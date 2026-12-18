<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FreeTicket extends Model
{
    protected $fillable = [
        'offered_by_user_id',
        'booking_id',
        'ticket_id',
        'reason',
        'returned_to_stock_at',
        'payment_alert_sent_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'returned_to_stock_at' => 'datetime',
            'payment_alert_sent_at' => 'datetime',
        ];
    }

    public function offeredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'offered_by_user_id');
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class)->withTrashed();
    }
}
