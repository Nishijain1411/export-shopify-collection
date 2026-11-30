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

class DownloadAndProcessShopifyBulkResultJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public array $backoff = [15, 60, 180];
    public int $timeout = 900;

    /**
     * @param string|null $bulkOperationId
     * @param string|null $downloadUrl
     * @param string|null $type 'collections', 'blogs', or null to auto-detect
     * @param bool $persistToDb
     * @param bool $exportToCsv
     */
    public function __construct(
        public ?string $bulkOperationId = null,
        public ?string $downloadUrl = null,
        public ?string $type = null,
        public bool $persistToDb = true,
        public bool $exportToCsv = true
    ) {
    }

    public function handle(ShopifyBulkExporter $exporter): void
    {
        Log::info("Handling bulk operation result job", [
            'operation_id' => $this->bulkOperationId,
            'download_url_provided' => !empty($this->downloadUrl),
            'type' => $this->type,
            'attempt' => $this->attempts(),
        ]);

        $url = $this->downloadUrl;

        // If URL wasn't directly in the webhook payload, query Shopify for currentBulkOperation
        if (empty($url)) {
            $operation = $exporter->getCurrentBulkOperation();
            if (!$operation) {
                throw new ShopifyBulkOperationException("Could not retrieve current bulk operation details from Shopify.");
            }

            if (($operation['status'] ?? '') !== 'COMPLETED') {
                $status = $operation['status'] ?? 'UNKNOWN';
                $errorCode = $operation['errorCode'] ?? 'UNKNOWN';
                throw new ShopifyBulkOperationException("Bulk operation {$status}: {$errorCode}");
            }

            $url = $operation['url'] ?? null;
        }

        if (empty($url)) {
            Log::info("Bulk operation finished with 0 records (download URL is null/empty).");
            return;
        }

        // Download JSONL
        $filePath = $exporter->downloadResult($url);

        // Detect type if not provided
        $type = $this->type;
        if (empty($type)) {
            $type = $this->detectTypeFromJsonl($exporter, $filePath);
            Log::info("Auto-detected bulk operation type: {$type}");
        }

        if ($this->persistToDb) {
            if ($type === 'collections') {
                $exporter->persistCollections($filePath);
            } elseif ($type === 'blogs') {
                $exporter->persistBlogs($filePath);
            } else {
                Log::warning("Unknown bulk operation type '{$type}', skipping DB persistence.");
            }
        }

        if ($this->exportToCsv) {
            if ($type === 'collections') {
                $exporter->exportCollectionsToCsv($filePath);
            } elseif ($type === 'blogs') {
                $exporter->exportBlogsToCsv($filePath);
            } else {
                Log::warning("Unknown bulk operation type '{$type}', skipping CSV export.");
            }
        }

        Log::info("Successfully processed bulk result for type {$type}");
    }

    /**
     * Inspect the first record in the JSONL to detect whether it's collections or blogs.
     */
    protected function detectTypeFromJsonl(ShopifyBulkExporter $exporter, string $filePath): string
    {
        foreach ($exporter->streamJsonl($filePath) as $record) {
            $id = (string) ($record['id'] ?? $record['__parentId'] ?? '');
            if (str_contains($id, '/Collection/') || str_contains($id, '/Product/')) {
                return 'collections';
            }
            if (str_contains($id, '/Blog/') || str_contains($id, '/Article/')) {
                return 'blogs';
            }
        }

        return 'collections';
    }

    public function failed(Throwable $exception): void
    {
        Log::error("DownloadAndProcessShopifyBulkResultJob permanently failed", [
            'operation_id' => $this->bulkOperationId,
            'exception' => $exception->getMessage(),
            'trace' => $exception->getTraceAsString(),
        ]);
    }
}
