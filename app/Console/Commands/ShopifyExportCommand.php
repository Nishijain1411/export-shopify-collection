<?php

namespace App\Console\Commands;

use App\Exceptions\ShopifyBulkOperationException;
use App\Jobs\ProcessShopifyBulkExportJob;
use App\Services\ShopifyBulkExporter;
use Illuminate\Console\Command;

class ShopifyExportCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'shopify:export
                            {type=all : Export type: collections, blogs, or all}
                            {--queue : Dispatch export as a queued background job}
                            {--no-db : Skip persisting to database tables}
                            {--no-csv : Skip exporting to CSV files}
                            {--cancel-active : Cancel any currently running bulk operation before starting}
                            {--status : Check status of the current bulk operation and exit}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Export Shopify collections and blogs in bulk using Shopify Admin GraphQL Bulk Operations API';

    /**
     * Execute the console command.
     */
    public function handle(ShopifyBulkExporter $exporter): int
    {
        $this->components->info("Shopify Bulk Exporter");
        $this->line("Store: <comment>{$exporter->getStore()}</comment>");
        $this->line("API Version: <comment>{$exporter->getApiVersion()}</comment>");

        // 1. Status check only
        if ($this->option('status')) {
            return $this->showStatus($exporter);
        }

        // 2. Cancel active operation if requested
        if ($this->option('cancel-active')) {
            $this->components->task('Cancelling active bulk operation', function () use ($exporter) {
                try {
                    $exporter->cancelCurrentBulkOperation();
                    return true;
                } catch (\Exception $e) {
                    $this->error("Failed to cancel: " . $e->getMessage());
                    return false;
                }
            });
        }

        $type = strtolower($this->argument('type'));
        if (!in_array($type, ['collections', 'blogs', 'all'])) {
            $this->components->error("Invalid export type '{$type}'. Allowed: collections, blogs, all.");
            return self::FAILURE;
        }

        $persistToDb = !$this->option('no-db');
        $exportToCsv = !$this->option('no-csv');

        // 3. Dispatch to Queue if --queue flag is set
        if ($this->option('queue')) {
            ProcessShopifyBulkExportJob::dispatch(
                type: $type,
                persistToDb: $persistToDb,
                exportToCsv: $exportToCsv
            );

            $this->components->info("Export job for '{$type}' successfully dispatched to the queue.");
            $this->line("Run <comment>php artisan queue:work</comment> to process it.");
            return self::SUCCESS;
        }

        // 4. Run Synchronously
        $typesToRun = $type === 'all' ? ['collections', 'blogs'] : [$type];

        foreach ($typesToRun as $currentType) {
            $this->newLine();
            $this->components->twoColumnDetail("<fg=yellow;options=bold>Starting export for: {$currentType}</>");

            try {
                // Check if an operation is currently active
                $active = $exporter->getCurrentBulkOperation();
                if ($active && in_array($active['status'], ['CREATED', 'RUNNING'])) {
                    $this->components->warn("A bulk operation is already in progress (ID: {$active['id']}, Status: {$active['status']}).");
                    if ($this->confirm("Do you want to wait for the existing operation to finish?", true)) {
                        $completedOp = $exporter->pollUntilComplete(
                            $currentType,
                            pollIntervalSeconds: 3,
                            maxWaitSeconds: 600,
                            onProgress: function (array $op) {
                                $this->output->write(".");
                            }
                        );
                        $this->newLine();
                    } else {
                        $this->components->error("Export aborted because an operation is already in progress.");
                        return self::FAILURE;
                    }
                } else {
                    // Start new bulk operation
                    $this->components->task("Requesting bulk query for {$currentType}", function () use ($exporter, $currentType, &$operation) {
                        $operation = $exporter->startExport($currentType);
                        return true;
                    });

                    $this->line("Operation ID: <comment>" . ($operation['id'] ?? 'unknown') . "</comment>");

                    // Poll until completed
                    $this->output->write("Waiting for Shopify to compile bulk data");
                    $completedOp = $exporter->pollUntilComplete(
                        $currentType,
                        pollIntervalSeconds: 3,
                        maxWaitSeconds: 600,
                        onProgress: function (array $op) {
                            $this->output->write(".");
                        }
                    );
                    $this->newLine();
                }

                $downloadUrl = $completedOp['url'] ?? null;
                $objectCount = $completedOp['objectCount'] ?? 0;

                if (empty($downloadUrl)) {
                    $this->components->warn("No records were found for {$currentType} (0 records produced).");
                    continue;
                }

                $this->components->info("Shopify completed operation: {$objectCount} objects compiled.");

                // Download result
                $localPath = '';
                $this->components->task("Downloading JSONL result", function () use ($exporter, $downloadUrl, &$localPath) {
                    $localPath = $exporter->downloadResult($downloadUrl);
                    return true;
                });
                $this->line("Saved to: <comment>{$localPath}</comment>");

                // Database Persistence
                if ($persistToDb) {
                    $this->components->task("Persisting {$currentType} to database", function () use ($exporter, $currentType, $localPath, &$dbCounts) {
                        if ($currentType === 'collections') {
                            $dbCounts = $exporter->persistCollections($localPath);
                        } else {
                            $dbCounts = $exporter->persistBlogs($localPath);
                        }
                        return true;
                    });

                    if ($currentType === 'collections') {
                        $this->line("  - Collections upserted: <info>{$dbCounts['collections_count']}</info>");
                        $this->line("  - Products linked: <info>{$dbCounts['products_count']}</info>");
                    } else {
                        $this->line("  - Blogs upserted: <info>{$dbCounts['blogs_count']}</info>");
                        $this->line("  - Articles upserted: <info>{$dbCounts['articles_count']}</info>");
                    }
                }

                // CSV Export
                if ($exportToCsv) {
                    $this->components->task("Generating CSV files for {$currentType}", function () use ($exporter, $currentType, $localPath, &$csvFiles) {
                        if ($currentType === 'collections') {
                            $csvFiles = $exporter->exportCollectionsToCsv($localPath);
                        } else {
                            $csvFiles = $exporter->exportBlogsToCsv($localPath);
                        }
                        return true;
                    });

                    if ($currentType === 'collections') {
                        $this->line("  - Collections CSV: <comment>{$csvFiles['collections_csv']}</comment>");
                        $this->line("  - Products CSV: <comment>{$csvFiles['products_csv']}</comment>");
                    } else {
                        $this->line("  - Blogs CSV: <comment>{$csvFiles['blogs_csv']}</comment>");
                        $this->line("  - Articles CSV: <comment>{$csvFiles['articles_csv']}</comment>");
                    }
                }

                $this->components->info("Finished export for {$currentType} successfully.");

            } catch (ShopifyBulkOperationException $e) {
                $this->components->error("Shopify Bulk Export Error: " . $e->getMessage());
                return self::FAILURE;
            } catch (\Exception $e) {
                $this->components->error("Unexpected Error: " . $e->getMessage());
                return self::FAILURE;
            }
        }

        $this->newLine();
        $this->components->info("All requested exports completed successfully.");
        return self::SUCCESS;
    }

    /**
     * Show status of the current bulk operation.
     */
    protected function showStatus(ShopifyBulkExporter $exporter): int
    {
        try {
            $operation = $exporter->getCurrentBulkOperation();

            if (!$operation) {
                $this->components->info("No bulk operation is currently active or recorded.");
                return self::SUCCESS;
            }

            $this->components->twoColumnDetail('ID', $operation['id'] ?? 'N/A');
            $this->components->twoColumnDetail('Status', $operation['status'] ?? 'N/A');
            $this->components->twoColumnDetail('Created At', $operation['createdAt'] ?? 'N/A');
            $this->components->twoColumnDetail('Completed At', $operation['completedAt'] ?? 'N/A');
            $this->components->twoColumnDetail('Objects Count', (string) ($operation['objectCount'] ?? '0'));
            $this->components->twoColumnDetail('File Size (bytes)', (string) ($operation['fileSize'] ?? '0'));
            $this->components->twoColumnDetail('Download URL', !empty($operation['url']) ? 'Available' : 'None');
            $this->components->twoColumnDetail('Error Code', $operation['errorCode'] ?? 'None');

            return self::SUCCESS;
        } catch (\Exception $e) {
            $this->components->error("Error retrieving status: " . $e->getMessage());
            return self::FAILURE;
        }
    }
}
