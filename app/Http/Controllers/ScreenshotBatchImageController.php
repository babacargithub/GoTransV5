<?php

namespace App\Http\Controllers;

use App\Models\ScreenshotBatch;
use App\Services\ScreenshotBatchService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

/**
 * Streams one screenshot of a batch. Screenshots are private (they show group members' names and numbers), so
 * they are only reachable here, by the agent who submitted the batch.
 */
class ScreenshotBatchImageController extends Controller
{
    public function download(ScreenshotBatch $screenshotBatch, ScreenshotBatchService $screenshotBatchService): BinaryFileResponse
    {
        abort_unless($screenshotBatch->isViewableBy(auth()->user()), 404);
        abort_if($screenshotBatch->file_count === 0, 404);

        $zipFilePath = $screenshotBatchService->createZipOfBatchImages($screenshotBatch);

        return response()
            ->download($zipFilePath, Str::slug($screenshotBatch->note ?? 'captures-ecran').'.zip')
            ->deleteFileAfterSend();
    }

    /**
     * Sends the ticked batches as one zip, one folder per batch. The temporary zip never stays on the server:
     * it is deleted once sent, or right away when it cannot be built.
     */
    public function downloadSelection(Request $request, ScreenshotBatchService $screenshotBatchService): BinaryFileResponse
    {
        $validated = $request->validate([
            'batches' => ['required', 'array', 'max:'.ScreenshotBatchService::MAXIMUM_BATCHES_PER_DOWNLOAD],
            'batches.*' => ['required', 'uuid'],
        ]);

        $batches = ScreenshotBatch::query()
            ->viewableBy($request->user())
            ->whereIn('uuid', $validated['batches'])
            ->where('file_count', '>', 0)
            ->orderBy('id')
            ->get();

        abort_if($batches->isEmpty(), 404);
        abort_if($batches->sum('file_count') > ScreenshotBatchService::MAXIMUM_IMAGES_PER_DOWNLOAD, 422, 'Trop d\'images pour un seul téléchargement.');

        $zipFilePath = tempnam(sys_get_temp_dir(), 'screenshot-batches-');

        try {
            $exportedCounts = $screenshotBatchService->exportBatchesToZip($batches, $zipFilePath);
            abort_if($exportedCounts['imageCount'] === 0, 404);
        } catch (Throwable $exportFailure) {
            File::delete($zipFilePath);

            throw $exportFailure;
        }

        return response()
            ->download($zipFilePath, 'captures-ecran-'.now()->format('Y-m-d_His').'.zip')
            ->deleteFileAfterSend();
    }

    public function show(ScreenshotBatch $screenshotBatch, string $fileName, ScreenshotBatchService $screenshotBatchService): BinaryFileResponse
    {
        abort_unless($screenshotBatch->isViewableBy(auth()->user()), 404);

        $imagePath = $screenshotBatchService->imagePath($screenshotBatch, $fileName);
        $disk = Storage::disk(ScreenshotBatchService::DISK);

        abort_unless($disk->exists($imagePath), 404);

        return response()->file($disk->path($imagePath));
    }
}
