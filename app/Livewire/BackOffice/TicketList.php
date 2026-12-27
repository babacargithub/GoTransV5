<?php

namespace App\Livewire\BackOffice;

use App\Enums\PermissionName;
use App\Models\Depart;
use App\Models\Ticket;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Back office "Tickets" page (Finances menu): the latest tickets sold, newest first, with the départ, bus
 * and customer of each one.
 *
 * The payment method, seller and ticket number filters all run in the database query (never on the loaded
 * page), and the total shown covers every ticket matching them, not only the page on screen.
 * Shows company-wide sales, so it is restricted to full-access users like the Bilans page.
 */
#[Layout('components.layouts.back-office')]
class TicketList extends Component
{
    use WithPagination;

    public const PAYMENT_METHOD_NOT_SPECIFIED = 'none';

    private const TICKETS_PER_PAGE = 25;

    /**
     * Payment method filter value => label. Values are matched case-insensitively in the database.
     *
     * @var array<string, string>
     */
    public const PAYMENT_METHOD_LABELS = [
        'wave' => 'Wave',
        'om' => 'Orange Money',
        'cash' => 'Espèces',
        'free' => 'Gratuit',
        self::PAYMENT_METHOD_NOT_SPECIFIED => 'Non renseigné',
    ];

    #[Url(as: 'paiement')]
    public string $paymentMethod = '';

    #[Url(as: 'vendeur')]
    public string $soldBy = '';

    #[Url(as: 'numero')]
    public string $ticketNumberSearch = '';

    public function mount(): void
    {
        PermissionName::FullAccess->authorizeForCurrentUser();
    }

    public function updatedPaymentMethod(): void
    {
        $this->resetPage();
    }

    public function updatedSoldBy(): void
    {
        $this->resetPage();
    }

    public function updatedTicketNumberSearch(): void
    {
        $this->resetPage();
    }

    public function resetFilters(): void
    {
        $this->reset(['paymentMethod', 'soldBy', 'ticketNumberSearch']);
        $this->resetPage();
    }

    public function hasActiveFilters(): bool
    {
        return $this->paymentMethod !== '' || $this->soldBy !== '' || trim($this->ticketNumberSearch) !== '';
    }

    /**
     * Every distinct seller recorded on the tickets, for the "Vendu par" filter.
     *
     * @return Collection<int, string>
     */
    #[Computed]
    public function sellerNames(): Collection
    {
        return Ticket::query()
            ->whereNotNull('soldBy')
            ->where('soldBy', '<>', '')
            ->distinct()
            ->orderBy('soldBy')
            ->pluck('soldBy');
    }

    /**
     * @return Builder<Ticket>
     */
    private function filteredTicketsQuery(): Builder
    {
        $ticketNumberSearch = ltrim(trim($this->ticketNumberSearch), '#');

        return Ticket::query()
            ->when($this->paymentMethod === self::PAYMENT_METHOD_NOT_SPECIFIED, fn (Builder $tickets) => $tickets
                ->whereRaw("COALESCE(TRIM(payment_method), '') = ''"))
            ->when(
                $this->paymentMethod !== '' && $this->paymentMethod !== self::PAYMENT_METHOD_NOT_SPECIFIED,
                fn (Builder $tickets) => $tickets->whereRaw('LOWER(TRIM(payment_method)) = ?', [strtolower($this->paymentMethod)])
            )
            ->when($this->soldBy !== '', fn (Builder $tickets) => $tickets->where('soldBy', $this->soldBy))
            ->when($ticketNumberSearch !== '', fn (Builder $tickets) => $tickets->where('number', 'like', '%'.$ticketNumberSearch.'%'));
    }

    /**
     * What the customers paid and what actually reached us (after Wave's fees), for every matching ticket.
     *
     * @return array{ticketsCount: int, amountPaid: int, amountReceived: int}
     */
    #[Computed]
    public function totals(): array
    {
        $totals = $this->filteredTicketsQuery()
            ->selectRaw('COUNT(*) as tickets_count, COALESCE(SUM(price), 0) as amount_paid, COALESCE(SUM(received_amount), 0) as amount_received')
            ->toBase()
            ->first();

        return [
            'ticketsCount' => (int) $totals->tickets_count,
            'amountPaid' => (int) $totals->amount_paid,
            'amountReceived' => (int) $totals->amount_received,
        ];
    }

    #[Computed]
    public function ticketsPage(): LengthAwarePaginator
    {
        return $this->filteredTicketsQuery()
            ->with([
                'booking.customer',
                'booking.bus',
                'booking.depart' => fn ($departs) => $departs->withoutGlobalScopes(),
                'booking.depart.trajet',
            ])
            ->orderByDesc('soldAt')
            ->orderByDesc('id')
            ->paginate(self::TICKETS_PER_PAGE);
    }

    /**
     * One display row per ticket of the current page.
     *
     * @return array<int, array{ticketId: int, number: string, soldAt: string, soldBy: string, paymentMethodLabel: string, price: int, receivedAmount: int, isRefunded: bool, departName: string, busName: string, customerFullName: string}>
     */
    #[Computed]
    public function ticketRows(): array
    {
        return $this->ticketsPage->getCollection()
            ->map(function (Ticket $ticket): array {
                $booking = $ticket->booking;
                $depart = $booking?->depart;
                $paymentMethodKey = strtolower(trim((string) $ticket->payment_method)) ?: self::PAYMENT_METHOD_NOT_SPECIFIED;

                return [
                    'ticketId' => $ticket->id,
                    'number' => (string) $ticket->number,
                    'soldAt' => $ticket->soldAt ? Carbon::parse($ticket->soldAt)->translatedFormat('d/m/Y H:i') : '—',
                    'soldBy' => (string) ($ticket->soldBy ?: '—'),
                    'paymentMethodLabel' => self::PAYMENT_METHOD_LABELS[$paymentMethodKey] ?? (string) $ticket->payment_method,
                    'price' => (int) $ticket->price,
                    'receivedAmount' => (int) $ticket->received_amount,
                    'isRefunded' => (bool) $ticket->refunded,
                    'departName' => $depart instanceof Depart ? $depart->identifier(with_trajet_prefix: true) : '—',
                    'busName' => (string) ($booking?->bus?->name ?? '—'),
                    'customerFullName' => $booking?->customer ? trim($booking->customer->full_name) : '—',
                ];
            })
            ->all();
    }

    public function render(): View
    {
        return view('livewire.back-office.ticket-list')->title('Tickets');
    }
}
