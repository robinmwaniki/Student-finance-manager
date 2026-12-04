<?php

use Illuminate\\Database\\Migrations\\Migration;
use Illuminate\\Database\\Schema\\Blueprint;
use Illuminate\\Support\\Facades\\DB;
use Illuminate\\Support\\Facades\\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->char('base_currency', 3)->default('KES');
        });

        Schema::table('income', function (Blueprint $table): void {
            $table->decimal('original_amount', 14, 2)->nullable();
            $table->char('original_currency', 3)->nullable();
            $table->decimal('exchange_rate', 20, 10)->nullable();
            $table->decimal('converted_amount', 14, 2)->nullable();
            $table->timestamp('exchange_rate_updated_at')->nullable();
            $table->string('exchange_rate_source', 100)->nullable();
            $table->char('base_currency', 3)->default('KES');
        });

        Schema::table('expenses', function (Blueprint $table): void {
            $table->char('base_currency', 3)->default('KES');
        });

        // Existing income rows predate currency-aware capture and are KES-denominated.
        // Preserve amount exactly and do not invent a historical rate timestamp.
        DB::table('income')->select(['id', 'amount'])->orderBy('id')->chunkById(500, function ($rows): void {
            foreach ($rows as $row) {
                DB::table('income')->where('id', $row->id)->update([
                    'original_amount' => $row->amount,
                    'original_currency' => 'KES',
                    'exchange_rate' => '1.0000000000',
                    'converted_amount' => $row->amount,
                    'exchange_rate_source' => 'Legacy KES snapshot',
                    'base_currency' => 'KES',
                ]);
            }
        });

        // Existing expense FX snapshots are intentionally not touched.
        // Only the new reporting-currency snapshot is initialized.
        DB::table('expenses')->whereNull('base_currency')->update(['base_currency' => 'KES']);
        DB::table('users')->whereNull('base_currency')->update(['base_currency' => 'KES']);
    }

    public function down(): void
    {
        Schema::table('expenses', function (Blueprint $table): void {
            $table->dropColumn('base_currency');
        });

        Schema::table('income', function (Blueprint $table): void {
            $table->dropColumn([
                'original_amount',
                'original_currency',
                'exchange_rate',
                'converted_amount',
                'exchange_rate_updated_at',
                'exchange_rate_source',
                'base_currency',
            ]);
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('base_currency');
        });
    }
};
