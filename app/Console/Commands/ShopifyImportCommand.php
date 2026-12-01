<?php

namespace App\Console\Commands;

use App\Exceptions\ShopifyBulkOperationException;
use App\Jobs\ProcessShopifyBulkImportJob;
use App\Services\ShopifyBulkImporter;
use Illuminate\Console\Command;

class ShopifyImportCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'shopify:import
                            {type=all : Import type: collections, blogs, or all}
                            {--collections-csv= : Path to collections CSV (defaults to latest in storage/app/shopify)}
                            {--products-csv= : Path to collection products CSV (defaults to matching/latest in storage/app/shopify)}
                            {--blogs-csv= : Path to blogs CSV (defaults to latest in storage/app/shopify)}
                            {--articles-csv= : Path to articles CSV (defaults to matching/latest in storage/app/shopify)}
                            {--resolve-handles : Resolve product handles to target store Product GIDs via GraphQL}
                            {--to-db : Import CSV records into local database tables instead of pushing to Shopify}
                            {--dry-run : Generate bulk mutation JSONL files locally without uploading or mutating Shopify}
                            {--queue : Dispatch import as a queued background job}
                            {--status : Check status of the current Shopify bulk MUTATION operation and exit}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Bulk import Shopify collections (with products) and blogs (with articles) from CSV files';

    /**
     * Execute the console command.
     */
    public function handle(ShopifyBulkImporter $importer): int
    {
        $this->components->info('Shopify Bulk Importer');
        $this->line("Store: <comment>{$importer->getStore()}</comment>");
        $this->line("API Version: <comment>{$importer->getApiVersion()}</comment>");

        if ($this->option('status')) {
            return $this->showMutationStatus($importer);
        }

        $type = strtolower((string) $this->argument('type'));
        if (!in_array($type, ['collections', 'blogs', 'all'], true)) {
            $this->components->error("Invalid import type '{$type}'. Allowed: collections, blogs, all.");
            return self::FAILURE;
        }

        $collectionsCsv = $this->option('collections-csv') ?: null;
        $productsCsv = $this->option('products-csv') ?: null;
        $blogsCsv = $this->option('blogs-csv') ?: null;
        $articlesCsv = $this->option('articles-csv') ?: null;
        $resolveHandles = (bool) $this->option('resolve-handles');
        $toDb = (bool) $this->option('to-db');
        $dryRun = (bool) $this->option('dry-run');

        if ($this->option('queue')) {
            if ($dryRun) {
                $this->components->warn('--dry-run is ignored when dispatching to --queue.');
            }

            ProcessShopifyBulkImportJob::dispatch(
                type: $type,
                collectionsCsvPath: $collectionsCsv,
                productsCsvPath: $productsCsv,
                blogsCsvPath: $blogsCsv,
                articlesCsvPath: $articlesCsv,
                resolveProductHandles: $resolveHandles,
                toDb: $toDb
            );

            $this->components->info("Import job for '{$type}' successfully dispatched to the queue.");
            $this->line('Run <comment>php artisan queue:work --timeout=900</comment> to process it.');
            return self::SUCCESS;
        }

        $typesToRun = $type === 'all' ? ['collections', 'blogs'] : [$type];

        if ($toDb) {
            return $this->runDatabaseImport($importer, $typesToRun, $collectionsCsv, $productsCsv, $blogsCsv, $articlesCsv);
        }

        foreach ($typesToRun as $currentType) {
            $this->newLine();
            $this->components->twoColumnDetail("<fg=yellow;options=bold>Starting Shopify bulk import for: {$currentType}</>");

            try {
                if ($currentType === 'collections') {
                    $result = $importer->importCollectionsFromCsv(
                        collectionsCsvPath: $collectionsCsv,
                        productsCsvPath: $productsCsv,
                        resolveProductHandles: $resolveHandles,
                        dryRun: $dryRun,
                        onProgress: function () {
                            $this->output->write('.');
                        }
                    );
                    if (!$dryRun) {
                        $this->newLine();
                    }
                    $this->renderCollectionsSummary($result);
                } else {
                    $result = $importer->importBlogsFromCsv(
                        blogsCsvPath: $blogsCsv,
                        articlesCsvPath: $articlesCsv,
                        dryRun: $dryRun,
                        onProgress: function () {
                            $this->output->write('.');
                        }
                    );
                    if (!$dryRun) {
                        $this->newLine();
                    }
                    $this->renderBlogsSummary($result);
                }
            } catch (ShopifyBulkOperationException $e) {
                $this->newLine();
                $this->components->error("Shopify Bulk Import Error ({$currentType}): " . $e->getMessage());
                return self::FAILURE;
            } catch (\Throwable $e) {
                $this->newLine();
                $this->components->error("Unexpected Error ({$currentType}): " . $e->getMessage());
                return self::FAILURE;
            }
        }

        $this->newLine();
        $this->components->info($dryRun ? 'Dry-run completed. JSONL variable files generated locally.' : 'All requested Shopify bulk imports completed.');

        return self::SUCCESS;
    }

    protected function runDatabaseImport(
        ShopifyBulkImporter $importer,
        array $typesToRun,
        ?string $collectionsCsv,
        ?string $productsCsv,
        ?string $blogsCsv,
        ?string $articlesCsv
    ): int {
        $colCsv = in_array('collections', $typesToRun, true) ? ($collectionsCsv ?: $importer->findLatestCsv('collections')) : null;
        $prodCsv = in_array('collections', $typesToRun, true) ? ($productsCsv ?: $importer->findLatestCsv('collection_products')) : null;
        $bCsv = in_array('blogs', $typesToRun, true) ? ($blogsCsv ?: $importer->findLatestCsv('blogs')) : null;
        $aCsv = in_array('blogs', $typesToRun, true) ? ($articlesCsv ?: $importer->findLatestCsv('articles')) : null;

        try {
            $counts = $importer->importCsvToDatabase($colCsv, $prodCsv, $bCsv, $aCsv);
            $this->components->info('CSV records imported into local database:');
            $this->line("  - Collections upserted: <info>{$counts['collections']}</info>");
            $this->line("  - Collection products upserted: <info>{$counts['products']}</info>");
            $this->line("  - Blogs upserted: <info>{$counts['blogs']}</info>");
            $this->line("  - Articles upserted: <info>{$counts['articles']}</info>");
            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->components->error('Database CSV import failed: ' . $e->getMessage());
            return self::FAILURE;
        }
    }

    protected function renderCollectionsSummary(array $result): void
    {
        $this->line('Collections CSV: <comment>' . ($result['collections_csv'] ?? 'N/A') . '</comment>');
        if (!empty($result['products_csv'])) {
            $this->line('Products CSV: <comment>' . $result['products_csv'] . '</comment>');
        }
        $this->line('Generated JSONL: <comment>' . ($result['jsonl_path'] ?? 'N/A') . '</comment>');
        $this->line('Records prepared: <info>' . ($result['records_count'] ?? 0) . '</info> (skipped: ' . ($result['skipped_count'] ?? 0) . ')');

        if (($result['status'] ?? '') === 'completed' && !empty($result['result'])) {
            $summary = $result['result'];
            $this->line("Shopify succeeded: <info>{$summary['succeeded_count']}</info> | Errors: <comment>{$summary['error_count']}</comment>");
            $this->renderMutationErrors($summary['errors'] ?? []);
        }
    }

    protected function renderBlogsSummary(array $result): void
    {
        $this->line('Blogs CSV: <comment>' . ($result['blogs_csv'] ?? 'N/A') . '</comment>');
        if (!empty($result['articles_csv'])) {
            $this->line('Articles CSV: <comment>' . $result['articles_csv'] . '</comment>');
        }

        $blogs = $result['blogs'] ?? [];
        $this->line('Blogs JSONL: <comment>' . ($blogs['jsonl_path'] ?? 'N/A') . '</comment> (prepared: ' . ($blogs['records_count'] ?? 0) . ')');
        if (!empty($blogs['result']) && ($result['status'] ?? '') === 'completed') {
            $this->line("Blogs succeeded: <info>{$blogs['result']['succeeded_count']}</info> | Errors: <comment>{$blogs['result']['error_count']}</comment>");
            $this->renderMutationErrors($blogs['result']['errors'] ?? []);
        }

        if (!empty($result['articles'])) {
            $articles = $result['articles'];
            $this->line('Articles JSONL: <comment>' . ($articles['jsonl_path'] ?? 'N/A') . '</comment> (prepared: ' . ($articles['records_count'] ?? 0) . ', skipped: ' . ($articles['skipped_count'] ?? 0) . ')');
            if (!empty($articles['result']) && ($result['status'] ?? '') === 'completed') {
                $this->line("Articles succeeded: <info>{$articles['result']['succeeded_count']}</info> | Errors: <comment>{$articles['result']['error_count']}</comment>");
                $this->renderMutationErrors($articles['result']['errors'] ?? []);
            }
        }
    }

    protected function renderMutationErrors(array $errors): void
    {
        if (empty($errors)) {
            return;
        }

        $this->components->warn('First reported Shopify userErrors:');
        foreach (array_slice($errors, 0, 5) as $err) {
            $this->line('  - Line ' . ($err['line'] ?? '?') . ': ' . json_encode($err));
        }
    }

    protected function showMutationStatus(ShopifyBulkImporter $importer): int
    {
        try {
            $operation = $importer->getCurrentBulkOperation('MUTATION');

            if (!$operation) {
                $this->components->info('No bulk mutation operation is currently active or recorded.');
                return self::SUCCESS;
            }

            $this->components->twoColumnDetail('ID', $operation['id'] ?? 'N/A');
            $this->components->twoColumnDetail('Status', $operation['status'] ?? 'N/A');
            $this->components->twoColumnDetail('Created At', $operation['createdAt'] ?? 'N/A');
            $this->components->twoColumnDetail('Completed At', $operation['completedAt'] ?? 'N/A');
            $this->components->twoColumnDetail('Objects Count', (string) ($operation['objectCount'] ?? '0'));
            $this->components->twoColumnDetail('Result URL', !empty($operation['url']) ? 'Available' : 'None');
            $this->components->twoColumnDetail('Error Code', $operation['errorCode'] ?? 'None');

            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->components->error('Error retrieving mutation status: ' . $e->getMessage());
            return self::FAILURE;
        }
    }
}
