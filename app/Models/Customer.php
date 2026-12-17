<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Customer extends Model
{
    use HasFactory;
    use SoftDeletes;

    protected $fillable = [
        'nombre_voyage',
        'prenom',
        'nom',
        'phone_number',
        'adresse',
        'sexe',
        'disabled',
        'active',
        'email',
        'deleted',
        'customer_category_id',
        'ambassador_id',
        'last_active'];

    // get full name
    public function getFullNameAttribute(): string
    {
        return $this->prenom.' '.$this->nom;

    }

    // get short name
    public function getShortNameAttribute(): string
    {
        // first letter of prenom and a point and the nom
        return strtoupper(substr($this->prenom, 0, 1)).'. '.strtoupper($this->nom);
    }

    public function ambassador(): BelongsTo
    {
        return $this->belongsTo(Ambassador::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(CustomerCategory::class, 'customer_category_id');
    }

    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(CustomerTag::class, 'customer_customer_tag')->withTimestamps();
    }

    /**
     * The customer's tags as plain arrays, for booking rows (the tags relation must be loaded to avoid N+1).
     *
     * @return array<int, array{name: string, color: string}>
     */
    public function tagBadges(): array
    {
        return $this->tags
            ->map(fn (CustomerTag $tag): array => ['name' => $tag->name, 'color' => $tag->color])
            ->all();
    }

    public function bookings(): HasMany
    {
        return $this->hasMany(Booking::class);

    }

    public function getCurrentBooking()
    {
        return $this->bookings()
            ->whereHas('depart', function ($query) {
                $query->where('date', '>=', now());
            })
            ->orderBy(function ($query) {
                $query->select('date')
                    ->from('departs')
                    ->whereColumn('depart_id', 'departs.id')
                    ->orderBy('date', 'asc')
                    ->limit(1);
            })->first();
    }

    public function updateLastActivity(): self
    {
        $this->last_active = now();

        return $this;
    }
}
