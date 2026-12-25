<?php

namespace App\Livewire\BackOffice;

use App\Enums\PermissionName;
use App\Models\Customer;
use App\Models\CustomerDiscount;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Back office "Remises clients" page (Clients menu).
 *
 * A discount is an amount saved for a customer and deducted from the price of their next paid ticket, whatever the
 * payment path (see CustomerDiscountService). Staff create one for a customer with a reason, and can withdraw it
 * while it is unused. Used discounts stay listed as a record of what was deducted from which ticket.
 */
#[Layout('components.layouts.back-office')]
class CustomerDiscountList extends Component
{
    public const STATUS_AVAILABLE = 'available';

    public const STATUS_USED = 'used';

    public const STATUS_CANCELLED = 'cancelled';

    /** A single discount never exceeds this amount (F): a typing mistake must not give away a ticket. */
    public const MAXIMUM_DISCOUNT_AMOUNT = 50000;

    private const CUSTOMER_SEARCH_MINIMUM_LENGTH = 3;

    private const CUSTOMER_SEARCH_RESULTS_LIMIT = 8;

    private const DISCOUNTS_LISTED_LIMIT = 200;

    public string $statusFilter = self::STATUS_AVAILABLE;

    public string $searchQuery = '';

    public bool $showCreateModal = false;

    public string $customerSearchQuery = '';

    public ?int $selectedCustomerId = null;

    public ?int $discountAmount = null;

    public string $discountReason = '';

    public bool $showCancelDiscountModal = false;

    public ?int $discountToCancelId = null;

    public function openCreateModal(): void
    {
        if (! $this->ensureAllowedToManageDiscounts()) {
            return;
        }

        $this->resetCreateForm();
        $this->showCreateModal = true;
    }

    public function closeCreateModal(): void
    {
        $this->showCreateModal = false;
        $this->resetCreateForm();
    }

    public function selectCustomer(int $customerId): void
    {
        if (Customer::query()->whereKey($customerId)->exists()) {
            $this->selectedCustomerId = $customerId;
            $this->customerSearchQuery = '';
            $this->resetValidation('selectedCustomerId');
        }
    }

    public function clearSelectedCustomer(): void
    {
        $this->selectedCustomerId = null;
    }

    public function createDiscount(): void
    {
        if (! $this->ensureAllowedToManageDiscounts()) {
            return;
        }

        $this->validate([
            'selectedCustomerId' => ['required', 'integer', 'exists:customers,id'],
            'discountAmount' => ['required', 'integer', 'min:1', 'max:'.self::MAXIMUM_DISCOUNT_AMOUNT],
            'discountReason' => ['required', 'string', 'max:255'],
        ], [], [
            'selectedCustomerId' => 'client',
            'discountAmount' => 'montant',
            'discountReason' => 'motif',
        ]);

        $customer = Customer::query()->findOrFail($this->selectedCustomerId);

        CustomerDiscount::query()->create([
            'customer_id' => $customer->id,
            'amount' => $this->discountAmount,
            'reason' => trim($this->discountReason),
            'created_by_user_id' => auth()->id(),
        ]);

        session()->flash('status', 'Remise de '.$this->formatAmount($this->discountAmount).' enregistrée pour '.$customer->full_name.' : elle sera déduite de son prochain billet.');
        $this->closeCreateModal();
    }

    public function askToCancelDiscount(int $discountId): void
    {
        if ($this->ensureAllowedToManageDiscounts()) {
            $this->discountToCancelId = $discountId;
            $this->showCancelDiscountModal = true;
        }
    }

    public function closeCancelDiscountModal(): void
    {
        $this->showCancelDiscountModal = false;
        $this->discountToCancelId = null;
    }

    public function confirmCancelDiscount(): void
    {
        if (! $this->ensureAllowedToManageDiscounts()) {
            return;
        }

        $discount = CustomerDiscount::query()->with('customer')->find($this->discountToCancelId);
        $this->closeCancelDiscountModal();

        if ($discount === null || ! $discount->isAvailable()) {
            session()->flash('error', 'Cette remise est introuvable ou a déjà été utilisée ou annulée.');

            return;
        }

        // The conditional update protects against the ticket being paid with this discount at the same moment.
        $withdrawnRows = CustomerDiscount::query()
            ->whereKey($discount->id)
            ->available()
            ->update(['cancelled_at' => now(), 'cancelled_by_user_id' => auth()->id()]);

        if ($withdrawnRows === 0) {
            session()->flash('error', 'Cette remise vient d\'être utilisée : elle ne peut plus être annulée.');

            return;
        }

        session()->flash('status', 'La remise de '.$this->formatAmount($discount->amount).' de '.$discount->customer->full_name.' a été annulée.');
    }

    /**
     * Customers matching the search box of the creation dialog (name or phone).
     *
     * @return list<array{id: int, full_name: string, phone_number: string}>
     */
    #[Computed]
    public function customerSearchResults(): array
    {
        $searchTerm = trim($this->customerSearchQuery);
        if (mb_strlen($searchTerm) < self::CUSTOMER_SEARCH_MINIMUM_LENGTH) {
            return [];
        }

        $escapedTerm = addcslashes($searchTerm, '%_\\');

        return Customer::query()
            ->where(function (Builder $query) use ($escapedTerm): void {
                $query->where('prenom', 'like', "%{$escapedTerm}%")
                    ->orWhere('nom', 'like', "%{$escapedTerm}%")
                    ->orWhere('phone_number', 'like', "%{$escapedTerm}%");
            })
            ->orderBy('prenom')
            ->limit(self::CUSTOMER_SEARCH_RESULTS_LIMIT)
            ->get()
            ->map(fn (Customer $customer): array => [
                'id' => $customer->id,
                'full_name' => $customer->full_name,
                'phone_number' => (string) $customer->phone_number,
            ])
            ->all();
    }

    #[Computed]
    public function selectedCustomer(): ?Customer
    {
        return $this->selectedCustomerId === null ? null : Customer::query()->find($this->selectedCustomerId);
    }

    /**
     * @return list<array<string, mixed>>
     */
    #[Computed]
    public function discountRows(): array
    {
        $searchTerm = trim($this->searchQuery);
        $escapedTerm = addcslashes($searchTerm, '%_\\');

        return CustomerDiscount::query()
            ->with(['customer', 'createdBy'])
            ->when($this->statusFilter === self::STATUS_AVAILABLE, fn (Builder $query) => $query->available())
            ->when($this->statusFilter === self::STATUS_USED, fn (Builder $query) => $query->whereNotNull('used_at'))
            ->when($this->statusFilter === self::STATUS_CANCELLED, fn (Builder $query) => $query->whereNotNull('cancelled_at'))
            ->when($searchTerm !== '', function (Builder $query) use ($escapedTerm): void {
                $query->whereHas('customer', function (Builder $customerQuery) use ($escapedTerm): void {
                    $customerQuery->where('prenom', 'like', "%{$escapedTerm}%")
                        ->orWhere('nom', 'like', "%{$escapedTerm}%")
                        ->orWhere('phone_number', 'like', "%{$escapedTerm}%");
                });
            })
            ->latest('id')
            ->limit(self::DISCOUNTS_LISTED_LIMIT)
            ->get()
            ->map(fn (CustomerDiscount $discount): array => [
                'id' => $discount->id,
                'customer_name' => $discount->customer?->full_name ?? '—',
                'customer_phone' => (string) $discount->customer?->phone_number,
                'amount' => $discount->amount,
                'reason' => $discount->reason,
                'created_at_label' => $discount->created_at?->format('d/m/Y'),
                'created_by_name' => $discount->createdBy?->name,
                'is_available' => $discount->isAvailable(),
                'is_used' => $discount->used_at !== null,
                'used_at_label' => $discount->used_at?->format('d/m/Y'),
                'applied_amount' => $discount->applied_amount,
                'is_cancelled' => $discount->cancelled_at !== null,
                'cancelled_at_label' => $discount->cancelled_at?->format('d/m/Y'),
            ])
            ->all();
    }

    public function render(): View
    {
        return view('livewire.back-office.customer-discount-list');
    }

    private function resetCreateForm(): void
    {
        $this->customerSearchQuery = '';
        $this->selectedCustomerId = null;
        $this->discountAmount = null;
        $this->discountReason = '';
        $this->resetValidation();
    }

    private function ensureAllowedToManageDiscounts(): bool
    {
        if (PermissionName::ManageCustomerDiscounts->allowedForCurrentUser()) {
            return true;
        }

        session()->flash('error', PermissionName::ManageCustomerDiscounts->unauthorizedMessage());

        return false;
    }

    private function formatAmount(int $amount): string
    {
        return number_format($amount, 0, ',', ' ').' F';
    }
}
