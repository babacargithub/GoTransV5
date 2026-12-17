<?php

namespace App\Console\Commands;

use App\Models\ScreenshotBatch;
use App\Services\ScreenshotBatchService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('screenshot-batches:export')]
#[Description('Export every screenshot batch into one zip, one folder per batch')]
class ExportScreenshotBatches extends Command
{
    public function handle(ScreenshotBatchService $screenshotBatchService): int
    {
        $zipFilePath = storage_path('app/screenshot-batches-'.now()->format('Y-m-d_His').'.zip');

        $exportedCounts = $screenshotBatchService->exportBatchesToZip(
            ScreenshotBatch::query()->where('file_count', '>', 0)->lazyById(),
            $zipFilePath,
        );

        if ($exportedCounts['imageCount'] === 0) {
            $this->warn('No images to export.');

            return self::SUCCESS;
        }

        $this->info("Exported {$exportedCounts['imageCount']} image(s) from {$exportedCounts['batchCount']} batch(es) to:");
        $this->line($zipFilePath);
        $this->comment('Delete this file once you have copied it: it holds group members\' names and numbers.');

        return self::SUCCESS;
    }
}
