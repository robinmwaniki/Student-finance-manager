<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('savings', function (Blueprint $table): void {
            $table->decimal('original_amount', 14, 2)->nullable();
            $table->char('original_currency', 3)->nullable();
            $table->decimal('exchange_rate', 20, 10)->nullable();
            $table->decimal('converted_amount', 14, 2)->nullable();
            $table->date('exchange_rate_date')->nullable();
            $table->timestamp('exchange_rate_updated_at')->nullable();
            $table->timestamp('exchange_rate_retrieved_at')->nullable();
            $table->string('exchange_rate_source', 100)->nullable();
            $table->char('base_currency', 3)->default('KES');
        });

        // Existing contributions are KES-denominated. Keep their amounts intact
        // and do not invent historical provider timestamps or observations.
        DB::table('savings')->whereNull('original_currency')->update([
            'original_currency' => 'KES',
            'original_amount' => DB::raw('amount'),
            'exchange_rate' => '1.0000000000',
            'converted_amount' => DB::raw('amount'),
            'exchange_rate_source' => 'Legacy KES snapshot',
            'base_currency' => 'KES',
        ]);
    }

    public function down(): void
    {
        Schema::table('savings', function (Blueprint $table): void {
            $table->dropColumn([
                'original_amount', 'original_currency', 'exchange_rate', 'converted_amount',
                'exchange_rate_date', 'exchange_rate_updated_at', 'exchange_rate_retrieved_at',
                'exchange_rate_source', 'base_currency',
            ]);
        });
    }
};
