<?php

namespace App\Http\Controllers;

use App\Models\SavingsGoal;
use App\Services\CurrencyRateService;
use App\Services\DecimalMathService;
use App\Services\ReportingCurrencySnapshotService;
use App\Services\StaleReportingRateException;
use DomainException;
use App\Services\SavingsGoalPlanningService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class SavingsController extends Controller
{
    public function index(Request $request, SavingsGoalPlanningService $planner, CurrencyRateService $currencies): View
    {
        $month = $request->query('month', now(config('app.timezone'))->format('Y-m'));
        abort_unless(preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month), 404);
        $start = $month.'-01';
        $end = now()->parse($start)->endOfMonth()->toDateString();
        $user = $request->user();
        $goals = $user->savingsGoals()->withSum('contributions', 'amount')->orderBy('due_date')->get();

        return view('finance.savings.index', [
            'records' => $user->savings()->with('savingsGoal')->whereBetween('transaction_date', [$start, $end])
                ->latest('transaction_date')->paginate(15)->withQueryString(),
            'goals' => $goals,
            'goalPlans' => $planner->forGoals($goals),
            'month' => $month,
            'monthlyTotal' => $user->savings()->whereBetween('transaction_date', [$start, $end])->sum('amount'),
            'submissionToken' => (string) Str::uuid(),
            'currencies' => $currencies->currencies(),
        ]);
    }

    public function storeGoal(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:100'],
            'target_amount' => ['nullable', 'numeric', 'gt:0', 'decimal:0,2', 'max:999999999999'],
            'due_date' => ['nullable', 'date', 'after_or_equal:today'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);
        $request->user()->savingsGoals()->create($data);

        return back()->with('success', 'Savings goal created.');
    }

    public function updateGoal(Request $request, int $goal): RedirectResponse
    {
        $data = $request->validate([
            'lock_version' => ['required', 'integer', 'min:0'],
            'title' => ['required', 'string', 'max:100'],
            'target_amount' => ['nullable', 'numeric', 'gt:0', 'decimal:0,2', 'max:999999999999'],
            'due_date' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);
        $user = $request->user();
        $user->savingsGoals()->whereKey($goal)->firstOrFail();
        $version = (int) $data['lock_version'];
        unset($data['lock_version']);
        DB::transaction(function () use ($user, $goal, $version, $data): void {
            $updated = $user->savingsGoals()->whereKey($goal)->where('lock_version', $version)
                ->update([...$data, 'lock_version' => DB::raw('lock_version + 1')]);
            abort_unless($updated === 1, 409, 'This savings goal changed after you opened it. Refresh and try again.');
            $this->syncGoal($user->savingsGoals()->whereKey($goal)->firstOrFail());
        });

        return back()->with('success', 'Savings goal updated.');
    }

    public function destroyGoal(Request $request, int $goal): RedirectResponse
    {
        $data = $request->validate(['lock_version' => ['required', 'integer', 'min:0']]);
        $user = $request->user();
        $user->savingsGoals()->whereKey($goal)->firstOrFail();
        DB::transaction(function () use ($user, $goal, $data): void {
            $deleted = $user->savingsGoals()->whereKey($goal)->where('lock_version', (int) $data['lock_version'])->delete();
            abort_unless($deleted === 1, 409, 'This savings goal changed after you opened it. Refresh before deleting it.');
            // Contributions survive goal deletion; the nullable foreign key is set to null.
        });

        return back()->with('success', 'Savings goal deleted. Its contribution history was retained.');
    }

    public function store(Request $request, CurrencyRateService $currencies, DecimalMathService $decimal, ReportingCurrencySnapshotService $reportingSnapshots): RedirectResponse
    {
        $data = $request->validate([
            'submission_token' => ['required', 'uuid'],
            'currency' => ['nullable', 'string', 'size:3', 'in:KES,USD,EUR,GBP,TZS,UGX,ZAR,AED,INR,CAD,AUD,JPY,CHF,CNY,NGN'],
            'accept_stale_rate' => ['sometimes', 'boolean'],
            'goal_id' => ['nullable', 'integer', Rule::exists('savings_goals', 'id')->where('user_id', $request->user()->id)],
            'goal' => ['nullable', 'string', 'max:100', 'required_without:goal_id'],
            'amount' => ['required', 'numeric', 'gt:0', 'decimal:0,2', 'max:999999999999'],
            'transaction_date' => ['required', 'date', 'before_or_equal:today'],
        ]);
        $token = $data['submission_token'];
        unset($data['submission_token']);
        // Idempotent replay returns before another FX lookup or snapshot mutation.
        $existing = $request->user()->savings()->where('submission_token', $token)->first();
        if ($existing) {
            return back()->with('success', 'Savings contribution was already saved.');
        }

        $goalId = $data['goal_id'] ?? null;
        $goal = $goalId ? $request->user()->savingsGoals()->whereKey($goalId)->firstOrFail() : null;
        $originalAmount = $data['amount'];
        $originalCurrency = $data['currency'] ?? 'KES';
        $quote = $currencies->quote($originalCurrency, 'KES', $data['transaction_date']);

        if ($quote === null || is_string($quote['rate'] ?? null) === false
            || preg_match('/^\d+(?:\.\d+)?$/D', $quote['rate']) !== 1
            || $decimal->compare($quote['rate'], '0') <= 0
            || empty($quote['updated_at']) || empty($quote['retrieved_at']) || empty($quote['source'])) {
            return back()->withErrors(['currency' => 'A valid exchange rate is not available. Choose KES or try again later.'])->withInput();
        }

        if ($quote['stale'] === true && $request->boolean('accept_stale_rate') === false) {
            $quote['rate_display_6'] = $decimal->formatThousands($quote['rate'], 6);

            return back()->withErrors(['currency' => 'Review and explicitly accept the cached rate before saving.'])
                ->with('stale_savings_quote', $quote)->withInput();
        }

        $convertedAmount = $decimal->multiply($originalAmount, $quote['rate'], 2);
        if ($decimal->compare($convertedAmount, '999999999999.99') > 0) {
            return back()->withErrors(['amount' => 'The converted KES amount exceeds the maximum supported savings value.'])->withInput();
        }

        $data['amount'] = $convertedAmount;
        $data['original_amount'] = $originalAmount;
        $data['original_currency'] = $originalCurrency;
        $data['exchange_rate'] = $decimal->toFixed($quote['rate'], 10);
        $data['converted_amount'] = $convertedAmount;
        $data['exchange_rate_date'] = $originalCurrency === 'KES' ? null : $quote['updated_at'];
        $data['exchange_rate_updated_at'] = $originalCurrency === 'KES' ? null : $quote['updated_at'];
        $data['exchange_rate_retrieved_at'] = $originalCurrency === 'KES' ? null : $quote['retrieved_at'];
        $data['exchange_rate_source'] = $originalCurrency === 'KES' ? 'Same currency' : $quote['source'];
        $acceptStaleRate = $request->boolean('accept_stale_rate');
        try {
            $data = [...$data, ...$reportingSnapshots->snapshot(
                $convertedAmount,
                'KES',
                (string) $request->user()->base_currency,
                $data['transaction_date'],
                $acceptStaleRate,
            )];
        } catch (StaleReportingRateException $exception) {
            return back()->withErrors(['currency' => 'Review and explicitly accept the cached reporting-currency rate before saving.'])
                ->with('stale_reporting_quote', $exception->quote)->withInput();
        } catch (DomainException $exception) {
            return back()->withErrors(['currency' => $exception->getMessage()])->withInput();
        }
        unset($data['currency'], $data['accept_stale_rate']);

        $saveResult = DB::transaction(function () use ($request, $data, $token, $goal): array {
            // PostgreSQL INSERT ... ON CONFLICT DO NOTHING makes retries safe even
            // when two identical submissions arrive at the same time.
            $inserted = DB::table('savings')->insertOrIgnore([
                'user_id' => $request->user()->id,
                'goal_id' => $goal?->id,
                'goal' => $goal?->title ?? $data['goal'],
                'amount' => $data['amount'],
                'original_amount' => $data['original_amount'],
                'original_currency' => $data['original_currency'],
                'exchange_rate' => $data['exchange_rate'],
                'converted_amount' => $data['converted_amount'],
                'exchange_rate_date' => $data['exchange_rate_date'],
                'exchange_rate_updated_at' => $data['exchange_rate_updated_at'],
                'exchange_rate_retrieved_at' => $data['exchange_rate_retrieved_at'],
                'exchange_rate_source' => $data['exchange_rate_source'],
                'base_currency' => $data['base_currency'],
                'reporting_amount' => $data['reporting_amount'],
                'reporting_exchange_rate' => $data['reporting_exchange_rate'],
                'reporting_exchange_rate_date' => $data['reporting_exchange_rate_date'],
                'reporting_exchange_rate_updated_at' => $data['reporting_exchange_rate_updated_at'],
                'reporting_exchange_rate_retrieved_at' => $data['reporting_exchange_rate_retrieved_at'],
                'reporting_exchange_rate_source' => $data['reporting_exchange_rate_source'],
                'transaction_date' => $data['transaction_date'],
                'savings_month' => substr($data['transaction_date'], 0, 7),
                'submission_token' => $token,
                'lock_version' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            if ($inserted !== 1) {
                return ['created' => false, 'goal_reached' => false];
            }

            return ['created' => true, 'goal_reached' => $goal ? $this->syncGoal($goal) : false];
        });

        $response = back()->with('success', 'Savings contribution saved.');
        if ($saveResult['created'] === false) {
            return $response;
        }

        return $saveResult['goal_reached']
            ? $response->with('sound_event', 'savings_goal_reached')
            : $response->with('sound_event', 'savings_saved');
    }

    public function update(Request $request, int $saving, DecimalMathService $decimal, ReportingCurrencySnapshotService $reportingSnapshots): RedirectResponse
    {
        $data = $request->validate([
            'lock_version' => ['required', 'integer', 'min:0'],
            'goal_id' => ['nullable', 'integer', Rule::exists('savings_goals', 'id')->where('user_id', $request->user()->id)],
            'goal' => ['nullable', 'string', 'max:100', 'required_without:goal_id'],
            'amount' => ['required', 'numeric', 'gt:0', 'decimal:0,2', 'max:999999999999'],
            'transaction_date' => ['required', 'date', 'before_or_equal:today'],
            'accept_stale_rate' => ['sometimes', 'boolean'],
        ]);
        $user = $request->user();
        $record = $user->savings()->whereKey($saving)->firstOrFail();
        $goalId = $data['goal_id'] ?? null;
        $goal = $goalId ? $user->savingsGoals()->whereKey($goalId)->firstOrFail() : null;
        $oldGoalId = $record->goal_id;
        if (($record->original_currency ?? 'KES') !== 'KES'
            && $decimal->compare($data['amount'], (string) $record->amount) !== 0) {
            return back()->withErrors(['amount' => 'This contribution has a foreign-currency snapshot. Its KES amount cannot be changed until an explicit conversion workflow is available.']);
        }

        $acceptStaleRate = $request->boolean('accept_stale_rate');
        unset($data['accept_stale_rate']);

        if (($record->original_currency ?? 'KES') === 'KES') {
            $data['original_amount'] = $data['amount'];
            $data['original_currency'] = 'KES';
            $data['exchange_rate'] = '1.0000000000';
            $data['converted_amount'] = $data['amount'];
            $data['exchange_rate_date'] = null;
            $data['exchange_rate_updated_at'] = null;
            $data['exchange_rate_retrieved_at'] = null;
            $data['exchange_rate_source'] = 'Same currency';
            try {
                $data = [...$data, ...$reportingSnapshots->snapshot(
                    $data['amount'],
                    'KES',
                    (string) $record->base_currency,
                    $data['transaction_date'],
                    $acceptStaleRate,
                )];
            } catch (StaleReportingRateException $exception) {
                return back()->withErrors(['currency' => 'Review and explicitly accept the cached reporting-currency rate before updating.'])
                    ->with('stale_reporting_quote', [...$exception->quote, 'record_id' => $record->id])->withInput();
            } catch (DomainException $exception) {
                return back()->withErrors(['currency' => $exception->getMessage()])->withInput();
            }
        } else {
            unset($data['amount']);
        }

        DB::transaction(function () use ($user, $record, $goal, $data, $oldGoalId): void {
            $updated = $user->savings()->whereKey($record->id)->where('lock_version', (int) $data['lock_version'])->update([
                'goal_id' => $goal?->id,
                'goal' => $goal?->title ?? $data['goal'],
                'amount' => $data['amount'] ?? $record->amount,
                'original_amount' => $data['original_amount'] ?? $record->original_amount,
                'original_currency' => $data['original_currency'] ?? $record->original_currency,
                'exchange_rate' => $data['exchange_rate'] ?? $record->exchange_rate,
                'converted_amount' => $data['converted_amount'] ?? $record->converted_amount,
                'exchange_rate_date' => $data['exchange_rate_date'] ?? $record->exchange_rate_date,
                'exchange_rate_updated_at' => $data['exchange_rate_updated_at'] ?? $record->exchange_rate_updated_at,
                'exchange_rate_retrieved_at' => $data['exchange_rate_retrieved_at'] ?? $record->exchange_rate_retrieved_at,
                'exchange_rate_source' => $data['exchange_rate_source'] ?? $record->exchange_rate_source,
                'base_currency' => $data['base_currency'] ?? $record->base_currency ?? 'KES',
                'reporting_amount' => $data['reporting_amount'] ?? $record->reporting_amount,
                'reporting_exchange_rate' => $data['reporting_exchange_rate'] ?? $record->reporting_exchange_rate,
                'reporting_exchange_rate_date' => $data['reporting_exchange_rate_date'] ?? $record->reporting_exchange_rate_date,
                'reporting_exchange_rate_updated_at' => $data['reporting_exchange_rate_updated_at'] ?? $record->reporting_exchange_rate_updated_at,
                'reporting_exchange_rate_retrieved_at' => $data['reporting_exchange_rate_retrieved_at'] ?? $record->reporting_exchange_rate_retrieved_at,
                'reporting_exchange_rate_source' => $data['reporting_exchange_rate_source'] ?? $record->reporting_exchange_rate_source,
                'transaction_date' => $data['transaction_date'],
                'savings_month' => substr($data['transaction_date'], 0, 7),
                'lock_version' => DB::raw('lock_version + 1'),
            ]);
            abort_unless($updated === 1, 409, 'This contribution changed after you opened it. Refresh and try again.');
            foreach (array_unique(array_filter([$oldGoalId, $goal?->id])) as $goalId) {
                $ownedGoal = $user->savingsGoals()->whereKey($goalId)->first();
                if ($ownedGoal) {
                    $this->syncGoal($ownedGoal);
                }
            }
        });

        return back()->with('success', 'Savings contribution updated.');
    }

    public function destroy(Request $request, int $saving): RedirectResponse
    {
        $data = $request->validate(['lock_version' => ['required', 'integer', 'min:0']]);
        $user = $request->user();
        $record = $user->savings()->whereKey($saving)->firstOrFail();
        DB::transaction(function () use ($user, $record, $data): void {
            $deleted = $user->savings()->whereKey($record->id)->where('lock_version', (int) $data['lock_version'])->delete();
            abort_unless($deleted === 1, 409, 'This contribution changed after you opened it. Refresh before deleting it.');
            if ($record->goal_id) {
                $goal = $user->savingsGoals()->whereKey($record->goal_id)->first();
                if ($goal) {
                    $this->syncGoal($goal);
                }
            }
        });

        return back()->with('success', 'Savings contribution deleted.');
    }

    /** Derive the denormalized balance from the ledger after each contribution mutation. */
    private function syncGoal(SavingsGoal $goal): bool
    {
        // Serialize balance reconciliation for this goal when concurrent contributions arrive.
        $lockedGoal = SavingsGoal::query()->whereKey($goal->id)->lockForUpdate()->firstOrFail();
        $wasCompleted = $lockedGoal->status === 'completed';
        $total = $lockedGoal->contributions()->sum('amount');
        $completed = $lockedGoal->target_amount !== null
            && $this->toMinorUnits((string) $total) >= $this->toMinorUnits((string) $lockedGoal->target_amount);

        $lockedGoal->forceFill([
            'current_amount' => $total,
            'status' => $completed ? 'completed' : 'active',
        ])->save();

        return $wasCompleted === false && $completed;
    }

    /** Convert a non-negative decimal money value to integer cents without floats. */
    private function toMinorUnits(string $amount): int
    {
        [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '0');

        return ((int) $whole * 100) + (int) str_pad(substr($fraction, 0, 2), 2, '0');
    }
}
