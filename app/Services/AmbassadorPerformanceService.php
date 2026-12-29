<?php

namespace App\Services;

use App\Data\Ambassador\AmbassadorBalanceDTO;
use App\Enums\AmbassadorEarningStatus;
use App\Enums\AmbassadorEarningType;
use App\Enums\AmbassadorPayoutStatus;
use App\Enums\AmbassadorStatus;
use App\Models\Ambassador;
use App\Models\AmbassadorEarning;
use App\Models\AmbassadorPayout;
use App\Models\Amicale;
use App\Models\Booking;
use App\Models\Customer;
use App\Models\Trajet;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Read-only queries about an ambassador's earnings and performance. It never writes anything.
 */
class AmbassadorPerformanceService
{
    /**
     * The ambassador's account balance, computed from the earnings ledger in a single query:
     * available = approved earnings, pending = earnings still in their waiting period,
     * total = both together, paid = already received. Cancelled earnings are excluded.
     */
    public function getAccountBalance(Ambassador|Amicale $beneficiary): AmbassadorBalanceDTO
    {
        $beneficiaryColumn = $beneficiary instanceof Amicale ? 'amicale_id' : 'ambassador_id';

        return $this->balanceOfEarnings(AmbassadorEarning::query()->where($beneficiaryColumn, $beneficiary->id));
    }

    /**
     * What is owed to all ambassadors together for the earnings recorded in the period (same available /
     * pending / total / paid breakdown as getAccountBalance()); with a trajet, only the earnings of
     * bookings on its départs.
     */
    public function getAllAmbassadorsBalance(CarbonInterface $periodStart, CarbonInterface $periodEnd, ?Trajet $trajet = null): AmbassadorBalanceDTO
    {
        return $this->balanceOfEarnings(
            AmbassadorEarning::query()
                ->ofAmbassadors()
                ->whereBetween('created_at', [$periodStart, $periodEnd])
                ->when($trajet, fn (Builder $earnings) => $earnings->whereHas(
                    'booking.depart',
                    fn (Builder $departs) => $departs->where('trajet_id', $trajet->id),
                )),
        );
    }

    /**
     * @param  Builder<AmbassadorEarning>  $earningsQuery
     */
    private function balanceOfEarnings(Builder $earningsQuery): AmbassadorBalanceDTO
    {
        $amountsByStatus = $earningsQuery
            ->whereIn('status', [AmbassadorEarningStatus::Approved, AmbassadorEarningStatus::Pending, AmbassadorEarningStatus::Paid])
            ->selectRaw('status, SUM(amount) as total_amount')
            ->groupBy('status')
            ->pluck('total_amount', 'status');

        $availableBalance = (int) ($amountsByStatus[AmbassadorEarningStatus::Approved->value] ?? 0);
        $pendingBalance = (int) ($amountsByStatus[AmbassadorEarningStatus::Pending->value] ?? 0);
        $paidBalance = (int) ($amountsByStatus[AmbassadorEarningStatus::Paid->value] ?? 0);

        return new AmbassadorBalanceDTO(
            totalBalance: $availableBalance + $pendingBalance,
            availableBalance: $availableBalance,
            pendingBalance: $pendingBalance,
            paidBalance: $paidBalance,
        );
    }

    public function countAcquiredCustomers(Ambassador $ambassador): int
    {
        return $ambassador->customersWithActiveBooking()->count();
    }

    /**
     * Bookings made with the ambassador's code by customers they did not acquire themselves (and who are not
     * the ambassador): the bookings a commission-rewarded ambassador earns an existing-customer commission on.
     * Cancelled bookings are not counted.
     */
    public function countExistingCustomerBookings(Ambassador $ambassador): int
    {
        $ambassadorPhoneSuffix = substr((string) $ambassador->phone_number, -9);

        return $ambassador->bookings()
            ->whereHas('customer', fn (Builder $customers) => $customers
                ->where(fn (Builder $notAcquiredByAmbassador) => $notAcquiredByAmbassador
                    ->whereNull('ambassador_id')
                    ->orWhere('ambassador_id', '!=', $ambassador->id))
                ->where('phone_number', 'not like', '%'.$ambassadorPhoneSuffix))
            ->count();
    }

    /**
     * Every active or suspended ambassador with the figures of the back-office statistics page, best first
     * (most new customers, then most existing-customer bookings): new_customers_count, existing_customer_bookings_count,
     * pending_commissions_amount (earned but not yet paid: pending and approved lines) and paid_commissions_amount.
     * Cancelled earnings and bookings are never counted. Ambassadors not rewarded by commission simply have no commissions.
     *
     * The figures come from one grouped query each, whatever the number of ambassadors, instead of subqueries
     * evaluated per ambassador row.
     *
     * @return Collection<int, Ambassador>
     */
    public function getAmbassadorStatistics(): Collection
    {
        $ambassadors = Ambassador::query()
            ->whereIn('status', AmbassadorStatus::payableStatuses())
            ->get();

        $ambassadorIds = $ambassadors->modelKeys();

        $newCustomersCounts = Customer::query()
            ->whereIn('ambassador_id', $ambassadorIds)
            ->whereHas('bookings')
            ->selectRaw('ambassador_id, count(*) as total')
            ->groupBy('ambassador_id')
            ->pluck('total', 'ambassador_id');

        $existingCustomerBookingsCounts = Booking::query()
            ->join('customers', 'customers.id', '=', 'bookings.customer_id')
            ->join('ambassadors', 'ambassadors.id', '=', 'bookings.ambassador_id')
            ->whereIn('bookings.ambassador_id', $ambassadorIds)
            ->whereNull('customers.deleted_at')
            ->where(fn (Builder $notAcquiredByAmbassador) => $notAcquiredByAmbassador
                ->whereNull('customers.ambassador_id')
                ->orWhereColumn('customers.ambassador_id', '!=', 'bookings.ambassador_id'))
            ->whereRaw('right(customers.phone_number, 9) != right(ambassadors.phone_number, 9)')
            ->selectRaw('bookings.ambassador_id, count(*) as total')
            ->groupBy('bookings.ambassador_id')
            ->pluck('total', 'bookings.ambassador_id');

        $commissionAmounts = AmbassadorEarning::query()
            ->whereIn('ambassador_id', $ambassadorIds)
            ->whereIn('status', [AmbassadorEarningStatus::Pending, AmbassadorEarningStatus::Approved, AmbassadorEarningStatus::Paid])
            ->selectRaw('ambassador_id, status, sum(amount) as total')
            ->groupBy('ambassador_id', 'status')
            ->get()
            ->groupBy('ambassador_id');

        return $ambassadors
            ->each(function (Ambassador $ambassador) use ($newCustomersCounts, $existingCustomerBookingsCounts, $commissionAmounts): void {
                $ambassadorCommissions = $commissionAmounts->get($ambassador->id, collect());
                $amountOfStatuses = fn (AmbassadorEarningStatus ...$statuses): int => (int) $ambassadorCommissions
                    ->filter(fn (AmbassadorEarning $earning): bool => in_array($earning->status, $statuses, true))
                    ->sum('total');

                $ambassador->new_customers_count = (int) ($newCustomersCounts[$ambassador->id] ?? 0);
                $ambassador->existing_customer_bookings_count = (int) ($existingCustomerBookingsCounts[$ambassador->id] ?? 0);
                $ambassador->pending_commissions_amount = $amountOfStatuses(AmbassadorEarningStatus::Pending, AmbassadorEarningStatus::Approved);
                $ambassador->paid_commissions_amount = $amountOfStatuses(AmbassadorEarningStatus::Paid);
            })
            ->sortBy([
                ['new_customers_count', 'desc'],
                ['existing_customer_bookings_count', 'desc'],
                ['first_name', 'asc'],
            ])
            ->values();
    }

    public function countSponsoredAmbassadors(Ambassador $ambassador): int
    {
        return $ambassador->sponsoredAmbassadors()->count();
    }

    /**
     * Bookings made with the ambassador's code, newest first, with everything the ambassador space
     * lists for each one (customer, départ, bus, seat, schedule and the commission it earned).
     */
    public function paginateReferredBookings(Ambassador $ambassador, int $perPage = 10): LengthAwarePaginator
    {
        return $ambassador->bookings()
            ->with([
                'customer',
                'depart.trajet',
                'depart.heuresDeparts',
                'bus.heuresDeparts',
                'seat.seat',
                'ambassadorBookingEarning',
            ])
            ->latest()
            ->paginate($perPage);
    }

    /**
     * The earnings ledger of an ambassador or an amicale, newest first, optionally narrowed to one status.
     */
    public function paginateEarnings(Ambassador|Amicale $beneficiary, ?AmbassadorEarningStatus $status = null, int $perPage = 15): LengthAwarePaginator
    {
        return AmbassadorEarning::query()
            ->where($beneficiary instanceof Amicale ? 'amicale_id' : 'ambassador_id', $beneficiary->id)
            ->when($status !== null, fn ($earningsQuery) => $earningsQuery->where('status', $status))
            ->latest('id')
            ->paginate($perPage);
    }

    /**
     * The ambassadors sponsored by this ambassador, each with the number of customers they acquired
     * (acquired_customers_count, the figure the sponsorship threshold is measured on) and whether the
     * sponsorship bonus was already earned for them (sponsorship_bonus_earned).
     */
    public function paginateSponsoredAmbassadorsWithProgress(Ambassador $ambassador, int $perPage = 15): LengthAwarePaginator
    {
        return $ambassador->sponsoredAmbassadors()
            ->withCount(['earnings as acquired_customers_count' => fn ($earningsQuery) => $earningsQuery
                ->where('type', AmbassadorEarningType::Acquisition)
                ->notCancelled()])
            ->withExists(['earningsGeneratedForSponsor as sponsorship_bonus_earned' => fn ($earningsQuery) => $earningsQuery
                ->where('type', AmbassadorEarningType::SponsorshipBonus)
                ->where('ambassador_id', $ambassador->id)
                ->notCancelled()])
            ->latest('id')
            ->paginate($perPage);
    }

    /**
     * The payouts requested for the ambassador, newest first.
     */
    public function paginatePayouts(Ambassador $ambassador, int $perPage = 15): LengthAwarePaginator
    {
        return AmbassadorPayout::query()
            ->where('ambassador_id', $ambassador->id)
            ->latest('id')
            ->paginate($perPage);
    }

    /**
     * Every payout for the back-office payout screen, newest first, optionally narrowed to one status.
     */
    public function paginatePayoutsForBackOffice(?AmbassadorPayoutStatus $status = null, int $perPage = 15): LengthAwarePaginator
    {
        return AmbassadorPayout::query()
            ->with(['ambassador', 'amicale', 'caisse', 'debitedAccount'])
            ->when($status !== null, fn ($payoutsQuery) => $payoutsQuery->where('status', $status))
            ->latest('id')
            ->paginate($perPage);
    }
}
