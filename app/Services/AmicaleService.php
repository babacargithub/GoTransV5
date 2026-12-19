<?php

namespace App\Services;

use App\Enums\AmicalePartnershipType;
use App\Http\Middleware\CachePublicHtmlResponse;
use App\Models\Amicale;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Back-office management of amicales and the resolution of the amicale a website host belongs to.
 * Callers are responsible for checking permissions before invoking a mutation.
 */
class AmicaleService
{
    /**
     * The active amicale whose subdomain of the public website is the given host, if any.
     */
    public function findActiveAmicaleByHost(string $host): ?Amicale
    {
        $publicWebsiteDomain = config('app.public_website_domain');
        $subdomainSuffix = '.'.$publicWebsiteDomain;

        if (! Str::endsWith($host, $subdomainSuffix)) {
            return null;
        }

        $slug = Str::beforeLast($host, $subdomainSuffix);

        return Amicale::query()->where('slug', $slug)->where('is_active', true)->first();
    }

    /**
     * Create an amicale together with the user account its managers log in with.
     *
     * @param  array{name: string, slug: string, welcome_message: ?string, partnership_type: AmicalePartnershipType, commission_per_ticket: int, bonus_amount: int}  $amicaleAttributes
     * @param  array{username: string, password: string}  $accountCredentials
     * @param  array<int, int>  $servedTrajetIds  empty = the amicale's site offers every trajet
     */
    public function createAmicaleWithAdminAccount(array $amicaleAttributes, array $accountCredentials, array $servedTrajetIds = []): Amicale
    {
        return DB::transaction(function () use ($amicaleAttributes, $accountCredentials, $servedTrajetIds): Amicale {
            $username = mb_strtolower($accountCredentials['username']);

            // The users table requires a unique email, which amicales are not asked for.
            $userAccount = (new User)->forceFill([
                'name' => $amicaleAttributes['name'],
                'username' => $username,
                'email' => $username.'@users.invalid',
                'password' => $accountCredentials['password'],
                'active' => true,
            ]);
            $userAccount->save();
            $userAccount->assignRole(Amicale::ACCOUNT_ROLE_NAME);

            $amicale = Amicale::create([
                ...$amicaleAttributes,
                'slug' => Str::lower($amicaleAttributes['slug']),
                'is_active' => true,
                'user_account_id' => $userAccount->id,
            ]);
            $this->syncServedTrajets($amicale, $servedTrajetIds);

            return $amicale;
        });
    }

    /**
     * Update the amicale's identity and partnership terms, keep its login account's name in step, and drop its cached
     * public pages. The slug is deliberately not editable: it is the amicale's web address.
     *
     * @param  array{name: string, welcome_message: ?string, partnership_type: AmicalePartnershipType, commission_per_ticket: int, bonus_amount: int}  $amicaleAttributes
     */
    public function updateAmicale(Amicale $amicale, array $amicaleAttributes): void
    {
        DB::transaction(function () use ($amicale, $amicaleAttributes): void {
            $amicale->update($amicaleAttributes);

            $amicale->userAccount?->forceFill(['name' => $amicaleAttributes['name']])->save();
        });

        CachePublicHtmlResponse::flushAll();
    }

    /**
     * Choose the trajets the amicale's site offers (none = all of them) and drop its cached public pages.
     *
     * @param  array<int, int>  $servedTrajetIds
     */
    public function syncServedTrajets(Amicale $amicale, array $servedTrajetIds): void
    {
        $amicale->trajets()->sync($servedTrajetIds);

        CachePublicHtmlResponse::flushAll();
    }

    /**
     * Choose the départs the amicale's site offers, with the optional name each is shown under and the optional special
     * ticket price its bookings pay, and drop its cached public pages. Départs that already left are forgotten, so that
     * choosing none for a trajet lifts its restriction again.
     *
     * @param  array<int, array{custom_name: ?string, special_ticket_price: ?int}>  $settingsByDepartId  chosen départ id => its settings (null/blank = the départ's own name / standard price)
     */
    public function syncServedDeparts(Amicale $amicale, array $settingsByDepartId): void
    {
        $pivotValues = collect($settingsByDepartId)
            ->map(fn (array $settings): array => [
                'custom_name' => filled($settings['custom_name'] ?? null) ? trim($settings['custom_name']) : null,
                'special_ticket_price' => filled($settings['special_ticket_price'] ?? null) ? (int) $settings['special_ticket_price'] : null,
            ])
            ->all();

        DB::transaction(function () use ($amicale, $pivotValues): void {
            $amicale->departs()->sync($pivotValues);
        });

        CachePublicHtmlResponse::flushAll();
    }

    /**
     * Replace the amicale's logo (the previous file is deleted) and drop its cached public pages.
     */
    public function replaceLogo(Amicale $amicale, UploadedFile $logoFile): void
    {
        $previousLogoPath = $amicale->logo_path;

        $amicale->update(['logo_path' => $logoFile->store('amicale-logos', 'public')]);

        $this->deleteLogoFile($previousLogoPath);
        CachePublicHtmlResponse::flushAll();
    }

    public function removeLogo(Amicale $amicale): void
    {
        $previousLogoPath = $amicale->logo_path;

        $amicale->update(['logo_path' => null]);

        $this->deleteLogoFile($previousLogoPath);
        CachePublicHtmlResponse::flushAll();
    }

    private function deleteLogoFile(?string $logoPath): void
    {
        if ($logoPath !== null) {
            Storage::disk('public')->delete($logoPath);
        }
    }

    public function setActive(Amicale $amicale, bool $isActive): void
    {
        $amicale->update(['is_active' => $isActive]);
    }
}
