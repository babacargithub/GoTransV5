<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\Customer;
use App\Models\CustomerDiscount;
use App\Models\Ticket;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Deducts the discounts saved for a customer from the price of their next ticket.
 *
 * Every available discount of the customer applies (oldest first), but a ticket is never discounted below
 * MINIMUM_PAYABLE_PRICE: a discount that does not fit entirely is still consumed (its excess is lost), so it
 * can never pile up. Pricing only reads ({@see deductionFor}); the discounts are marked used by {@see consumeFor}
 * once a ticket has really been paid, never when a payment is merely requested.
 */
class CustomerDiscountService
{
    /** A discounted ticket always costs at least this much (a free ticket goes through "Offrir le billet"). */
    public const MINIMUM_PAYABLE_PRICE = 100;

    /**
     * How much would be deducted from a ticket of this price for this customer, without touching anything.
     */
    public function totalDeductionFor(?Customer $customer, int $priceBeforeDiscounts): int
    {
        return array_sum(array_column($this->deductionPlanFor($customer, $priceBeforeDiscounts), 'applied_amount'));
    }

    /**
     * Which discounts would be deducted from a ticket of this price for this customer, and how much of each.
     *
     * @return list<array{discount: CustomerDiscount, applied_amount: int}>
     */
    public function deductionPlanFor(?Customer $customer, int $priceBeforeDiscounts): array
    {
        return $this->planDeduction($this->availableDiscountsOf($customer), $priceBeforeDiscounts);
    }

    /**
     * @return Collection<int, CustomerDiscount>
     */
    public function availableDiscountsOf(?Customer $customer): Collection
    {
        if ($customer === null) {
            return new Collection;
        }

        return CustomerDiscount::query()
            ->available()
            ->where('customer_id', $customer->id)
            ->orderBy('id')
            ->get();
    }

    /**
     * Marks as used the discounts that were deducted from this paid ticket and returns the amount deducted. Locks the
     * customer's discounts so two simultaneous payments can never spend the same discount, and does nothing when this
     * ticket already consumed some (the same payment notified twice).
     *
     * @param  int  $priceBeforeDiscounts  The ticket price before any customer discount.
     */
    public function consumeFor(Booking $booking, Ticket $ticket, int $priceBeforeDiscounts): int
    {
        return DB::transaction(function () use ($booking, $ticket, $priceBeforeDiscounts): int {
            if (CustomerDiscount::query()->where('used_on_ticket_id', $ticket->id)->exists()) {
                return 0;
            }

            $lockedAvailableDiscounts = CustomerDiscount::query()
                ->available()
                ->where('customer_id', $booking->customer_id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $totalDeducted = 0;
            foreach ($this->planDeduction($lockedAvailableDiscounts, $priceBeforeDiscounts) as $plannedDeduction) {
                $plannedDeduction['discount']->update([
                    'used_at' => now(),
                    'used_on_booking_id' => $booking->id,
                    'used_on_ticket_id' => $ticket->id,
                    'applied_amount' => $plannedDeduction['applied_amount'],
                ]);
                $totalDeducted += $plannedDeduction['applied_amount'];
            }

            return $totalDeducted;
        });
    }

    /**
     * @param  Collection<int, CustomerDiscount>  $availableDiscounts  Oldest first.
     * @return list<array{discount: CustomerDiscount, applied_amount: int}>
     */
    private function planDeduction(Collection $availableDiscounts, int $priceBeforeDiscounts): array
    {
        $deductibleRoom = $priceBeforeDiscounts - self::MINIMUM_PAYABLE_PRICE;
        $plannedDeductions = [];

        foreach ($availableDiscounts as $discount) {
            if ($deductibleRoom <= 0) {
                break;
            }

            $appliedAmount = min((int) $discount->amount, $deductibleRoom);
            $plannedDeductions[] = ['discount' => $discount, 'applied_amount' => $appliedAmount];
            $deductibleRoom -= $appliedAmount;
        }

        return $plannedDeductions;
    }
}
