<?php

namespace App\Services;

use App\Models\User;
use App\Support\Money;
use Carbon\CarbonImmutable;

class ExpenseAnomalyService
{
    /**
     * Generate informational signals for one user's selected reporting month.
     *
     * @return array{signals:array<int,array{fingerprint:string,type:string,title:string,detail:string,level:string}>,coverage_note:string}
     */
    public function forMonth(User $user, string $month): array
    {
        $timezone = config('app.timezone');
        $today = CarbonImmutable::now($timezone);
        $currency = strtoupper((string) ($user->base_currency ?: 'KES'));
        $monthStart = CarbonImmutable::createFromFormat('!Y-m-d', $month.'-01', $timezone)->startOfMonth();
        $monthEnd = $monthStart->endOfMonth();
        $isFutureMonth = $monthStart->greaterThan($today->startOfMonth());
        $periodEnd = $isFutureMonth
            ? null
            : ($monthStart->isSameMonth($today) ? $today : $monthEnd);
        $dayLimit = $periodEnd?->day ?? 0;
        $historyStart = $monthStart->subMonths(3)->startOfMonth();
        $historyEnd = $monthStart->subDay();
        $historyMonths = [];
        for ($offset = 3; $offset >= 1; $offset--) {
            $historyMonths[] = $monthStart->subMonths($offset)->format('Y-m');
        }

        $signals = [];
        $historyMonthKeys = [];

        if ($periodEnd !== null) {
            $currentByCategory = $user->expenses()
                ->where('base_currency', $currency)
                ->whereBetween('transaction_date', [$monthStart->toDateString(), $periodEnd->toDateString()])
                ->selectRaw('category, SUM(reporting_amount) AS period_total')
                ->groupBy('category')
                ->get();

            $historyByCategory = [];
            $historyRows = $user->expenses()
                ->where('base_currency', $currency)
                ->whereBetween('transaction_date', [$historyStart->toDateString(), $historyEnd->toDateString()])
                ->whereRaw("DATE_PART('day', transaction_date) <= ?", [$dayLimit])
                ->selectRaw("EXTRACT(YEAR FROM transaction_date)::integer::text || '-' || LPAD(EXTRACT(MONTH FROM transaction_date)::integer::text, 2, '0') AS month, category, SUM(reporting_amount) AS historical_total")
                ->groupByRaw('EXTRACT(YEAR FROM transaction_date), EXTRACT(MONTH FROM transaction_date), category')
                ->get();

            foreach ($historyRows as $row) {
                $category = (string) ($row->category ?? '');
                $historyByCategory[$category][$row->month] = $this->toMinorUnits($row->historical_total);
                $historyMonthKeys[$row->month] = true;
            }

            $historyLabel = $historyStart->format('M').'–'.$historyEnd->format('M Y');

            foreach ($currentByCategory as $row) {
                $category = trim((string) ($row->category ?? ''));
                $currentCents = $this->toMinorUnits($row->period_total);
                if ($category === '' || $currentCents < 100000) {
                    continue;
                }

                $comparison = [];
                foreach ($historyMonths as $historyMonth) {
                    $amount = $historyByCategory[$category][$historyMonth] ?? 0;
                    if ($amount > 0) {
                        $comparison[] = $amount;
                    }
                }

                if (count($comparison) < 2) {
                    continue;
                }

                $medianCents = $this->median($comparison);
                $increaseCents = $currentCents - $medianCents;
                if ($medianCents <= 0
                    || $increaseCents < 50000
                    || $currentCents * 100 < $medianCents * 150) {
                    continue;
                }

                $signals[] = [
                    'fingerprint' => hash('sha256', implode('|', ['unusual-spend', $month, $category])),
                    'type' => 'unusual_spend',
                    'title' => 'Higher-than-usual spending: '.$category,
                    'detail' => ''.$currency.' '.Money::fromMinorUnits($currentCents).' recorded for '.$category.' by '.$periodEnd->format('j M Y').' is at least 50% and '.$currency.' 500 above the '.$currency.' '.Money::fromMinorUnits($medianCents).' median across '.$historyLabel.' ('.$this->coverageLabel(count($comparison)).'). Review the entries; this is a prompt to check, not proof of a problem.',
                    'level' => 'warning',
                ];
            }

            $duplicateRows = $user->expenses()
                ->where('base_currency', $currency)
                ->whereBetween('transaction_date', [$monthStart->toDateString(), $periodEnd->toDateString()])
                ->whereNotNull('tag')
                ->whereRaw("BTRIM(tag) <> ''")
                ->selectRaw("transaction_date, MIN(BTRIM(category)) AS category, LOWER(REGEXP_REPLACE(BTRIM(category), '\\s+', ' ', 'g')) AS normalized_category, reporting_amount AS amount, LOWER(REGEXP_REPLACE(BTRIM(tag), '\\s+', ' ', 'g')) AS normalized_tag, MIN(BTRIM(tag)) AS note, COUNT(*) AS occurrences")
                ->groupByRaw("transaction_date, LOWER(REGEXP_REPLACE(BTRIM(category), '\\s+', ' ', 'g')), reporting_amount, LOWER(REGEXP_REPLACE(BTRIM(tag), '\\s+', ' ', 'g'))")
                ->havingRaw('COUNT(*) > 1')
                ->orderByDesc('transaction_date')
                ->limit(5)
                ->get();

            foreach ($duplicateRows as $row) {
                $category = trim((string) ($row->category ?? ''));
                $amountCents = $this->toMinorUnits($row->amount);
                $date = CarbonImmutable::parse($row->transaction_date)->toDateString();
                $normalisedTag = (string) $row->normalized_tag;
                $normalisedCategory = (string) $row->normalized_category;

                $signals[] = [
                    'fingerprint' => hash('sha256', implode('|', ['possible-duplicate', $month, $date, $normalisedCategory, $amountCents, $normalisedTag])),
                    'type' => 'possible_duplicate',
                    'title' => 'Check possible duplicate expense',
                    'detail' => (string) $row->occurrences.' expenses share the date '.$date.', category '.($category !== '' ? $category : 'Uncategorised').', amount '.$currency.' '.Money::fromMinorUnits($amountCents).', and the same note “'.mb_substr((string) $row->note, 0, 80).'”. Repeated payments can be legitimate; compare the entries before taking action.',
                    'level' => 'info',
                ];
            }
        }

        $monthsWithAnyExpenses = count($historyMonthKeys);
        $coverageNote = $isFutureMonth
            ? 'The selected month is in the future, so spending signals are not generated.'
            : 'Spend-pattern checks compare the selected period with the same day range in the previous three calendar months. A category is flagged only when at least two comparison months contain recorded spending; coverage is '.$monthsWithAnyExpenses.' of 3 months with any recorded expenses.';

        return [
            'signals' => array_slice($signals, 0, 8),
            'coverage_note' => $coverageNote,
        ];
    }

    private function toMinorUnits(mixed $amount): int
    {
        return Money::toMinorUnits((string) ($amount ?? '0.00'));
    }

    /**
     * @param  array<int, int>  $values
     */
    private function median(array $values): int
    {
        sort($values, SORT_NUMERIC);
        $count = count($values);
        $middle = intdiv($count, 2);

        if ($count % 2 === 1) {
            return $values[$middle];
        }

        return intdiv($values[$middle - 1] + $values[$middle], 2);
    }

    private function coverageLabel(int $months): string
    {
        return $months.' of 3 comparison months had recorded spending';
    }
}
