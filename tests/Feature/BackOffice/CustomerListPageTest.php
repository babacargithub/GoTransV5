<?php

namespace Tests\Feature\BackOffice;

use App\Livewire\BackOffice\CustomerList;
use App\Models\Customer;
use App\Models\CustomerCategory;
use App\Models\CustomerTag;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;
use Tests\TestCase;

class CustomerListPageTest extends TestCase
{
    use DatabaseTransactions;

    public function test_guests_are_redirected_to_the_login_page(): void
    {
        $this->get(route('back-office.customers.index'))->assertRedirect(route('login'));
    }

    public function test_by_default_only_customers_created_this_month_are_listed(): void
    {
        $customerCreatedThisMonth = Customer::factory()->create(['nom' => 'Recentzz', 'created_at' => now()]);
        $customerCreatedLongAgo = Customer::factory()->create(['nom' => 'Anciennzz', 'created_at' => now()->subMonths(3)]);

        Livewire::actingAs($this->createUserWithFullAccess())
            ->test(CustomerList::class)
            ->assertSet('selectedMonth', now()->format('Y-m'))
            ->assertSee($customerCreatedThisMonth->nom)
            ->assertDontSee($customerCreatedLongAgo->nom);
    }

    public function test_customers_are_listed_latest_created_first(): void
    {
        Customer::factory()->create(['nom' => 'Premierzz', 'created_at' => now()->startOfMonth()->addMinute()]);
        Customer::factory()->create(['nom' => 'Dernierzz', 'created_at' => now()->startOfMonth()->addHour()]);

        Livewire::actingAs($this->createUserWithFullAccess())
            ->test(CustomerList::class)
            ->assertSeeInOrder(['Dernierzz', 'Premierzz']);
    }

    public function test_the_month_can_be_changed_or_cleared_to_see_older_customers(): void
    {
        $oldCustomer = Customer::factory()->create(['nom' => 'Anciennzz', 'created_at' => now()->subMonths(3)]);

        Livewire::actingAs($this->createUserWithFullAccess())
            ->test(CustomerList::class)
            ->assertDontSee($oldCustomer->nom)
            ->set('selectedMonth', now()->subMonths(3)->format('Y-m'))
            ->assertSee($oldCustomer->nom)
            ->call('showCurrentMonth')
            ->assertDontSee($oldCustomer->nom)
            ->call('showAllPeriods')
            ->assertSet('selectedMonth', '')
            ->assertSee($oldCustomer->nom);
    }

    public function test_searching_queries_every_customer_not_only_the_month_being_browsed(): void
    {
        $oldCustomer = Customer::factory()->create(['nom' => 'Lointainzz', 'created_at' => now()->subYear()]);

        Livewire::actingAs($this->createUserWithFullAccess())
            ->test(CustomerList::class)
            ->assertDontSee('Lointainzz')
            ->set('searchQuery', 'Lointainzz')
            ->assertSee('Lointainzz')
            ->set('searchQuery', (string) $oldCustomer->phone_number)
            ->assertSee('Lointainzz')
            ->set('searchQuery', '')
            ->assertDontSee('Lointainzz');
    }

    public function test_customers_can_be_searched_and_filtered_by_category_and_tag(): void
    {
        $category = CustomerCategory::factory()->create();
        $tag = CustomerTag::factory()->create();
        $matchingCustomer = Customer::factory()->create(['nom' => 'Cibleaa', 'customer_category_id' => $category->id, 'created_at' => now()]);
        $matchingCustomer->tags()->attach($tag);
        $otherCustomer = Customer::factory()->create(['nom' => 'Autrebb', 'created_at' => now()]);

        $component = Livewire::actingAs($this->createUserWithFullAccess())->test(CustomerList::class);

        $component->set('searchQuery', 'Cibleaa')->assertSee('Cibleaa')->assertDontSee('Autrebb');
        $component->set('searchQuery', (string) $otherCustomer->phone_number)->assertSee('Autrebb')->assertDontSee('Cibleaa');
        $component->set('searchQuery', '')->set('categoryFilterId', $category->id)->assertSee('Cibleaa')->assertDontSee('Autrebb');
        $component->set('categoryFilterId', null)->set('tagFilterId', $tag->id)->assertSee('Cibleaa')->assertDontSee('Autrebb');
    }

    public function test_creating_a_customer_persists_it_with_its_category(): void
    {
        $category = CustomerCategory::factory()->create();

        Livewire::actingAs($this->createUserWithFullAccess())
            ->test(CustomerList::class)
            ->call('openCreateCustomer')
            ->set('customerFirstName', 'Awa')
            ->set('customerLastName', 'Diopzz')
            ->set('customerPhoneNumber', '779998877')
            ->set('customerEmail', '')
            ->set('customerCategoryId', $category->id)
            ->call('saveCustomer')
            ->assertHasNoErrors()
            ->assertSet('showCustomerModal', false);

        $this->assertDatabaseHas('customers', [
            'nom' => 'Diopzz',
            'phone_number' => 779998877,
            'email' => null,
            'customer_category_id' => $category->id,
        ]);
    }

    public function test_the_phone_number_must_be_unique_and_numeric(): void
    {
        $existingCustomer = Customer::factory()->create();

        Livewire::actingAs($this->createUserWithFullAccess())
            ->test(CustomerList::class)
            ->call('openCreateCustomer')
            ->set('customerFirstName', 'Awa')
            ->set('customerLastName', 'Diop')
            ->set('customerPhoneNumber', (string) $existingCustomer->phone_number)
            ->call('saveCustomer')
            ->assertHasErrors(['customerPhoneNumber'])
            ->set('customerPhoneNumber', 'abc')
            ->call('saveCustomer')
            ->assertHasErrors(['customerPhoneNumber']);
    }

    public function test_editing_a_customer_keeps_its_own_phone_number_valid(): void
    {
        $customer = Customer::factory()->create(['nom' => 'Avantzz']);

        Livewire::actingAs($this->createUserWithFullAccess())
            ->test(CustomerList::class)
            ->call('openEditCustomer', $customer->id)
            ->assertSet('customerLastName', 'Avantzz')
            ->set('customerLastName', 'Apreszz')
            ->call('saveCustomer')
            ->assertHasNoErrors();

        $this->assertSame('Apreszz', $customer->fresh()->nom);
    }

    public function test_deleting_a_customer_soft_deletes_it(): void
    {
        $customer = Customer::factory()->create();

        Livewire::actingAs($this->createUserWithFullAccess())
            ->test(CustomerList::class)
            ->call('askToDeleteCustomer', $customer->id)
            ->call('confirmDeleteCustomer');

        $this->assertSoftDeleted('customers', ['id' => $customer->id]);
    }

    public function test_tags_can_be_attached_and_detached_from_a_customer(): void
    {
        $customer = Customer::factory()->create();
        [$firstTag, $secondTag] = CustomerTag::factory()->count(2)->create();
        $customer->tags()->attach($firstTag);

        Livewire::actingAs($this->createUserWithFullAccess())
            ->test(CustomerList::class)
            ->call('openTagsModal', $customer->id)
            ->assertSeeHtml('background-color: '.$firstTag->color)
            ->assertSee($secondTag->name)
            ->assertSet('selectedTagIds', [(string) $firstTag->id])
            ->set('selectedTagIds', [(string) $secondTag->id])
            ->call('saveCustomerTags')
            ->assertSet('showTagsModal', false);

        $this->assertSame([$secondTag->id], $customer->tags()->pluck('customer_tags.id')->all());
    }

    public function test_a_user_without_permissions_cannot_create_delete_or_tag_customers(): void
    {
        $customer = Customer::factory()->create();
        $tag = CustomerTag::factory()->create();

        Livewire::actingAs($this->createUserWithPermissions([]))
            ->test(CustomerList::class)
            ->call('openCreateCustomer')
            ->set('customerFirstName', 'Awa')
            ->set('customerLastName', 'Interditzz')
            ->set('customerPhoneNumber', '779998866')
            ->call('saveCustomer')
            ->call('askToDeleteCustomer', $customer->id)
            ->call('confirmDeleteCustomer')
            ->call('openTagsModal', $customer->id)
            ->set('selectedTagIds', [(string) $tag->id])
            ->call('saveCustomerTags');

        $this->assertDatabaseMissing('customers', ['nom' => 'Interditzz']);
        $this->assertNotSoftDeleted('customers', ['id' => $customer->id]);
        $this->assertSame(0, $customer->tags()->count());
    }
}
