<?php

namespace App\Jobs;

use App\Services\NotificationService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sends one back-office-written SMS to one customer of an incident, used when a message goes to several customers
 * at once so the page does not wait for every SMS. Runs exactly once and never retries: a retry after an
 * unclear failure could text the same customer twice. The outcome of each SMS is kept in the outbound SMS log.
 */
class SendIncidentCustomerSmsJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(private readonly string $phoneNumber, private readonly string $message) {}

    public function handle(NotificationService $notificationService): void
    {
        try {
            $notificationService->sendMessageToPhoneNumber($this->phoneNumber, $this->message);
        } catch (Throwable $exception) {
            Log::error("Incident SMS to {$this->phoneNumber} failed: {$exception->getMessage()}");
        }
    }
}
