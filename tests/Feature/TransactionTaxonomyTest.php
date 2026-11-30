<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TransactionTaxonomyTest extends TestCase
{
    use RefreshDatabase;

    public function test_category_defaults_are_created_once_for_each_user(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user)->get(route('categories.index'))->assertOk();
        $firstCount = $user->transactionCategories()->count();
        $this->get(route('categories.index'))->assertOk();

        $this->assertSame(17, $firstCount);
        $this->assertSame($firstCount, $user->transactionCategories()->count());
        $this->assertDatabaseHas('transaction_categories', [
            'user_id' => $user->id,
            'type' => 'expense',
            'normalized_name' => 'food & groceries',
            'is_default' => true,
        ]);
    }

    public function test_user_can_create_categories_and_tags_with_normalized_names(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user)->post(route('categories.store'), [
            'type' => 'expense',
            'name' => '  School Fees  ',
            'color' => '#123abc',
            'icon' => '🎓',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->post(route('tags.store'), ['name' => '  Campus Life  '])
            ->assertRedirect()->assertSessionHasNoErrors();

        $this->assertDatabaseHas('transaction_categories', [
            'user_id' => $user->id,
            'type' => 'expense',
            'name' => 'School Fees',
            'normalized_name' => 'school fees',
            'color' => '#123abc',
        ]);
        $this->assertDatabaseHas('transaction_tags', [
            'user_id' => $user->id,
            'name' => 'Campus Life',
            'normalized_name' => 'campus life',
        ]);
    }

    public function test_duplicate_categories_and_tags_are_rejected_case_insensitively(): void
    {
        $user = $this->makeUser();
        $user->transactionCategories()->create([
            'type' => 'expense',
            'name' => 'School Fees',
            'normalized_name' => 'school fees',
            'color' => '#64748b',
        ]);
        $user->transactionTags()->create(['name' => 'Campus', 'normalized_name' => 'campus']);

        $this->actingAs($user)->from(route('categories.index'))->post(route('categories.store'), [
            'type' => 'expense',
            'name' => '  SCHOOL FEES ',
            'color' => '#64748b',
        ])->assertRedirect()->assertSessionHasErrors('name');

        $this->from(route('categories.index'))->post(route('tags.store'), [
            'name' => ' campus ',
        ])->assertRedirect()->assertSessionHasErrors('name');

        $this->assertSame(1, $user->transactionCategories()->where('normalized_name', 'school fees')->count());
        $this->assertSame(1, $user->transactionTags()->where('normalized_name', 'campus')->count());
    }

    public function test_renaming_or_archiving_category_preserves_historical_transaction_labels(): void
    {
        $user = $this->makeUser();
        $category = $user->transactionCategories()->create([
            'type' => 'expense',
            'name' => 'Books',
            'normalized_name' => 'books',
            'color' => '#64748b',
        ]);
        $expense = $user->expenses()->create([
            'category_id' => $category->id,
            'category' => 'Books',
            'amount' => '450.00',
            'transaction_date' => '2026-11-10',
        ]);

        $this->actingAs($user)->put(route('categories.update', $category), [
            'name' => 'Learning materials',
            'color' => '#123abc',
            'lock_version' => 0,
        ])->assertRedirect();

        $this->assertDatabaseHas('expenses', ['id' => $expense->id, 'category' => 'Books']);
        $this->assertDatabaseHas('transaction_categories', ['id' => $category->id, 'name' => 'Learning materials']);

        $this->patch(route('categories.archive', $category))->assertRedirect();
        $this->assertDatabaseHas('expenses', ['id' => $expense->id, 'category' => 'Books', 'category_id' => $category->id]);
        $this->assertNotNull($category->fresh()->archived_at);
    }

    public function test_category_and_tag_records_are_isolated_between_users(): void
    {
        $owner = $this->makeUser('owner@example.test');
        $other = $this->makeUser('other@example.test');
        $category = $owner->transactionCategories()->create([
            'type' => 'expense',
            'name' => 'Private',
            'normalized_name' => 'private',
            'color' => '#64748b',
        ]);
        $tag = $owner->transactionTags()->create(['name' => 'Private tag', 'normalized_name' => 'private tag']);

        $this->actingAs($other)->put(route('categories.update', $category), [
            'name' => 'Stolen',
            'color' => '#123abc',
        ])->assertNotFound();
        $this->patch(route('categories.archive', $category))->assertNotFound();
        $this->put(route('tags.update', $tag), ['name' => 'Stolen'])->assertNotFound();
        $this->patch(route('tags.archive', $tag))->assertNotFound();

        $this->assertDatabaseHas('transaction_categories', ['id' => $category->id, 'user_id' => $owner->id, 'name' => 'Private']);
        $this->assertDatabaseHas('transaction_tags', ['id' => $tag->id, 'user_id' => $owner->id, 'name' => 'Private tag']);
    }

    public function test_stale_category_and_tag_edits_are_rejected_without_overwriting_newer_values(): void
    {
        $user = $this->makeUser();
        $category = $user->transactionCategories()->create([
            'type' => 'expense',
            'name' => 'Books',
            'normalized_name' => 'books',
            'color' => '#64748b',
        ]);
        $tag = $user->transactionTags()->create([
            'name' => 'Campus',
            'normalized_name' => 'campus',
        ]);

        $this->actingAs($user)->put(route('categories.update', $category), [
            'name' => 'Learning materials',
            'color' => '#123abc',
            'lock_version' => 0,
        ])->assertRedirect();

        $this->put(route('categories.update', $category), [
            'name' => 'Stale category name',
            'color' => '#123abc',
            'lock_version' => 0,
        ])->assertStatus(409);

        $this->put(route('tags.update', $tag), [
            'name' => 'University',
            'lock_version' => 0,
        ])->assertRedirect();

        $this->put(route('tags.update', $tag), [
            'name' => 'Stale tag name',
            'lock_version' => 0,
        ])->assertStatus(409);

        $this->assertDatabaseHas('transaction_categories', [
            'id' => $category->id,
            'name' => 'Learning materials',
            'lock_version' => 1,
        ]);
        $this->assertDatabaseHas('transaction_tags', [
            'id' => $tag->id,
            'name' => 'University',
            'lock_version' => 1,
        ]);
    }

    private function makeUser(string $email = 'taxonomy@example.test'): User
    {
        static $counter = 0;
        $counter++;

        return User::create([
            'fullname' => 'Taxonomy Owner',
            'email' => $counter === 1 ? $email : str_replace('@', $counter.'@', $email),
            'password' => 'StrongPassword123',
        ]);
    }
}
