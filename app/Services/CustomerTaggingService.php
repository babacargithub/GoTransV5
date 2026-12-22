<?php

namespace App\Services;

use App\Jobs\SendLoyaltyRecognitionSmsJob;
use App\Models\Customer;
use App\Models\CustomerTag;
use App\Models\P37CohortMember;
use Illuminate\Support\Facades\DB;

/**
 * Attaches the automatic customer tags: "P37" (UGB student cohort, matched on phone number) and
 * "Clients fidèle" (5 ticketed bookings). Tags are only ever added here, never removed, and
 * every method is idempotent so it can run after each booking and each payment.
 */
class CustomerTaggingService
{
    /**
     * Runs every automatic tag rule for one customer. The loyalty SMS is the last step, sent by a delayed
     * job so it never lands together with the ticket payment SMS of the booking that made the customer loyal.
     */
    public function tagCustomer(Customer $customer): void
    {
        $this->attachP37TagIfInCohort($customer);

        if ($this->attachLoyalCustomerTagIfEligible($customer)) {
            SendLoyaltyRecognitionSmsJob::dispatch($customer->id)
                ->delay(now()->addSeconds(SendLoyaltyRecognitionSmsJob::DELAY_AFTER_TICKET_PAYMENT_SMS_IN_SECONDS));
        }
    }

    public function attachP37TagIfInCohort(Customer $customer): bool
    {
        $isInCohort = P37CohortMember::query()
            ->where('phone_number', substr((string) $customer->phone_number, -9))
            ->exists();

        return $isInCohort && $this->attachTag($customer, $this->p37Tag());
    }

    /**
     * @return bool true only when the tag was attached by this call (the customer just became loyal)
     */
    public function attachLoyalCustomerTagIfEligible(Customer $customer): bool
    {
        $loyalCustomerTag = $this->loyalCustomerTag();

        if ($customer->tags()->whereKey($loyalCustomerTag->getKey())->exists()) {
            return false;
        }

        $ticketedBookingsCount = $customer->bookings()->whereNotNull('ticket_id')->count();

        return $ticketedBookingsCount >= CustomerTag::LOYAL_CUSTOMER_BOOKINGS_THRESHOLD
            && $this->attachTag($customer, $loyalCustomerTag);
    }

    /**
     * Tags every existing customer whose phone number is in the imported cohort list and who is not
     * tagged yet. Matches on the last 9 digits, like the rest of the app.
     *
     * @return int number of customers newly tagged
     */
    public function attachP37TagToExistingCustomers(): int
    {
        $p37Tag = $this->p37Tag();
        $newlyTaggedCount = 0;

        Customer::query()
            ->whereIn(DB::raw('RIGHT(phone_number, 9)'), P37CohortMember::query()->select('phone_number'))
            ->whereDoesntHave('tags', fn ($query) => $query->whereKey($p37Tag->getKey()))
            ->chunkById(500, function ($customers) use ($p37Tag, &$newlyTaggedCount): void {
                foreach ($customers as $customer) {
                    $newlyTaggedCount += (int) $this->attachTag($customer, $p37Tag);
                }
            });

        return $newlyTaggedCount;
    }

    private function attachTag(Customer $customer, CustomerTag $tag): bool
    {
        return $customer->tags()->syncWithoutDetaching([$tag->getKey()])['attached'] !== [];
    }

    private function p37Tag(): CustomerTag
    {
        return CustomerTag::firstOrCreate(
            ['name' => CustomerTag::P37_NAME],
            ['color' => CustomerTag::P37_COLOR],
        );
    }

    private function loyalCustomerTag(): CustomerTag
    {
        return CustomerTag::firstOrCreate(
            ['name' => CustomerTag::LOYAL_CUSTOMER_NAME],
            ['color' => CustomerTag::DEFAULT_COLOR],
        );
    }
}
