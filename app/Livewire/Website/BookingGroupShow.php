<?php

namespace App\Livewire\Website;

use App\Http\Controllers\MobileAppController;
use App\Http\Resources\PaymentResponseResource;
use App\Manager\TicketManager;
use App\Models\AppParams;
use App\Models\Booking;
use App\Models\CustomerDiscount;
use App\Services\CustomerDiscountService;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Component;

/**
 * Public booking page for a group of bookings created from the student booking form.
 *
 * Addressed by the group's shared UUID (see the add_uuid_to_bookings migration) so the numeric
 * group_id is never exposed. Mirrors the mobile app's ShowMultipleBooking screen: unpaid groups
 * get "Payer" buttons (reusing MobileAppController@generatePaymentUrlForMultipleBooking), paid
 * groups get a "Télécharger mon ticket" link to the existing public ticket page.
 */
class BookingGroupShow extends Component
{
    public const PAYMENT_OUTCOME_SUCCESS = 'success';

    public const PAYMENT_OUTCOME_ERROR = 'error';

    public string $uuid;

    /**
     * Set when the customer lands here from the payment provider's redirect: one of the
     * PAYMENT_OUTCOME_* constants, null on the plain booking page.
     */
    public ?string $paymentOutcome = null;

    /** "wave" | "om" */
    public ?string $paymentMethod = null;

    public ?string $orangeMoneyNumber = null;

    public ?string $paymentError = null;

    public function mount(string $uuid, ?string $paymentOutcome = null): void
    {
        $this->uuid = $uuid;
        $this->paymentOutcome = $paymentOutcome;

        abort_if($this->bookings->isEmpty(), 404);
    }

    /**
     * @return Collection<int, Booking>
     */
    #[Computed]
    public function bookings(): Collection
    {
        return Booking::query()
            ->where('uuid', $this->uuid)
            ->with([
                'customer',
                'depart.heuresDeparts',
                'amicale',
                'bus.heuresDeparts',
                'point_dep',
                'destination',
                'seat.seat',
                'ticket',
            ])
            ->orderBy('id')
            ->get();
    }

    /**
     * The départ's name as the customer saw it when booking: the amicale's own name for it if the booking was made on an amicale's site.
     */
    #[Computed]
    public function departDisplayName(): string
    {
        $firstBooking = $this->bookings->first();
        $depart = $firstBooking?->depart;

        if ($depart === null) {
            return '';
        }

        return $firstBooking->amicale?->displayedDepartName($depart) ?? (string) $depart->name;
    }

    /**
     * What the group pays, with the customers' discounts and the reason of each: the amounts to be deducted while
     * unpaid, the ones really deducted once paid. Shown only here, on the page addressed by the group's private
     * UUID, so a discount's reason is never revealed to someone who merely typed a phone number.
     *
     * @return array{lines: list<array{customer_name: string, price_before_discounts: int, discounts: list<array{reason: string, amount: int}>, price_to_pay: int}>, total_to_pay: int, has_discount: bool}
     */
    #[Computed]
    public function paymentSummary(): array
    {
        $ticketManager = app(TicketManager::class);
        $discountService = app(CustomerDiscountService::class);

        $lines = $this->bookings->map(function (Booking $booking) use ($ticketManager, $discountService): array {
            if ($booking->hasTicket()) {
                $discounts = CustomerDiscount::query()->where('used_on_booking_id', $booking->id)->orderBy('id')->get()
                    ->map(fn (CustomerDiscount $discount): array => ['reason' => $discount->reason, 'amount' => (int) $discount->applied_amount])
                    ->all();
                $pricePaid = (int) $booking->ticket->price;

                return [
                    'customer_name' => $booking->customer->full_name,
                    'price_before_discounts' => $pricePaid + array_sum(array_column($discounts, 'amount')),
                    'discounts' => $discounts,
                    'price_to_pay' => $pricePaid,
                ];
            }

            $priceBeforeDiscounts = $ticketManager->calculateTicketPriceForBooking($booking, withCustomerDiscounts: false);
            $discounts = collect($discountService->deductionPlanFor($booking->customer, $priceBeforeDiscounts))
                ->map(fn (array $plannedDeduction): array => ['reason' => $plannedDeduction['discount']->reason, 'amount' => $plannedDeduction['applied_amount']])
                ->all();

            return [
                'customer_name' => $booking->customer->full_name,
                'price_before_discounts' => $priceBeforeDiscounts,
                'discounts' => $discounts,
                'price_to_pay' => $priceBeforeDiscounts - array_sum(array_column($discounts, 'amount')),
            ];
        })->all();

        return [
            'lines' => $lines,
            'total_to_pay' => array_sum(array_column($lines, 'price_to_pay')),
            'has_discount' => collect($lines)->contains(fn (array $line): bool => $line['discounts'] !== []),
        ];
    }

    #[Computed]
    public function groupIsPaid(): bool
    {
        return $this->bookings->isNotEmpty()
            && $this->bookings->every(fn (Booking $booking): bool => $booking->hasTicket());
    }

    #[Computed]
    public function departHasPassed(): bool
    {
        return (bool) $this->bookings->first()?->depart?->isPassed();
    }

    #[Computed]
    public function groupId(): ?int
    {
        return $this->bookings->first()?->group_id;
    }

    #[Computed]
    public function nonRefundableReminder(): string
    {
        return data_get(AppParams::first()?->data, 'warning_message_before_booking')
            ?? "N.B. Le ticket n'est pas remboursable !";
    }

    /**
     * The pickup time for a booking (its bus schedule, else the départ schedule). Guarded because
     * legacy data can be missing a HeureDepart for the chosen point de départ.
     */
    public function pickupTimeFor(Booking $booking): ?string
    {
        try {
            $schedule = $booking->bus?->heuresDeparts->firstWhere('point_dep_id', $booking->point_dep_id)
                ?? $booking->depart?->heuresDeparts->firstWhere('point_dep_id', $booking->point_dep_id)
                ?? $booking->depart?->heuresDeparts->sortBy('heureDepart')->first();

            return $schedule?->heureDepart?->format('H\hi');
        } catch (\Throwable) {
            return null;
        }
    }

    public function agentNumberFor(Booking $booking): ?string
    {
        return $booking->bus?->resolveAgentContactNumber(AppParams::first()?->getBusAgentDefaultNumber());
    }

    public function payWithWave(): void
    {
        $this->initiateGroupPayment('wave');
    }

    public function payWithOrangeMoney(): void
    {
        $this->initiateGroupPayment('om');
    }

    private function initiateGroupPayment(string $paymentMethod): void
    {
        $this->paymentError = null;
        $this->paymentMethod = $paymentMethod;

        if ($this->groupIsPaid) {
            $this->paymentError = 'Cette réservation est déjà payée.';

            return;
        }

        if ($this->departHasPassed) {
            $this->paymentError = 'Le départ de cette réservation est déjà passé.';

            return;
        }

        if ($paymentMethod === 'om' && ! preg_match('/^(77|78|76|70|75|71)[0-9]{7}$/', trim((string) $this->orangeMoneyNumber))) {
            $this->addError('orangeMoneyNumber', 'Veuillez entrer le numéro Orange Money qui va payer.');

            return;
        }

        request()->merge([
            'group_id' => $this->groupId,
            'payment_method' => $paymentMethod,
            'om_number' => $paymentMethod === 'om' ? trim((string) $this->orangeMoneyNumber) : null,
        ]);

        try {
            $paymentResponse = app(MobileAppController::class)->generatePaymentUrlForMultipleBooking(request());
        } catch (ValidationException $exception) {
            $this->paymentError = $exception->validator->errors()->first()
                ?: "Le paiement n'a pas pu être initié.";

            return;
        } catch (\Throwable $exception) {
            report($exception);
            $this->paymentError = "Le paiement n'a pas pu être initié. Veuillez réessayer dans un instant.";

            return;
        }

        $responseData = $paymentResponse instanceof PaymentResponseResource
            ? $paymentResponse->data
            : (array) (method_exists($paymentResponse, 'getData') ? $paymentResponse->getData(true) : []);

        if ($paymentResponse instanceof PaymentResponseResource && ! $paymentResponse->isOK()) {
            $this->paymentError = data_get($responseData, 'message')
                ?? "Le paiement n'a pas pu être initié. Veuillez réessayer dans un instant.";

            return;
        }

        if ($paymentMethod === 'wave') {
            $waveLaunchUrl = data_get($responseData, 'paymentResponse.wave_launch_url');

            if (filled($waveLaunchUrl)) {
                $this->redirect($waveLaunchUrl);

                return;
            }

            $this->paymentError = "Le paiement Wave n'a pas pu être initié. Veuillez réessayer dans un instant.";

            return;
        }

        session()->flash('status', "Le paiement Orange Money a été initié. Validez l'opération sur votre téléphone en tapant #144# puis votre code secret.");
        unset($this->bookings);
    }

    public function render(): View
    {
        return view('livewire.website.booking-group-show')
            ->layout('components.layouts.website', [
                'title' => 'Ma réservation | Globe One Transport',
                'description' => 'Suivez votre réservation de bus Globe One Transport.',
                'robots' => 'noindex, nofollow',
            ]);
    }
}
