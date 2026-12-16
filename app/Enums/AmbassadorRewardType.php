<?php

namespace App\Enums;

/**
 * How an ambassador is rewarded. Only commission-rewarded ambassadors earn a line in the earnings ledger for
 * each customer or booking they bring; for every other type the number of bookings is only an indication of
 * their performance, and the company rewards them another way (an arbitrary bonus, a salary, a tier).
 */
enum AmbassadorRewardType: string
{
    case Commission = 'commission';
    case Tier = 'tier';
    case Bonus = 'bonus';
    case Salary = 'salary';

    public function label(): string
    {
        return match ($this) {
            self::Commission => 'Commission par client / réservation',
            self::Tier => 'Prime par palier',
            self::Bonus => 'Bonus',
            self::Salary => 'Salaire',
        };
    }

    /**
     * Whether each customer or booking brought earns the ambassador a commission line.
     */
    public function earnsCommissionPerBooking(): bool
    {
        return $this === self::Commission;
    }
}
