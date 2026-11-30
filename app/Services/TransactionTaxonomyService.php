<?php

namespace App\Services;

use App\Models\TransactionCategory;
use App\Models\TransactionTag;
use App\Models\User;
use Illuminate\Support\Str;

class TransactionTaxonomyService
{
    private const DEFAULT_CATEGORIES = [
        'expense' => ['Food & Groceries', 'Transport', 'Housing', 'Utilities', 'Airtime & Data', 'Health', 'Education', 'Entertainment', 'Shopping', 'Debt & Loans', 'Other'],
        'income' => ['Salary', 'Business', 'Allowance', 'Gift', 'Investment', 'Other'],
    ];

    public function ensureDefaults(User $user): void
    {
        foreach (self::DEFAULT_CATEGORIES as $type => $names) {
            if ($user->transactionCategories()->where('type', $type)->exists()) {
                continue;
            }

            foreach ($names as $name) {
                $user->transactionCategories()->firstOrCreate(
                    ['type' => $type, 'normalized_name' => Str::lower($name)],
                    ['name' => $name, 'color' => '#64748b', 'is_default' => true],
                );
            }
        }
    }

    public function activeCategories(User $user, string $type)
    {
        $this->ensureDefaults($user);

        return $user->transactionCategories()
            ->where('type', $type)
            ->whereNull('archived_at')
            ->orderBy('name')
            ->get();
    }

    public function activeTags(User $user)
    {
        return $user->transactionTags()
            ->whereNull('archived_at')
            ->orderBy('name')
            ->get();
    }

    public function resolveCategory(User $user, string $type, ?string $name): ?TransactionCategory
    {
        $name = Str::squish((string) $name);
        if ($name === '') {
            return null;
        }

        $normalized = Str::lower($name);
        $existing = $user->transactionCategories()
            ->where('type', $type)
            ->where('normalized_name', $normalized)
            ->first();

        if ($existing !== null) {
            return $existing->archived_at === null ? $existing : null;
        }

        return $user->transactionCategories()->firstOrCreate(
            ['type' => $type, 'normalized_name' => $normalized],
            ['name' => $name, 'color' => '#64748b'],
        );
    }

    public function resolveTag(User $user, ?string $name): ?TransactionTag
    {
        $name = Str::squish((string) $name);
        if ($name === '') {
            return null;
        }

        $normalized = Str::lower($name);
        $existing = $user->transactionTags()->where('normalized_name', $normalized)->first();

        if ($existing !== null) {
            return $existing->archived_at === null ? $existing : null;
        }

        return $user->transactionTags()->firstOrCreate(
            ['normalized_name' => $normalized],
            ['name' => $name],
        );
    }
}
