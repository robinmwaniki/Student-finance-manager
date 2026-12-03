<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\TransactionCategorySuggestionService;
use App\Services\TransactionTaxonomyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class TransactionCategorySuggestionTest extends TestCase
{
    use RefreshDatabase;

    public function test_import_preview_suggests_a_user_category_but_does_not_write_until_confirmation(): void
    {
        $user = $this->makeUser();
        $csv = implode("\n", [
            'type,date,description,amount',
            'expense,2026-12-02,Naivas Supermarket,1250.50',
        ]);

        $response = $this->actingAs($user)->post(route('imports.preview.store'), [
            'file' => UploadedFile::fake()->createWithContent('transactions.csv', $csv),
        ]);

        $previewUrl = $response->headers->get('Location');
        $this->assertNotNull($previewUrl);
        $this->assertDatabaseCount('expenses', 0);

        $this->get($previewUrl)
            ->assertOk()
            ->assertSee('Suggested')
            ->assertSee('Food & Groceries')
            ->assertSee('Matched naivas');

        $this->assertDatabaseCount('expenses', 0);

        $this->post($previewUrl.'/confirm', [
            'categories' => [0 => 'Food & Groceries'],
        ])->assertRedirect(route('dashboard'));

        $this->assertDatabaseHas('expenses', [
            'user_id' => $user->id,
            'category' => 'Food & Groceries',
            'amount' => '1250.50',
        ]);
    }

    public function test_ambiguous_or_unknown_descriptions_do_not_receive_a_suggestion(): void
    {
        $user = $this->makeUser();
        $categories = app(TransactionTaxonomyService::class)->activeCategories($user, 'expense');
        $service = app(TransactionCategorySuggestionService::class);

        $this->assertNull($service->suggest('Naivas fuel station', $categories));
        $this->assertNull($service->suggest('Payment to an unknown person', $categories));
        $this->assertNull($service->suggest('', $categories));
    }

    public function test_matching_user_defined_category_can_be_suggested(): void
    {
        $user = $this->makeUser();
        $user->transactionCategories()->create([
            'type' => 'expense',
            'name' => 'Campus Supplies',
            'normalized_name' => 'campus supplies',
            'color' => '#64748b',
        ]);

        $categories = app(TransactionTaxonomyService::class)->activeCategories($user, 'expense');
        $suggestion = app(TransactionCategorySuggestionService::class)->suggest('Campus Supplies at the bookstore', $categories);

        $this->assertSame('Campus Supplies', $suggestion['category'] ?? null);
        $this->assertSame('Matched category label Campus Supplies', $suggestion['reason'] ?? null);
    }

    public function test_archived_categories_are_not_suggested(): void
    {
        $user = $this->makeUser();
        app(TransactionTaxonomyService::class)->activeCategories($user, 'expense');
        $category = $user->transactionCategories()
            ->where('type', 'expense')
            ->where('name', 'Food & Groceries')
            ->firstOrFail();
        $category->update(['archived_at' => now()]);

        $categories = app(TransactionTaxonomyService::class)->activeCategories($user, 'expense');

        $this->assertNull(app(TransactionCategorySuggestionService::class)->suggest('Naivas Supermarket', $categories));
    }

    private function makeUser(string $email = 'category-suggestions@example.test'): User
    {
        static $counter = 0;
        $counter++;

        return User::create([
            'fullname' => 'Category Suggestion Owner',
            'email' => $counter === 1 ? $email : str_replace('@', $counter.'@', $email),
            'password' => 'StrongPassword123',
        ]);
    }
}
