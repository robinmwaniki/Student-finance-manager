<?php

namespace App\\Console\\Commands;

use App\\Models\\Budget;
use App\\Services\\BudgetThresholdAlertService;
use Illuminate\\Console\\Command;

class CheckBudgetThresholds extends Command
{
    protected $signature = 'finance:check-budget-thresholds {--limit=500 : Maximum budgets to reconcile in one run}';

    protected $description = 'Reconcile monthly budget threshold notifications';

    public function handle(BudgetThresholdAlertService $alerts): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 5000],
        ]);

        if ($limit === false) {
            $this->error('The limit must be an integer between 1 and 5000.');

            return self::INVALID;
        }

        $processed = 0;
        $created = 0;

        Budget::query()->orderBy('id')->chunkById(min($limit, 100), function ($budgets) use ($alerts, $limit, &$processed, &$created): bool {
            foreach ($budgets as $budget) {
                if ($processed >= $limit) {
                    return false;
                }

                $created += $alerts->reconcileBudget($budget->id);
                $processed++;
            }

            return $processed < $limit;
        });

        $this->info("Reconciled {$processed} budget(s); created {$created} threshold notification(s).");

        return self::SUCCESS;
    }
}
