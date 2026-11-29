<?php

namespace Tests\Feature;

use App\Enums\AmbassadorProgramDocumentType;
use App\Enums\PermissionName;
use App\Livewire\BackOffice\AmbassadorList;
use App\Models\Ambassador;
use App\Models\AmbassadorProgramDocument;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;
use Tests\TestCase;

class AmbassadorContractMarkedSignedTest extends TestCase
{
    use DatabaseTransactions;

    private function ensureAContractIsPublished(): void
    {
        if (AmbassadorProgramDocument::current(AmbassadorProgramDocumentType::Contract) === null) {
            AmbassadorProgramDocument::factory()->contract()->create();
        }
    }

    public function test_a_user_with_full_access_marks_the_contract_as_signed_and_the_ambassador_can_acquire_customers(): void
    {
        $this->ensureAContractIsPublished();
        $administrator = $this->createUserWithFullAccess();
        $ambassador = Ambassador::factory()->withoutSignedContract()->create();

        $this->assertFalse($ambassador->hasSignedContract());

        Livewire::actingAs($administrator)
            ->test(AmbassadorList::class)
            ->call('markContractAsSigned', $ambassador->id);

        $this->assertTrue($ambassador->fresh()->hasSignedContract());

        $signature = $ambassador->contractSignatures()->firstOrFail();
        $this->assertSame($administrator->id, $signature->recorded_by_user_id);
        $this->assertSame($ambassador->full_name, $signature->typed_full_name);
        $this->assertSame(hash('sha256', $signature->content_snapshot), $signature->content_sha256);
    }

    public function test_a_user_without_the_permission_cannot_mark_a_contract_as_signed(): void
    {
        $this->ensureAContractIsPublished();
        $manager = $this->createUserWithPermissions([PermissionName::ViewAmbassadors->value, PermissionName::EditAmbassador->value]);
        $ambassador = Ambassador::factory()->withoutSignedContract()->create();

        Livewire::actingAs($manager)
            ->test(AmbassadorList::class)
            ->call('markContractAsSigned', $ambassador->id);

        $this->assertFalse($ambassador->fresh()->hasSignedContract());
    }

    public function test_marking_an_already_signed_contract_does_not_create_a_second_signature(): void
    {
        $this->ensureAContractIsPublished();
        $administrator = $this->createUserWithFullAccess();
        $signedAmbassador = Ambassador::factory()->create();
        $signatureCountBefore = $signedAmbassador->contractSignatures()->count();

        Livewire::actingAs($administrator)
            ->test(AmbassadorList::class)
            ->call('markContractAsSigned', $signedAmbassador->id);

        $this->assertSame($signatureCountBefore, $signedAmbassador->contractSignatures()->count());
    }
}
