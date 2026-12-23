<?php

namespace App\Livewire\BackOffice;

use App\Models\Booking;
use App\Models\Bus;
use App\Models\Depart;
use App\Services\WaveService;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Back office "Paiements Wave" page.
 *
 * Lists the latest transactions of the Wave merchant account next to its live balance. Each transaction carries the
 * `client_reference` we sent to Wave when the checkout was created (e.g. {"type":"multiple_booking","group_id":"…",
 * "depart_id":4363}); the group id and the customer's phone number are clickable and hand their value to the header
 * search (GlobalSearch), and the départ id opens a dialog describing that départ. Every provider call is caught so an
 * unreachable Wave API only degrades the page.
 */
#[Layout('components.layouts.back-office')]
class WavePaymentsPage extends Component
{
    public const DIRECTION_ALL = 'all';

    public const DIRECTION_INCOMING = 'incoming';

    public const DIRECTION_OUTGOING = 'outgoing';

    public string $transactionSearch = '';

    /**
     * 'all' | 'incoming' (positive amounts: customer payments) | 'outgoing' (negative amounts: payouts, refunds).
     */
    public string $transactionDirection = self::DIRECTION_ALL;

    /**
     * Exact amount to look for (e.g. "3939"), typed with or without spaces; blank = any amount. The sign is ignored,
     * so 20000 also finds a -20000 payout. Wave lists a received payment net of its fee (paid 3939 -> amount 3900,
     * fee 39) while a payout is listed with its fee included, so a transaction matches both its listed amount and
     * the gross amount (listed amount + fee for a payment, listed amount - fee for a payout).
     */
    public string $transactionAmount = '';

    public bool $showDepartDialog = false;

    public ?int $inspectedDepartId = null;

    /**
     * Live Wave merchant balance, or null when the Wave API is unreachable.
     */
    #[Computed]
    public function waveBalance(): ?int
    {
        try {
            return app(WaveService::class)->getBalance();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Latest Wave transactions shaped for the table, or null when the Wave API is unreachable.
     *
     * @return array<int, array{
     *     transactionId: string,
     *     occurredAt: string,
     *     customerName: string,
     *     customerPhoneNumber: string,
     *     searchablePhoneNumber: string,
     *     amount: int|float|null,
     *     grossAmount: int|float|null,
     *     fee: int|float|null,
     *     clientReferenceType: string|null,
     *     groupId: string|null,
     *     departId: int|null,
     *     rawClientReference: string
     * }>|null
     */
    #[Computed]
    public function waveTransactions(): ?array
    {
        try {
            $latestTransactions = app(WaveService::class)->getLatestTransactions();
        } catch (\Throwable) {
            return null;
        }

        return collect($latestTransactions)
            ->filter(fn ($transaction): bool => is_array($transaction))
            ->map(fn (array $transaction): array => $this->mapTransactionRow($transaction))
            ->values()
            ->all();
    }

    /**
     * Transactions narrowed by the direction filter (incoming / outgoing), the exact amount and the search box: matches the Wave transaction id, the group id, the départ id, the
     * customer name or the phone number (digits only, so "77 123 45 67" finds "+221771234567").
     *
     * @return array<int, array<string, mixed>>|null
     */
    #[Computed]
    public function filteredWaveTransactions(): ?array
    {
        $waveTransactions = $this->waveTransactions;
        $searchTerm = $this->normalizeForSearch($this->transactionSearch);

        if ($waveTransactions === null) {
            return null;
        }

        $waveTransactions = array_values(array_filter(
            $waveTransactions,
            fn (array $transactionRow): bool => match ($this->transactionDirection) {
                self::DIRECTION_INCOMING => ($transactionRow['amount'] ?? 0) > 0,
                self::DIRECTION_OUTGOING => ($transactionRow['amount'] ?? 0) < 0,
                default => true,
            }
        ));

        $wantedAmount = preg_replace('/\D+/', '', $this->transactionAmount);

        if ($wantedAmount !== '') {
            $waveTransactions = array_values(array_filter(
                $waveTransactions,
                fn (array $transactionRow): bool => $transactionRow['amount'] !== null
                    && in_array((int) $wantedAmount, [
                        (int) round(abs($transactionRow['amount'])),
                        (int) round($transactionRow['grossAmount']),
                    ], true)
            ));
        }

        if ($searchTerm === '') {
            return $waveTransactions;
        }

        $searchDigits = preg_replace('/\D+/', '', $searchTerm);

        return array_values(array_filter(
            $waveTransactions,
            function (array $transactionRow) use ($searchTerm, $searchDigits): bool {
                $matchesText = collect([
                    $transactionRow['transactionId'],
                    $transactionRow['customerName'],
                    $transactionRow['groupId'],
                    $transactionRow['departId'],
                ])->contains(fn ($value): bool => $value !== null && str_contains($this->normalizeForSearch((string) $value), $searchTerm));

                $matchesPhoneNumber = $searchDigits !== ''
                    && str_contains(preg_replace('/\D+/', '', $transactionRow['customerPhoneNumber']), $searchDigits);

                return $matchesText || $matchesPhoneNumber;
            }
        ));
    }

    /**
     * Lower-cases and strips accents so "fatou" finds "Fatoù" / "FATOU" ("contains" matching, not equality).
     */
    private function normalizeForSearch(string $text): string
    {
        return mb_strtolower(Str::ascii(trim($text)));
    }

    public function openDepartDialog(int $departId): void
    {
        $this->inspectedDepartId = $departId;
        $this->showDepartDialog = true;
    }

    public function closeDepartDialog(): void
    {
        $this->showDepartDialog = false;
        $this->inspectedDepartId = null;
    }

    /**
     * What the départ dialog shows, or null when the départ no longer exists.
     *
     * @return array{
     *     id: int,
     *     name: string,
     *     trajetName: string,
     *     dateLabel: string,
     *     statusLabels: array<int, string>,
     *     bookingsCount: int,
     *     paidBookingsCount: int,
     *     buses: array<int, array{name: string, ticketPrice: int|float|null, seatsLeft: int, bookingsCount: int, isClosed: bool}>
     * }|null
     */
    #[Computed]
    public function inspectedDepart(): ?array
    {
        if ($this->inspectedDepartId === null) {
            return null;
        }

        $depart = Depart::query()
            ->withoutGlobalScope('notCanceled')
            ->with(['trajet', 'buses.vehicule'])
            ->find($this->inspectedDepartId);

        if ($depart === null) {
            return null;
        }

        $statusLabels = array_values(array_filter([
            $depart->canceled ? 'Annulé' : null,
            $depart->closed ? 'Clôturé' : null,
            $depart->isPassed() ? 'Déjà parti' : 'À venir',
        ]));

        return [
            'id' => $depart->id,
            'name' => (string) $depart->name,
            'trajetName' => (string) ($depart->trajet?->public_name ?? $depart->trajet?->name ?? '—'),
            'dateLabel' => ucfirst($depart->date->locale('fr')->translatedFormat('l j F Y \à H\hi')),
            'statusLabels' => $statusLabels,
            'bookingsCount' => Booking::query()->where('depart_id', $depart->id)->count(),
            'paidBookingsCount' => Booking::query()->where('depart_id', $depart->id)->whereNotNull('ticket_id')->count(),
            'buses' => $depart->buses
                ->map(fn (Bus $bus): array => [
                    'name' => (string) ($bus->vehicule?->name ?? $bus->name ?? 'Bus'),
                    'ticketPrice' => $bus->ticket_price,
                    'seatsLeft' => $bus->seatsLeft(),
                    'bookingsCount' => $bus->numberOfBookings(),
                    'isClosed' => (bool) $bus->closed,
                ])
                ->values()
                ->all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $transaction
     * @return array<string, mixed>
     */
    private function mapTransactionRow(array $transaction): array
    {
        $rawClientReference = data_get($transaction, 'client_reference');
        $clientReference = is_string($rawClientReference)
            ? json_decode($rawClientReference, true)
            : $rawClientReference;
        $clientReference = is_array($clientReference) ? $clientReference : [];

        $customerPhoneNumber = (string) (data_get($transaction, 'mobile')
            ?? data_get($transaction, 'sender_mobile')
            ?? data_get($transaction, 'counterparty_mobile')
            ?? '');

        $amount = $this->numericOrNull(data_get($transaction, 'amount'));
        $fee = $this->numericOrNull(data_get($transaction, 'fee'));

        $groupId = data_get($clientReference, 'group_id');
        $departId = data_get($clientReference, 'depart_id');

        return [
            'transactionId' => (string) (data_get($transaction, 'transaction_id') ?? data_get($transaction, 'id') ?? '—'),
            'occurredAt' => (string) (data_get($transaction, 'timestamp') ?? data_get($transaction, 'created_at') ?? data_get($transaction, 'date') ?? ''),
            'customerName' => (string) (data_get($transaction, 'name') ?? ''),
            'customerPhoneNumber' => $customerPhoneNumber,
            'searchablePhoneNumber' => $this->toLocalPhoneNumber($customerPhoneNumber),
            'amount' => $amount,
            'grossAmount' => $amount === null ? null : abs($amount) + ($amount <=> 0) * ($fee ?? 0),
            'fee' => $fee,
            'clientReferenceType' => is_string(data_get($clientReference, 'type')) ? data_get($clientReference, 'type') : null,
            'groupId' => is_scalar($groupId) && $groupId !== '' ? (string) $groupId : null,
            'departId' => is_numeric($departId) ? (int) $departId : null,
            'rawClientReference' => is_string($rawClientReference) ? $rawClientReference : (string) json_encode($rawClientReference),
        ];
    }

    /**
     * "+221 77 123 45 67" / "221771234567" -> "771234567", the format the header search understands.
     */
    private function toLocalPhoneNumber(string $phoneNumber): string
    {
        $digitsOnly = preg_replace('/\D+/', '', $phoneNumber);

        if (strlen($digitsOnly) > 9) {
            return substr($digitsOnly, -9);
        }

        return $digitsOnly;
    }

    private function numericOrNull(mixed $value): int|float|null
    {
        return is_numeric($value) ? $value + 0 : null;
    }

    public function render(): View
    {
        return view('livewire.back-office.wave-payments-page')->title('Paiements Wave — Back Office');
    }
}
