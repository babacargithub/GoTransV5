<?php

namespace App\Services;

use App\Models\Booking;
use Illuminate\Database\Eloquent\Builder;

/**
 * Backs the "Format de contact" export: lets back-office users copy the phone
 * numbers of a départ's (or a single bus's) customers, filtered by point de
 * départ, to paste into a messaging app for bulk texts (ETAs, embouteillages...).
 */
class ContactExportService
{
    /**
     * Point de départ filter options, each with its booking count, scoped to a
     * départ or — when $busId is given — a single bus of that départ. Only
     * point de départs that actually have a booking are offered.
     *
     * @return array<int, array{id: int, name: string, bookingsCount: int}>
     */
    public function pointDepFilterOptions(int $departId, ?int $busId): array
    {
        return $this->scopedBookingsQuery($departId, $busId)
            ->join('point_deps', 'bookings.point_dep_id', '=', 'point_deps.id')
            ->selectRaw('point_deps.id as id, point_deps.name as name, COUNT(bookings.id) as bookingsCount')
            ->groupBy('point_deps.id', 'point_deps.name')
            ->orderBy('point_deps.id')
            ->get()
            ->map(fn ($row): array => [
                'id' => (int) $row->id,
                'name' => (string) $row->name,
                'bookingsCount' => (int) $row->bookingsCount,
            ])
            ->all();
    }

    /**
     * Distinct customer phone numbers of the bookings on the selected point de
     * départs, scoped to a départ or a single bus, normalized to the local
     * 9-digit form (no country code) to match how numbers are keyed everywhere
     * else in the app (e.g. NotificationService's substr(-9) SMS lookups).
     *
     * @param  array<int, int>  $pointDepIds
     * @return array<int, string>
     */
    public function phoneNumbers(int $departId, ?int $busId, array $pointDepIds): array
    {
        if ($pointDepIds === []) {
            return [];
        }

        return $this->normalizePhoneNumbers(
            $this->scopedBookingsQuery($departId, $busId)
                ->whereIn('point_dep_id', $pointDepIds)
                ->with('customer')
                ->get()
                ->map(fn (Booking $booking): ?string => $booking->customer?->phone_number)
        );
    }

    /**
     * The "Format de contact" normalisation, shared with every list that offers it (bookings, waiting list):
     * blanks dropped, local 9-digit form, duplicates removed.
     *
     * @param  iterable<int, string|int|null>  $rawPhoneNumbers
     * @return array<int, string>
     */
    public function normalizePhoneNumbers(iterable $rawPhoneNumbers): array
    {
        return collect($rawPhoneNumbers)
            ->filter()
            ->map(fn ($phoneNumber): string => substr((string) $phoneNumber, -9))
            ->unique()
            ->values()
            ->all();
    }

    /**
     * The text pasted into a messaging app: the numbers separated by commas.
     *
     * @param  array<int, string>  $phoneNumbers
     */
    public function formatForCopy(array $phoneNumbers): string
    {
        return implode(',', $phoneNumbers);
    }

    /**
     * @return Builder<Booking>
     */
    private function scopedBookingsQuery(int $departId, ?int $busId): Builder
    {
        return Booking::query()
            ->where('depart_id', $departId)
            ->when($busId !== null, fn (Builder $query): Builder => $query->where('bus_id', $busId));
    }
}
