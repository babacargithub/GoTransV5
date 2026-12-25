<?php

namespace App\Models;

use Database\Factories\CustomerDiscountFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An amount (in F) saved for a customer and deducted from the price of their next paid ticket. Single use: once a
 * ticket has been paid with it, it is "used"; staff can withdraw ("cancel") it as long as it is unused.
 */
class CustomerDiscount extends Model
{
    /** @use HasFactory<CustomerDiscountFactory> */
    use HasFactory;

    protected $fillable = [
        'customer_id',
        'amount',
        'reason',
        'incident_customer_id',
        'notification_sent_at',
        'created_by_user_id',
        'used_at',
        'used_on_booking_id',
        'used_on_ticket_id',
        'applied_amount',
        'cancelled_at',
        'cancelled_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'applied_amount' => 'integer',
            'used_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'notification_sent_at' => 'datetime',
        ];
    }

    /**
     * Discounts still waiting for the customer's next ticket.
     *
     * @param  Builder<CustomerDiscount>  $query
     */
    public function scopeAvailable(Builder $query): void
    {
        $query->whereNull('used_at')->whereNull('cancelled_at');
    }

    public function isAvailable(): bool
    {
        return $this->used_at === null && $this->cancelled_at === null;
    }

    public function incidentCustomer(): BelongsTo
    {
        return $this->belongsTo(IncidentCustomer::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class)->withTrashed();
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function usedOnBooking(): BelongsTo
    {
        return $this->belongsTo(Booking::class, 'used_on_booking_id')->withTrashed();
    }
}
