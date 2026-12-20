<?php

namespace App\Jobs;

use App\Models\Customer;
use App\Services\CustomerTaggingService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Applies the automatic customer tags (P37 cohort, loyal customer) after a booking is created
 * or its ticket is paid. Dispatched from BookingObserver, so every booking channel is covered.
 * Never throws: tagging must not fail or delay a booking or a ticket sale.
 */
class SyncCustomerTagsJob implements ShouldQueue
{
    use Queueable;

    public function __construct(private readonly int $customerId) {}

    public function handle(CustomerTaggingService $customerTaggingService): void
    {
        try {
            $customer = Customer::find($this->customerId);

            if ($customer !== null) {
                $customerTaggingService->tagCustomer($customer);
            }
        } catch (Throwable $exception) {
            Log::error("Automatic tagging failed for customer #{$this->customerId}: {$exception->getMessage()}");
        }
    }
}
