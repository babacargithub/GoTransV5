<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DiscountedTicket extends Model
{
    protected $fillable = [
        'ticket_id',
        'booking_id',
        'standard_price',
        'sold_price',
        'reason',
        'granted_by_user_id',
    ];

    public function grantedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'granted_by_user_id');
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class)->withTrashed();
    }
}
