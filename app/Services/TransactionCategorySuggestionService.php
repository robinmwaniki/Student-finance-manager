<?php

namespace App\Services;

use App\Models\TransactionCategory;
use Illuminate\Support\Collection;

class TransactionCategorySuggestionService
{
    /**
     * Suggestions are intentionally limited to transparent, high-signal rules.
     *
     * @var array<string, array<int, string>>
     */
    private const RULES = [
        'Food & Groceries' => ['naivas', 'quickmart', 'carrefour', 'tuskys', 'chandarana', 'supermarket', 'groceries', 'grocery', 'mama mboga', 'butchery', 'restaurant', 'cafe'],
        'Transport' => ['uber', 'bolt', 'matatu', 'fare', 'fuel', 'petrol', 'diesel', 'shell', 'rubis', 'total energies', 'parking', 'taxi'],
        'Housing' => ['house rent', 'rent payment', 'landlord', 'caretaker'],
        'Utilities' => ['kplc', 'kenya power', 'nairobi water', 'water bill', 'electricity bill', 'internet bill', 'wifi'],
        'Airtime & Data' => ['airtime', 'data bundle', 'safaricom bundle', 'airtel bundle', 'telkom bundle'],
        'Health' => ['pharmacy', 'hospital', 'clinic', 'medical', 'chemist'],
        'Education' => ['school fees', 'tuition', 'university', 'college', 'textbook', 'school books'],
        'Entertainment' => ['netflix', 'spotify', 'cinema', 'movie ticket', 'playstation'],
        'Shopping' => ['jumia', 'clothing', 'shoes', 'clothes'],
        'Debt & Loans' => ['loan repayment', 'fuliza repayment', 'loan payment'],
    ];

    /**
     * @param  Collection<int, TransactionCategory>  $activeCategories
     * @return array{category:string,confidence:string,reason:string}|null
     */
    public function suggest(string $description, Collection $activeCategories): ?array
    {
        $text = mb_strtolower(trim(preg_replace('/\s+/u', ' ', $description) ?? ''));
        if ($text === '') {
            return null;
        }

        $available = $activeCategories
            ->where('type', 'expense')
            ->keyBy(fn ($category) => mb_strtolower($category->name));

        $matches = [];
        foreach (self::RULES as $categoryName => $keywords) {
            $category = $available->get(mb_strtolower($categoryName));
            if ($category === null || $category->archived_at !== null) {
                continue;
            }

            foreach ($keywords as $keyword) {
                if ($this->containsPhrase($text, $keyword)) {
                    $matches[$categoryName] = $keyword;
                    break;
                }
            }
        }

        $canonicalNames = array_map('mb_strtolower', array_keys(self::RULES));
        foreach ($activeCategories as $category) {
            $normalisedName = mb_strtolower(trim($category->name));
            if ($category->type !== 'expense'
                || $category->archived_at !== null
                || in_array($normalisedName, $canonicalNames, true)
                || mb_strlen($normalisedName) < 4) {
                continue;
            }

            if ($this->containsPhrase($text, $normalisedName)) {
                $matches[$category->name] = 'category label '.$category->name;
            }
        }

        if (count($matches) !== 1) {
            return null;
        }

        $categoryName = array_key_first($matches);
        $keyword = $matches[$categoryName];

        return [
            'category' => $available->get(mb_strtolower($categoryName))->name,
            'confidence' => 'high',
            'reason' => 'Matched '.$keyword,
        ];
    }

    private function containsPhrase(string $text, string $phrase): bool
    {
        $pattern = '/(?<![\pL\pN])'.preg_quote($phrase, '/').'(?![\pL\pN])/u';

        return preg_match($pattern, $text) === 1;
    }
}
