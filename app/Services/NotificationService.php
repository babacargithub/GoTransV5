<?php

namespace App\Services;

use App\Enums\PermissionName;
use App\Models\Ambassador;
use App\Models\AmbassadorPayout;
use App\Models\AppParams;
use App\Models\Booking;
use App\Models\Bus;
use App\Models\BusSeat;
use App\Models\Customer;
use App\Models\CustomerCategory;
use App\Models\Employe;
use App\Models\Trajet;
use App\Models\User;
use App\Utils\NotificationSender\SMSSender\SMSSender;
use Illuminate\Support\Collection;

/**
 * Single place for every outgoing SMS notification in the app. Callers gather whatever data a
 * message needs (a Booking, a Bus, a plain string, ...) and hand it to the matching method here;
 * this class owns message wording and recipient phone numbers.
 */
class NotificationService
{
    // Operations manager: one-seat-left alerts, unassignable group bookings.
    private const OPERATIONS_MANAGER_PHONE = '773300853';

    // Dispatch: also receives the one-seat-left alert, along with the operations manager.
    private const BUS_DISPATCH_PHONE = '771273535';

    // GP/Yobuma terminal staff: new GP ticket purchases, unassignable group bookings.
    private const GP_TEAM_PHONE = '771273535';

    // Brand a customer sees in SMS: GP bookings (Global Transports) vs every other customer, students included.
    private const GP_BRAND_NAME = 'Global Transports';

    private const STUDENT_BRAND_NAME = 'Globe One Transport';

    public function __construct(private readonly SMSSender $smsSender) {}

    private function isGpBooking(Booking $booking): bool
    {
        return is_request_for_gp_customers() || $booking->is_for_gp;
    }

    private function brandNameFor(Booking $booking): string
    {
        return $this->isGpBooking($booking) ? self::GP_BRAND_NAME : self::STUDENT_BRAND_NAME;
    }

    private function isFreeTicketBooking(Booking $booking): bool
    {
        return $booking->ticket?->payment_method === FreeTicketService::PAYMENT_METHOD;
    }

    /**
     * Notifies a customer that a single booking's ticket payment succeeded.
     */
    public function notifyCustomerOfTicketPayment(Booking $booking, bool $online = true): void
    {
        $departName = $booking->depart->name;
        $seatNumber = $booking->depart->trajet_id == Trajet::UGB_DAKAR ? "\n Num siège :".$booking->seat_number.' ' :
            '';
        $schedule = $seatNumber."\n Heure:  ".$booking->formatted_schedule."\n Arret du bus ".
            $booking->point_dep->arret_bus;
        $defaultContactAgent = $this->isGpBooking($booking) ? 777794818 : AppParams::first()
            ->getBusAgentDefaultNumber();
        $contactAgent = $booking->bus->resolveAgentContactNumber($defaultContactAgent);
        $brandName = $this->brandNameFor($booking);
        $ticketLabel = $this->isFreeTicketBooking($booking) ? 'Ticket gratuit' : 'Vous avez acheté un ticket';
        $notificationMessageForOnlineUsers = "$ticketLabel sur $brandName pour le départ $departName. RV: ".$schedule.",
         \nBus: ".$booking->bus->name.','.
            "\nContact du convoyeur qui sera dans le bus: ".$contactAgent;
        $registeredTicketLabel = $this->isFreeTicketBooking($booking) ? 'Ticket gratuit enregistré' : 'Votre  ticket est enregistré';
        $paymentLabel = $this->isFreeTicketBooking($booking) ? '' : ', paiement reçu';
        $notificationMessage = "$registeredTicketLabel sur $brandName pour $departName$paymentLabel. ".$booking->bus->name.','.
            $seatNumber.'
            RV '.$schedule.',
            Contact convoyeur du bus: '.$contactAgent;
        $message = $online ? $notificationMessageForOnlineUsers : $notificationMessage;
        $this->smsSender->sendSms($booking->customer->phone_number, $message);
    }

    /**
     * The SMS telling a customer a discount ("réduction": the word customers know) was granted for their next
     * ticket, with the reason staff typed. The wording must match what the booking pages show.
     */
    public function discountGrantedMessage(string $customerFirstName, int $amount, string $reason): string
    {
        return 'Bonjour '.trim($customerFirstName).', une réduction de '.number_format($amount, 0, ',', ' ').' F vous est accordée sur votre prochain ticket Globe One Transport, pour motif : '.trim($reason).'. Elle sera déduite automatiquement lors de votre prochaine réservation.';
    }

    /**
     * Sends a back-office-written message to a phone number (e.g. the follow-up of an incident, where the
     * customer's booking may be gone) and tells whether the SMS provider accepted it.
     */
    public function sendMessageToPhoneNumber(string $phoneNumber, string $message): bool
    {
        return $this->smsSender->sendSms(substr($phoneNumber, -9), $message) === true;
    }

    /**
     * Thanks a customer who just became a loyal customer and tells them the field agents see it
     * on the bus's customer list.
     */
    public function notifyCustomerOfLoyaltyRecognition(Customer $customer): void
    {
        $brandName = $customer->customer_category_id === CustomerCategory::GRAND_PUBLIC_ID
            ? self::GP_BRAND_NAME
            : self::STUDENT_BRAND_NAME;
        $message = "Merci pour votre fidélité à $brandName, {$customer->prenom} ! Vous êtes client fidèle. "
            .'Nos agents sur le terrain verront votre fidélité sur la liste des clients du bus et vous accueilleront en conséquence.';

        $this->smsSender->sendSms(substr((string) $customer->phone_number, -9), $message);
    }

    /**
     * Sends the invited ambassador the link they must open to accept their sponsor's invitation.
     */
    public function notifyAmbassadorOfSponsorshipInvitation(Ambassador $invitedAmbassador): void
    {
        $acceptanceUrl = route('website.ambassador-invitation', ['invitationToken' => $invitedAmbassador->invitation_token]);

        $this->smsSender->sendSms(
            (string) $invitedAmbassador->phone_number,
            self::STUDENT_BRAND_NAME." : {$invitedAmbassador->sponsor->full_name} vous invite à devenir ambassadeur Globe One Transports. Gagnez de l'argent à chaque nouveau client. Acceptez l'invitation ici : {$acceptanceUrl}",
        );
    }

    /**
     * Tells a sponsor that the ambassador they invited accepted, and now waits for the back office to approve them.
     */
    public function notifySponsorOfAcceptedInvitation(Ambassador $acceptedAmbassador): void
    {
        $this->smsSender->sendSms(
            (string) $acceptedAmbassador->sponsor->phone_number,
            self::STUDENT_BRAND_NAME." : {$acceptedAmbassador->full_name} a accepté votre invitation. Son compte ambassadeur est en cours de validation.",
        );
    }

    /**
     * Tells every user holding the full-access permission that an ambassador is waiting for approval, so it is
     * done quickly. Their phone number is the one of the employee linked to their user account; a full-access
     * user without an employee record cannot be reached and is skipped.
     */
    public function notifyAdministratorsOfAmbassadorAwaitingApproval(Ambassador $acceptedAmbassador): void
    {
        foreach ($this->administratorPhoneNumbers() as $administratorPhoneNumber) {
            $this->smsSender->sendSms(
                (string) $administratorPhoneNumber,
                self::STUDENT_BRAND_NAME." : le nouvel ambassadeur {$acceptedAmbassador->full_name} (parrainé par {$acceptedAmbassador->sponsor->full_name}) attend votre validation.",
            );
        }
    }

    /**
     * Tells an ambassador their request was approved. When their login account was created with the approval,
     * the message carries the address of their space and their credentials.
     *
     * @param  array{username: string, password: string}|null  $accountCredentials
     */
    public function notifyAmbassadorOfApproval(Ambassador $approvedAmbassador, ?array $accountCredentials = null): void
    {
        $message = self::STUDENT_BRAND_NAME." : {$approvedAmbassador->first_name}, votre compte ambassadeur est validé. Votre code : {$approvedAmbassador->code}.";

        if ($accountCredentials !== null) {
            $message .= ' Connectez-vous à votre espace : '.route('ambassador.home')
                ." Identifiant : {$accountCredentials['username']} Mot de passe : {$accountCredentials['password']}";
        }

        $this->smsSender->sendSms((string) $approvedAmbassador->phone_number, $message);
    }

    /**
     * Sends an ambassador the code that confirms their signature of the contract.
     */
    public function notifyAmbassadorOfContractSigningCode(Ambassador $signingAmbassador, string $signingCode): void
    {
        $this->smsSender->sendSms(
            (string) $signingAmbassador->phone_number,
            self::STUDENT_BRAND_NAME." : votre code pour signer le contrat ambassadeur est {$signingCode}. Ne le communiquez à personne.",
        );
    }

    /**
     * Tells every full-access user that an ambassador signed the contract.
     */
    public function notifyAdministratorsOfSignedAmbassadorContract(Ambassador $signedAmbassador): void
    {
        foreach ($this->administratorPhoneNumbers() as $administratorPhoneNumber) {
            $this->smsSender->sendSms(
                (string) $administratorPhoneNumber,
                self::STUDENT_BRAND_NAME." : l'ambassadeur {$signedAmbassador->full_name} a signé son contrat.",
            );
        }
    }

    /**
     * Phone numbers of the users holding the full-access permission: the one of the employee linked to their user
     * account. A full-access user without an employee record cannot be reached and is skipped.
     *
     * @return Collection<int, mixed>
     */
    private function administratorPhoneNumbers(): Collection
    {
        $administratorUserIds = User::permission(PermissionName::FullAccess->value)->pluck('users.id');

        return Employe::query()
            ->whereIn('user_account_id', $administratorUserIds)
            ->pluck('tel');
    }

    /**
     * Tells an ambassador that a payout was sent to their Wave account.
     */
    public function notifyAmbassadorOfSuccessfulPayout(AmbassadorPayout $payout): void
    {
        $amountLabel = number_format($payout->amount, 0, ',', ' ');

        $this->smsSender->sendSms(
            (string) $payout->ambassador->phone_number,
            self::STUDENT_BRAND_NAME." : le paiement des vos commissions d'ambassadeur Globe One Transports pour un montant de {$amountLabel} FCFA a été envoyé sur votre compte Wave ({$payout->wave_phone_number}).",
        );
    }

    /**
     * Tells an ambassador that a payout could not be sent yet. The technical reason is deliberately left out.
     */
    public function notifyAmbassadorOfFailedPayout(AmbassadorPayout $payout): void
    {
        $amountLabel = number_format($payout->amount, 0, ',', ' ');

        $this->smsSender->sendSms(
            (string) $payout->ambassador->phone_number,
            self::STUDENT_BRAND_NAME." : votre paiement ambassadeur de {$amountLabel} FCFA a échoué pour une erreur interne. Le système renverra automatiquement une nouvelle tentative, vous n'avez rien à faire.",
        );
    }

    /**
     * Reminds the operations manager that ambassador payouts are due today and what they add up to.
     */
    public function notifyManagerOfAmbassadorPayoutDay(int $ambassadorsCount, int $totalAmount): void
    {
        $totalAmountLabel = number_format($totalAmount, 0, ',', ' ');

        $this->smsSender->sendSms(
            self::OPERATIONS_MANAGER_PHONE,
            "PAIEMENT AMBASSADEURS : {$ambassadorsCount} ambassadeur(s) à payer aujourd'hui, {$totalAmountLabel} FCFA au total. Lancez les paiements depuis le back-office (Ambassadeurs > Paiements).",
        );
    }

    /**
     * Notifies each customer in a group/multiple-booking payment that their ticket(s) are paid.
     *
     * A round trip creates two Booking rows per passenger (outbound + return leg) sharing the same
     * round_trip_id. Sending one message per Booking row — as this used to do — meant a round-trip
     * customer got two near-identical, confusing SMS. Bookings are grouped per passenger
     * (customer + round_trip_id) first, so a round-trip passenger gets a single message describing
     * both legs, while single-leg bookings keep the original one-message wording.
     */
    public function notifyCustomerOfGroupTicketPayment(Collection $bookings): void
    {
        if ($bookings->isEmpty()) {
            return;
        }

        $groups = $bookings->groupBy(fn (Booking $booking) => $booking->round_trip_id !== null
            ? 'roundtrip:'.$booking->customer_id.':'.$booking->round_trip_id
            : 'single:'.$booking->id);

        $messages = $groups->map(fn (Collection $bookingsForPassenger) => $this->buildGroupTicketPaymentMessage($bookingsForPassenger))
            ->values()
            ->all();

        $this->smsSender->sendMultipleSms($messages);
    }

    /**
     * @param  Collection<int, Booking>  $bookingsForPassenger  One or two bookings (outbound [+ return]) for the same passenger.
     * @return array{message: string, phone_number: string}
     */
    private function buildGroupTicketPaymentMessage(Collection $bookingsForPassenger): array
    {
        /** @var Booking $firstBooking */
        $firstBooking = $bookingsForPassenger->first();
        $defaultAgentNumber = AppParams::first()->getBusAgentDefaultNumber();

        if ($bookingsForPassenger->count() > 1) {
            // Outbound and return legs can run on different buses, each with its own field agent,
            // so the contact number is shown per leg rather than once for the whole message.
            $legsDescription = $bookingsForPassenger
                ->sortBy(fn (Booking $booking) => $booking->trip_leg === Booking::TRIP_LEG_RETURN ? 1 : 0)
                ->map(function (Booking $booking) use ($defaultAgentNumber) {
                    $legLabel = $booking->trip_leg === Booking::TRIP_LEG_RETURN ? 'Retour' : 'Aller';
                    $agentNumber = $booking->bus->resolveAgentContactNumber($defaultAgentNumber);

                    return "$legLabel: ".$booking->depart->name.', RV '.$booking->formatted_schedule
                        .' a '.$booking->point_dep->arret_bus.', Convoyeur '.$agentNumber;
                })
                ->implode(' | ');

            $roundTripLabel = $bookingsForPassenger->every(fn (Booking $booking) => $this->isFreeTicketBooking($booking))
                ? 'Ticket gratuit aller-retour' : 'Achat de ticket aller-retour réussi';
            $message = $roundTripLabel.' sur '.$this->brandNameFor($firstBooking).'. '.$legsDescription.'.';
        } else {
            $agentNumber = $firstBooking->bus->resolveAgentContactNumber($defaultAgentNumber);
            $singleLabel = $this->isFreeTicketBooking($firstBooking) ? 'Ticket gratuit' : 'Achat de ticket réussi';
            $message = $singleLabel.' sur '.$this->brandNameFor($firstBooking).'. Date voyage '
                .$firstBooking->depart->name
                .' RV '.$firstBooking->formatted_schedule
                .' A '.$firstBooking->point_dep->arret_bus.'. '
                ."\n Convoyeur ".$agentNumber;
        }

        return [
            'message' => $message,
            'phone_number' => $firstBooking->customer->phone_number,
        ];
    }

    /**
     * Notifies a customer that a booking was cancelled. When it was one leg of a round trip whose
     * other leg is still active (detached from the round trip but not cancelled), says so.
     */
    public function notifyCustomerOfBookingCancellation(Booking $booking, bool $otherLegStillActive = false): void
    {
        $message = 'Votre réservation sur Global Transports pour le départ '.$booking->depart->name
            .' a été annulée.';
        if ($otherLegStillActive) {
            $message .= ' Votre autre trajet (aller-retour) reste maintenu.';
        }
        $this->smsSender->sendSms($booking->customer->phone_number, $message);
    }

    /**
     * Notifies a customer that their booking was moved to a different bus/seat.
     */
    public function notifyCustomerOfBookingTransfer(Booking $booking, Bus $targetBus, BusSeat $targetSeat): void
    {
        $message = 'Votre réservation a été transférée sur le départ '.$targetBus->depart->name
            .' sur le bus '.$targetBus->name.' Nouveau Nº de siège '.$targetSeat->number
            .' Contact 771273535/771163003';
        $this->smsSender->sendSms(substr($booking->customer->phone_number, -9, 9), $message);
    }

    /**
     * Sends a customer the link to pay for their booking.
     */
    public function notifyCustomerOfPaymentLink(Booking $booking, string $paymentUrl): void
    {
        $message = 'Bnjr. Payez votre réservation Globe Transport sur le départ '.$booking->depart->name
            ."  sur ce lien : $paymentUrl";
        $this->smsSender->sendSms(substr($booking->customer->phone_number, -9, 9), $message);
    }

    /**
     * Sends an arbitrary, agent-authored message to a booking's customer (admin "send a note" action).
     */
    public function sendCustomMessageToCustomer(Booking $booking, string $message): ?bool
    {
        return $this->smsSender->sendSms(substr($booking->customer->phone_number, -9, 9), $message);
    }

    /**
     * Alerts the operations manager about a bus-related event (closed, full, ...). Caller builds
     * the message text; this just resolves and dispatches to the right recipient.
     */
    public function notifyManagerOfBusEvent(string $message): void
    {
        $this->smsSender->sendSms(self::OPERATIONS_MANAGER_PHONE, $message);
    }

    /**
     * Asks the operations manager to refund, by hand in the Wave app, one cancelled booking's share of a
     * payment that covered a whole group (Wave cannot partially refund through its API yet).
     *
     * @return bool False when the SMS provider reported a failure.
     */
    public function notifyManagerOfManualPartialRefund(
        Booking $cancelledBooking,
        string $waveReference,
        int $amountToRefund,
        int $groupPassengerCount,
        int $totalAmountPaid,
    ): bool {
        $message = 'REMBOURSEMENT WAVE MANUEL (paiement groupé, réservation annulée).'
            .$cancelledBooking->bus->full_name.' '
            ."\nTransaction id: ".($waveReference !== '' ? $waveReference : 'inconnue')
            ."\nMontant à rembourser: ".$amountToRefund.' F'
            ."\nTotal payé: ".$totalAmountPaid.' F'
            ."\nClient: ".normalize_passenger_display_name($cancelledBooking->customer->full_name)
            ."\nTel: ".$cancelledBooking->customer->phone_number
            ."\nPassagers du groupe: ".$groupPassengerCount;

        return $this->smsSender->sendSms(self::OPERATIONS_MANAGER_PHONE, $message) !== false;
    }

    /**
     * Alerts the GP/Yobuma terminal team about a bus or booking event they need to act on.
     */
    public function notifyGpTeamOfBusEvent(string $message): void
    {
        $this->smsSender->sendSms(self::GP_TEAM_PHONE, $message);
    }

    /**
     * A bus is one seat away from full: tells both the operations manager and dispatch.
     */
    public function notifyOneSeatLeft(string $message): void
    {
        $this->smsSender->sendSms(self::OPERATIONS_MANAGER_PHONE, $message);
        $this->smsSender->sendSms(self::BUS_DISPATCH_PHONE, $message);
    }
}
