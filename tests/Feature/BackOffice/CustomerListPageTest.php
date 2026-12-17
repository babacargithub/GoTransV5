<?php

namespace Tests\Feature\BackOffice;

use App\Livewire\BackOffice\CustomerList;
use App\Models\Customer;
use App\Models\CustomerCategory;
use App\Models\CustomerTag;
use App\Models\Depart;
use App\Models\Trajet;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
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

    public function test_tags_are_added_to_every_search_result_across_pages_and_only_to_them(): void
    {
        $matchingCustomers = Customer::factory()->count(30)->create(['nom' => 'Masseetiqzz']);
        $unmatchedCustomer = Customer::factory()->create(['nom' => 'Autrezz']);
        $existingTag = CustomerTag::factory()->create();
        $addedTags = CustomerTag::factory()->count(2)->create();
        $matchingCustomers->first()->tags()->attach([$existingTag->id, $addedTags[0]->id]);

        Livewire::actingAs($this->createUserWithFullAccess())
            ->test(CustomerList::class)
            ->set('searchQuery', 'Masseetiqzz')
            ->call('openBulkTagsModal')
            ->set('bulkTagIds', $addedTags->map(fn (CustomerTag $tag): string => (string) $tag->id)->all())
            ->call('attachTagsToSearchResults')
            ->assertSet('showBulkTagsModal', false);

        foreach ($addedTags as $addedTag) {
            $this->assertSame(30, DB::table('customer_customer_tag')->where('customer_tag_id', $addedTag->id)->count());
        }
        $this->assertCount(3, $matchingCustomers->first()->tags()->get());
        $this->assertCount(0, $unmatchedCustomer->tags()->get());
    }

    public function test_bulk_tagging_needs_a_search_and_the_permission_to_update_customers(): void
    {
        $customer = Customer::factory()->create(['nom' => 'Protegezz']);
        $tag = CustomerTag::factory()->create();

        Livewire::actingAs($this->createUserWithFullAccess())
            ->test(CustomerList::class)
            ->set('bulkTagIds', [(string) $tag->id])
            ->call('attachTagsToSearchResults');

        Livewire::actingAs(User::factory()->create())
            ->test(CustomerList::class)
            ->set('searchQuery', 'Protegezz')
            ->set('bulkTagIds', [(string) $tag->id])
            ->call('attachTagsToSearchResults');

        $this->assertCount(0, $customer->tags()->get());
    }

    private function createBookingsForCustomer(Customer $customer, int $numberOfBookings, ?string $departDate = null): void
    {
        $trajet = Trajet::query()->has('pointDeps')->has('destinations')->firstOrFail();
        $pointDepId = $trajet->pointDeps()->firstOrFail()->id;
        $destinationId = $trajet->destinations()->firstOrFail()->id;

        for ($bookingNumber = 0; $bookingNumber < $numberOfBookings; $bookingNumber++) {
            $depart = Depart::create([
                'name' => 'DEPART RECHERCHE '.uniqid(),
                'date' => $departDate ?? now()->addDays(3),
                'trajet_id' => $trajet->id,
                'closed' => false,
                'locked' => false,
                'canceled' => false,
            ]);

            $bus = $depart->buses()->create([
                'name' => 'Bus recherche',
                'nombre_place' => 50,
                'ticket_price' => 3550,
                'gp_ticket_price' => 6000,
                'closed' => false,
            ]);

            $bus->bookings()->create([
                'customer_id' => $customer->id,
                'depart_id' => $depart->id,
                'point_dep_id' => $pointDepId,
                'destination_id' => $destinationId,
                'paye' => true,
            ]);
        }
    }

    /**
     * @param  array<string, string>  $criterionOverrides
     * @return array{type: string, connector: string, operator: string, value: string, startDate: string, endDate: string}
     */
    private function criterion(string $type, array $criterionOverrides = []): array
    {
        return array_merge([
            'type' => $type, 'connector' => 'and', 'operator' => '', 'value' => '', 'startDate' => '', 'endDate' => '',
        ], $criterionOverrides);
    }

    public function test_advanced_search_by_name_looks_through_all_periods_and_accepts_words_in_any_order(): void
    {
        Customer::factory()->create(['prenom' => 'Awa', 'nom' => 'Ndiayezz', 'created_at' => now()->subMonths(5)]);
        Customer::factory()->create(['prenom' => 'Moussa', 'nom' => 'Fallzz']);

        Livewire::actingAs($this->createUserWithFullAccess())
            ->test(CustomerList::class)
            ->call('openAdvancedSearch')
            ->set('draftCriteria', [$this->criterion('name', ['value' => 'ndiayezz awa'])])
            ->call('applyAdvancedSearch')
            ->assertSet('showAdvancedSearchModal', false)
            ->assertSee('Ndiayezz')
            ->assertDontSee('Fallzz');
    }

    public function test_advanced_search_by_trip_count_with_and_or_chaining(): void
    {
        $frequentTraveller = Customer::factory()->create(['nom' => 'Frequentzz']);
        $occasionalTraveller = Customer::factory()->create(['nom' => 'Occasionzz']);
        $neverTravelled = Customer::factory()->create(['nom' => 'Jamaiszz']);
        $this->createBookingsForCustomer($frequentTraveller, 3);
        $this->createBookingsForCustomer($occasionalTraveller, 1);

        $component = Livewire::actingAs($this->createUserWithFullAccess())->test(CustomerList::class);

        $component->set('draftCriteria', [$this->criterion('trips', ['operator' => 'more_than', 'value' => '2'])])
            ->call('applyAdvancedSearch')
            ->assertSee('Frequentzz')
            ->assertDontSee('Occasionzz')
            ->assertDontSee('Jamaiszz');

        $component->set('draftCriteria', [
            $this->criterion('trips', ['operator' => 'more_than', 'value' => '2']),
            $this->criterion('name', ['connector' => 'or', 'value' => 'Jamaiszz']),
        ])->call('applyAdvancedSearch')
            ->assertSee('Frequentzz')
            ->assertSee('Jamaiszz')
            ->assertDontSee('Occasionzz');

        $component->set('draftCriteria', [
            $this->criterion('trips', ['operator' => 'at_least', 'value' => '1']),
            $this->criterion('name', ['connector' => 'and', 'value' => 'Occasionzz']),
        ])->call('applyAdvancedSearch')
            ->assertSee('Occasionzz')
            ->assertDontSee('Frequentzz');
    }

    public function test_advanced_search_trip_count_can_be_limited_to_a_period(): void
    {
        $recentTraveller = Customer::factory()->create(['nom' => 'Recentvoyzz']);
        $pastTraveller = Customer::factory()->create(['nom' => 'Passevoyzz']);
        $this->createBookingsForCustomer($recentTraveller, 2, now()->subDays(5)->toDateTimeString());
        $this->createBookingsForCustomer($pastTraveller, 2, now()->subMonths(8)->toDateTimeString());

        Livewire::actingAs($this->createUserWithFullAccess())
            ->test(CustomerList::class)
            ->set('draftCriteria', [$this->criterion('trips', [
                'operator' => 'at_least',
                'value' => '2',
                'startDate' => now()->subMonth()->toDateString(),
                'endDate' => now()->toDateString(),
            ])])
            ->call('applyAdvancedSearch')
            ->assertSee('Recentvoyzz')
            ->assertDontSee('Passevoyzz');
    }

    public function test_advanced_search_by_tag_category_and_created_period(): void
    {
        $category = CustomerCategory::factory()->create();
        $tag = CustomerTag::factory()->create();
        $matchingCustomer = Customer::factory()->create(['nom' => 'Cibleezz', 'customer_category_id' => $category->id, 'created_at' => now()->subMonths(2)]);
        $matchingCustomer->tags()->attach($tag);
        Customer::factory()->create(['nom' => 'Horscibzz', 'customer_category_id' => $category->id, 'created_at' => now()->subMonths(2)]);
        $taggedButOutsidePeriod = Customer::factory()->create(['nom' => 'Hors periodzz', 'customer_category_id' => $category->id, 'created_at' => now()->subYear()]);
        $taggedButOutsidePeriod->tags()->attach($tag);

        Livewire::actingAs($this->createUserWithFullAccess())
            ->test(CustomerList::class)
            ->set('draftCriteria', [
                $this->criterion('tag', ['operator' => 'has', 'value' => (string) $tag->id]),
                $this->criterion('category', ['operator' => 'is', 'value' => (string) $category->id]),
                $this->criterion('created_period', ['startDate' => now()->subMonths(3)->toDateString(), 'endDate' => now()->toDateString()]),
            ])
            ->call('applyAdvancedSearch')
            ->assertSee('Cibleezz')
            ->assertDontSee('Horscibzz')
            ->assertDontSee('Hors periodzz');
    }

    public function test_advanced_search_rejects_incomplete_criteria_and_can_be_cleared(): void
    {
        Livewire::actingAs($this->createUserWithFullAccess())
            ->test(CustomerList::class)
            ->set('draftCriteria', [
                $this->criterion('name', ['value' => ' ']),
                $this->criterion('trips', ['operator' => 'more_than', 'value' => 'abc']),
                $this->criterion('created_period', ['startDate' => '2026-05-10', 'endDate' => '2026-05-01']),
            ])
            ->call('applyAdvancedSearch')
            ->assertHasErrors(['draftCriteria.0.value', 'draftCriteria.1.value', 'draftCriteria.2.value'])
            ->assertSet('appliedCriteria', [])
            ->set('draftCriteria', [$this->criterion('name', ['value' => 'abc'])])
            ->call('applyAdvancedSearch')
            ->assertCount('appliedCriteria', 1)
            ->call('clearAdvancedSearch')
            ->assertSet('appliedCriteria', []);
    }
}
