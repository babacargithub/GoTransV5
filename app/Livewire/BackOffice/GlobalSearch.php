<?php

namespace App\Livewire\BackOffice;

use App\Livewire\BackOffice\Concerns\ManagesBookingActions;
use App\Models\Booking;
use App\Models\Customer;
use App\Rules\PhoneNumber;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Header quick-search.
 *
 * A collapsed magnifying-glass button in the back-office header that expands into
 * an input. The eventual goal is to look up a customer, a payment or a booking;
 * it searches a customer by phone number or a booking group by its group id (a
 * 12-digit number). When the typed value is a valid Senegalese mobile number or looks
 * like a group id the lookup fires automatically. A phone hit opens a result dialog
 * with the customer's bookings split into current / past; a group hit lists every
 * booking of the group (cancelled ones included); a miss shows a red "Aucun résultat"
 * toast and no dialog.
 *
 * The booking list uses the same filter as the legacy
 * CustomerController@findByPhoneNumber (every booking of the customer whose
 * départ is not cancelled). Every booking row action (annuler / transférer /
 * modifier / détails) is the shared {@see ManagesBookingActions} behaviour,
 * identical to the bus passengers page.
 */
class GlobalSearch extends Component
{
    use ManagesBookingActions;

    public bool $showSearchInput = false;

    public string $searchQuery = '';

    public ?string $searchValidationMessage = null;

    public bool $showResultDialog = false;

    public ?int $foundCustomerId = null;

    /**
     * Set instead of $foundCustomerId when the search matched a booking group.
     */
    public ?string $foundGroupId = null;

    /**
     * Active tab in the result dialog: 'reservations' | 'past' | 'payments'.
     */
    public string $activeResultTab = 'reservations';

    public function toggleSearchInput(): void
    {
        $this->showSearchInput = ! $this->showSearchInput;
        $this->searchValidationMessage = null;

        if (! $this->showSearchInput) {
            $this->searchQuery = '';
        }
    }

    /**
     * Fire the search as soon as the typed value looks like a phone number.
     */
    public function updatedSearchQuery(): void
    {
        $this->searchValidationMessage = null;

        $typedQuery = trim($this->searchQuery);

        if (preg_match('/^(77|78|76|70|75|71)[0-9]{7}$/', $typedQuery) || $this->looksLikeBookingGroupId($typedQuery)) {
            $this->search();
        }
    }

    /**
     * Group ids are long digit strings (BookingManager::generateBookingGroupId), unlike 9-digit phone numbers.
     */
    private function looksLikeBookingGroupId(string $query): bool
    {
        return preg_match('/^[0-9]{10,20}$/', $query) === 1;
    }

    /**
     * Look the customer up by phone number.
     */
    public function search(): void
    {
        $phoneNumber = trim($this->searchQuery);

        if ($this->looksLikeBookingGroupId($phoneNumber)) {
            $this->searchBookingGroup($phoneNumber);

            return;
        }

        $validator = validator(
            ['phoneNumber' => $phoneNumber],
            ['phoneNumber' => [new PhoneNumber]],
        );

        if ($validator->fails()) {
            $this->searchValidationMessage = $validator->errors()->first('phoneNumber');

            return;
        }

        $customer = Customer::query()->where('phone_number', $phoneNumber)->first();

        if ($customer === null) {
            $this->foundCustomerId = null;
            $this->showResultDialog = false;
            $this->dispatch('global-search-no-result', message: 'Aucun résultat pour le '.$phoneNumber);

            return;
        }

        $this->openCustomerDialog($customer->id, 'reservations');
    }

    /**
     * Fills the header search with a value picked elsewhere (a phone number or group id clicked on the Wave payments
     * page) and runs it right away.
     */
    #[On('global-search-requested')]
    public function runSearchRequestedElsewhere(string $searchQuery): void
    {
        $this->showSearchInput = true;
        $this->searchQuery = trim($searchQuery);
        $this->searchValidationMessage = null;

        $this->search();
    }

    /**
     * Opens the same result dialog for a customer picked elsewhere (e.g. the Clients page), on their past trips.
     */
    #[On('show-customer-travel-history')]
    public function showCustomerTravelHistory(int $customerId): void
    {
        $this->openCustomerDialog($customerId, 'past');
    }

    private function openCustomerDialog(int $customerId, string $resultTab): void
    {
        $this->refreshBookingRows();
        $this->foundGroupId = null;
        $this->foundCustomerId = $customerId;
        $this->activeResultTab = $resultTab;
        $this->resetFlashMessages();
        $this->showResultDialog = true;
    }

    /**
     * Look a booking group up by its group id, cancelled bookings included.
     */
    private function searchBookingGroup(string $groupId): void
    {
        $groupExists = Booking::query()->withTrashed()->where('group_id', $groupId)->exists();

        if (! $groupExists) {
            $this->foundGroupId = null;
            $this->showResultDialog = false;
            $this->dispatch('global-search-no-result', message: 'Aucun groupe de réservations pour le '.$groupId);

            return;
        }

        $this->foundCustomerId = null;
        $this->foundGroupId = $groupId;
        $this->resetFlashMessages();
        $this->showResultDialog = true;
    }

    public function closeResultDialog(): void
    {
        $this->showResultDialog = false;
        $this->foundCustomerId = null;
        $this->foundGroupId = null;
        $this->resetFlashMessages();
    }

    #[Computed]
    public function foundCustomer(): ?Customer
    {
        return $this->foundCustomerId !== null
            ? Customer::query()->find($this->foundCustomerId)
            : null;
    }

    /**
     * @return array{fullName: string, phoneNumber: string, createdAtLabel: ?string, totalBookings: int}|null
     */
    #[Computed]
    public function customerHeader(): ?array
    {
        $customer = $this->foundCustomer;

        if ($customer === null) {
            return null;
        }

        return [
            'fullName' => normalize_passenger_display_name($customer->full_name),
            'phoneNumber' => (string) $customer->phone_number,
            'createdAtLabel' => $this->frenchDateTime($customer->created_at),
            'totalBookings' => $this->customerBookingsQuery()->count(),
        ];
    }

    /**
     * @return array{groupId: string, totalBookings: int, activeBookings: int}|null
     */
    #[Computed]
    public function groupHeader(): ?array
    {
        if ($this->foundGroupId === null) {
            return null;
        }

        return [
            'groupId' => $this->foundGroupId,
            'totalBookings' => $this->foundBookingsQuery()->count(),
            'activeBookings' => $this->foundBookingsQuery()->whereNull('bookings.deleted_at')->count(),
        ];
    }

    /**
     * Every booking of the found group, cancelled ones included, oldest first.
     *
     * @return array<int, array<string, mixed>>
     */
    #[Computed]
    public function groupBookingRows(): array
    {
        if ($this->foundGroupId === null) {
            return [];
        }

        return $this->foundBookingsQuery()
            ->with(['seat.seat', 'ticket', 'depart.trajet', 'bus', 'point_dep', 'destination', 'customer.tags'])
            ->orderBy('bookings.id')
            ->get()
            ->map(fn (Booking $booking): array => $this->mapBookingRow($booking))
            ->all();
    }

    /**
     * Current bookings of the found customer: an upcoming départ, not cancelled.
     *
     * @return array<int, array<string, mixed>>
     */
    #[Computed]
    public function currentBookingRows(): array
    {
        return $this->bookingRowsForScope(past: false);
    }

    /**
     * Past bookings of the found customer: a passed départ OR a cancelled
     * booking (deleted_at not null), whichever the départ date.
     *
     * @return array<int, array<string, mixed>>
     */
    #[Computed]
    public function pastBookingRows(): array
    {
        return $this->bookingRowsForScope(past: true);
    }

    /**
     * Every booking of the found customer, cancelled ones (soft-deleted)
     * included, on a départ that is not itself cancelled — the same départ
     * filter as CustomerController@findByPhoneNumber.
     */
    private function customerBookingsQuery(): Builder
    {
        return $this->foundBookingsQuery();
    }

    /**
     * Bookings of whatever the search found: the group when a group matched, else the customer.
     */
    private function foundBookingsQuery(): Builder
    {
        $foundBookings = Booking::query()->withTrashed();

        if ($this->foundGroupId !== null) {
            $foundBookings->where('group_id', $this->foundGroupId);
        } else {
            $foundBookings->where('customer_id', $this->foundCustomerId);
        }

        return $foundBookings
            ->whereDoesntHave('depart', function ($query): void {
                $query->withoutGlobalScope('notCanceled')->where('canceled', true);
            });
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function bookingRowsForScope(bool $past): array
    {
        if ($this->foundCustomerId === null) {
            return [];
        }

        return $this->customerBookingsQuery()
            ->with(['seat.seat', 'ticket', 'depart.trajet', 'bus', 'point_dep', 'destination', 'customer.tags'])
            ->get()
            ->filter(function (Booking $booking) use ($past): bool {
                $isPastBooking = $booking->trashed() || ($booking->depart?->isPassed() ?? true);

                return $isPastBooking === $past;
            })
            ->sortByDesc('id')
            ->map(fn (Booking $booking): array => $this->mapBookingRow($booking))
            ->values()
            ->all();
    }

    /**
     * The row shape the shared booking partials expect (a subset of
     * BookingResource, without the throw-prone formatted_schedule accessor).
     *
     * @return array<string, mixed>
     */
    private function mapBookingRow(Booking $booking): array
    {
        return [
            'id' => $booking->id,
            'seatNumber' => $booking->seat?->seat?->number,
            'hasTicket' => $booking->has_ticket,
            'paymentMethod' => $booking->ticket?->payment_method,
            'pointDep' => $booking->point_dep?->name,
            'destination' => $booking->destination?->name,
            'departLabel' => $booking->depart?->identifier(with_trajet_prefix: true),
            'createdAtLabel' => $this->frenchDateTime($booking->created_at),
            'busName' => $booking->bus?->name,
            'isPassed' => $booking->depart?->isPassed() ?? true,
            'isCancelled' => $booking->trashed(),
            'cancelledBy' => $booking->deleted_by,
            'belongsToGroup' => $booking->isGroupBooking(),
            'isRoundTrip' => $booking->isRoundTrip(),
            'isForGp' => $booking->is_for_gp,
            'extra_info' => [
                'transactionId' => $booking->ticket?->comment,
                'group_id' => $booking->group_id,
            ],
            'agentNote' => $booking->agent_note,
            'client' => [
                'fullName' => normalize_passenger_display_name($booking->customer->full_name),
                'phoneNumber' => $booking->customer->phone_number,
                'tags' => $booking->customer->tagBadges(),
            ],
        ];
    }

    /**
     * "le 19 janvier 2026 à 19h30", or null.
     */
    private function frenchDateTime(?Carbon $dateTime): ?string
    {
        return $dateTime?->locale('fr')->translatedFormat('\l\e j F Y \à H\hi');
    }

    protected function resolveBookingForAction(int $bookingId): Booking
    {
        if ($this->foundGroupId !== null) {
            return Booking::query()->where('group_id', $this->foundGroupId)->findOrFail($bookingId);
        }

        return Customer::findOrFail($this->foundCustomerId)->bookings()->findOrFail($bookingId);
    }

    protected function resolveCancelledBookingForRestore(int $bookingId): Booking
    {
        return $this->foundBookingsQuery()->onlyTrashed()->findOrFail($bookingId);
    }

    protected function refreshBookingRows(): void
    {
        unset(
            $this->foundCustomer,
            $this->customerHeader,
            $this->groupHeader,
            $this->groupBookingRows,
            $this->currentBookingRows,
            $this->pastBookingRows,
        );
    }

    public function render(): View
    {
        return view('livewire.back-office.global-search');
    }
}
