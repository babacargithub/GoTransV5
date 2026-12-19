<?php

namespace App\Enums;

/**
 * What a partner amicale gets out of its partnership with Globe One Transports.
 */
enum AmicalePartnershipType: string
{
    /** The amicale earns a fixed commission on every paid ticket booked on its site. */
    case Commission = 'commission';

    /** The amicale earns one fixed bonus amount, whatever the number of tickets. */
    case Bonus = 'bonus';

    /** The amicale earns nothing: it benefits from better travel conditions (e.g. direct non-stop buses). */
    case BetterConditions = 'better_conditions';

    public function label(): string
    {
        return match ($this) {
            self::Commission => 'Commission par billet',
            self::Bonus => 'Bonus fixe',
            self::BetterConditions => 'Meilleures conditions de voyage',
        };
    }

    /**
     * Whether an amicale of this type earns money, hence has a balance to show.
     */
    public function earnsReward(): bool
    {
        return $this !== self::BetterConditions;
    }
}
