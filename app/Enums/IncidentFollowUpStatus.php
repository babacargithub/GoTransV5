<?php

namespace App\Enums;

/**
 * Where the handling of one customer affected by an incident stands.
 */
enum IncidentFollowUpStatus: string
{
    case OngoingHandling = 'ongoing_handling';
    case Resolved = 'resolved';
    /** We could not find any solution for this customer. */
    case NoSolution = 'no_solution';
    /** We proposed a solution but the customer is not happy with it. */
    case SolutionRejectedByCustomer = 'solution_rejected_by_customer';

    public function label(): string
    {
        return match ($this) {
            self::OngoingHandling => 'En cours de traitement',
            self::Resolved => 'Résolu',
            self::NoSolution => 'Aucune solution trouvée',
            self::SolutionRejectedByCustomer => 'Solution refusée par le client',
        };
    }

    /**
     * Heroicon name standing for the state where the label is too long for the space available.
     */
    public function icon(): string
    {
        return match ($this) {
            self::OngoingHandling => 'arrow-path',
            self::Resolved => 'check-circle',
            self::NoSolution => 'x-circle',
            self::SolutionRejectedByCustomer => 'hand-thumb-down',
        };
    }

    public function badgeColor(): string
    {
        return match ($this) {
            self::OngoingHandling => 'amber',
            self::Resolved => 'green',
            self::NoSolution => 'red',
            self::SolutionRejectedByCustomer => 'orange',
        };
    }
}
