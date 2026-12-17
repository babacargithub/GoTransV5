<?php

namespace Tests\Feature\BackOffice;

use App\Livewire\BackOffice\CustomerTagList;
use App\Models\Customer;
use App\Models\CustomerTag;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;
use Tests\TestCase;

class CustomerTagListPageTest extends TestCase
{
    use DatabaseTransactions;

    public function test_guests_are_redirected_to_the_login_page(): void
    {
        $this->get(route('back-office.customer-tags.index'))->assertRedirect(route('login'));
    }

    public function test_the_page_lists_tags_with_their_customer_count(): void
    {
        $tag = CustomerTag::factory()->create(['name' => 'Fidèle test']);
        $tag->customers()->attach(Customer::factory()->count(3)->create());

        Livewire::actingAs($this->createUserWithFullAccess())
            ->test(CustomerTagList::class)
            ->assertOk()
            ->assertSeeInOrder(['Fidèle test', '3']);
    }

    public function test_creating_and_editing_a_tag(): void
    {
        $component = Livewire::actingAs($this->createUserWithFullAccess())
            ->test(CustomerTagList::class)
            ->call('openCreateTag')
            ->set('tagLabel', 'Retardataire')
            ->set('tagColor', '#ff0000')
            ->call('saveTag')
            ->assertHasNoErrors()
            ->assertSet('showTagModal', false);

        $tag = CustomerTag::where('name', 'Retardataire')->firstOrFail();
        $this->assertSame('#ff0000', $tag->color);

        $component->call('openEditTag', $tag->id)
            ->set('tagColor', '#0000ff')
            ->call('saveTag')
            ->assertHasNoErrors();

        $this->assertSame('#0000ff', $tag->fresh()->color);
    }

    public function test_a_tag_created_without_touching_the_colour_picker_gets_the_default_colour(): void
    {
        Livewire::actingAs($this->createUserWithFullAccess())
            ->test(CustomerTagList::class)
            ->call('openCreateTag')
            ->set('tagLabel', 'Sans couleur')
            ->call('saveTag')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('customer_tags', ['name' => 'Sans couleur', 'color' => CustomerTag::DEFAULT_COLOR]);
    }

    public function test_the_name_must_be_unique_and_the_colour_a_hex_value(): void
    {
        $existingTag = CustomerTag::factory()->create();

        Livewire::actingAs($this->createUserWithFullAccess())
            ->test(CustomerTagList::class)
            ->call('openCreateTag')
            ->set('tagLabel', $existingTag->name)
            ->set('tagColor', 'red')
            ->call('saveTag')
            ->assertHasErrors(['tagLabel', 'tagColor']);
    }

    public function test_deleting_a_tag_detaches_it_from_customers_without_deleting_them(): void
    {
        $tag = CustomerTag::factory()->create();
        $customer = Customer::factory()->create();
        $customer->tags()->attach($tag);

        Livewire::actingAs($this->createUserWithFullAccess())
            ->test(CustomerTagList::class)
            ->call('askToDeleteTag', $tag->id)
            ->call('confirmDeleteTag');

        $this->assertDatabaseMissing('customer_tags', ['id' => $tag->id]);
        $this->assertDatabaseMissing('customer_customer_tag', ['customer_id' => $customer->id]);
        $this->assertNotNull($customer->fresh());
    }

    public function test_a_user_without_permission_cannot_create_a_tag(): void
    {
        Livewire::actingAs($this->createUserWithPermissions([]))
            ->test(CustomerTagList::class)
            ->call('openCreateTag')
            ->set('tagLabel', 'Interdite')
            ->call('saveTag');

        $this->assertDatabaseMissing('customer_tags', ['name' => 'Interdite']);
    }
}
