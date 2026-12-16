<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('recurring_transactions', function (Blueprint $table): void {
            $table->decimal('reporting_amount', 14, 2)->nullable();
            $table->decimal('reporting_exchange_rate', 20, 10)->nullable();
            $table->date('reporting_exchange_rate_date')->nullable();
            $table->timestamp('reporting_exchange_rate_updated_at')->nullable();
            $table->timestamp('reporting_exchange_rate_retrieved_at')->nullable();
            $table->string('reporting_exchange_rate_source', 100)->nullable();
        });

        // Existing schedules are KES-denominated. Preserve their amounts exactly;
        // do not fabricate historical FX observation or retrieval timestamps.
        DB::table('recurring_transactions')->whereNull('reporting_amount')->update([
            'base_currency' => 'KES',
            'reporting_amount' => DB::raw('amount'),
            'reporting_exchange_rate' => '1.0000000000',
            'reporting_exchange_rate_source' => 'Legacy KES recurring snapshot',
        ]);
    }

    public function down(): void
    {
        Schema::table('recurring_transactions', function (Blueprint $table): void {
            $table->dropColumn([
                'reporting_amount',
                'reporting_exchange_rate',
                'reporting_exchange_rate_date',
                'reporting_exchange_rate_updated_at',
                'reporting_exchange_rate_retrieved_at',
                'reporting_exchange_rate_source',
            ]);
        });
    }
};
