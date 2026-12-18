<?php

namespace App\Livewire\BackOffice;

use App\Enums\PermissionName;
use App\Models\FreeTicket;
use App\Models\FreeTicketBatch;
use App\Models\User;
use App\Services\FreeTicketService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Supervisor page: each agent's free ticket stock, refills, and what was offered to whom.
 */
#[Layout('components.layouts.back-office')]
#[Title('Billets gratuits')]
class FreeTicketStockList extends Component
{
    use WithPagination;

    private const MAXIMUM_REFILL_QUANTITY = 50;

    public bool $showRefillModal = false;

    public ?int $refillAgentId = null;

    public int $refillQuantity = FreeTicketService::DEFAULT_BATCH_QUANTITY;

    public ?string $flashStatusMessage = null;

    public function mount(): void
    {
        PermissionName::ManageFreeTicketStock->authorizeForCurrentUser();
    }

    /**
     * Everyone who may offer free tickets, plus anyone who already received a batch.
     *
     * @return Collection<int, array{id: int, name: string, remainingStock: int}>
     */
    #[Computed]
    public function agentRows(): Collection
    {
        $freeTicketService = app(FreeTicketService::class);

        return $this->eligibleAgentsQuery()
            ->orderBy('name')
            ->get()
            ->map(fn (User $agent): array => [
                'id' => $agent->id,
                'name' => $agent->name ?: $agent->username,
                'remainingStock' => $freeTicketService->remainingStockOf($agent),
            ]);
    }

    #[Computed]
    public function offeredTickets(): LengthAwarePaginator
    {
        return FreeTicket::query()
            ->with(['offeredBy', 'booking.customer', 'booking.depart'])
            ->latest('id')
            ->paginate(20);
    }

    /**
     * @return Collection<int, FreeTicketBatch>
     */
    #[Computed]
    public function latestBatches(): Collection
    {
        return FreeTicketBatch::query()->with(['agent', 'grantedBy'])->latest('id')->limit(20)->get();
    }

    public function askToRefill(int $agentId): void
    {
        $this->resetValidation();
        $this->flashStatusMessage = null;
        $this->refillAgentId = $agentId;
        $this->refillQuantity = FreeTicketService::DEFAULT_BATCH_QUANTITY;
        $this->showRefillModal = true;
    }

    public function refill(): void
    {
        PermissionName::ManageFreeTicketStock->authorizeForCurrentUser();

        $this->validate(
            ['refillQuantity' => ['required', 'integer', 'min:1', 'max:'.self::MAXIMUM_REFILL_QUANTITY]],
            attributes: ['refillQuantity' => 'quantité'],
        );

        $agent = $this->eligibleAgentsQuery()->findOrFail($this->refillAgentId);
        app(FreeTicketService::class)->grantBatch($agent, $this->refillQuantity, auth()->user());

        $this->flashStatusMessage = $this->refillQuantity.' billet(s) gratuit(s) ajouté(s) au stock de '.($agent->name ?: $agent->username).'.';
        $this->showRefillModal = false;
        unset($this->agentRows, $this->latestBatches);
    }

    public function render(): View
    {
        return view('livewire.back-office.free-ticket-stock-list');
    }

    private function eligibleAgentsQuery(): Builder
    {
        return User::query()->where(fn ($query) => $query
            ->whereIn('id', User::permission([PermissionName::OfferFreeTicket->value, PermissionName::FullAccess->value])->select('id'))
            ->orWhereIn('id', FreeTicketBatch::query()->select('agent_user_id')));
    }
}
