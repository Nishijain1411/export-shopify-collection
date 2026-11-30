<?php

namespace App\Jobs;

use App\Exceptions\ShopifyBulkOperationException;
use App\Services\ShopifyBulkExporter;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

class ProcessShopifyBulkExportJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * The number of times the job may be attempted.
     */
    public int $tries = 3;

    /**
     * The number of seconds to wait before retrying the job (exponential backoff).
     */
    public array $backoff = [15, 60, 180];

    /**
     * The number of seconds the job can run before timing out.
     */
    public int $timeout = 900;

    /**
     * Create a new job instance.
     *
     * @param string $type 'collections', 'blogs', or 'all'
     * @param bool $persistToDb
     * @param bool $exportToCsv
     */
    public function __construct(
        public string $type = 'all',
        public bool $persistToDb = true,
        public bool $exportToCsv = true
    ) {
    }

    /**
     * Execute the job.
     */
    public function handle(ShopifyBulkExporter $exporter): void
    {
        $types = strtolower($this->type) === 'all' ? ['collections', 'blogs'] : [strtolower($this->type)];

        Log::info("Starting queued Shopify bulk export job", [
            'type' => $this->type,
            'types_to_run' => $types,
            'persist_db' => $this->persistToDb,
            'export_csv' => $this->exportToCsv,
            'attempt' => $this->attempts(),
        ]);

        foreach ($types as $type) {
            $this->executeExportForType($exporter, $type);
        }

        Log::info("Completed queued Shopify bulk export job for type {$this->type}");
    }

    /**
     * Execute full export lifecycle for a single type.
     */
    protected function executeExportForType(ShopifyBulkExporter $exporter, string $type): void
    {
        Log::info("Initiating export step for {$type}");

        // 1. Start bulk operation in Shopify
        try {
            $operation = $exporter->startExport($type);
        } catch (ShopifyBulkOperationException $e) {
            // Check if already in progress
            if (str_contains(strtolower($e->getMessage()), 'already in progress')) {
                Log::warning("A bulk operation is already in progress. Checking current operation...");
                $operation = $exporter->getCurrentBulkOperation();
            } else {
                throw $e;
            }
        }

        $operationId = $operation['id'] ?? null;
        Log::info("Polling bulk operation until completion for {$type}", ['operation_id' => $operationId]);

        // 2. Poll until Shopify finishes preparing the JSONL data
        $completedOperation = $exporter->pollUntilComplete(
            $type,
            pollIntervalSeconds: 5,
            maxWaitSeconds: 600,
            onProgress: function (array $op) use ($type) {
                Log::debug("Bulk operation polling for {$type}", [
                    'status' => $op['status'] ?? null,
                    'object_count' => $op['objectCount'] ?? 0,
                ]);
            }
        );

        $url = $completedOperation['url'] ?? null;
        if (empty($url)) {
            Log::info("Shopify bulk operation for {$type} produced 0 records (url is null/empty).");
            return;
        }

        // 3. Download JSONL file
        $filePath = $exporter->downloadResult($url);

        // 4. Persistence
        if ($this->persistToDb) {
            if ($type === 'collections') {
                $exporter->persistCollections($filePath);
            } elseif ($type === 'blogs') {
                $exporter->persistBlogs($filePath);
            }
        }

        // 5. CSV export
        if ($this->exportToCsv) {
            if ($type === 'collections') {
                $exporter->exportCollectionsToCsv($filePath);
            } elseif ($type === 'blogs') {
                $exporter->exportBlogsToCsv($filePath);
            }
        }

        Log::info("Successfully processed export for {$type}");
    }

    /**
     * Handle a job failure.
     */
    public function failed(Throwable $exception): void
    {
        Log::error("ProcessShopifyBulkExportJob permanently failed", [
            'type' => $this->type,
            'exception' => $exception->getMessage(),
            'trace' => $exception->getTraceAsString(),
        ]);
    }
}
