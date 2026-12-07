<?php

namespace App\Enums;

enum ReserveMovementType: string
{
    /** Profit taken out of the caisses and kept aside. */
    case SetAside = 'SET_ASIDE';

    /** Money brought back from a reserve into a caisse. */
    case Return = 'RETURN';

    public function label(): string
    {
        return match ($this) {
            self::SetAside => 'Mise en réserve',
            self::Return => 'Retour en caisse',
        };
    }

    /** Reference type of the ledger entries this movement writes. */
    public function ledgerReferenceType(): string
    {
        return match ($this) {
            self::SetAside => 'RESERVE_SET_ASIDE',
            self::Return => 'RESERVE_RETURN',
        };
    }
}
