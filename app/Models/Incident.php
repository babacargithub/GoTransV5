<?php

namespace App\Models;

use App\Enums\IncidentScope;
use App\Enums\IncidentStatus;
use Database\Factories\IncidentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Something that went wrong on a départ (and sometimes one of its buses) for one or several customers.
 * Phase 1 only tracks it: who was affected and how the follow-up with each of them stands.
 */
class Incident extends Model
{
    /** @use HasFactory<IncidentFactory> */
    use HasFactory;

    protected $fillable = [
        'title',
        'incident_type_id',
        'depart_id',
        'bus_id',
        'occurred_at',
        'description',
        'scope',
        'status',
        'reported_by_user_id',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'occurred_at' => 'datetime',
            'scope' => IncidentScope::class,
            'status' => IncidentStatus::class,
        ];
    }

    public function incidentType(): BelongsTo
    {
        return $this->belongsTo(IncidentType::class);
    }

    public function depart(): BelongsTo
    {
        return $this->belongsTo(Depart::class)->withoutGlobalScope('notCanceled');
    }

    public function bus(): BelongsTo
    {
        return $this->belongsTo(Bus::class);
    }

    public function reportedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reported_by_user_id');
    }

    public function incidentCustomers(): HasMany
    {
        return $this->hasMany(IncidentCustomer::class);
    }
}
