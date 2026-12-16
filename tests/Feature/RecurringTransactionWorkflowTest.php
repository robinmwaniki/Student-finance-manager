<?php

namespace Tests\Feature;

use App\Jobs\ProcessRecurringTransactionsForUser;
use App\Models\User;
use App\Services\RecurringTransactionProcessor;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use DomainException;
use RuntimeException;
use App\Services\RecurringCashFlowProjectionService;
use App\Services\ReportingCurrencySnapshotService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Tests\TestCase;

class RecurringTransactionWorkflowTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_user_can_create_and_view_a_recurring_expense(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user)->post(route('recurring.store'), [
            'label' => 'Monthly rent',
            'type' => 'expense',
            'category' => 'Housing',
            'amount' => '12000.00',
            'frequency' => 'monthly',
            'next_due' => '2026-12-01',
            'day_of_month' => 1,
        ])->assertRedirect();

        $this->assertDatabaseHas('recurring_transactions', [
            'user_id' => $user->id,
            'label' => 'Monthly rent',
            'base_currency' => 'KES',
            'type' => 'expense',
            'frequency' => 'monthly',
            'active' => true,
        ]);

        $this->actingAs($user)->get(route('recurring.index'))->assertOk()->assertSee('Monthly rent');
    }

    public function test_due_daily_expense_is_applied_once_and_advances_schedule(): void
    {
        Carbon::setTestNow('2026-11-19 10:00:00');
        $user = $this->makeUser();
        $schedule = $user->recurringTransactions()->create([
            'label' => 'Daily commute',
            'type' => 'expense',
            'category' => 'Transport',
            'amount' => '150.00',
            'frequency' => 'daily',
            'next_due' => '2026-11-19',
            'status' => 'active',
            'active' => true,
        ]);

        $this->actingAs($user)->post(route('recurring.process'), ['recurring_id' => $schedule->id])->assertRedirect();

        $this->assertDatabaseHas('expenses', [
            'user_id' => $user->id,
            'category' => 'Transport',
            'amount' => '150.00',
            'transaction_date' => '2026-11-19',
        ]);
        $expense = $user->expenses()->firstOrFail();
        $this->assertSame('150.00', $expense->reporting_amount);
        $this->assertSame('KES', $expense->base_currency);
        $this->assertSame('Same currency', $expense->reporting_exchange_rate_source);
        $this->assertDatabaseHas('recurring_log', [
            'recurring_id' => $schedule->id,
            'period_key' => 'D:2026-11-19',
            'expense_id' => $expense->id,
        ]);
        $this->assertDatabaseHas('recurring_transactions', ['id' => $schedule->id, 'next_due' => '2026-11-20']);

        app(RecurringTransactionProcessor::class)->process($user->id, $schedule->id);
        $this->assertDatabaseCount('expenses', 1);
        $this->assertDatabaseCount('recurring_log', 1);
    }

    public function test_weekly_income_catches_up_missed_periods_without_duplicates(): void
    {
        Carbon::setTestNow('2026-11-19 12:00:00');
        $user = $this->makeUser();
        $schedule = $user->recurringTransactions()->create([
            'label' => 'Weekly allowance',
            'type' => 'income',
            'amount' => '2000.00',
            'frequency' => 'weekly',
            'next_due' => '2026-11-05',
            'status' => 'active',
            'active' => true,
        ]);

        $count = app(RecurringTransactionProcessor::class)->process($user->id, $schedule->id);

        $this->assertSame(3, $count);
        $this->assertDatabaseCount('income', 3);
        $this->assertSame(3, $user->income()->where('reporting_amount', '2000.00')->count());
        $this->assertSame(3, $user->income()->where('base_currency', 'KES')->count());
        $this->assertDatabaseCount('recurring_log', 3);
        $this->assertDatabaseHas('recurring_log', ['period_key' => 'W:2026-46']);
        $this->assertDatabaseHas('recurring_transactions', ['id' => $schedule->id, 'next_due' => '2026-11-26']);
    }

    public function test_monthly_schedule_clamps_short_month_and_restores_configured_day(): void
    {
        Carbon::setTestNow('2026-04-30 09:00:00');
        $user = $this->makeUser();
        $schedule = $user->recurringTransactions()->create([
            'label' => 'Monthly subscription',
            'type' => 'expense',
            'category' => 'Subscriptions',
            'amount' => '499.00',
            'frequency' => 'monthly',
            'next_due' => '2026-04-30',
            'day_of_month' => 31,
            'status' => 'active',
            'active' => true,
        ]);

        app(RecurringTransactionProcessor::class)->process($user->id, $schedule->id);

        $this->assertDatabaseHas('recurring_transactions', ['id' => $schedule->id, 'next_due' => '2026-05-31']);
        $this->assertDatabaseHas('recurring_log', ['period_key' => 'M:2026-04']);
    }

    public function test_paused_schedule_is_not_processed_and_can_be_resumed(): void
    {
        Carbon::setTestNow('2026-11-19');
        $user = $this->makeUser();
        $schedule = $user->recurringTransactions()->create([
            'type' => 'expense',
            'category' => 'Food',
            'amount' => '300.00',
            'frequency' => 'daily',
            'next_due' => '2026-11-18',
            'status' => 'active',
            'active' => true,
        ]);

        $this->actingAs($user)->patch(route('recurring.toggle', $schedule))->assertRedirect();
        $this->assertDatabaseHas('recurring_transactions', ['id' => $schedule->id, 'active' => false, 'status' => 'paused']);

        app(RecurringTransactionProcessor::class)->process($user->id);
        $this->assertDatabaseCount('expenses', 0);

        $this->actingAs($user)->patch(route('recurring.toggle', $schedule))->assertRedirect();
        app(RecurringTransactionProcessor::class)->process($user->id);
        $this->assertDatabaseCount('expenses', 2);
    }

    public function test_user_cannot_process_another_users_recurring_schedule(): void
    {
        $owner = $this->makeUser('owner@example.test');
        $other = $this->makeUser('other@example.test');
        $schedule = $owner->recurringTransactions()->create([
            'type' => 'income',
            'amount' => '100.00',
            'frequency' => 'daily',
            'next_due' => '2026-11-18',
            'status' => 'active',
            'active' => true,
        ]);

        $this->actingAs($other)->post(route('recurring.process'), ['recurring_id' => $schedule->id])->assertNotFound();
        $this->assertDatabaseCount('income', 0);
    }

    public function test_failed_occurrence_rolls_back_ledger_log_and_schedule_advance(): void
    {
        Carbon::setTestNow('2026-11-19');
        $user = $this->makeUser();
        $schedule = $user->recurringTransactions()->create([
            'type' => 'unsupported',
            'amount' => '100.00',
            'frequency' => 'daily',
            'next_due' => '2026-11-19',
            'status' => 'active',
            'active' => true,
        ]);

        try {
            app(RecurringTransactionProcessor::class)->process($user->id, $schedule->id);
            $this->fail('An unsupported type must not be applied.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('income', 0);
            $this->assertDatabaseCount('expenses', 0);
            $this->assertDatabaseCount('recurring_log', 0);
            $this->assertDatabaseHas('recurring_transactions', ['id' => $schedule->id, 'next_due' => '2026-11-19']);
        }
    }

    public function test_processor_handles_more_than_one_schedule_batch_without_skipping_updated_due_rows(): void
    {
        Carbon::setTestNow('2026-11-19 10:00:00');
        $user = $this->makeUser();

        for ($index = 1; $index <= 101; $index++) {
            $user->recurringTransactions()->create([
                'label' => 'Daily expense '.$index,
                'type' => 'expense',
                'category' => 'Utilities',
                'amount' => '10.00',
                'frequency' => 'daily',
                'next_due' => '2026-11-19',
                'status' => 'active',
                'active' => true,
            ]);
        }

        $processed = app(RecurringTransactionProcessor::class)->process($user->id);

        $this->assertSame(101, $processed);
        $this->assertDatabaseCount('expenses', 101);
        $this->assertDatabaseCount('recurring_log', 101);
        $this->assertSame(
            101,
            $user->recurringTransactions()->whereDate('next_due', '2026-11-20')->count()
        );
    }

    public function test_scheduled_command_processes_due_records_across_multiple_database_batches(): void
    {
        Carbon::setTestNow('2026-11-19 00:05:00');
        $first = $this->makeUser('first@example.test');
        $second = $this->makeUser('second@example.test');

        foreach ([$first, $second] as $user) {
            $user->recurringTransactions()->create([
                'type' => 'expense',
                'category' => 'Utilities',
                'amount' => '75.50',
                'frequency' => 'monthly',
                'next_due' => '2026-11-19',
                'day_of_month' => 19,
                'status' => 'active',
                'active' => true,
            ]);
        }

        $this->artisan('finance:process-recurring', ['--chunk' => 1])->assertExitCode(0);

        $this->assertDatabaseCount('expenses', 2);
        $this->assertDatabaseCount('recurring_log', 2);
        $this->assertDatabaseHas('expenses', ['user_id' => $first->id, 'wallet_id' => $first->wallets()->where('is_default', true)->value('id')]);
        $this->assertDatabaseHas('expenses', ['user_id' => $second->id, 'wallet_id' => $second->wallets()->where('is_default', true)->value('id')]);
    }

    public function test_scheduled_command_emits_structured_run_metrics_without_user_identifiers(): void
    {
        Carbon::setTestNow('2026-11-19 00:05:00');
        $user = $this->makeUser();
        $user->recurringTransactions()->create([
            'type' => 'expense',
            'category' => 'Utilities',
            'amount' => '75.50',
            'frequency' => 'monthly',
            'next_due' => '2026-11-19',
            'day_of_month' => 19,
            'status' => 'active',
            'active' => true,
        ]);

        Log::spy();

        $this->artisan('finance:process-recurring', ['--chunk' => 1])->assertExitCode(0);

        Log::shouldHaveReceived('info')->withArgs(function (string $message, array $context): bool {
            return $message === 'Recurring processing run started'
                && ($context['event'] ?? null) === 'recurring.processing.started'
                && ($context['chunk_size'] ?? null) === 1;
        })->once();

        Log::shouldHaveReceived('info')->withArgs(function (string $message, array $context): bool {
            return $message === 'Recurring processing run completed'
                && ($context['event'] ?? null) === 'recurring.processing.completed'
                && ($context['chunk_size'] ?? null) === 1
                && ($context['batches_processed'] ?? null) === 1
                && ($context['users_attempted'] ?? null) === 1
                && ($context['occurrences_processed'] ?? null) === 1
                && ($context['failed_users'] ?? null) === 0
                && is_int($context['duration_ms'] ?? null)
                && $context['duration_ms'] >= 0
                && ! array_key_exists('user_id', $context)
                && ! array_key_exists('email', $context);
        })->once();
    }

    public function test_async_command_dispatches_one_bounded_job_per_due_user(): void
    {
        Carbon::setTestNow('2026-11-19 00:05:00');
        $first = $this->makeUser('first@example.test');
        $second = $this->makeUser('second@example.test');

        foreach ([$first, $second] as $user) {
            $user->recurringTransactions()->create([
                'type' => 'expense',
                'category' => 'Utilities',
                'amount' => '75.50',
                'frequency' => 'monthly',
                'next_due' => '2026-11-19',
                'day_of_month' => 19,
                'status' => 'active',
                'active' => true,
            ]);
        }

        Queue::fake();

        $this->artisan('finance:process-recurring', ['--chunk' => 1, '--async' => true])
            ->assertExitCode(0);

        Queue::assertPushedOn('recurring', ProcessRecurringTransactionsForUser::class, fn ($job): bool => $job->userId === $first->id);
        Queue::assertPushedOn('recurring', ProcessRecurringTransactionsForUser::class, fn ($job): bool => $job->userId === $second->id);
        Queue::assertPushed(ProcessRecurringTransactionsForUser::class, 2);
        $this->assertDatabaseCount('expenses', 0);
    }

    public function test_queued_user_job_applies_due_occurrences_through_the_idempotent_processor(): void
    {
        Carbon::setTestNow('2026-11-19 00:05:00');
        $user = $this->makeUser();
        $user->recurringTransactions()->create([
            'type' => 'expense',
            'category' => 'Utilities',
            'amount' => '75.50',
            'frequency' => 'daily',
            'next_due' => '2026-11-19',
            'status' => 'active',
            'active' => true,
        ]);

        (new ProcessRecurringTransactionsForUser($user->id))->handle(app(RecurringTransactionProcessor::class));
        (new ProcessRecurringTransactionsForUser($user->id))->handle(app(RecurringTransactionProcessor::class));

        $this->assertDatabaseCount('expenses', 1);
        $this->assertDatabaseCount('recurring_log', 1);
    }

    public function test_queued_user_job_emits_low_cardinality_lifecycle_metrics(): void
    {
        Carbon::setTestNow('2026-11-19 00:05:00');
        $user = $this->makeUser();
        $user->recurringTransactions()->create([
            'type' => 'expense',
            'category' => 'Utilities',
            'amount' => '75.50',
            'frequency' => 'daily',
            'next_due' => '2026-11-19',
            'status' => 'active',
            'active' => true,
        ]);

        Log::spy();

        (new ProcessRecurringTransactionsForUser($user->id))->onQueue('recurring')
            ->handle(app(RecurringTransactionProcessor::class));

        Log::shouldHaveReceived('info')->withArgs(function (string $message, array $context): bool {
            return $message === 'Recurring queue job started'
                && ($context['event'] ?? null) === 'recurring.processing.job_started'
                && ($context['queue'] ?? null) === 'recurring'
                && ($context['attempt'] ?? null) === 1
                && ! array_key_exists('user_id', $context);
        })->once();

        Log::shouldHaveReceived('info')->withArgs(function (string $message, array $context): bool {
            return $message === 'Recurring queue job completed'
                && ($context['event'] ?? null) === 'recurring.processing.job_completed'
                && ($context['queue'] ?? null) === 'recurring'
                && ($context['attempt'] ?? null) === 1
                && ($context['occurrences_processed'] ?? null) === 1
                && is_int($context['duration_ms'] ?? null)
                && $context['duration_ms'] >= 0
                && ! array_key_exists('user_id', $context)
                && ! array_key_exists('email', $context);
        })->once();
    }

    public function test_queued_job_logs_failed_attempt_without_sensitive_identifiers_and_rethrows(): void
    {
        $user = $this->makeUser();
        Log::spy();
        $processor = $this->createMock(RecurringTransactionProcessor::class);
        $processor->expects($this->once())
            ->method('process')
            ->with($user->id)
            ->willThrowException(new \RuntimeException('Synthetic processor failure'));

        try {
            (new ProcessRecurringTransactionsForUser($user->id))->onQueue('recurring')->handle($processor);
            $this->fail('The queue worker must receive the exception so it can retry the job.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Synthetic processor failure', $exception->getMessage());
        }

        Log::shouldHaveReceived('warning')->withArgs(function (string $message, array $context): bool {
            return $message === 'Recurring queue job attempt failed'
                && ($context['event'] ?? null) === 'recurring.processing.job_attempt_failed'
                && ($context['queue'] ?? null) === 'recurring'
                && ($context['attempt'] ?? null) === 1
                && is_int($context['duration_ms'] ?? null)
                && $context['duration_ms'] >= 0
                && ! array_key_exists('user_id', $context)
                && ! array_key_exists('email', $context);
        })->once();
    }

    public function test_scheduled_command_rejects_unsafe_batch_sizes(): void
    {
        $this->artisan('finance:process-recurring', ['--chunk' => 0])->assertExitCode(2);
        $this->artisan('finance:process-recurring', ['--chunk' => 1001])->assertExitCode(2);
        $this->artisan('finance:process-recurring', ['--chunk' => 'not-a-number'])->assertExitCode(2);

        $this->assertDatabaseCount('expenses', 0);
    }

    public function test_recurring_command_is_registered_in_the_laravel_scheduler(): void
    {
        $scheduled = collect(Schedule::events())->first(
            fn ($event) => str_contains($event->command ?? '', 'finance:process-recurring')
        );

        $this->assertNotNull($scheduled);
        $this->assertSame('5 0 * * *', $scheduled->expression);
    }

    public function test_non_kes_recurring_schedule_requires_complete_snapshot_and_copies_it_to_generated_entries(): void
    {
        Carbon::setTestNow('2026-12-16 10:00:00');
        $user = $this->makeUser();
        $schedule = $user->recurringTransactions()->create([
            'label' => 'USD subscription',
            'type' => 'expense',
            'category' => 'Software',
            'amount' => '130.00',
            'frequency' => 'daily',
            'next_due' => '2026-12-16',
            'status' => 'active',
            'active' => true,
            'base_currency' => 'USD',
            'reporting_amount' => '1.00',
            'reporting_exchange_rate' => '0.0076923077',
            'reporting_exchange_rate_date' => '2026-12-15',
            'reporting_exchange_rate_updated_at' => '2026-12-15 00:00:00',
            'reporting_exchange_rate_retrieved_at' => '2026-12-16 09:00:00',
            'reporting_exchange_rate_source' => 'Test FX provider',
        ]);

        $processed = app(RecurringTransactionProcessor::class)->process($user->id, $schedule->id);

        $this->assertSame(1, $processed);
        $expense = $user->expenses()->firstOrFail();
        $this->assertSame('130.00', $expense->amount);
        $this->assertSame('KES', $expense->original_currency);
        $this->assertSame('USD', $expense->base_currency);
        $this->assertSame('1.00', $expense->reporting_amount);
        $this->assertSame('0.0076923077', $expense->reporting_exchange_rate);
        $this->assertSame('Test FX provider', $expense->reporting_exchange_rate_source);

        app(RecurringTransactionProcessor::class)->process($user->id, $schedule->id);
        $this->assertDatabaseCount('expenses', 1);
        $this->assertDatabaseCount('recurring_log', 1);
    }

    public function test_non_kes_recurring_schedule_cannot_be_saved_without_rate_provenance(): void
    {
        $user = $this->makeUser();

        $this->expectException(\DomainException::class);
        $user->recurringTransactions()->create([
            'type' => 'expense',
            'category' => 'Software',
            'amount' => '130.00',
            'frequency' => 'monthly',
            'next_due' => '2026-12-20',
            'base_currency' => 'USD',
            'reporting_amount' => '1.00',
            'reporting_exchange_rate' => '0.0076923077',
        ]);
    }

    public function test_projection_uses_reporting_amount_and_keeps_currency_partitioned(): void
    {
        Carbon::setTestNow('2026-12-16 10:00:00');
        $user = $this->makeUser();
        $user->forceFill(['base_currency' => 'USD'])->save();
        $user->recurringTransactions()->create([
            'label' => 'USD recurring expense',
            'type' => 'expense',
            'category' => 'Software',
            'amount' => '130.00',
            'frequency' => 'monthly',
            'next_due' => '2026-12-20',
            'base_currency' => 'USD',
            'reporting_amount' => '1.00',
            'reporting_exchange_rate' => '0.0076923077',
            'reporting_exchange_rate_date' => '2026-12-15',
            'reporting_exchange_rate_updated_at' => '2026-12-15 00:00:00',
            'reporting_exchange_rate_retrieved_at' => '2026-12-16 09:00:00',
            'reporting_exchange_rate_source' => 'Test FX provider',
        ]);

        $user->recurringTransactions()->create([
            'label' => 'Legacy KES recurring expense',
            'type' => 'expense',
            'category' => 'Transport',
            'amount' => '200.00',
            'frequency' => 'monthly',
            'next_due' => '2026-12-22',
            'base_currency' => 'KES',
        ]);

        $projection = app(\App\Services\RecurringCashFlowProjectionService::class)
            ->forMonth($user, CarbonImmutable::parse('2026-12-01'));

        $this->assertSame('USD', $projection['currency']);
        $this->assertSame('1.00', $projection['expenses']);
        $this->assertSame('1.00', $projection['items'][0]['amount_each']);
        $this->assertSame(['KES', 'USD'], collect($projection['currency_partitions'])->pluck('currency')->all());
        $this->assertSame('200.00', $projection['currency_partitions'][0]['expenses']);
        $this->assertSame('1.00', $projection['currency_partitions'][1]['expenses']);
    }

    public function test_creating_recurring_schedule_requires_explicit_stale_rate_acceptance(): void
    {
        Carbon::setTestNow('2026-12-16 10:00:00');
        $user = $this->makeUser();
        $user->forceFill(['base_currency' => 'USD'])->save();

        $this->mock(\App\Services\ReportingCurrencySnapshotService::class, function ($mock): void {
            $mock->shouldReceive('snapshot')
                ->once()
                ->with('130.00', 'KES', 'USD', '2026-12-16', false)
                ->andThrow(new \DomainException('The KES-to-USD rate is stale. Review and explicitly accept it.'));
        });

        $this->actingAs($user)->post(route('recurring.store'), [
            'type' => 'expense',
            'category' => 'Software',
            'amount' => '130.00',
            'frequency' => 'monthly',
            'next_due' => '2026-12-20',
        ])->assertSessionHasErrors('currency');

        $this->assertDatabaseCount('recurring_transactions', 0);
    }

    public function test_creating_recurring_schedule_persists_accepted_reporting_snapshot(): void
    {
        Carbon::setTestNow('2026-12-16 10:00:00');
        $user = $this->makeUser();
        $user->forceFill(['base_currency' => 'USD'])->save();

        $this->mock(\App\Services\ReportingCurrencySnapshotService::class, function ($mock): void {
            $mock->shouldReceive('snapshot')
                ->once()
                ->with('130.00', 'KES', 'USD', '2026-12-16', true)
                ->andReturn([
                    'base_currency' => 'USD',
                    'reporting_amount' => '1.00',
                    'reporting_exchange_rate' => '0.0076923077',
                    'reporting_exchange_rate_date' => '2026-12-15',
                    'reporting_exchange_rate_updated_at' => '2026-12-15 00:00:00',
                    'reporting_exchange_rate_retrieved_at' => '2026-12-16 09:00:00',
                    'reporting_exchange_rate_source' => 'Test FX provider',
                ]);
        });

        $this->actingAs($user)->post(route('recurring.store'), [
            'type' => 'expense',
            'category' => 'Software',
            'amount' => '130.00',
            'frequency' => 'monthly',
            'next_due' => '2026-12-20',
            'accept_stale_rate' => '1',
        ])->assertRedirect();

        $this->assertDatabaseHas('recurring_transactions', [
            'user_id' => $user->id,
            'amount' => '130.00',
            'base_currency' => 'USD',
            'reporting_amount' => '1.00',
            'reporting_exchange_rate' => '0.0076923077',
            'reporting_exchange_rate_source' => 'Test FX provider',
        ]);
    }

    public function test_editing_schedule_after_preference_change_preserves_posted_rows_and_snapshots_future_rows(): void
    {
        Carbon::setTestNow('2026-12-16 10:00:00');
        $user = $this->makeUser();
        $schedule = $user->recurringTransactions()->create([
            'label' => 'Daily subscription',
            'type' => 'income',
            'amount' => '100.00',
            'frequency' => 'daily',
            'next_due' => '2026-12-16',
            'status' => 'active',
            'active' => true,
        ]);

        app(RecurringTransactionProcessor::class)->process($user->id, $schedule->id);
        $posted = $user->income()->firstOrFail();
        $this->assertSame('KES', $posted->base_currency);
        $this->assertSame('100.00', $posted->amount);

        $user->forceFill(['base_currency' => 'USD'])->save();
        $this->mock(\App\Services\ReportingCurrencySnapshotService::class, function ($mock): void {
            $mock->shouldReceive('snapshot')
                ->once()
                ->with('200.00', 'KES', 'USD', '2026-12-16', false)
                ->andReturn([
                    'base_currency' => 'USD',
                    'reporting_amount' => '1.54',
                    'reporting_exchange_rate' => '0.0077000000',
                    'reporting_exchange_rate_date' => '2026-12-16',
                    'reporting_exchange_rate_updated_at' => '2026-12-16 00:00:00',
                    'reporting_exchange_rate_retrieved_at' => '2026-12-16 10:00:00',
                    'reporting_exchange_rate_source' => 'Test FX provider',
                ]);
        });

        $this->actingAs($user)->put(route('recurring.update', $schedule), [
            'label' => 'Daily subscription',
            'type' => 'income',
            'amount' => '200.00',
            'frequency' => 'daily',
            'next_due' => '2026-12-17',
        ])->assertRedirect();

        $this->assertSame('KES', $posted->fresh()->base_currency);
        $this->assertSame('100.00', $posted->fresh()->amount);
        $this->assertDatabaseHas('recurring_transactions', [
            'id' => $schedule->id,
            'amount' => '200.00',
            'base_currency' => 'USD',
            'reporting_amount' => '1.54',
        ]);

        Carbon::setTestNow('2026-12-17 10:00:00');
        app(RecurringTransactionProcessor::class)->process($user->id, $schedule->id);
        $future = $user->income()->orderByDesc('id')->firstOrFail();
        $this->assertSame('KES', $posted->fresh()->base_currency);
        $this->assertSame('USD', $future->base_currency);
        $this->assertSame('1.54', $future->reporting_amount);
        $this->assertSame('200.00', $future->amount);
    }

    private function makeUser(string $email = 'recurring@example.test'): User
    {
        static $counter = 0;
        $counter++;

        return User::create([
            'fullname' => 'Recurring Owner',
            'email' => $counter === 1 ? $email : str_replace('@', $counter.'@', $email),
            'password' => 'StrongPassword123',
        ]);
    }
}
