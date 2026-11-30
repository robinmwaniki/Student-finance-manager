<?php

namespace Tests\\Feature;

use Tests\\TestCase;

class DatabaseConnectionBudgetCommandTest extends TestCase
{
    public function test_it_reports_estimated_connections_and_remaining_budget(): void
    {
        $this->artisan('finance:database-connection-budget', [
            '--web-replicas' => 3,
            '--php-workers' => 4,
            '--queue-workers' => 2,
            '--headroom' => 6,
            '--db-limit' => 25,
        ])
            ->expectsOutputToContain('Estimated 20 of 25 allowed connections; 5 remaining.')
            ->assertExitCode(0);
    }

    public function test_strict_mode_fails_when_estimated_connections_exceed_database_limit(): void
    {
        $this->artisan('finance:database-connection-budget', [
            '--web-replicas' => 3,
            '--php-workers' => 4,
            '--queue-workers' => 2,
            '--headroom' => 6,
            '--db-limit' => 19,
            '--strict' => true,
        ])
            ->expectsOutputToContain('Estimated 20 of 19 allowed connections; -1 remaining.')
            ->assertExitCode(1);
    }

    public function test_strict_mode_requires_an_explicit_database_limit(): void
    {
        $this->artisan('finance:database-connection-budget --strict')
            ->expectsOutputToContain('Database/pooler limit is unknown')
            ->assertExitCode(1);
    }

    public function test_it_rejects_invalid_worker_counts(): void
    {
        $this->artisan('finance:database-connection-budget', [
            '--web-replicas' => 0,
        ])->assertExitCode(2);
    }
}
