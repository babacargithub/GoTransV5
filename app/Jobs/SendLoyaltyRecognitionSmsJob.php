<?php

namespace App\Jobs;

use App\Models\Customer;
use App\Services\NotificationService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Texts a customer who just became loyal. Dispatched with a delay by CustomerTaggingService: the loyalty
 * tag is attached by the very booking whose ticket payment SMS is sent at the same moment, and two SMS
 * sent to one number at once lose the payment confirmation. Never throws: a messaging problem must not
 * fail anything else.
 */
class SendLoyaltyRecognitionSmsJob implements ShouldQueue
{
    use Queueable;

    /** Gap that lets the ticket payment SMS be delivered before the loyalty thank-you. */
    public const DELAY_AFTER_TICKET_PAYMENT_SMS_IN_SECONDS = 90;

    public function __construct(private readonly int $customerId) {}

    public function handle(NotificationService $notificationService): void
    {
        try {
            $customer = Customer::find($this->customerId);

            if ($customer !== null) {
                $notificationService->notifyCustomerOfLoyaltyRecognition($customer);
            }
        } catch (Throwable $exception) {
            Log::error("Loyalty SMS failed for customer #{$this->customerId}: {$exception->getMessage()}");
        }
    }
}
