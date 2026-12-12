<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('budgets', function (Blueprint $table): void {
            $table->string('base_currency', 3)->default('KES');
        });

        // Existing budgets were all KES-denominated. The default preserves
        // their amounts without attempting any historical conversion.
        DB::table('budgets')->whereNull('base_currency')->update([
            'base_currency' => 'KES',
        ]);

        Schema::table('budgets', function (Blueprint $table): void {
            $table->dropUnique('budgets_user_category_month_unique');
        });

        Schema::table('budgets', function (Blueprint $table): void {
            $table->unique(
                ['user_id', 'category', 'budget_month', 'base_currency'],
                'budgets_user_category_month_currency_unique',
            );
        });
    }

    public function down(): void
    {
        $hasDuplicateCategoriesAcrossCurrencies = DB::table('budgets')
            ->select(['user_id', 'category', 'budget_month'])
            ->groupBy(['user_id', 'category', 'budget_month'])
            ->havingRaw('COUNT(*) > 1')
            ->exists();

        throw_if(
            $hasDuplicateCategoriesAcrossCurrencies,
            'Cannot restore the KES-only budget uniqueness constraint while multiple currencies exist for the same user/category/month. Reconcile these budgets before rolling back.',
        );

        Schema::table('budgets', function (Blueprint $table): void {
            $table->dropUnique('budgets_user_category_month_currency_unique');
        });

        Schema::table('budgets', function (Blueprint $table): void {
            $table->unique(
                ['user_id', 'category', 'budget_month'],
                'budgets_user_category_month_unique',
            );
            $table->dropColumn('base_currency');
        });
    }
};
