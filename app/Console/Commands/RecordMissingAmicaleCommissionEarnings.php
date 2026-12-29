<?php

namespace App\Console\Commands;

use App\Enums\AmicalePartnershipType;
use App\Models\Booking;
use App\Services\AmbassadorEarningService;
use Illuminate\Console\Command;
use Throwable;

class RecordMissingAmicaleCommissionEarnings extends Command
{
    protected $signature = 'amicale:record-missing-commission-earnings';

    protected $description = 'Record the commission earnings of paid amicale bookings that have none yet (bookings made before amicales earned through the ledger). Safe to run again.';

    public function handle(AmbassadorEarningService $ambassadorEarningService): int
    {
        $recordedEarningsCount = 0;
        $failedBookingsCount = 0;

        Booking::query()
            ->whereNotNull('ticket_id')
            ->whereHas('amicale', fn ($amicales) => $amicales
                ->where('partnership_type', AmicalePartnershipType::Commission->value)
                ->where('commission_per_ticket', '>', 0))
            ->whereDoesntHave('amicaleEarning')
            ->lazyById()
            ->each(function (Booking $paidBooking) use ($ambassadorEarningService, &$recordedEarningsCount, &$failedBookingsCount): void {
                try {
                    if ($ambassadorEarningService->recordAmicaleCommissionEarning($paidBooking)?->wasRecentlyCreated) {
                        $recordedEarningsCount++;
                    }
                } catch (Throwable $throwable) {
                    $failedBookingsCount++;
                    report($throwable);
                }
            });

        $this->info("{$recordedEarningsCount} earning(s) recorded, {$failedBookingsCount} failed.");

        return $failedBookingsCount === 0 ? self::SUCCESS : self::FAILURE;
    }
}
