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
            $table->string('base_currency', 3)->default('KES');
        });

        DB::table('recurring_transactions')->whereNull('base_currency')->update([
            'base_currency' => 'KES',
        ]);
    }

    public function down(): void
    {
        Schema::table('recurring_transactions', function (Blueprint $table): void {
            $table->dropColumn('base_currency');
        });
    }
};
