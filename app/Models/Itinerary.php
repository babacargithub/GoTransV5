<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;

class Itinerary extends Model
{
    use HasFactory;

    public $timestamps = false;

    private ?Collection $memoizedPointDeparts = null;

    private ?string $memoizedPointDepartsKey = null;

    protected $fillable = [
        'name',
        'trajet_id',
        'point_deps',
        'disabled',
    ];

    protected $casts = [
        'point_deps' => 'array',
        'disabled' => 'boolean',
    ];

    public function trajet(): BelongsTo
    {
        return $this->belongsTo(Trajet::class);

    }

    /**
     * Point départs of this itinerary. Remembered per instance (and per point_deps value) so buses sharing
     * one eager-loaded itinerary cost a single query.
     *
     * @return Collection<int, PointDep>
     */
    public function pointDeparts(): Collection
    {
        $pointDepIds = $this->point_deps ?? [];
        $memoKey = json_encode($pointDepIds);

        if ($this->memoizedPointDepartsKey !== $memoKey || $this->memoizedPointDeparts === null) {
            $this->memoizedPointDeparts = PointDep::whereIn('id', $pointDepIds)->get();
            $this->memoizedPointDepartsKey = $memoKey;
        }

        return $this->memoizedPointDeparts;
    }
}
