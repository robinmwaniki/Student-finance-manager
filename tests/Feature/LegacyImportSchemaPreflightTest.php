<?php

namespace Tests\Feature;

use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Builder;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\TestCase;

class LegacyImportSchemaPreflightTest extends TestCase
{
    public function test_import_stops_before_transactions_when_a_required_source_column_is_missing(): void
    {
        $this->app->detectEnvironment(fn (): string => 'staging');

        config([
            'legacy-import.allowed_environment' => 'staging',
            'legacy-import.source_connection' => 'legacy_mysql',
            'legacy-import.target_connection' => 'pgsql',
            'legacy-import.allowed_source_hosts' => ['legacy-test:3306'],
            'legacy-import.allowed_source_databases' => ['legacy_finance_test'],
            'legacy-import.allowed_target_hosts' => ['postgres-test:5432'],
            'legacy-import.allowed_target_databases' => ['student_finance_test'],
            'database.connections.legacy_mysql' => [
                'driver' => 'mysql', 'host' => 'legacy-test', 'port' => 3306, 'database' => 'legacy_finance_test',
            ],
            'database.connections.pgsql' => [
                'driver' => 'pgsql', 'host' => 'postgres-test', 'port' => 5432, 'database' => 'student_finance_test',
            ],
        ]);

        // DB::shouldReceive swaps the facade's DatabaseManager in the container.
        // Preserve and restore the real manager so later tests do not inherit it.
        $databaseManager = $this->app->make('db');

        $sourceConnection = Mockery::mock(Connection::class);
        $targetConnection = Mockery::mock(Connection::class);
        $sourceConnection->shouldReceive('transactionLevel')->andReturn(0);
        $targetConnection->shouldReceive('transactionLevel')->andReturn(0);
        DB::shouldReceive('getConnections')->andReturn([
            'legacy_mysql' => $sourceConnection,
            'pgsql' => $targetConnection,
        ]);
        DB::shouldReceive('connection')->withNoArgs()->andReturn($sourceConnection);
        DB::shouldReceive('connection')->atLeast()->once()->with('legacy_mysql')->andReturn($sourceConnection);
        DB::shouldReceive('connection')->atLeast()->once()->with('pgsql')->andReturn($targetConnection);

        $sourceSchema = Mockery::mock(Builder::class);
        $targetSchema = Mockery::mock(Builder::class);
        $sourceConnection->shouldReceive('getSchemaBuilder')->atLeast()->once()->andReturn($sourceSchema);
        $targetConnection->shouldReceive('getSchemaBuilder')->atLeast()->once()->andReturn($targetSchema);
        $sourceSchema->shouldReceive('hasTable')->once()->with('users')->andReturn(true);
        $sourceSchema->shouldReceive('hasTable')->once()->with('income')->andReturn(true);
        $sourceSchema->shouldReceive('getColumnListing')->andReturnUsing(
            fn (string $table): array => $table === 'income'
                ? ['id', 'user_id', 'amount', 'date', 'tag']
                : ['id', 'fullname', 'email', 'password', 'points', 'avatar', 'user_id', 'category', 'source', 'date', 'tag', 'amount', 'limit_amount', 'budget_month', 'title', 'target_amount', 'current_amount', 'due_date', 'status', 'notes', 'goal', 'savings_month', 'description', 'type', 'unlocked_at', 'message', 'read_at', 'frequency', 'next_due', 'label', 'day_of_month', 'active', 'recurring_id', 'applied_month', 'applied_at']
        );
        $targetSchema->shouldReceive('hasTable')->once()->with('users')->andReturn(true);
        // The importer verifies the corresponding target table before it
        // validates the source columns, so both target tables must exist here.
        $targetSchema->shouldReceive('hasTable')->once()->with('income')->andReturn(true);

        try {
            $this->artisan('finance:import-legacy')
                ->expectsOutputToContain('Legacy source table income is missing required columns: source.')
                ->assertExitCode(1);
        } finally {
            $this->app->instance('db', $databaseManager);
            DB::clearResolvedInstance('db');
        }
    }
}
