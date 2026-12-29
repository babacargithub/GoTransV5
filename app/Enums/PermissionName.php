<?php

namespace App\Enums;

use Illuminate\Auth\Access\AuthorizationException;

/**
 * The catalogue of application permissions.
 *
 * The backing string is the stable internal constant every guard checks against
 * (never edited from the UI). {@see self::defaultLabel()} is only the seed value
 * for the editable French `permissions.label` column managers see in the UI.
 *
 * `FullAccess` is the super-admin permission: a user holding it passes every
 * permission check (wired through a `Gate::before` hook), so guards never need to
 * name it explicitly.
 */
enum PermissionName: string
{
    case FullAccess = 'full-access';
    case CreateDeparts = 'create-departs';
    case UpdateDeparts = 'update-departs';
    case CancelDeparts = 'cancel-departs';
    case CloseDepart = 'close-depart';
    case FreezeDepart = 'freeze-depart';
    case UnfreezeDepart = 'unfreeze-depart';
    case TransferBooking = 'transfer-booking';
    case TransferPastBooking = 'transfer-past-booking';
    case CancelUnpaidBooking = 'cancel-unpaid-booking';
    case CancelPaidBooking = 'cancel-paid-booking';
    case RefundTicket = 'refund-ticket';
    case UpdateCustomerInfo = 'update-customer-info';
    case CreateCustomer = 'create-customer';
    case DeleteCustomer = 'delete-customer';
    case CreateBus = 'create-bus';
    case CloseBus = 'close-bus';
    case UncloseBus = 'unclose-bus';
    case EditBus = 'edit-bus';
    case DeleteBus = 'delete-bus';
    case UpdateSchedules = 'update-schedules';
    case SendMessages = 'send-messages';
    case ManageCaisse = 'manage-caisse';
    case ManageAccounts = 'manage-accounts';
    case CreateUser = 'create-user';
    case EditUser = 'edit-user';
    case ViewAmbassadors = 'view-ambassadors';
    case CreateAmbassador = 'create-ambassador';
    case EditAmbassador = 'edit-ambassador';
    case ApproveAmbassador = 'approve-ambassador';
    case SuspendAmbassador = 'suspend-ambassador';
    case DeleteAmbassador = 'delete-ambassador';
    case PayAmbassadors = 'pay-ambassadors';
    case ManageAmbassadorRewardRules = 'manage-ambassador-reward-rules';
    case ManageAmbassadorDocuments = 'manage-ambassador-documents';
    case RecordAmbassadorPromotionRewards = 'record-ambassador-promotion-rewards';
    case ApproveAmbassadorEarnings = 'approve-ambassador-earnings';
    case CancelAmbassadorEarnings = 'cancel-ambassador-earnings';
    case MarkAmbassadorContractSigned = 'mark-ambassador-contract-signed';
    case ManageAmicales = 'manage-amicales';
    case ManageAmicalePayments = 'manage-amicale-payments';
    case ManageDepartCostReport = 'manage-depart-cost-report';
    case MarkDepartArrived = 'mark-depart-arrived';
    case ConductDepartFeedbackCalls = 'conduct-depart-feedback-calls';
    case ViewDepartFeedback = 'view-depart-feedback';
    case ListenDepartFeedbackRecordings = 'listen-depart-feedback-recordings';
    case ManageFeedbackCriteria = 'manage-feedback-criteria';
    case OfferFreeTicket = 'offer-free-ticket';
    case ManageFreeTicketStock = 'manage-free-ticket-stock';
    case SellDiscountedTicket = 'sell-discounted-ticket';
    case ManageIncidents = 'manage-incidents';
    case ManageCustomerDiscounts = 'manage-customer-discounts';

    /**
     * The French label seeded into the editable `permissions.label` column.
     */
    public function defaultLabel(): string
    {
        return match ($this) {
            self::FullAccess => 'Accès total (super-administrateur)',
            self::CreateDeparts => 'Créer des départs',
            self::UpdateDeparts => 'Modifier des départs',
            self::CancelDeparts => 'Annuler des départs',
            self::CloseDepart => 'Clôturer un départ',
            self::FreezeDepart => 'Geler un départ',
            self::UnfreezeDepart => 'Dégeler un départ',
            self::TransferBooking => 'Transférer réservation',
            self::TransferPastBooking => 'Transférer réservation passée',
            self::CancelUnpaidBooking => 'Annuler une réservation non payée',
            self::CancelPaidBooking => 'Annuler une réservation payée',
            self::RefundTicket => 'Rembourser un billet',
            self::UpdateCustomerInfo => 'Modifier les informations d\'un client',
            self::CreateCustomer => 'Créer un client',
            self::DeleteCustomer => 'Supprimer un client',
            self::CreateBus => 'Créer un bus',
            self::CloseBus => 'Clôturer un bus',
            self::UncloseBus => 'Réouvrir un bus',
            self::EditBus => 'Modifier un bus',
            self::DeleteBus => 'Supprimer un bus',
            self::UpdateSchedules => 'Modifier les horaires bus / départ',
            self::SendMessages => 'Envoyer des messages',
            self::ManageCaisse => 'Gérer les caisses',
            self::ManageAccounts => 'Gérer les comptes',
            self::CreateUser => 'Créer un utilisateur',
            self::EditUser => 'Modifier les permissions et rôles d\'un utilisateur',
            self::ViewAmbassadors => 'Consulter les ambassadeurs',
            self::CreateAmbassador => 'Créer un ambassadeur',
            self::EditAmbassador => 'Modifier un ambassadeur',
            self::ApproveAmbassador => 'Valider ou refuser un ambassadeur',
            self::SuspendAmbassador => 'Suspendre ou réactiver un ambassadeur',
            self::DeleteAmbassador => 'Supprimer un ambassadeur',
            self::PayAmbassadors => 'Payer les ambassadeurs (envoi d\'argent via Wave)',
            self::ManageAmbassadorRewardRules => 'Gérer les règles de récompense des ambassadeurs',
            self::ManageAmbassadorDocuments => 'Modifier les documents du programme ambassadeurs',
            self::RecordAmbassadorPromotionRewards => 'Enregistrer les partages de publicité et vidéos des ambassadeurs',
            self::ApproveAmbassadorEarnings => 'Approuver les gains des ambassadeurs avant leur échéance',
            self::CancelAmbassadorEarnings => 'Annuler des commissions d\'ambassadeurs ou d\'amicales (le montant réservé retourne au compte Charges)',
            self::MarkAmbassadorContractSigned => 'Marquer le contrat d\'un ambassadeur comme signé',
            self::ManageAmicales => 'Gérer les amicales partenaires et leurs comptes',
            self::ManageAmicalePayments => 'Consulter les gains des amicales et enregistrer les paiements qui leur sont faits',
            self::ManageDepartCostReport => 'Enregistrer et modifier le bilan d\'un départ',
            self::MarkDepartArrived => 'Marquer un départ comme arrivé',
            self::ConductDepartFeedbackCalls => 'Passer les appels d\'avis clients',
            self::ViewDepartFeedback => 'Consulter les avis clients',
            self::ListenDepartFeedbackRecordings => 'Écouter les enregistrements des appels d\'avis clients',
            self::ManageFeedbackCriteria => 'Gérer les critères d\'avis clients',
            self::OfferFreeTicket => 'Offrir un billet gratuit',
            self::ManageFreeTicketStock => 'Gérer les stocks de billets gratuits',
            self::SellDiscountedTicket => 'Vendre un billet à prix réduit',
            self::ManageIncidents => 'Gérer les incidents (rapporter, suivre les clients touchés, gérer les types)',
            self::ManageCustomerDiscounts => 'Gérer les remises clients (créer, annuler une remise sur le prochain billet)',
        };
    }

    /**
     * Every permission name as its backing string.
     *
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $permission): string => $permission->value, self::cases());
    }

    /**
     * The user-facing message shown when this permission is missing.
     */
    public function unauthorizedMessage(): string
    {
        return 'Vous n\'avez pas l\'autorisation de « '.$this->defaultLabel().' ».';
    }

    /**
     * Whether the currently authenticated user may perform this action.
     *
     * Goes through the Gate, so a user holding {@see self::FullAccess} passes
     * every check (see App\Providers\AuthServiceProvider).
     */
    public function allowedForCurrentUser(): bool
    {
        return auth()->check() && auth()->user()->can($this->value);
    }

    /**
     * Assert the currently authenticated user may perform this action, aborting
     * with a 403 otherwise. Used to guard sensitive controller and Livewire
     * actions with an implicit "OR full-access".
     *
     * @throws AuthorizationException
     */
    public function authorizeForCurrentUser(): void
    {
        if (! $this->allowedForCurrentUser()) {
            throw new AuthorizationException($this->unauthorizedMessage());
        }
    }
}
