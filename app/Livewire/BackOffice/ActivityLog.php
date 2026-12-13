<?php

namespace App\Livewire\BackOffice;

use App\Enums\OrangeMoneyRefundStatus;
use App\Enums\PermissionName;
use App\Models\AccountTransaction;
use App\Models\Booking;
use App\Models\BookingTransfer;
use App\Models\OrangeMoneyRefund;
use App\Models\OutboundSmsMessage;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Back office "Activités" page (Admin menu): a read-only audit trail in three tabs — annulations et
 * remboursements, transferts de réservations, messages de notification — all searchable by the phone
 * number of the customer concerned (a +221 / 221 prefix and spaces are ignored; a partial number matches).
 */
#[Layout('components.layouts.back-office')]
class ActivityLog extends Component
{
    use WithPagination;

    private const ROWS_PER_PAGE = 25;

    private const INTERNATIONAL_PREFIX = '221';

    #[Url(as: 'tel')]
    public string $phoneNumberSearch = '';

    /**
     * 'cancellations' | 'transfers' | 'notifications'
     */
    #[Url(as: 'onglet')]
    public string $activeTab = 'cancellations';

    public function mount(): void
    {
        abort_unless(PermissionName::FullAccess->allowedForCurrentUser(), 403);
    }

    public function updatedPhoneNumberSearch(): void
    {
        $this->resetPage('cancellationsPage');
        $this->resetPage('transfersPage');
        $this->resetPage('notificationsPage');
    }

    public function showTab(string $tabName): void
    {
        if (in_array($tabName, ['cancellations', 'transfers', 'notifications'], true)) {
            $this->activeTab = $tabName;
        }
    }

    /**
     * The searched number reduced to its digits, without the international prefix; '' when nothing is searched.
     */
    private function searchedPhoneDigits(): string
    {
        $digits = preg_replace('/\D+/', '', $this->phoneNumberSearch) ?? '';

        if (strlen($digits) > 9 && str_starts_with($digits, self::INTERNATIONAL_PREFIX)) {
            $digits = substr($digits, strlen(self::INTERNATIONAL_PREFIX));
        }

        return $digits;
    }

    /**
     * Cancelled bookings (soft-deleted), newest first, each with what became of its payment.
     *
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    #[Computed]
    public function cancellationRows(): LengthAwarePaginator
    {
        $searchedDigits = $this->searchedPhoneDigits();

        $cancelledBookings = Booking::onlyTrashed()
            ->with(['customer', 'ticket', 'bus', 'depart' => fn ($depart) => $depart->withoutGlobalScope('notCanceled')->with('trajet')])
            ->when($searchedDigits !== '', fn (Builder $bookings) => $bookings->where(function (Builder $matching) use ($searchedDigits): void {
                $matching
                    ->whereHas('customer', fn (Builder $customer) => $customer->where('phone_number', 'like', "%{$searchedDigits}%"))
                    ->orWhereIn('id', OrangeMoneyRefund::query()
                        ->where('recipient_phone_number', 'like', "%{$searchedDigits}%")
                        ->select('booking_id'));
            }))
            ->orderByDesc('deleted_at')
            ->orderByDesc('id')
            ->paginate(self::ROWS_PER_PAGE, pageName: 'cancellationsPage');

        $ticketIds = $cancelledBookings->getCollection()->pluck('ticket_id')->filter()->all();
        $bookingIds = $cancelledBookings->getCollection()->pluck('id')->all();
        $ledgerRefundedTicketIds = AccountTransaction::query()
            ->where('reference_type', 'TICKET_REFUND')
            ->whereIn('reference_id', $ticketIds)
            ->pluck('reference_id')
            ->all();
        $orangeMoneyRefundByBookingId = OrangeMoneyRefund::query()
            ->whereIn('booking_id', $bookingIds)
            ->orderBy('id')
            ->get()
            ->keyBy('booking_id');

        return $cancelledBookings->through(function (Booking $booking) use ($ledgerRefundedTicketIds, $orangeMoneyRefundByBookingId): array {
            $orangeMoneyRefund = $orangeMoneyRefundByBookingId->get($booking->id);

            return [
                'id' => $booking->id,
                'cancelledAt' => $booking->deleted_at,
                'cancelledBy' => $booking->deleted_by,
                'customerName' => $booking->customer ? normalize_passenger_display_name($booking->customer->full_name) : '—',
                'customerPhoneNumber' => $booking->customer?->phone_number,
                'departLabel' => $booking->depart?->identifier(with_trajet_prefix: true),
                'busName' => $booking->bus?->name,
                'wasPaid' => $booking->ticket_id !== null,
                'paymentMethod' => $booking->ticket?->payment_method,
                'refund' => $this->refundSummary($booking, $ledgerRefundedTicketIds, $orangeMoneyRefund),
            ];
        });
    }

    /**
     * @param  array<int, int|string>  $ledgerRefundedTicketIds
     * @return array{label: string, color: string}|null
     */
    private function refundSummary(Booking $booking, array $ledgerRefundedTicketIds, ?OrangeMoneyRefund $orangeMoneyRefund): ?array
    {
        if ($orangeMoneyRefund !== null) {
            return match ($orangeMoneyRefund->status) {
                OrangeMoneyRefundStatus::Succeeded => ['label' => 'Remboursé (Orange Money)', 'color' => 'green'],
                OrangeMoneyRefundStatus::Failed => ['label' => 'Remboursement OM refusé', 'color' => 'red'],
                default => ['label' => 'Remboursement OM à vérifier', 'color' => 'amber'],
            };
        }

        if ($booking->ticket_id !== null && in_array($booking->ticket_id, $ledgerRefundedTicketIds, false)) {
            return ['label' => 'Remboursé ('.($booking->ticket?->payment_method === 'om' ? 'Orange Money' : 'Wave').')', 'color' => 'green'];
        }

        return null;
    }

    /**
     * Booking transfers, newest first.
     *
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    #[Computed]
    public function transferRows(): LengthAwarePaginator
    {
        $searchedDigits = $this->searchedPhoneDigits();

        $transfers = BookingTransfer::query()
            ->with(['sourceBus.depart.trajet', 'targetBus.depart.trajet'])
            ->when($searchedDigits !== '', fn (Builder $transfers) => $transfers->whereIn(
                'booking_id',
                Booking::withTrashed()
                    ->whereHas('customer', fn (Builder $customer) => $customer->where('phone_number', 'like', "%{$searchedDigits}%"))
                    ->select('id')
            ))
            ->orderByDesc('transferred_at')
            ->orderByDesc('id')
            ->paginate(self::ROWS_PER_PAGE, pageName: 'transfersPage');

        $bookingById = Booking::withTrashed()
            ->with('customer')
            ->whereIn('id', $transfers->getCollection()->pluck('booking_id'))
            ->get()
            ->keyBy('id');
        $usernameByUserId = User::query()
            ->whereIn('id', $transfers->getCollection()->pluck('user_id')->filter())
            ->pluck('username', 'id');

        return $transfers->through(function (BookingTransfer $transfer) use ($bookingById, $usernameByUserId): array {
            $customer = $bookingById->get($transfer->booking_id)?->customer;

            return [
                'id' => $transfer->id,
                'transferredAt' => $transfer->transferred_at,
                'customerName' => $customer ? normalize_passenger_display_name($customer->full_name) : '—',
                'customerPhoneNumber' => $customer?->phone_number,
                'source' => $this->busWithSeatLabel($transfer->sourceBus?->depart?->identifier(with_trajet_prefix: true), $transfer->sourceBus?->name, $transfer->source_seat_number),
                'target' => $this->busWithSeatLabel($transfer->targetBus?->depart?->identifier(with_trajet_prefix: true), $transfer->targetBus?->name, $transfer->target_seat_number),
                'isBulk' => $transfer->transfer_type->value === 'BULK',
                'doneBy' => $usernameByUserId->get($transfer->user_id),
                'comment' => $transfer->comment,
            ];
        });
    }

    private function busWithSeatLabel(?string $departLabel, ?string $busName, ?string $seatNumber): string
    {
        $label = collect([$departLabel, $busName])->filter()->implode(' · ');

        if ($label === '') {
            $label = '—';
        }

        return $seatNumber !== null ? $label.' (siège '.$seatNumber.')' : $label;
    }

    /**
     * SMS the app sent through Orange, newest first.
     *
     * @return LengthAwarePaginator<int, OutboundSmsMessage>
     */
    #[Computed]
    public function notificationRows(): LengthAwarePaginator
    {
        $searchedDigits = $this->searchedPhoneDigits();

        return OutboundSmsMessage::query()
            ->when($searchedDigits !== '', fn (Builder $messages) => $messages->where('recipient_phone_number', 'like', "%{$searchedDigits}%"))
            ->orderByDesc('id')
            ->paginate(self::ROWS_PER_PAGE, pageName: 'notificationsPage');
    }

    public function render(): View
    {
        return view('livewire.back-office.activity-log')->title('Activités — Back Office');
    }
}
