<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Ticket extends Model
{
    /**
     * Present when the ticket was sold below the standard price by a back office user.
     */
    public function discountRecord(): HasOne
    {
        return $this->hasOne(DiscountedTicket::class);
    }
}
