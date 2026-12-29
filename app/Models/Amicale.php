<?php

namespace App\Models;

use App\Enums\AmicalePartnershipType;
use Database\Factories\AmicaleFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A student association ("amicale") that uses the public website on its own subdomain and earns a fixed
 * commission on every ticket its members book there.
 */
class Amicale extends Model
{
    /** @use HasFactory<AmicaleFactory> */
    use HasFactory;

    /** Role carried by the user account an amicale logs in with. */
    public const ACCOUNT_ROLE_NAME = 'ROLE_AMICALE';

    /** Subdomains already used by the platform itself: no amicale may take them. */
    public const RESERVED_SLUGS = ['www', 'admin', 'amicales', 'ambassadeurs', 'api', 'mail', 'static'];

    protected $fillable = [
        'name',
        'slug',
        'welcome_message',
        'logo_path',
        'partnership_type',
        'commission_per_ticket',
        'bonus_amount',
        'is_active',
        'user_account_id',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'partnership_type' => AmicalePartnershipType::class,
            'commission_per_ticket' => 'integer',
            'bonus_amount' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function userAccount(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_account_id');
    }

    /**
     * The trajets this amicale's site offers. An amicale without any is not restricted: its site offers them all.
     */
    public function trajets(): BelongsToMany
    {
        return $this->belongsToMany(Trajet::class, 'amicale_trajet');
    }

    public function servesTrajet(Trajet $trajet): bool
    {
        return ! $this->trajets()->exists() || $this->trajets()->whereKey($trajet->getKey())->exists();
    }

    /**
     * Narrows a trajets query to the ones this amicale's site offers.
     *
     * @param  Builder<Trajet>  $trajetsQuery
     * @return Builder<Trajet>
     */
    public function limitToServedTrajets(Builder $trajetsQuery): Builder
    {
        $servedTrajetIds = $this->trajets()->pluck('trajets.id');

        return $servedTrajetIds->isEmpty() ? $trajetsQuery : $trajetsQuery->whereIn('trajets.id', $servedTrajetIds);
    }

    /**
     * The départs this amicale's site offers, each with the name it is shown under (pivot custom_name) and its
     * special ticket price. The site offers only these départs.
     */
    public function departs(): BelongsToMany
    {
        return $this->belongsToMany(Depart::class, 'amicale_depart')->withPivot('custom_name', 'special_ticket_price');
    }

    /**
     * The départs chosen for the given trajet, keyed by départ id.
     *
     * @return Collection<int, Depart>
     */
    public function chosenDepartsOfTrajet(Trajet $trajet): Collection
    {
        return $this->departs()->where('departs.trajet_id', $trajet->getKey())->get()->keyBy('id');
    }

    public function servesDepart(Depart $depart): bool
    {
        if (! $this->servesTrajet($depart->trajet)) {
            return false;
        }

        return $this->offersDepart($depart, $this->chosenDepartsOfTrajet($depart->trajet));
    }

    /**
     * Whether the amicale's site offers the départ: only the départs the amicale was given are offered (regular or
     * amicale-only alike), so a départ nobody chose for it never shows on its site.
     *
     * @param  Collection<int, Depart>  $chosenDepartsOfTrajet  keyed by départ id
     */
    public function offersDepart(Depart $depart, Collection $chosenDepartsOfTrajet): bool
    {
        return $chosenDepartsOfTrajet->has($depart->getKey());
    }

    /**
     * The special base ticket price (FCFA, before payment fees) agreed for this départ on the amicale's site, or null
     * when the départ keeps its standard price.
     */
    public function specialTicketPriceFor(int $departId): ?int
    {
        $specialTicketPrice = $this->departs()->whereKey($departId)->first()?->pivot->special_ticket_price;

        return $specialTicketPrice === null ? null : (int) $specialTicketPrice;
    }

    /**
     * The name the départ is shown under on this amicale's site: the custom one if set, else its own name.
     */
    public function displayedDepartName(Depart $depart): string
    {
        $customName = $this->departs()->whereKey($depart->getKey())->first()?->pivot->custom_name;

        return filled($customName) ? $customName : (string) $depart->name;
    }

    public function bookings(): HasMany
    {
        return $this->hasMany(Booking::class);
    }

    /**
     * The commissions the amicale earned (see AmbassadorEarning: amicales share the ambassadors' ledger).
     */
    public function earnings(): HasMany
    {
        return $this->hasMany(AmbassadorEarning::class);
    }

    /**
     * What the company already paid the amicale, newest first.
     */
    public function payouts(): HasMany
    {
        return $this->hasMany(AmbassadorPayout::class)->latest('paid_at')->latest('id');
    }

    /**
     * Public URL of the amicale's logo, relative to the host being browsed so it loads on every site domain.
     */
    public function getLogoUrlAttribute(): ?string
    {
        return $this->logo_path ? asset('storage/'.$this->logo_path) : null;
    }

    /**
     * Why this amicale's account may not use its space right now, or null when it may.
     */
    public function accessRejectionMessage(): ?string
    {
        return $this->is_active ? null : "L'accès de votre amicale est désactivé. Contactez Globe One Transports.";
    }
}
