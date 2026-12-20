<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('household_budget_contributions', function (Blueprint $table): void {
            $table->uuid('idempotency_key')->nullable();
            $table->unique(['user_id', 'idempotency_key'], 'household_contributions_user_idempotency_unique');
        });
    }

    public function down(): void
    {
        Schema::table('household_budget_contributions', function (Blueprint $table): void {
            $table->dropUnique('household_contributions_user_idempotency_unique');
            $table->dropColumn('idempotency_key');
        });
    }
};
