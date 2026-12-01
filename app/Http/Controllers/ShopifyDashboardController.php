<?php

namespace App\Http\Controllers;

use App\Exceptions\ShopifyBulkOperationException;
use App\Services\ShopifyBulkExporter;
use App\Services\ShopifyBulkImporter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ShopifyDashboardController extends Controller
{
    public function index(ShopifyBulkExporter $exporter): View
    {
        return view('shopify.dashboard', [
            'store' => $exporter->getStore(),
            'csvFiles' => $this->listCsvFiles(),
        ]);
    }

    /**
     * Export collections or blogs from Shopify and save CSV files for download.
     */
    public function export(Request $request, ShopifyBulkExporter $exporter): RedirectResponse
    {
        $validated = $request->validate([
            'type' => 'required|in:collections,blogs',
        ]);

        $type = $validated['type'];
        @set_time_limit(900);

        try {
            $exporter->startExport($type);
            $completed = $exporter->pollUntilComplete($type, pollIntervalSeconds: 3, maxWaitSeconds: 600);
            $url = $completed['url'] ?? null;

            if (empty($url)) {
                return redirect()
                    ->route('shopify.dashboard')
                    ->with('status', ucfirst($type) . ' export completed: 0 records found.');
            }

            $jsonlPath = $exporter->downloadResult($url);

            if ($type === 'collections') {
                $exporter->persistCollections($jsonlPath);
                $csv = $exporter->exportCollectionsToCsv($jsonlPath);
                $files = [basename($csv['collections_csv']), basename($csv['products_csv'])];
                $message = "Collections exported ({$csv['collections_count']} collections, {$csv['products_count']} product links).";
            } else {
                $exporter->persistBlogs($jsonlPath);
                $csv = $exporter->exportBlogsToCsv($jsonlPath);
                $files = [basename($csv['blogs_csv']), basename($csv['articles_csv'])];
                $message = "Blogs exported ({$csv['blogs_count']} blogs, {$csv['articles_count']} articles).";
            }

            return redirect()
                ->route('shopify.dashboard')
                ->with('status', $message)
                ->with('exported_files', $files);
        } catch (ShopifyBulkOperationException|\Throwable $e) {
            return redirect()
                ->route('shopify.dashboard')
                ->with('error', 'Export failed: ' . $e->getMessage());
        }
    }

    /**
     * Import CSV file(s) uploaded from the user's local system into Shopify.
     */
    public function import(Request $request, ShopifyBulkImporter $importer): RedirectResponse
    {
        $validated = $request->validate([
            'import_type' => 'required|in:collections,blogs',
            'collections_file' => 'required_if:import_type,collections|nullable|file|extensions:csv|max:51200',
            'products_file' => 'nullable|file|extensions:csv|max:51200',
            'blogs_file' => 'required_if:import_type,blogs|nullable|file|extensions:csv|max:51200',
            'articles_file' => 'nullable|file|extensions:csv|max:51200',
        ]);

        @set_time_limit(900);

        $uploadDir = storage_path('app/shopify/uploads');
        File::ensureDirectoryExists($uploadDir);
        $tempPaths = [];

        try {
            if ($validated['import_type'] === 'collections') {
                $colPath = $this->moveUpload($request->file('collections_file'), $uploadDir, 'collections');
                $tempPaths[] = $colPath;

                $prodPath = null;
                if ($request->hasFile('products_file')) {
                    $prodPath = $this->moveUpload($request->file('products_file'), $uploadDir, 'products');
                    $tempPaths[] = $prodPath;
                }

                $result = $importer->importCollectionsFromCsv(
                    collectionsCsvPath: $colPath,
                    productsCsvPath: $prodPath
                );

                $summary = $result['result'] ?? ['succeeded_count' => 0, 'error_count' => 0, 'error_summary' => [], 'errors' => []];
                $errorSummary = $summary['error_summary'] ?? [];
                $msg = "Collections import finished: {$summary['succeeded_count']} succeeded, {$summary['error_count']} failed.";

                if (!empty($errorSummary)) {
                    $topReason = array_key_first($errorSummary);
                    $msg .= " Reason: {$topReason} ({$errorSummary[$topReason]}).";
                }

                if (!empty($summary['errors']) || $summary['error_count'] > 0) {
                    $flashKey = $summary['succeeded_count'] === 0 ? 'error' : 'warning';

                    return redirect()
                        ->route('shopify.dashboard')
                        ->with($flashKey, $msg)
                        ->with('import_error_summary', $errorSummary)
                        ->with('import_errors', $summary['errors'] ?? []);
                }

                return redirect()->route('shopify.dashboard')->with('status', $msg);
            }

            $blogsPath = $this->moveUpload($request->file('blogs_file'), $uploadDir, 'blogs');
            $tempPaths[] = $blogsPath;

            $articlesPath = null;
            if ($request->hasFile('articles_file')) {
                $articlesPath = $this->moveUpload($request->file('articles_file'), $uploadDir, 'articles');
                $tempPaths[] = $articlesPath;
            }

            $result = $importer->importBlogsFromCsv(
                blogsCsvPath: $blogsPath,
                articlesCsvPath: $articlesPath
            );

            $blogSummary = $result['blogs']['result'] ?? ['succeeded_count' => 0, 'error_count' => 0, 'error_summary' => [], 'errors' => []];
            $artSummary = $result['articles']['result'] ?? ['succeeded_count' => 0, 'error_count' => 0, 'error_summary' => [], 'errors' => []];
            $totalSucceeded = ($blogSummary['succeeded_count'] ?? 0) + ($artSummary['succeeded_count'] ?? 0);
            $totalErrors = ($blogSummary['error_count'] ?? 0) + ($artSummary['error_count'] ?? 0);

            $mergedSummary = $blogSummary['error_summary'] ?? [];
            foreach (($artSummary['error_summary'] ?? []) as $reason => $count) {
                $mergedSummary[$reason] = ($mergedSummary[$reason] ?? 0) + $count;
            }
            arsort($mergedSummary);

            $msg = "Blogs & Articles import finished: Blogs ({$blogSummary['succeeded_count']} ok / {$blogSummary['error_count']} err), Articles ({$artSummary['succeeded_count']} ok / {$artSummary['error_count']} err).";
            if (!empty($mergedSummary)) {
                $topReason = array_key_first($mergedSummary);
                $msg .= " Reason: {$topReason} ({$mergedSummary[$topReason]}).";
            }

            $allErrors = array_merge($blogSummary['errors'] ?? [], $artSummary['errors'] ?? []);
            if (!empty($allErrors) || $totalErrors > 0) {
                $flashKey = $totalSucceeded === 0 ? 'error' : 'warning';

                return redirect()
                    ->route('shopify.dashboard')
                    ->with($flashKey, $msg)
                    ->with('import_error_summary', $mergedSummary)
                    ->with('import_errors', $allErrors);
            }

            return redirect()->route('shopify.dashboard')->with('status', $msg);
        } catch (ShopifyBulkOperationException|\Throwable $e) {
            return redirect()
                ->route('shopify.dashboard')
                ->with('error', 'Import failed: ' . $e->getMessage());
        } finally {
            foreach ($tempPaths as $path) {
                if ($path && file_exists($path)) {
                    @unlink($path);
                }
            }
        }
    }

    /**
     * Download an exported CSV file to the user's local system.
     */
    public function downloadCsv(string $filename): StreamedResponse
    {
        $baseDir = realpath(storage_path('app/shopify'));
        $safeName = basename($filename);

        if ($baseDir === false || !str_ends_with(strtolower($safeName), '.csv')) {
            abort(404, 'CSV file not found.');
        }

        $candidate = realpath($baseDir . DIRECTORY_SEPARATOR . $safeName);
        if ($candidate === false || !str_starts_with($candidate, $baseDir . DIRECTORY_SEPARATOR) || !is_file($candidate)) {
            abort(404, 'CSV file not found.');
        }

        return response()->streamDownload(function () use ($candidate) {
            $stream = fopen($candidate, 'rb');
            if ($stream !== false) {
                fpassthru($stream);
                fclose($stream);
            }
        }, $safeName, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    protected function moveUpload(\Illuminate\Http\UploadedFile $file, string $dir, string $prefix): string
    {
        File::ensureDirectoryExists($dir);
        $filename = $prefix . '_' . date('Ymd_His') . '_' . bin2hex(random_bytes(3)) . '.csv';
        $targetPath = $dir . DIRECTORY_SEPARATOR . $filename;

        $src = fopen($file->getRealPath(), 'rb');
        $dst = fopen($targetPath, 'wb');
        if ($src === false || $dst === false) {
            if (is_resource($src)) {
                fclose($src);
            }
            if (is_resource($dst)) {
                fclose($dst);
            }
            throw new \RuntimeException("Unable to store uploaded CSV file at {$targetPath}.");
        }

        try {
            stream_copy_to_stream($src, $dst);
        } finally {
            fclose($src);
            fclose($dst);
        }

        return $targetPath;
    }

    /**
     * List exported CSV files inside storage/app/shopify/.
     *
     * @return array<int, array<string, string>>
     */
    protected function listCsvFiles(): array
    {
        $dir = storage_path('app/shopify');
        File::ensureDirectoryExists($dir);

        $paths = glob($dir . DIRECTORY_SEPARATOR . '*.csv') ?: [];
        rsort($paths, SORT_STRING);

        $files = [];
        foreach ($paths as $path) {
            $bytes = filesize($path) ?: 0;
            $files[] = [
                'name' => basename($path),
                'size' => $bytes < 1024 ? $bytes . ' B' : ($bytes < 1048576 ? round($bytes / 1024, 1) . ' KB' : round($bytes / 1048576, 2) . ' MB'),
                'modified' => date('Y-m-d H:i', filemtime($path) ?: time()),
            ];
        }

        return $files;
    }
}
