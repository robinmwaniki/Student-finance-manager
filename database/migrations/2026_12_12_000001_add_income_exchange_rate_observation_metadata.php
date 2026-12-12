<?php

use Illuminate\\Database\\Migrations\\Migration;
use Illuminate\\Database\\Schema\\Blueprint;
use Illuminate\\Support\\Facades\\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('income', function (Blueprint $table): void {
            $table->date('exchange_rate_date')->nullable();
            $table->timestamp('exchange_rate_retrieved_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('income', function (Blueprint $table): void {
            $table->dropColumn(['exchange_rate_date', 'exchange_rate_retrieved_at']);
        });
    }
};
