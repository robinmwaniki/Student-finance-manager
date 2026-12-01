<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('households', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('owner_id')->constrained('users')->cascadeOnDelete();
            $table->string('name', 100);
            $table->timestamps();
            $table->index('owner_id');
        });

        Schema::create('household_memberships', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('household_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('role', 16);
            $table->timestampTz('joined_at')->useCurrent();
            $table->timestamps();
            $table->unique(['household_id', 'user_id']);
            $table->index(['user_id', 'household_id']);
        });

        Schema::create('household_invitations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('household_id')->constrained()->cascadeOnDelete();
            $table->foreignId('invited_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('email', 255);
            $table->string('role', 16);
            $table->string('token_hash', 64)->unique();
            $table->timestampTz('expires_at');
            $table->timestampTz('accepted_at')->nullable();
            $table->timestampTz('revoked_at')->nullable();
            $table->timestamps();
            $table->index(['household_id', 'email']);
            $table->index(['email', 'expires_at']);
        });

        Schema::create('household_budgets', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('household_id')->constrained()->cascadeOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('category', 50);
            $table->char('budget_month', 7);
            $table->decimal('limit_amount', 14, 2);
            $table->timestamps();
            $table->unique(['household_id', 'category', 'budget_month']);
            $table->index(['household_id', 'budget_month']);
        });

        Schema::create('household_budget_contributions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('household_budget_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->decimal('amount', 14, 2);
            $table->date('contribution_date');
            $table->string('note', 120)->nullable();
            $table->timestamps();
            $table->index(['household_budget_id', 'contribution_date']);
            $table->index(['user_id', 'household_budget_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('household_budget_contributions');
        Schema::dropIfExists('household_budgets');
        Schema::dropIfExists('household_invitations');
        Schema::dropIfExists('household_memberships');
        Schema::dropIfExists('households');
    }
};
