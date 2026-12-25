<?php

namespace App\Enums;

enum IncidentScope: string
{
    case SingleCustomer = 'single_customer';
    case MultipleCustomers = 'multiple_customers';

    public function label(): string
    {
        return match ($this) {
            self::SingleCustomer => 'Un seul client',
            self::MultipleCustomers => 'Plusieurs clients',
        };
    }

    public function badgeColor(): string
    {
        return match ($this) {
            self::SingleCustomer => 'sky',
            self::MultipleCustomers => 'purple',
        };
    }
}
