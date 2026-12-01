<?php

namespace App\Jobs;

use App\Services\ShopifyBulkImporter;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

class ProcessShopifyBulkImportJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public array $backoff = [15, 60, 180];
    public int $timeout = 900;

    public function __construct(
        public string $type = 'all',
        public ?string $collectionsCsvPath = null,
        public ?string $productsCsvPath = null,
        public ?string $blogsCsvPath = null,
        public ?string $articlesCsvPath = null,
        public bool $resolveProductHandles = false,
        public bool $toDb = false
    ) {
    }

    public function handle(ShopifyBulkImporter $importer): void
    {
        $type = strtolower($this->type);
        $types = $type === 'all' ? ['collections', 'blogs'] : [$type];

        Log::info('Starting queued Shopify bulk import job', [
            'type' => $this->type,
            'types_to_run' => $types,
            'to_db' => $this->toDb,
            'resolve_handles' => $this->resolveProductHandles,
            'attempt' => $this->attempts(),
        ]);

        if ($this->toDb) {
            $collectionsCsv = $this->collectionsCsvPath ?: $importer->findLatestCsv('collections');
            $productsCsv = $this->productsCsvPath ?: $importer->findLatestCsv('collection_products');
            $blogsCsv = $this->blogsCsvPath ?: $importer->findLatestCsv('blogs');
            $articlesCsv = $this->articlesCsvPath ?: $importer->findLatestCsv('articles');

            $counts = $importer->importCsvToDatabase(
                collectionsCsvPath: in_array('collections', $types, true) ? $collectionsCsv : null,
                productsCsvPath: in_array('collections', $types, true) ? $productsCsv : null,
                blogsCsvPath: in_array('blogs', $types, true) ? $blogsCsv : null,
                articlesCsvPath: in_array('blogs', $types, true) ? $articlesCsv : null,
            );

            Log::info('Completed queued CSV-to-database import', $counts);
            return;
        }

        foreach ($types as $currentType) {
            if ($currentType === 'collections') {
                $res = $importer->importCollectionsFromCsv(
                    collectionsCsvPath: $this->collectionsCsvPath,
                    productsCsvPath: $this->productsCsvPath,
                    resolveProductHandles: $this->resolveProductHandles
                );
                Log::info('Completed queued Shopify collections bulk import', $res);
            } elseif ($currentType === 'blogs') {
                $res = $importer->importBlogsFromCsv(
                    blogsCsvPath: $this->blogsCsvPath,
                    articlesCsvPath: $this->articlesCsvPath
                );
                Log::info('Completed queued Shopify blogs bulk import', $res);
            }
        }
    }

    public function failed(Throwable $exception): void
    {
        Log::error('ProcessShopifyBulkImportJob permanently failed', [
            'type' => $this->type,
            'exception' => $exception->getMessage(),
            'trace' => $exception->getTraceAsString(),
        ]);
    }
}
