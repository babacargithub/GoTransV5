<?php

namespace App\Services;

use App\Enums\OrangeMoneyRefundStatus;
use App\Exceptions\OrangeMoneyRefundRefusedException;
use App\Http\Controllers\OrangeMoneyController;
use App\Models\Booking;
use App\Models\OrangeMoneyRefund;
use Closure;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Refunds one booking paid by Orange Money by sending its ticket price back to the payer with a cash-in.
 *
 * Money leaves the company here, so every doubt refuses the refund. Orange's own records are the source
 * of truth: the original payment must be confirmed there, and the cash-ins already made are read there,
 * so that a refund which was sent but not saved in our database is never sent a second time.
 */
class OrangeMoneyRefundService
{
    private const API_BASE_URL = 'https://api.orange-sonatel.com/api/eWallet/v1';

    private const TRANSACTIONS_PER_PAGE = 500;

    private const MAXIMUM_TRANSACTION_PAGES = 20;

    private const REFERENCE_PREFIX = 'refund-booking-';

    private const STATUSES_WITHOUT_MONEY_MOVEMENT = ['FAILED', 'REJECTED'];

    private const LOCK_NAME = 'orange-money-refund';

    private const LOCK_SECONDS = 600;

    private ?Lock $lock = null;

    /**
     * Returns the refund with its outcome. The booking must only be cancelled when the status is Succeeded.
     *
     * @throws OrangeMoneyRefundRefusedException when nothing was sent.
     */
    public function refund(Booking $booking, ?int $requestedByUserId): OrangeMoneyRefund
    {
        if (config('app.om_refunds_enabled') !== true) {
            throw new OrangeMoneyRefundRefusedException("Les remboursements Orange Money sont désactivés. Aucun argent n'a été envoyé.");
        }

        // One refund at a time for the whole company: two bookings of one group share the original payment.
        $this->lock = Cache::lock(self::LOCK_NAME, self::LOCK_SECONDS);
        if (! $this->lock->get()) {
            throw new OrangeMoneyRefundRefusedException('Un autre remboursement Orange Money est en cours. Réessayez dans quelques instants.');
        }

        try {
            return $this->refundWhileLocked($booking, $requestedByUserId);
        } catch (ConnectionException|RequestException $exception) {
            Log::error("Orange Money refund of booking {$booking->id} could not be checked: {$exception->getMessage()}");

            throw new OrangeMoneyRefundRefusedException("Impossible de vérifier auprès d'Orange Money. Aucun argent n'a été envoyé.");
        } finally {
            $this->lock->release();
        }
    }

    private function refundWhileLocked(Booking $booking, ?int $requestedByUserId): OrangeMoneyRefund
    {
        $booking = Booking::find($booking->id);
        $ticket = $booking?->ticket;
        if ($ticket === null || $ticket->payment_method !== 'om' || (int) $ticket->price <= 0) {
            throw new OrangeMoneyRefundRefusedException("Cette réservation n'a pas de ticket Orange Money à rembourser.");
        }
        $ticketPrice = (int) $ticket->price;

        $existingRefund = OrangeMoneyRefund::where('booking_id', $booking->id)->first();
        if ($existingRefund !== null && $existingRefund->ticket_id !== $ticket->id) {
            throw new OrangeMoneyRefundRefusedException('Un remboursement existe déjà pour cette réservation avec un autre ticket. Vérifiez manuellement.');
        }
        if ($existingRefund?->status === OrangeMoneyRefundStatus::Succeeded) {
            return $existingRefund;
        }

        $reference = self::REFERENCE_PREFIX.$booking->id.'-ticket-'.$ticket->id;
        // A booking is only ever refunded once, so any cash-in naming it ends the search.
        $isCashInOfThisBooking = fn (array $cashIn): bool => str_starts_with((string) ($cashIn['reference'] ?? ''), self::REFERENCE_PREFIX.$booking->id.'-')
            || (string) data_get($cashIn, 'metadata.refund_booking_id') === (string) $booking->id;

        // Neither the payment nor a refund of a booking can be older than the booking itself.
        $historyStart = $booking->created_at->copy()->subDay();
        $cashIns = $this->fetchCashIns($historyStart, $isCashInOfThisBooking);

        $cashInOfThisBooking = $cashIns->first($isCashInOfThisBooking);
        if ($cashInOfThisBooking !== null) {
            return $this->recordCashInFoundAtOrange($cashInOfThisBooking, $booking, $ticketPrice, $reference, $requestedByUserId);
        }

        if ($existingRefund !== null && $existingRefund->status !== OrangeMoneyRefundStatus::Failed) {
            $existingRefund->update(['status' => OrangeMoneyRefundStatus::ToCheck]);

            throw new OrangeMoneyRefundRefusedException('Un remboursement de cette réservation est à vérifier dans Orange Money. Il ne sera pas renvoyé automatiquement.');
        }

        // A cancelled départ is hidden by a global scope, so it is null here and stays refundable.
        if ($booking->depart?->isPassed()) {
            throw new OrangeMoneyRefundRefusedException('Le départ est passé : ce remboursement doit être fait manuellement.');
        }

        $originalPayment = $this->findConfirmedOriginalPayment($booking, $historyStart);
        $payerPhoneNumber = $this->nationalPhoneNumber((string) data_get($originalPayment, 'customer.id'));
        if (preg_match('/^7[0-9]{8}$/', $payerPhoneNumber) !== 1) {
            throw new OrangeMoneyRefundRefusedException('Le numéro du payeur est introuvable sur le paiement Orange Money.');
        }

        $this->assertAmountIsStillRefundable($booking, $originalPayment, $cashIns, $payerPhoneNumber, $ticketPrice);

        // Fetched before recording the refund: if Orange refuses to authenticate, nothing is left "pending".
        $headers = app(OrangeMoneyController::class)->omHeaders();

        // The checks above can be slow: never send if the lock expired meanwhile.
        if (! $this->lock->isOwnedByCurrentProcess()) {
            throw new OrangeMoneyRefundRefusedException("Les vérifications ont pris trop de temps. Aucun argent n'a été envoyé.");
        }

        $refund = $this->claimRefund($existingRefund, [
            'booking_id' => $booking->id,
            'ticket_id' => $ticket->id,
            'original_transaction_id' => $originalPayment['transactionId'],
            'recipient_phone_number' => $payerPhoneNumber,
            'amount' => $ticketPrice,
            'reference' => $reference,
            'status' => OrangeMoneyRefundStatus::Pending,
            'cash_in_transaction_id' => null,
            'failure_reason' => null,
            'requested_by_user_id' => $requestedByUserId,
        ]);

        return $this->sendCashIn($refund, $headers);
    }

    /**
     * Reserves the right to send, in the database itself: only one request can create the row, or move a
     * failed one back to pending, even if the cache lock does not hold.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function claimRefund(?OrangeMoneyRefund $existingRefund, array $attributes): OrangeMoneyRefund
    {
        $alreadyClaimed = new OrangeMoneyRefundRefusedException("Ce remboursement est déjà en cours. Rien n'a été renvoyé.");

        if ($existingRefund === null) {
            try {
                return OrangeMoneyRefund::create($attributes);
            } catch (UniqueConstraintViolationException) {
                throw $alreadyClaimed;
            }
        }

        $claimedRows = OrangeMoneyRefund::whereKey($existingRefund->id)
            ->where('status', OrangeMoneyRefundStatus::Failed)
            ->update([...$attributes, 'status' => OrangeMoneyRefundStatus::Pending->value, 'updated_at' => now()]);
        if ($claimedRows !== 1) {
            throw $alreadyClaimed;
        }

        return $existingRefund->refresh();
    }

    /**
     * Sends the money exactly once: no retry, whatever happens.
     *
     * @param  array<string, string>  $headers
     */
    private function sendCashIn(OrangeMoneyRefund $refund, array $headers): OrangeMoneyRefund
    {
        try {
            $response = Http::asJson()->withHeaders($headers)->timeout(60)->post(self::API_BASE_URL.'/cashins', [
                'partner' => [
                    'idType' => 'MSISDN',
                    'id' => config('app.om_merchant_msisdn'),
                    'encryptedPinCode' => config('app.om_merchant_encrypted_pin'),
                ],
                'customer' => ['idType' => 'MSISDN', 'id' => $refund->recipient_phone_number],
                'amount' => ['value' => $refund->amount, 'unit' => 'XOF'],
                'reference' => $refund->reference,
                'metadata' => [
                    'type' => 'ticket_refund',
                    'refund_booking_id' => (string) $refund->booking_id,
                    'refund_ticket_id' => (string) $refund->ticket_id,
                    'refund_original_transaction_id' => $refund->original_transaction_id,
                ],
                'receiveNotification' => true,
            ]);
        } catch (Throwable $exception) {
            return $this->closeRefund($refund, OrangeMoneyRefundStatus::ToCheck, $exception->getMessage());
        }

        return $this->closeRefundFromResponse($refund, $response);
    }

    private function closeRefundFromResponse(OrangeMoneyRefund $refund, Response $response): OrangeMoneyRefund
    {
        $cashInStatus = $response->json('status');

        if ($response->successful() && $cashInStatus === 'SUCCESS' && filled($response->json('transactionId'))) {
            return $this->closeRefund($refund, OrangeMoneyRefundStatus::Succeeded, cashInTransactionId: $response->json('transactionId'));
        }

        $wasClearlyRejected = ($response->successful() && in_array($cashInStatus, self::STATUSES_WITHOUT_MONEY_MOVEMENT, true))
            || ($response->clientError() && ! in_array($response->status(), [408, 409, 429], true));

        return $this->closeRefund(
            $refund,
            $wasClearlyRejected ? OrangeMoneyRefundStatus::Failed : OrangeMoneyRefundStatus::ToCheck,
            'HTTP '.$response->status().' '.Str::limit($response->body(), 500),
        );
    }

    private function closeRefund(OrangeMoneyRefund $refund, OrangeMoneyRefundStatus $status, ?string $failureReason = null, ?string $cashInTransactionId = null): OrangeMoneyRefund
    {
        $refund->update([
            'status' => $status,
            'failure_reason' => $failureReason,
            'cash_in_transaction_id' => $cashInTransactionId,
        ]);
        Log::alert("Orange Money refund of booking {$refund->booking_id}: {$status->value}, {$refund->amount} XOF, cash-in {$cashInTransactionId} {$failureReason}");

        return $refund;
    }

    /**
     * Orange already holds a cash-in for this ticket (for example saving it failed): record it, send nothing.
     *
     * @param  array<string, mixed>  $cashIn
     */
    private function recordCashInFoundAtOrange(array $cashIn, Booking $booking, int $ticketPrice, string $reference, ?int $requestedByUserId): OrangeMoneyRefund
    {
        // Only a successful cash-in of this very ticket and price allows the booking to be cancelled.
        $isConfirmed = $cashIn['status'] === 'SUCCESS'
            && (int) round(data_get($cashIn, 'amount.value')) === $ticketPrice
            && ($cashIn['reference'] === $reference || (string) data_get($cashIn, 'metadata.refund_ticket_id') === (string) $booking->ticket_id);

        $refund = OrangeMoneyRefund::updateOrCreate(['booking_id' => $booking->id], [
            'ticket_id' => $booking->ticket_id,
            'original_transaction_id' => data_get($cashIn, 'metadata.refund_original_transaction_id')
                ?? OrangeMoneyRefund::where('booking_id', $booking->id)->value('original_transaction_id'),
            'recipient_phone_number' => (string) data_get($cashIn, 'customer.id'),
            'amount' => (int) round(data_get($cashIn, 'amount.value')),
            'reference' => $reference,
            'status' => $isConfirmed ? OrangeMoneyRefundStatus::Succeeded : OrangeMoneyRefundStatus::ToCheck,
            'cash_in_transaction_id' => $cashIn['transactionId'],
            'requested_by_user_id' => $requestedByUserId,
        ]);

        if (! $isConfirmed) {
            throw new OrangeMoneyRefundRefusedException("Un envoi existe déjà chez Orange Money pour cette réservation ({$cashIn['transactionId']}) et doit être vérifié. Rien n'a été renvoyé.");
        }

        return $refund;
    }

    /**
     * The payment must exist at Orange for this booking, with the money received, and be the only one.
     * Our own database is not trusted for this: the payment callback is not authenticated.
     *
     * @return array<string, mixed>
     */
    private function findConfirmedOriginalPayment(Booking $booking, Carbon $historyStart): array
    {
        $paymentsOfThisBooking = $this->fetchTransactions('MERCHANT_PAYMENT', $historyStart)
            ->filter(fn (array $payment): bool => (string) data_get($payment, 'metadata.booking_id') === (string) $booking->id
                || ($booking->group_id !== null && (string) data_get($payment, 'metadata.group_id') === (string) $booking->group_id))
            ->unique('transactionId');

        $headers = $paymentsOfThisBooking->isEmpty() ? [] : app(OrangeMoneyController::class)->omHeaders();

        // The transaction list says "ACCEPTED" even for received money; the status endpoint is authoritative.
        $confirmedPayments = $paymentsOfThisBooking->filter(fn (array $payment): bool => Http::withHeaders($headers)
            ->timeout(60)
            ->get(self::API_BASE_URL.'/transactions/'.$payment['transactionId'].'/status')
            ->throw()
            ->json('status') === 'SUCCESS');

        if ($confirmedPayments->count() !== 1) {
            throw new OrangeMoneyRefundRefusedException($confirmedPayments->isEmpty()
                ? "Aucun paiement Orange Money reçu n'a été trouvé pour cette réservation."
                : 'Plusieurs paiements Orange Money existent pour cette réservation. Le remboursement doit être fait manuellement.');
        }

        return $confirmedPayments->first();
    }

    /**
     * @param  array<string, mixed>  $originalPayment
     * @param  Collection<int, array<string, mixed>>  $cashIns
     */
    private function assertAmountIsStillRefundable(Booking $booking, array $originalPayment, Collection $cashIns, string $payerPhoneNumber, int $ticketPrice): void
    {
        $paidAt = Carbon::parse($originalPayment['createdAt']);
        $cashInsToPayerSincePayment = $cashIns->filter(fn (array $cashIn): bool => $this->nationalPhoneNumber((string) data_get($cashIn, 'customer.id')) === $payerPhoneNumber
            && Carbon::parse($cashIn['createdAt'])->greaterThanOrEqualTo($paidAt));

        [$refundCashIns, $unidentifiedCashIns] = $cashInsToPayerSincePayment->partition(fn (array $cashIn): bool => str_starts_with($cashIn['reference'], self::REFERENCE_PREFIX)
            || data_get($cashIn, 'metadata.type') === 'ticket_refund');

        if ($unidentifiedCashIns->isNotEmpty()) {
            throw new OrangeMoneyRefundRefusedException("Un envoi d'argent vers {$payerPhoneNumber} existe depuis ce paiement ({$unidentifiedCashIns->pluck('transactionId')->implode(', ')}). Il est peut-être déjà un remboursement : vérifiez manuellement.");
        }

        // What Orange shows and what we recorded, counted once per ticket.
        $refundedAmountsByReference = $refundCashIns
            ->filter(fn (array $cashIn): bool => in_array(data_get($cashIn, 'metadata.refund_original_transaction_id'), [null, $originalPayment['transactionId']], true))
            ->mapWithKeys(fn (array $cashIn): array => [$cashIn['reference'] => (int) round(data_get($cashIn, 'amount.value'))])
            ->union(OrangeMoneyRefund::where('original_transaction_id', $originalPayment['transactionId'])
                ->where('booking_id', '!=', $booking->id)
                ->where('status', '!=', OrangeMoneyRefundStatus::Failed)
                ->pluck('amount', 'reference'));

        if ($refundedAmountsByReference->sum() + $ticketPrice > (int) round(data_get($originalPayment, 'amount.value'))) {
            throw new OrangeMoneyRefundRefusedException('Le montant à rembourser dépasse ce qui reste du paiement initial.');
        }
    }

    /** The last nine digits, so that "+221 77..." and "77..." are recognised as the same number. */
    private function nationalPhoneNumber(string $phoneNumber): string
    {
        return substr(preg_replace('/\D+/', '', $phoneNumber), -9);
    }

    /**
     * The cash-ins since the given date that moved, or may have moved, money. Reading stops at the first
     * such cash-in of the booking, since nothing will be sent then. A failed one moved no money.
     *
     * @param  Closure(array<string, mixed>): bool  $isCashInOfThisBooking
     * @return Collection<int, array<string, mixed>>
     */
    private function fetchCashIns(Carbon $historyStart, Closure $isCashInOfThisBooking): Collection
    {
        $isRefundOfThisBooking = fn (array $cashIn): bool => ! in_array($cashIn['status'] ?? null, self::STATUSES_WITHOUT_MONEY_MOVEMENT, true)
            && $isCashInOfThisBooking($cashIn);

        return $this->fetchTransactions('CASHIN', $historyStart, $isRefundOfThisBooking)
            ->groupBy('transactionId')
            ->map(function (Collection $records): ?array {
                $successfulRecord = $records->firstWhere('status', 'SUCCESS');
                if ($successfulRecord === null && $records->whereIn('status', self::STATUSES_WITHOUT_MONEY_MOVEMENT)->isNotEmpty()) {
                    return null;
                }
                $record = $successfulRecord ?? $records->first();
                $record['reference'] = (string) ($record['reference'] ?? '');

                return $record;
            })
            ->filter()
            ->values();
    }

    /**
     * Reads Orange's transactions, newest first, until the history asked for is covered or a page
     * contains what is being looked for.
     *
     * @param  (Closure(array<string, mixed>): bool)|null  $stopWhenFound
     * @return Collection<int, array<string, mixed>>
     */
    private function fetchTransactions(string $type, Carbon $notOlderThan, ?Closure $stopWhenFound = null): Collection
    {
        $headers = app(OrangeMoneyController::class)->omHeaders();
        $transactions = collect();

        for ($page = 0; $page < self::MAXIMUM_TRANSACTION_PAGES; $page++) {
            $pageOfTransactions = Http::withHeaders($headers)
                ->timeout(60)
                ->get(self::API_BASE_URL.'/transactions', ['type' => $type, 'size' => self::TRANSACTIONS_PER_PAGE, 'page' => $page])
                ->throw()
                ->json();

            if (! is_array($pageOfTransactions) || ! array_is_list($pageOfTransactions)) {
                throw new OrangeMoneyRefundRefusedException("Réponse inattendue d'Orange Money. Aucun argent n'a été envoyé.");
            }
            $transactions->push(...$pageOfTransactions);

            // Only an empty page ends the history: a short one could mean Orange lowered the page size.
            if ($pageOfTransactions === []
                || Carbon::parse(last($pageOfTransactions)['createdAt'])->lessThan($notOlderThan)
                || ($stopWhenFound !== null && collect($pageOfTransactions)->contains($stopWhenFound))) {
                return $transactions;
            }
        }

        throw new OrangeMoneyRefundRefusedException("L'historique Orange Money est trop long pour être vérifié entièrement. Aucun argent n'a été envoyé.");
    }
}
