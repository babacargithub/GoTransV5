<?php

namespace Tests\Feature\BackOffice;

use App\Livewire\BackOffice\CustomerCategoryList;
use App\Models\Customer;
use App\Models\CustomerCategory;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;
use Tests\TestCase;

class CustomerCategoryListPageTest extends TestCase
{
    use DatabaseTransactions;

    public function test_guests_are_redirected_to_the_login_page(): void
    {
        $this->get(route('back-office.customer-categories.index'))->assertRedirect(route('login'));
    }

    public function test_the_page_lists_categories_with_their_customer_count(): void
    {
        $category = CustomerCategory::factory()->create(['name' => 'Étudiants test']);
        Customer::factory()->count(2)->create(['customer_category_id' => $category->id]);

        Livewire::actingAs($this->createUserWithFullAccess())
            ->test(CustomerCategoryList::class)
            ->assertOk()
            ->assertSee('Étudiants test')
            ->assertSeeInOrder(['Étudiants test', '2']);
    }

    public function test_creating_and_editing_a_category(): void
    {
        $component = Livewire::actingAs($this->createUserWithFullAccess())
            ->test(CustomerCategoryList::class)
            ->call('openCreateCategory')
            ->set('categoryName', 'Voyageurs VIP')
            ->set('categoryAbbreviation', 'VIPX')
            ->call('saveCategory')
            ->assertHasNoErrors()
            ->assertSet('showCategoryModal', false);

        $category = CustomerCategory::where('abrv', 'VIPX')->firstOrFail();

        $component->call('openEditCategory', $category->id)
            ->assertSet('categoryName', 'Voyageurs VIP')
            ->set('categoryName', 'Voyageurs Premium')
            ->call('saveCategory')
            ->assertHasNoErrors();

        $this->assertSame('Voyageurs Premium', $category->fresh()->name);
    }

    public function test_the_name_and_abbreviation_must_be_unique(): void
    {
        $existingCategory = CustomerCategory::factory()->create();

        Livewire::actingAs($this->createUserWithFullAccess())
            ->test(CustomerCategoryList::class)
            ->call('openCreateCategory')
            ->set('categoryName', $existingCategory->name)
            ->set('categoryAbbreviation', $existingCategory->abrv)
            ->call('saveCategory')
            ->assertHasErrors(['categoryName', 'categoryAbbreviation']);
    }

    public function test_an_unused_category_can_be_deleted(): void
    {
        $category = CustomerCategory::factory()->create();

        Livewire::actingAs($this->createUserWithFullAccess())
            ->test(CustomerCategoryList::class)
            ->call('askToDeleteCategory', $category->id)
            ->call('confirmDeleteCategory');

        $this->assertDatabaseMissing('customer_categories', ['id' => $category->id]);
    }

    public function test_a_category_still_used_by_customers_cannot_be_deleted(): void
    {
        $category = CustomerCategory::factory()->create();
        Customer::factory()->create(['customer_category_id' => $category->id]);

        Livewire::actingAs($this->createUserWithFullAccess())
            ->test(CustomerCategoryList::class)
            ->call('askToDeleteCategory', $category->id)
            ->call('confirmDeleteCategory');

        $this->assertDatabaseHas('customer_categories', ['id' => $category->id]);
    }

    public function test_a_user_without_permission_cannot_create_a_category(): void
    {
        Livewire::actingAs($this->createUserWithPermissions([]))
            ->test(CustomerCategoryList::class)
            ->call('openCreateCategory')
            ->set('categoryName', 'Interdite')
            ->set('categoryAbbreviation', 'NOPE')
            ->call('saveCategory');

        $this->assertDatabaseMissing('customer_categories', ['abrv' => 'NOPE']);
    }
}
