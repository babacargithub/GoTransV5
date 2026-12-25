<?php

namespace App\Models;

use App\Enums\IncidentFollowUpStatus;
use Database\Factories\IncidentCustomerFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One customer affected by an incident, with the manager's follow-up notes and compensation decision.
 */
class IncidentCustomer extends Model
{
    /** @use HasFactory<IncidentCustomerFactory> */
    use HasFactory;

    protected $fillable = [
        'incident_id',
        'customer_id',
        'booking_id',
        'follow_up_status',
        'notes',
        'compensation_decision',
        'status_updated_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'follow_up_status' => IncidentFollowUpStatus::class,
            'status_updated_at' => 'datetime',
        ];
    }

    public function incident(): BelongsTo
    {
        return $this->belongsTo(Incident::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function customerDiscounts(): HasMany
    {
        return $this->hasMany(CustomerDiscount::class);
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class)->withTrashed();
    }
}
