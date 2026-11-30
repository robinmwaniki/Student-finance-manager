<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('transaction_categories', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('type', 16);
            $table->string('name', 50);
            $table->string('normalized_name', 50);
            $table->string('color', 7)->default('#64748b');
            $table->string('icon', 32)->nullable();
            $table->boolean('is_default')->default(false);
            $table->unsignedInteger('lock_version')->default(0);
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'type', 'normalized_name'], 'transaction_categories_owner_type_name_unique');
            $table->index(['user_id', 'type', 'archived_at']);
        });

        Schema::create('transaction_tags', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 50);
            $table->string('normalized_name', 50);
            $table->unsignedInteger('lock_version')->default(0);
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'normalized_name'], 'transaction_tags_owner_name_unique');
            $table->index(['user_id', 'archived_at']);
        });

        Schema::table('income', function (Blueprint $table): void {
            $table->string('category', 50)->nullable();
            $table->foreignId('category_id')->nullable()->constrained('transaction_categories')->nullOnDelete();
        });

        Schema::table('expenses', function (Blueprint $table): void {
            $table->foreignId('category_id')->nullable()->constrained('transaction_categories')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('expenses', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('category_id');
        });

        Schema::table('income', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('category_id');
            $table->dropColumn('category');
        });

        Schema::dropIfExists('transaction_tags');
        Schema::dropIfExists('transaction_categories');
    }
};
