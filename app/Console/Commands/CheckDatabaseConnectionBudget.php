<?php

namespace App\\Console\\Commands;

use Illuminate\\Console\\Command;

class CheckDatabaseConnectionBudget extends Command
{
    protected $signature = 'finance:database-connection-budget
        {--web-replicas=1 : Number of web application replicas}
        {--php-workers=2 : Maximum PHP-FPM workers per web replica}
        {--queue-workers=0 : Number of queue workers consuming the database}
        {--headroom=5 : Connections reserved for scheduler, migrations and operations}
        {--db-limit= : Maximum application connection budget allowed by the database or pooler}
        {--strict : Exit with failure when the budget is unknown or exceeded}';

    protected $description = 'Estimate peak application database connections against an explicit database or pooler limit';

    public function handle(): int
    {
        $webReplicas = $this->integerOption('web-replicas');
        $phpWorkers = $this->integerOption('php-workers');
        $queueWorkers = $this->integerOption('queue-workers');
        $headroom = $this->integerOption('headroom');
        $dbLimit = $this->integerOption('db-limit', nullable: true);

        $rawDbLimit = $this->option('db-limit');
        if ($rawDbLimit !== null && trim((string) $rawDbLimit) !== '' && $dbLimit === null) {
            $this->components->error('The --db-limit option must be a positive integer.');

            return self::INVALID;
        }

        foreach ([
            'web-replicas' => [$webReplicas, 1],
            'php-workers' => [$phpWorkers, 1],
            'queue-workers' => [$queueWorkers, 0],
            'headroom' => [$headroom, 0],
            'db-limit' => [$dbLimit, 1],
        ] as $name => [$value, $minimum]) {
            if ($value !== null && $value < $minimum) {
                $this->components->error(sprintf(
                    'The --%s option must be an integer greater than or equal to %d.',
                    $name,
                    $minimum,
                ));

                return self::INVALID;
            }
        }

        if ($webReplicas === null || $phpWorkers === null || $queueWorkers === null || $headroom === null) {
            $this->components->error('Replica, worker and headroom options must be valid integers.');

            return self::INVALID;
        }

        $webConnections = $webReplicas * $phpWorkers;
        $queueConnections = $queueWorkers;
        $requiredConnections = $webConnections + $queueConnections + $headroom;

        $this->table(
            ['Component', 'Assumption', 'Connections'],
            [
                ['Web PHP-FPM', sprintf('%d replicas × %d workers', $webReplicas, $phpWorkers), $webConnections],
                ['Queue workers', sprintf('%d workers × 1 DB connection each', $queueWorkers), $queueConnections],
                ['Operational headroom', 'Scheduler, migrations and operator access', $headroom],
                ['Estimated peak', 'Conservative additive estimate', $requiredConnections],
            ],
        );

        if ($dbLimit === null) {
            $this->warn('Database/pooler limit is unknown; pass --db-limit with the verified application connection budget.');
            $this->comment('This estimate assumes at most one active database connection per PHP or queue worker.');
            $this->comment('It does not verify live connections, pooler mode, other services, connection lifetimes or database availability.');

            return $this->option('strict') ? self::FAILURE : self::SUCCESS;
        }

        $remaining = $dbLimit - $requiredConnections;
        $withinBudget = $remaining >= 0;

        $this->line(sprintf(
            '%s Estimated %d of %d allowed connections; %d remaining.',
            $withinBudget ? '<info>WITHIN BUDGET</info>' : '<error>OVER BUDGET</error>',
            $requiredConnections,
            $dbLimit,
            $remaining,
        ));
        $this->comment('Configuration estimate only; verify the provider limit, pooler server-side pool, other clients and observed peak connections.');

        if (! $withinBudget && $this->option('strict')) {
            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    private function integerOption(string $name, bool $nullable = false): ?int
    {
        $value = $this->option($name);

        if ($nullable && ($value === null || trim((string) $value) === '')) {
            return null;
        }

        $validated = filter_var($value, FILTER_VALIDATE_INT);

        return $validated === false ? null : $validated;
    }
}
