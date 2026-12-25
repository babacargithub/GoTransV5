<?php

namespace App\Livewire\Website;

use App\Http\Controllers\BookingController;
use App\Http\Controllers\MobileAppController;
use App\Http\Requests\MobileMultipleBookingRequest;
use App\Http\Resources\MobileTrajetDepartsResource;
use App\Http\Resources\PaymentResponseResource;
use App\Manager\BookingManager;
use App\Manager\TicketManager;
use App\Models\Amicale;
use App\Models\AppParams;
use App\Models\Booking;
use App\Models\Bus;
use App\Models\Customer;
use App\Models\Depart;
use App\Services\AmicaleService;
use App\Services\CustomerDiscountService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Component;

/**
 * Public-website "réservation étudiant" form.
 *
 * Students are the default customer segment of the public site; other segments (GP, staff…)
 * follow different business rules and get their own forms — hence the explicit name.
 *
 * The form itself is 100% front-end: it collects the passengers, then hands the exact same
 * payload the mobile app sends to the untouched MobileAppController@saveMultipleBookings
 * (via the MobileMultipleBookingRequest it type-hints), so every booking rule — customer
 * creation, bus assignment, "déjà réservé" checks, waiting list, payment initiation — is the
 * battle-tested backend logic, not a re-implementation.
 */
class StudentBooking extends Component
{
    public const MAX_PASSENGERS = 10;

    /** Mirrors the mobile app's client-side phone check (utils/phone_number_validator.js). */
    private const SENEGAL_MOBILE_REGEX = '/^(77|78|76|70|75|71)[0-9]{7}$/';

    public Depart $depart;

    public ?int $busId = null;

    public ?int $passengersCount = null;

    /** Code of the ambassador who shared the site link (`?ref=`), lower-case; resolved server-side when booking. */
    public ?string $ambassadorCode = null;

    /**
     * One row per passenger.
     *
     * @var array<int, array{full_name: string, phone_number: string, point_dep_id: int|string|null}>
     */
    public array $passengers = [];

    /** "wave" | "om" */
    public ?string $paymentMethod = null;

    /** Orange Money paying number — only required when $paymentMethod === "om". */
    public ?string $orangeMoneyNumber = null;

    public bool $showSummary = false;

    public bool $showNonRefundableWarning = false;

    public ?string $formError = null;

    /**
     * The "vous avez déjà une réservation non payée" dialog: shown instead of a hard rejection
     * when the conflicting booking has no ticket yet, so the customer can pay it or replace it.
     */
    public bool $showUnpaidConflictModal = false;

    public ?string $unpaidConflictGroupId = null;

    public ?string $unpaidConflictUuid = null;

    public ?string $unpaidConflictDepartName = null;

    public ?string $unpaidConflictCustomerName = null;

    /**
     * Set right before re-submitting after "Remplacer par une nouvelle" — tells the backend
     * validation to let this specific unpaid group through instead of rejecting it again.
     * Intentionally not `public`: it only needs to survive the synchronous
     * replaceWithNewBooking() -> confirmBooking() call, never a Livewire round-trip.
     */
    private ?string $replacingBookingGroupId = null;

    public function mount(Depart $depart): void
    {
        // An amicale's site only books the trajets that apply to it.
        $amicaleOfCurrentSite = $this->amicaleOfCurrentSite();
        abort_if($amicaleOfCurrentSite?->servesDepart($depart) === false, 404);
        // A départ reserved for amicale members is never bookable from the main site.
        abort_if($amicaleOfCurrentSite === null && $depart->isAmicaleOnly(), 404);

        $this->depart = $depart;
        $this->busId = request()->integer('bus_id') ?: null;
        $this->ambassadorCode = $this->normalizedAmbassadorCode(request()->query('ref'));
    }

    /**
     * Livewire sync of the code remembered by the browser (see resources/js/app.js) when the visitor
     * landed on another page first. Anything that does not look like a code is dropped.
     */
    public function updatedAmbassadorCode(mixed $value): void
    {
        $this->ambassadorCode = $this->normalizedAmbassadorCode($value);
    }

    private function normalizedAmbassadorCode(mixed $enteredCode): ?string
    {
        $normalizedCode = Str::lower(trim((string) $enteredCode));

        return preg_match('/^[a-z0-9_-]{1,50}$/', $normalizedCode) === 1 ? $normalizedCode : null;
    }

    /**
     * The name the amicale chose for this départ on its site, or null when it is not on an amicale's site or kept the départ's own name.
     */
    #[Computed]
    public function amicaleDepartName(): ?string
    {
        $amicale = $this->amicaleOfCurrentSite();

        if ($amicale === null) {
            return null;
        }

        $displayedName = $amicale->displayedDepartName($this->depart);

        return $displayedName === (string) $this->depart->name ? null : $displayedName;
    }

    /**
     * The trajet's départs / point-departs / destinations, straight from the resource the
     * mobile API and the caravane page already use.
     *
     * @return array<string, mixed>
     */
    #[Computed]
    public function trajetResource(): array
    {
        return (new MobileTrajetDepartsResource($this->depart->trajet))->resolve(request());
    }

    /**
     * Pickup points offered to the customer, each labelled with its time and bus stop ("Thies -- 8h00 devant la mairie"). They are the
     * ones the chosen bus serves ({@see Bus::pointDepartsWithSchedules()}); a bus without any (no itinerary
     * set up yet) falls back to every point départ of the trajet, by name only.
     *
     * @return array<int, array{id: int, name: string}>
     */
    #[Computed]
    public function pointDepartOptions(): array
    {
        $bus = $this->busId !== null
            ? $this->depart->buses->firstWhere('id', $this->busId)
            : $this->depart->getBusForBooking();

        $busPointDeparts = $bus?->pointDepartsWithSchedules(include_arret_bus: true) ?? collect();

        if ($busPointDeparts->isNotEmpty()) {
            return $busPointDeparts
                ->map(fn (string $label, int $pointDepartId): array => ['id' => $pointDepartId, 'name' => $label])
                ->values()
                ->all();
        }

        return collect($this->trajetResource['pointDeparts'] ?? [])
            ->map(fn ($pointDepart): array => [
                'id' => (int) $pointDepart['id'],
                'name' => (string) $pointDepart['name'],
            ])
            ->values()
            ->all();
    }

    #[Computed]
    public function guessedDestinationName(): ?string
    {
        return $this->defaultDestination()['name'] ?? null;
    }

    /**
     * Used when the customer has not chosen a destination: the farthest one along the trajet
     * (highest `position`). A later iteration must resolve it from each passenger's drop-off point.
     *
     * @return array{id: int, name: string, position: int}|null
     */
    private function defaultDestination(): ?array
    {
        return collect($this->trajetResource['destinations'] ?? [])
            ->sortByDesc('position')
            ->first();
    }

    /**
     * The bus the customer is booking: the one picked on the caravane page, else the bus the backend
     * would assign by default.
     */
    #[Computed]
    public function selectedBus(): ?Bus
    {
        if ($this->busId !== null) {
            $pickedBus = $this->depart->buses->firstWhere('id', $this->busId);

            if ($pickedBus !== null) {
                return $pickedBus;
            }
        }

        return $this->depart->getBusForBooking();
    }

    /**
     * Same label the caravane page shows for a bus (its vehicle type name).
     */
    #[Computed]
    public function selectedBusName(): string
    {
        return $this->selectedBus()?->vehicule?->name ?? 'Bus ordinaire';
    }

    #[Computed]
    public function ticketPrice(): float
    {
        // On an amicale's site the départ may carry a special price agreed with the amicale.
        $specialTicketPrice = $this->amicaleOfCurrentSite()?->specialTicketPriceFor($this->depart->id);
        if ($specialTicketPrice !== null) {
            return (float) $specialTicketPrice;
        }

        return (float) ($this->selectedBus()?->ticket_price ?? 0);
    }

    /**
     * The discounts saved for each passenger, found by phone number, with the reason of each: they are deducted
     * from that passenger's ticket at payment. Only complete, valid phone numbers are looked up.
     *
     * @return array<int, array{discounts: list<array{reason: string, amount: int}>, total: int}>
     */
    #[Computed]
    public function passengerDiscounts(): array
    {
        $ticketPrice = $this->ticketPriceWithPaymentFees();
        $discountService = app(CustomerDiscountService::class);
        $discountsByPassengerIndex = [];

        foreach ($this->passengers as $passengerIndex => $passenger) {
            $phoneNumber = trim((string) ($passenger['phone_number'] ?? ''));
            if ($ticketPrice <= 0 || ! preg_match(self::SENEGAL_MOBILE_REGEX, $phoneNumber)) {
                continue;
            }

            $discounts = collect($discountService->deductionPlanFor(Customer::where('phone_number', $phoneNumber)->first(), $ticketPrice))
                ->map(fn (array $plannedDeduction): array => ['reason' => $plannedDeduction['discount']->reason, 'amount' => $plannedDeduction['applied_amount']])
                ->all();

            if ($discounts !== []) {
                $discountsByPassengerIndex[$passengerIndex] = ['discounts' => $discounts, 'total' => array_sum(array_column($discounts, 'amount'))];
            }
        }

        return $discountsByPassengerIndex;
    }

    /**
     * The summary's totals, laid out the way the customer reads them: tickets, payment method fees, discounts
     * (with their reason), total to pay. A discount is deducted from the price including the fees, like at payment.
     *
     * @return array{tickets_total: int, fees_total: int, fees_percent: int, discount_lines: list<array{reason: string, amount: int}>, discounts_total: int, total_to_pay: int}
     */
    public function priceBreakdown(): array
    {
        $passengersCount = max(1, count($this->passengers));
        $ticketsTotal = (int) $this->ticketPrice() * $passengersCount;
        $feesTotal = ($this->ticketPriceWithPaymentFees() - (int) $this->ticketPrice()) * $passengersCount;
        $discountLines = collect($this->passengerDiscounts)->flatMap(fn (array $passengerDiscount): array => $passengerDiscount['discounts'])->values()->all();
        $discountsTotal = array_sum(array_column($discountLines, 'amount'));

        return [
            'tickets_total' => $ticketsTotal,
            'fees_total' => $feesTotal,
            'fees_percent' => (int) round($this->paymentFeesRate() * 100),
            'discount_lines' => $discountLines,
            'discounts_total' => $discountsTotal,
            'total_to_pay' => $ticketsTotal + $feesTotal - $discountsTotal,
        ];
    }

    public function totalToPayAfterDiscounts(): int
    {
        return $this->priceBreakdown()['total_to_pay'];
    }

    private function paymentFeesRate(): float
    {
        return match ($this->paymentMethod) {
            'wave' => TicketManager::WAVE_FEES,
            'om' => TicketManager::OM_FEES,
            default => 0.0,
        };
    }

    /**
     * One ticket's price with the fees of the chosen payment method, as computed at payment.
     */
    private function ticketPriceWithPaymentFees(): int
    {
        $ticketPrice = (int) $this->ticketPrice();

        return (int) ($ticketPrice + $ticketPrice * $this->paymentFeesRate());
    }

    #[Computed]
    public function bookingIsOpen(): bool
    {
        return ! $this->depart->isPassed() && ! $this->depart->closed;
    }

    /**
     * The non-refundable warning shown when the customer clicks "Valider" on the summary.
     * Text (with {ticketPrice} / {payment_method} placeholders) is stored in app_params.
     */
    #[Computed]
    public function nonRefundableWarning(): string
    {
        $template = data_get(AppParams::first()?->data, 'warning_message_before_booking')
            ?? "N.B. Le ticket n'est pas remboursable !";

        return strtr($template, [
            '{ticketPrice}' => number_format($this->totalToPayAfterDiscounts(), 0, ',', ' '),
            '{payment_method}' => $this->paymentMethodLabel(),
        ]);
    }

    public function updatedPassengersCount(mixed $value): void
    {
        $count = max(1, min(self::MAX_PASSENGERS, (int) $value));
        $previousRows = $this->passengers;

        $this->passengers = [];
        for ($index = 0; $index < $count; $index++) {
            $this->passengers[$index] = $previousRows[$index] ?? [
                'full_name' => '',
                'phone_number' => '',
                'point_dep_id' => null,
            ];
        }

        $this->resetBookingStepState();
        $this->resetErrorBag();
    }

    /**
     * Any edit to the form:
     *  - dismisses the summary / warning steps,
     *  - clears the (possibly stale) submission error for the edited field so a lingering
     *    message never misleads a customer who is already correcting their input,
     *  - re-runs the live validation for that field.
     */
    public function updated(string $name, mixed $value): void
    {
        $this->formError = null;
        $this->resetBookingStepState();
        $this->closeUnpaidConflictModal();

        if (! str_starts_with($name, 'passengers.')) {
            $this->resetErrorBag($name);

            return;
        }

        [, $rawIndex, $field] = array_pad(explode('.', $name), 3, null);
        $passengerIndex = (int) $rawIndex;

        $this->resetErrorBag($name);

        if ($field === 'phone_number') {
            $this->validatePassengerPhoneNumberLive($passengerIndex);
        } elseif ($field === 'full_name') {
            $this->validatePassengerFullNameLive($passengerIndex);
        }
    }

    /**
     * "Vérifier ma réservation" — validates every field, then opens the summary modal.
     */
    public function reviewBooking(): void
    {
        if (! $this->validateBookingForm()) {
            return;
        }

        $this->showSummary = true;
        $this->showNonRefundableWarning = false;
    }

    /**
     * "Valider" on the summary — reveals the non-refundable warning before the final confirmation.
     */
    public function acknowledgeSummary(): void
    {
        $this->showNonRefundableWarning = true;
    }

    public function closeSummary(): void
    {
        $this->resetBookingStepState();
    }

    /**
     * Final confirmation: hand the payload to the backend and route the customer to payment.
     */
    public function confirmBooking(): void
    {
        if (! $this->validateBookingForm()) {
            $this->resetBookingStepState();

            return;
        }

        // Close the summary/warning modal up front: from here on the outcome is either a redirect
        // to payment or a form-level error banner — the modal must never stay stuck on screen.
        $this->resetBookingStepState();

        try {
            $mobileRequest = $this->buildValidatedMobileBookingRequest();
        } catch (HttpResponseException $exception) {
            $responseData = $exception->getResponse()->getData(true);

            if (data_get($responseData, 'error_code') === MobileMultipleBookingRequest::ERROR_UNPAID_BOOKING_EXISTS) {
                $payload = data_get($responseData, 'error_payload', []);
                $this->unpaidConflictGroupId = (string) data_get($payload, 'current_booking_group_id');
                $this->unpaidConflictUuid = data_get($payload, 'current_booking_uuid');
                $this->unpaidConflictDepartName = data_get($payload, 'current_booking_depart');
                $this->unpaidConflictCustomerName = data_get($payload, 'customer_full_name');
                $this->showUnpaidConflictModal = true;

                return;
            }

            $this->formError = data_get($responseData, 'message')
                ?? "Votre réservation n'a pas pu être enregistrée.";

            return;
        } catch (ValidationException $exception) {
            $this->formError = $exception->validator->errors()->first()
                ?: 'Certaines informations des passagers sont invalides.';

            return;
        } catch (\Throwable $exception) {
            report($exception);
            $this->formError = "Votre réservation n'a pas pu être enregistrée. Veuillez vérifier les informations saisies.";

            return;
        }

        try {
            $paymentResponse = app(MobileAppController::class)->saveMultipleBookings($this->depart, $mobileRequest);
        } catch (\Throwable $exception) {
            report($exception);
            $this->formError = "Le paiement n'a pas pu être initié. Veuillez réessayer dans un instant.";
            $this->resetBookingStepState();

            return;
        }

        $responseData = $paymentResponse instanceof PaymentResponseResource
            ? $paymentResponse->data
            : (array) (method_exists($paymentResponse, 'getData') ? $paymentResponse->getData(true) : []);

        $groupId = data_get($responseData, 'group_id');

        if ($groupId === null || ($paymentResponse instanceof PaymentResponseResource && ! $paymentResponse->isOK())) {
            $this->formError = $this->paymentInitiationErrorMessage($paymentResponse, $responseData);
            $this->resetBookingStepState();

            return;
        }

        $bookingUuid = $this->tagGroupBookingsWithUuid((int) $groupId);

        if ($this->replacingBookingGroupId !== null) {
            $this->cancelBookingGroup($this->replacingBookingGroupId);
            $this->replacingBookingGroupId = null;
        }

        if ($this->paymentMethod === 'wave') {
            $waveLaunchUrl = data_get($responseData, 'paymentResponse.wave_launch_url');

            if (filled($waveLaunchUrl)) {
                // Open the Wave checkout handler. The booking page (route below) is where the
                // customer lands afterwards to see the bookings / download the tickets.
                $this->redirect($waveLaunchUrl);

                return;
            }
        }

        session()->flash('status', $this->paymentMethod === 'om'
            ? "Le paiement Orange Money a été initié. Validez l'opération sur votre téléphone en tapant #144# puis votre code secret."
            : 'Votre réservation a été enregistrée. Procédez au paiement pour confirmer vos billets.');

        $this->redirectRoute('website.bookings.show', ['uuid' => $bookingUuid]);
    }

    /**
     * "Payer la réservation" — sends the customer to the existing unpaid group's own page to
     * finish paying it, instead of creating a second, competing booking.
     */
    public function payExistingBooking(): void
    {
        if ($this->unpaidConflictUuid === null) {
            $this->closeUnpaidConflictModal();

            return;
        }

        $this->redirectRoute('website.bookings.show', ['uuid' => $this->unpaidConflictUuid]);
    }

    /**
     * "Remplacer par une nouvelle" — cancels the previous unpaid group and re-submits this form's
     * data as a fresh booking/checkout. A group submission overrides the whole old group, not just
     * the conflicting passenger.
     */
    public function replaceWithNewBooking(): void
    {
        if ($this->unpaidConflictGroupId === null) {
            $this->closeUnpaidConflictModal();

            return;
        }

        $this->replacingBookingGroupId = $this->unpaidConflictGroupId;
        $this->closeUnpaidConflictModal();
        $this->confirmBooking();
    }

    public function closeUnpaidConflictModal(): void
    {
        $this->showUnpaidConflictModal = false;
        $this->unpaidConflictGroupId = null;
        $this->unpaidConflictUuid = null;
        $this->unpaidConflictDepartName = null;
        $this->unpaidConflictCustomerName = null;
    }

    public function render(): View
    {
        $routeLabel = $this->depart->trajet->public_name ?? $this->depart->trajet->name;

        return view('livewire.website.student-booking')
            ->layout('components.layouts.website', [
                'title' => 'Réserver — '.$routeLabel.' | Globe One Transport',
                'description' => 'Réservez vos billets de bus pour '.$routeLabel
                    .' avec Globe One Transport. Paiement sécurisé par Wave ou Orange Money.',
                'robots' => 'noindex, follow',
            ]);
    }

    /* --------------------------------------------------------------------- */
    /*  Validation */
    /* --------------------------------------------------------------------- */

    private function validateBookingForm(): bool
    {
        $this->resetErrorBag();
        $this->formError = null;

        if ($this->passengersCount === null || $this->passengers === []) {
            $this->formError = 'Veuillez choisir le nombre de passagers.';

            return false;
        }

        $formIsValid = true;
        $validPointDepartIds = collect($this->pointDepartOptions)->pluck('id')->all();

        foreach ($this->passengers as $passengerIndex => $passenger) {
            $fullName = trim((string) ($passenger['full_name'] ?? ''));
            $phoneNumber = trim((string) ($passenger['phone_number'] ?? ''));
            $pointDepartId = $passenger['point_dep_id'] ?? null;

            if ($fullName === '') {
                $this->addError("passengers.{$passengerIndex}.full_name", 'Le nom complet est requis.');
                $formIsValid = false;
            } elseif (($nameError = $this->fullNameValidationError($fullName)) !== null) {
                $this->addError("passengers.{$passengerIndex}.full_name", $nameError);
                $formIsValid = false;
            }

            if ($phoneNumber === '') {
                $this->addError("passengers.{$passengerIndex}.phone_number", 'Le numéro de téléphone est requis.');
                $formIsValid = false;
            } elseif (! preg_match(self::SENEGAL_MOBILE_REGEX, $phoneNumber)) {
                $this->addError("passengers.{$passengerIndex}.phone_number", 'Veuillez entrer un numéro de téléphone valide.');
                $formIsValid = false;
            }

            if (blank($pointDepartId)) {
                $this->addError("passengers.{$passengerIndex}.point_dep_id", 'Le point de départ est requis.');
                $formIsValid = false;
            } elseif (! in_array((int) $pointDepartId, $validPointDepartIds, true)) {
                $this->addError("passengers.{$passengerIndex}.point_dep_id", 'Point de départ invalide.');
                $formIsValid = false;
            }
        }

        foreach ($this->duplicatePhoneNumberIndexes() as $duplicateIndex) {
            $this->addError("passengers.{$duplicateIndex}.phone_number", 'Vous avez déjà saisi ce numéro de téléphone pour une autre personne.');
            $formIsValid = false;
        }

        if (! in_array($this->paymentMethod, ['wave', 'om'], true)) {
            $this->addError('paymentMethod', 'Veuillez choisir un moyen de paiement.');
            $formIsValid = false;
        }

        if ($this->paymentMethod === 'om' && ! preg_match(self::SENEGAL_MOBILE_REGEX, trim((string) $this->orangeMoneyNumber))) {
            $this->addError('orangeMoneyNumber', 'Veuillez entrer le numéro Orange Money qui va payer.');
            $formIsValid = false;
        }

        return $formIsValid;
    }

    private function validatePassengerPhoneNumberLive(int $passengerIndex): void
    {
        $phoneNumber = trim((string) ($this->passengers[$passengerIndex]['phone_number'] ?? ''));

        if ($phoneNumber === '') {
            return;
        }

        if (strlen($phoneNumber) !== 9) {
            $this->addError("passengers.{$passengerIndex}.phone_number", 'Le numéro de téléphone doit comporter 9 chiffres.');

            return;
        }

        if (! preg_match(self::SENEGAL_MOBILE_REGEX, $phoneNumber)) {
            $this->addError("passengers.{$passengerIndex}.phone_number", 'Veuillez entrer un numéro de téléphone valide.');

            return;
        }

        if (in_array($passengerIndex, $this->duplicatePhoneNumberIndexes(), true)) {
            $this->addError("passengers.{$passengerIndex}.phone_number", 'Vous avez déjà saisi ce numéro de téléphone pour une autre personne.');

            return;
        }

        // Prefill the full name for a customer we already know (mirrors the mobile client_exists lookup).
        if (blank($this->passengers[$passengerIndex]['full_name'] ?? null)) {
            $knownCustomer = app(MobileAppController::class)->clientExists($phoneNumber)->getData(true);

            if (($knownCustomer['client_exists'] ?? false) && filled($knownCustomer['fullName'] ?? null)) {
                $this->passengers[$passengerIndex]['full_name'] = $knownCustomer['fullName'];
                $this->resetErrorBag("passengers.{$passengerIndex}.full_name");
            }
        }
    }

    private function validatePassengerFullNameLive(int $passengerIndex): void
    {
        $fullName = trim((string) ($this->passengers[$passengerIndex]['full_name'] ?? ''));

        if ($fullName === '') {
            return;
        }

        if (($nameError = $this->fullNameValidationError($fullName)) !== null) {
            $this->addError("passengers.{$passengerIndex}.full_name", $nameError);
        }
    }

    /**
     * Port of the mobile app's validateFullName() (utils/phone_number_validator.js): the full
     * name must be "<prénom(s)> <nom>", separated by a space, min 5 chars, the nom letters-only.
     */
    private function fullNameValidationError(string $fullName): ?string
    {
        $fullName = trim($fullName);

        if (! (str_contains($fullName, ' ') && strpos($fullName, ' ') > 0 && strlen($fullName) > 5)) {
            return 'Le prénom et le nom doivent être séparés par un espace et comporter au moins 5 caractères.';
        }

        $nameParts = preg_split('/\s+/', $fullName);
        $lastName = (string) array_pop($nameParts);
        $firstName = implode(' ', $nameParts);

        if (strlen($lastName) < 2) {
            return 'La longueur du nom doit être au minimum de 2 caractères.';
        }

        // Same character set the mobile app enforces on the "nom" AND what the backend
        // accepts (Customer last_name is validated `alpha_num`): letters only, no apostrophe,
        // space or hyphen — so "N'Diaye" / "Ba Sow" must be typed "Ndiaye" / "Basow".
        if (! preg_match('/^[a-zA-Z.éèÈÉ]+$/u', $lastName)) {
            return 'Le nom doit contenir uniquement des lettres de A à Z (sans apostrophe ni espace).';
        }

        if (strlen($firstName) < 2) {
            return 'La longueur du prénom doit être au minimum de 2 caractères.';
        }

        return null;
    }

    /**
     * The amicale whose subdomain the form is served on, resolved from the host on every call because Livewire
     * actions run on a request that does not go through the website routes.
     */
    private function amicaleOfCurrentSite(): ?Amicale
    {
        return app(AmicaleService::class)->findActiveAmicaleByHost(request()->getHost());
    }

    /**
     * @return array<int, int> passenger indexes whose phone number is repeated elsewhere in the form
     */
    private function duplicatePhoneNumberIndexes(): array
    {
        $normalisedPhoneNumbers = collect($this->passengers)
            ->map(fn (array $passenger): string => trim((string) ($passenger['phone_number'] ?? '')))
            ->filter(fn (string $phoneNumber): bool => $phoneNumber !== '');

        return $normalisedPhoneNumbers
            ->duplicates()
            ->keys()
            ->map(fn ($index): int => (int) $index)
            ->all();
    }

    /* --------------------------------------------------------------------- */
    /*  Backend hand-off */
    /* --------------------------------------------------------------------- */

    /**
     * Builds — and runs the full validation of — the exact MobileMultipleBookingRequest the
     * mobile route would resolve, with the départ bound as its route parameter.
     */
    private function buildValidatedMobileBookingRequest(): MobileMultipleBookingRequest
    {
        $mobileRequest = MobileMultipleBookingRequest::create('/', 'POST', $this->bookingPayload());
        $mobileRequest->setContainer(app());
        $mobileRequest->setRedirector(app('redirect'));
        $mobileRequest->amicaleId = $this->amicaleOfCurrentSite()?->id;

        $boundRoute = (new RoutingRoute('POST', '/', []))->bind($mobileRequest);
        $boundRoute->setParameter('depart', $this->depart);
        $mobileRequest->setRouteResolver(fn () => $boundRoute);

        $mobileRequest->validateResolved();

        return $mobileRequest;
    }

    /**
     * @return array<string, mixed>
     */
    private function bookingPayload(): array
    {
        $payload = [
            'bookings' => collect($this->passengers)->map(function (array $passenger): array {
                [$firstName, $lastName] = $this->splitFullName((string) $passenger['full_name']);

                return [
                    'phone_number' => trim((string) $passenger['phone_number']),
                    'point_dep_id' => (int) $passenger['point_dep_id'],
                    'destination_id' => $this->guessedDestinationId(),
                    'first_name' => $firstName,
                    'last_name' => $lastName,
                ];
            })->all(),
            'payment_method' => $this->paymentMethod,
            'booked_with_platform' => 'website',
            // A booking has a single beneficiary: on an amicale's site the amicale earns it, never an ambassador.
            'ambassador_code' => $this->amicaleOfCurrentSite() === null ? $this->ambassadorCode : null,
        ];

        // The backend request auto-picks a bus when none is given, but its normalizeBookings()
        // then reads bus_id straight from validated() — so we always resolve one here, using the
        // same "bus for booking" the départ list / caravane page shows.
        $resolvedBusId = $this->busId ?? $this->depart->getBusForBooking()?->id;
        if ($resolvedBusId !== null) {
            $payload['bus_id'] = $resolvedBusId;
        }

        if ($this->paymentMethod === 'om') {
            $payload['om_number'] = trim((string) $this->orangeMoneyNumber);
        }

        if ($this->replacingBookingGroupId !== null) {
            $payload['replacing_booking_group_id'] = $this->replacingBookingGroupId;
        }

        return $payload;
    }

    private function guessedDestinationId(): int
    {
        return (int) ($this->defaultDestination()['id'] ?? 0);
    }

    /**
     * @return array{0: string, 1: string} [first name(s), last name]
     */
    private function splitFullName(string $fullName): array
    {
        $nameParts = preg_split('/\s+/', trim($fullName));
        $lastName = (string) array_pop($nameParts);

        return [implode(' ', $nameParts), $lastName];
    }

    /**
     * Stamps every booking of the freshly created group with a shared UUID, used as the public,
     * non-enumerable key of the booking page.
     */
    private function tagGroupBookingsWithUuid(int $groupId): string
    {
        return BookingManager::ensureGroupHasUuid((string) $groupId);
    }

    /**
     * Cancels every still-unpaid booking of a group (freeing seats, soft-deleting the rows) via
     * the same legacy BookingController::cancelBooking() the back office uses. Paid rows are left
     * untouched as a safety net in case the customer paid the old group in another tab while this
     * dialog was open.
     */
    private function cancelBookingGroup(string $groupId): void
    {
        Booking::where('group_id', $groupId)->get()->each(function (Booking $booking): void {
            if (! $booking->hasTicket()) {
                app(BookingController::class)->cancelBooking($booking);
            }
        });
    }

    /* --------------------------------------------------------------------- */
    /*  Small helpers */
    /* --------------------------------------------------------------------- */

    /**
     * Turns a failed payment initiation into a message the customer can act on: the reason the
     * gateway (Wave / Orange Money) itself returned, then the backend's own message, and only
     * as a last resort a generic "try again". Mirrors how the mobile app surfaces
     * PaymentResponseHandler.getOmPaymentError() rather than a canned string.
     *
     * @param  array<string, mixed>  $responseData
     */
    private function paymentInitiationErrorMessage(mixed $paymentResponse, array $responseData): string
    {
        if ($paymentResponse instanceof PaymentResponseResource) {
            $gatewayErrorMessage = $paymentResponse->paymentGatewayErrorMessage();

            if (filled($gatewayErrorMessage)) {
                return $gatewayErrorMessage;
            }
        }

        return data_get($responseData, 'message')
            ?: "Le paiement n'a pas pu être initié. Veuillez réessayer dans un instant.";
    }

    private function totalTicketPrice(): float
    {
        return $this->ticketPrice() * max(1, count($this->passengers));
    }

    public function paymentMethodLabel(): string
    {
        return $this->paymentMethod === 'om' ? 'Orange Money' : 'Wave';
    }

    private function resetBookingStepState(): void
    {
        $this->showSummary = false;
        $this->showNonRefundableWarning = false;
    }
}
