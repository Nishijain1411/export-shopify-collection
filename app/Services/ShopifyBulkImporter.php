<?php

namespace App\Services;

use App\Exceptions\ShopifyBulkOperationException;
use App\Models\ShopifyArticle;
use App\Models\ShopifyBlog;
use App\Models\ShopifyCollection;
use App\Models\ShopifyCollectionProduct;
use App\Services\Concerns\InteractsWithShopifyApi;
use Carbon\Carbon;
use Generator;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class ShopifyBulkImporter
{
    use InteractsWithShopifyApi;

    public function __construct(
        ?string $store = null,
        ?string $adminToken = null,
        ?string $apiVersion = null,
        ?string $webhookSecret = null,
        ?string $clientId = null,
        ?string $clientSecret = null
    ) {
        $this->initShopifyCredentials(
            store: $store,
            adminToken: $adminToken,
            apiVersion: $apiVersion,
            webhookSecret: $webhookSecret,
            clientId: $clientId,
            clientSecret: $clientSecret
        );
    }

    /**
     * Find the latest exported CSV file in storage/app/shopify/ matching a prefix.
     */
    public function findLatestCsv(string $prefix, ?string $directory = null): ?string
    {
        $dir = $directory ?: storage_path('app/shopify');
        if (!is_dir($dir)) {
            return null;
        }

        $files = glob($dir . DIRECTORY_SEPARATOR . "{$prefix}_*.csv");
        if (empty($files)) {
            return null;
        }

        // Sort descending by filename (timestamped YYYYMMDD_HHMMSS)
        rsort($files, SORT_STRING);

        return $files[0] ?? null;
    }

    /**
     * Memory-efficient generator that streams a CSV file as associative arrays.
     *
     * @return Generator<int, array<string, string>>
     */
    public function streamCsv(string $csvPath): Generator
    {
        if (!file_exists($csvPath)) {
            throw new RuntimeException("CSV file not found at: {$csvPath}");
        }

        $handle = fopen($csvPath, 'r');
        if ($handle === false) {
            throw new RuntimeException("Failed to open CSV file for reading: {$csvPath}");
        }

        try {
            $headers = fgetcsv($handle);
            if ($headers === false || empty($headers)) {
                return;
            }

            // Strip UTF-8 BOM from the first column header if present
            $headers[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $headers[0]);
            $headers = array_map(fn ($h) => trim((string) $h), $headers);
            $headerCount = count($headers);

            while (($row = fgetcsv($handle)) !== false) {
                if ($row === [null] || $row === []) {
                    continue;
                }

                // Pad or slice row to align with header count
                if (count($row) < $headerCount) {
                    $row = array_pad($row, $headerCount, '');
                } elseif (count($row) > $headerCount) {
                    $row = array_slice($row, 0, $headerCount);
                }

                yield array_combine($headers, $row);
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * Build a Shopify bulk mutation JSONL file from collections & collection_products CSVs.
     *
     * @return array{jsonl_path: string, records_count: int, skipped_count: int}
     */
    public function buildCollectionsBulkJsonl(
        string $collectionsCsvPath,
        ?string $productsCsvPath = null,
        ?string $outputPath = null,
        bool $resolveProductHandles = false
    ): array {
        $productsByCollection = [];
        $handleToGidCache = [];

        if ($productsCsvPath && file_exists($productsCsvPath)) {
            foreach ($this->streamCsv($productsCsvPath) as $prodRow) {
                $colId = trim((string) ($prodRow['shopify_collection_id'] ?? ''));
                $prodId = trim((string) ($prodRow['shopify_product_id'] ?? ''));
                $prodHandle = trim((string) ($prodRow['product_handle'] ?? ''));

                if ($colId === '') {
                    continue;
                }

                if ($resolveProductHandles && $prodHandle !== '') {
                    if (!array_key_exists($prodHandle, $handleToGidCache)) {
                        $handleToGidCache[$prodHandle] = $this->lookupProductIdByHandle($prodHandle);
                    }
                    $resolvedId = $handleToGidCache[$prodHandle];
                    if ($resolvedId) {
                        $productsByCollection[$colId][] = $resolvedId;
                    }
                } elseif ($prodId !== '') {
                    $productsByCollection[$colId][] = $prodId;
                }
            }
        }

        $outputPath = $this->prepareImportJsonlPath('collections_vars', $outputPath);
        $outHandle = fopen($outputPath, 'w');
        if ($outHandle === false) {
            throw new RuntimeException("Unable to open JSONL output file for writing: {$outputPath}");
        }

        $recordsCount = 0;
        $skippedCount = 0;

        try {
            foreach ($this->streamCsv($collectionsCsvPath) as $row) {
                $title = trim((string) ($row['title'] ?? ''));
                if ($title === '') {
                    $skippedCount++;
                    continue;
                }

                $input = ['title' => $title];

                if (($handle = trim((string) ($row['handle'] ?? ''))) !== '') {
                    $input['handle'] = $handle;
                }

                if (($descriptionHtml = (string) ($row['description_html'] ?? '')) !== '') {
                    $input['descriptionHtml'] = $descriptionHtml;
                }

                if (($sortOrder = trim((string) ($row['sort_order'] ?? ''))) !== '') {
                    $input['sortOrder'] = $this->normalizeSortOrder($sortOrder);
                }

                $seoTitle = trim((string) ($row['seo_title'] ?? ''));
                $seoDesc = trim((string) ($row['seo_description'] ?? ''));
                if ($seoTitle !== '' || $seoDesc !== '') {
                    $input['seo'] = array_filter([
                        'title' => $seoTitle !== '' ? $seoTitle : null,
                        'description' => $seoDesc !== '' ? $seoDesc : null,
                    ], fn ($v) => $v !== null);
                }

                $imageUrl = trim((string) ($row['image_url'] ?? ''));
                $imageAlt = trim((string) ($row['image_alt'] ?? ''));
                if ($imageUrl !== '') {
                    $input['image'] = array_filter([
                        'src' => $imageUrl,
                        'altText' => $imageAlt !== '' ? $imageAlt : null,
                    ], fn ($v) => $v !== null);
                }

                $isSmartCollection = false;
                $ruleSetJson = trim((string) ($row['rule_set_json'] ?? ''));
                if ($ruleSetJson !== '') {
                    $decodedRules = json_decode($ruleSetJson, true);
                    if (is_array($decodedRules) && !empty($decodedRules['rules'])) {
                        $input['ruleSet'] = [
                            'appliedDisjunctively' => (bool) ($decodedRules['appliedDisjunctively'] ?? false),
                            'rules' => array_map(fn (array $r) => [
                                'column' => $r['column'],
                                'relation' => $r['relation'],
                                'condition' => (string) $r['condition'],
                            ], $decodedRules['rules']),
                        ];
                        $isSmartCollection = true;
                    }
                }

                // Manual collections can specify initial products; smart collections reject products
                $sourceId = trim((string) ($row['shopify_id'] ?? ''));
                if (!$isSmartCollection && $sourceId !== '' && !empty($productsByCollection[$sourceId])) {
                    $input['products'] = array_values(array_unique($productsByCollection[$sourceId]));
                }

                fwrite($outHandle, json_encode(['input' => $input], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
                $recordsCount++;
            }
        } finally {
            fclose($outHandle);
        }

        return [
            'jsonl_path' => $outputPath,
            'records_count' => $recordsCount,
            'skipped_count' => $skippedCount,
        ];
    }

    /**
     * Build a Shopify bulk mutation JSONL file from blogs CSV.
     *
     * @param array<string, string> $existingHandlesToSkip Map of lowercase handle => existing GID to skip re-creating
     * @return array{jsonl_path: string, records_count: int, skipped_count: int, source_blogs: array<int, array{source_id: string, handle: string, title: string}>}
     */
    public function buildBlogsBulkJsonl(
        string $blogsCsvPath,
        ?string $outputPath = null,
        array $existingHandlesToSkip = []
    ): array {
        $outputPath = $this->prepareImportJsonlPath('blogs_vars', $outputPath);
        $outHandle = fopen($outputPath, 'w');
        if ($outHandle === false) {
            throw new RuntimeException("Unable to open JSONL output file for writing: {$outputPath}");
        }

        $recordsCount = 0;
        $skippedCount = 0;
        $sourceBlogs = [];

        try {
            foreach ($this->streamCsv($blogsCsvPath) as $row) {
                $sourceId = trim((string) ($row['shopify_id'] ?? ''));
                $title = trim((string) ($row['title'] ?? ''));
                $handle = trim((string) ($row['handle'] ?? ''));

                if ($title === '') {
                    $skippedCount++;
                    continue;
                }

                $sourceBlogs[] = [
                    'source_id' => $sourceId,
                    'handle' => strtolower($handle),
                    'title' => $title,
                ];

                if ($handle !== '' && isset($existingHandlesToSkip[strtolower($handle)])) {
                    $skippedCount++;
                    continue;
                }

                $blog = ['title' => $title];

                if ($handle !== '') {
                    $blog['handle'] = $handle;
                }

                if (($policy = trim((string) ($row['comment_policy'] ?? ''))) !== '') {
                    $blog['commentPolicy'] = $policy;
                }

                fwrite($outHandle, json_encode(['blog' => $blog], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
                $recordsCount++;
            }
        } finally {
            fclose($outHandle);
        }

        return [
            'jsonl_path' => $outputPath,
            'records_count' => $recordsCount,
            'skipped_count' => $skippedCount,
            'source_blogs' => $sourceBlogs,
        ];
    }

    /**
     * Build a Shopify bulk mutation JSONL file from articles CSV, mapping source blog IDs to target blog IDs.
     *
     * @param array<string, string> $blogIdMap Map of source_blog_id => target_blog_id
     * @return array{jsonl_path: string, records_count: int, skipped_count: int}
     */
    public function buildArticlesBulkJsonl(
        string $articlesCsvPath,
        array $blogIdMap = [],
        ?string $outputPath = null
    ): array {
        $outputPath = $this->prepareImportJsonlPath('articles_vars', $outputPath);
        $outHandle = fopen($outputPath, 'w');
        if ($outHandle === false) {
            throw new RuntimeException("Unable to open JSONL output file for writing: {$outputPath}");
        }

        $recordsCount = 0;
        $skippedCount = 0;

        try {
            foreach ($this->streamCsv($articlesCsvPath) as $row) {
                $title = trim((string) ($row['title'] ?? ''));
                $sourceBlogId = trim((string) ($row['shopify_blog_id'] ?? ''));
                $targetBlogId = $blogIdMap[$sourceBlogId] ?? (empty($blogIdMap) ? $sourceBlogId : null);

                if ($title === '' || empty($targetBlogId)) {
                    $skippedCount++;
                    continue;
                }

                $authorName = trim((string) ($row['author_name'] ?? ''));
                $article = [
                    'blogId' => $targetBlogId,
                    'title' => $title,
                    'author' => [
                        'name' => $authorName !== '' ? $authorName : 'Store Admin',
                    ],
                ];

                if (($handle = trim((string) ($row['handle'] ?? ''))) !== '') {
                    $article['handle'] = $handle;
                }

                if (($body = (string) ($row['body'] ?? '')) !== '') {
                    $article['body'] = $body;
                }

                if (($summary = (string) ($row['summary'] ?? '')) !== '') {
                    $article['summary'] = $summary;
                }

                $tagsJson = trim((string) ($row['tags_json'] ?? ''));
                if ($tagsJson !== '') {
                    $tags = json_decode($tagsJson, true);
                    if (is_array($tags) && !empty($tags)) {
                        $article['tags'] = array_values(array_map('strval', $tags));
                    }
                }

                $isPublishedRaw = strtolower(trim((string) ($row['is_published'] ?? '')));
                $isPublished = in_array($isPublishedRaw, ['1', 'true', 'yes'], true);
                $article['isPublished'] = $isPublished;

                if (($publishedAt = trim((string) ($row['published_at'] ?? ''))) !== '') {
                    $article['publishDate'] = Carbon::parse($publishedAt)->toIso8601String();
                }

                $imageUrl = trim((string) ($row['image_url'] ?? ''));
                $imageAlt = trim((string) ($row['image_alt'] ?? ''));
                if ($imageUrl !== '') {
                    $article['image'] = array_filter([
                        'url' => $imageUrl,
                        'altText' => $imageAlt !== '' ? $imageAlt : null,
                    ], fn ($v) => $v !== null);
                }

                fwrite($outHandle, json_encode(['article' => $article], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
                $recordsCount++;
            }
        } finally {
            fclose($outHandle);
        }

        return [
            'jsonl_path' => $outputPath,
            'records_count' => $recordsCount,
            'skipped_count' => $skippedCount,
        ];
    }

    /**
     * Request a staged upload target from Shopify for BULK_MUTATION_VARIABLES.
     *
     * @throws ShopifyBulkOperationException
     */
    public function createStagedUpload(string $filePath): array
    {
        $mutation = <<<'GRAPHQL'
mutation stagedUploadsCreate($input: [StagedUploadInput!]!) {
  stagedUploadsCreate(input: $input) {
    stagedTargets {
      url
      resourceUrl
      parameters {
        name
        value
      }
    }
    userErrors {
      field
      message
    }
  }
}
GRAPHQL;

        $variables = [
            'input' => [
                [
                    'filename' => basename($filePath),
                    'mimeType' => 'text/jsonl',
                    'httpMethod' => 'POST',
                    'resource' => 'BULK_MUTATION_VARIABLES',
                ],
            ],
        ];

        $response = $this->executeGraphql($mutation, $variables);
        $data = $response->json();

        if (!empty($data['errors'])) {
            $errorMessage = collect($data['errors'])->pluck('message')->implode('; ');
            throw new ShopifyBulkOperationException("GraphQL errors creating staged upload: {$errorMessage}");
        }

        $payload = $data['data']['stagedUploadsCreate'] ?? null;
        if (!$payload) {
            throw new ShopifyBulkOperationException('Invalid GraphQL response from stagedUploadsCreate.');
        }

        if (!empty($payload['userErrors'])) {
            $errorMessage = collect($payload['userErrors'])->pluck('message')->implode('; ');
            throw new ShopifyBulkOperationException("Staged upload error: {$errorMessage}", 0, null, $payload['userErrors']);
        }

        $target = $payload['stagedTargets'][0] ?? null;
        if (empty($target['url'])) {
            throw new ShopifyBulkOperationException('Shopify did not return a staged upload target URL.');
        }

        return $target;
    }

    /**
     * Upload a JSONL variables file to Shopify's staged upload target and return stagedUploadPath.
     *
     * @throws ShopifyBulkOperationException
     */
    public function uploadStagedFile(array $stagedTarget, string $filePath): string
    {
        if (!file_exists($filePath)) {
            throw new RuntimeException("JSONL file to upload not found: {$filePath}");
        }

        $uploadUrl = (string) ($stagedTarget['url'] ?? '');
        $parameters = $stagedTarget['parameters'] ?? [];

        $formFields = [];
        $stagedUploadPath = null;

        foreach ($parameters as $param) {
            $name = (string) ($param['name'] ?? '');
            $value = (string) ($param['value'] ?? '');
            if ($name !== '') {
                $formFields[$name] = $value;
            }
            if ($name === 'key') {
                $stagedUploadPath = $value;
            }
        }

        if (empty($stagedUploadPath) && !empty($stagedTarget['resourceUrl'])) {
            $stagedUploadPath = ltrim((string) parse_url($stagedTarget['resourceUrl'], PHP_URL_PATH), '/');
        }

        if (empty($stagedUploadPath)) {
            throw new ShopifyBulkOperationException('Could not determine stagedUploadPath from Shopify staged target.');
        }

        $handle = fopen($filePath, 'r');
        if ($handle === false) {
            throw new RuntimeException("Unable to open JSONL file for upload: {$filePath}");
        }

        try {
            $response = Http::timeout(120)
                ->attach('file', $handle, basename($filePath))
                ->post($uploadUrl, $formFields);

            if (!$response->successful()) {
                Log::error('Failed uploading bulk mutation JSONL to Shopify staged target', [
                    'status' => $response->status(),
                    'body' => $response->body(),
                ]);
                throw new ShopifyBulkOperationException("Staged upload POST failed (HTTP {$response->status()}): {$response->body()}");
            }
        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }
        }

        Log::info('Uploaded bulk mutation JSONL to Shopify staged storage', [
            'staged_upload_path' => $stagedUploadPath,
        ]);

        return $stagedUploadPath;
    }

    /**
     * Initiate a Shopify bulkOperationRunMutation.
     *
     * @throws ShopifyBulkOperationException
     */
    public function startBulkMutation(string $mutationString, string $stagedUploadPath): array
    {
        $mutation = <<<'GRAPHQL'
mutation bulkOperationRunMutation($mutation: String!, $stagedUploadPath: String!) {
  bulkOperationRunMutation(mutation: $mutation, stagedUploadPath: $stagedUploadPath) {
    bulkOperation {
      id
      status
      createdAt
    }
    userErrors {
      field
      message
    }
  }
}
GRAPHQL;

        $response = $this->executeGraphql($mutation, [
            'mutation' => $mutationString,
            'stagedUploadPath' => $stagedUploadPath,
        ]);
        $data = $response->json();

        if (!empty($data['errors'])) {
            $errorMessage = collect($data['errors'])->pluck('message')->implode('; ');
            Log::error("Shopify GraphQL errors starting bulk mutation: {$errorMessage}");
            throw new ShopifyBulkOperationException("GraphQL errors: {$errorMessage}");
        }

        $result = $data['data']['bulkOperationRunMutation'] ?? null;
        if (!$result) {
            throw new ShopifyBulkOperationException('Invalid GraphQL response structure from bulkOperationRunMutation.');
        }

        if (!empty($result['userErrors'])) {
            $errorMessage = collect($result['userErrors'])->pluck('message')->implode('; ');
            Log::warning("Shopify bulkOperationRunMutation userErrors: {$errorMessage}", [
                'userErrors' => $result['userErrors'],
            ]);
            throw new ShopifyBulkOperationException("Shopify bulk mutation error: {$errorMessage}", 0, null, $result['userErrors']);
        }

        $operation = $result['bulkOperation'] ?? [];
        Log::info('Shopify bulk mutation initiated', [
            'operation_id' => $operation['id'] ?? null,
            'status' => $operation['status'] ?? null,
        ]);

        return $operation;
    }

    /**
     * Poll the current bulk MUTATION operation until COMPLETED or terminal failure.
     *
     * @throws ShopifyBulkOperationException
     */
    public function pollMutationUntilComplete(
        int $pollIntervalSeconds = 5,
        int $maxWaitSeconds = 600,
        ?callable $onProgress = null
    ): array {
        $startTime = time();

        while ((time() - $startTime) < $maxWaitSeconds) {
            $operation = $this->getCurrentBulkOperation('MUTATION');

            if (!$operation) {
                throw new ShopifyBulkOperationException('No active bulk mutation operation found during polling.');
            }

            if ($onProgress) {
                $onProgress($operation);
            }

            $status = $operation['status'] ?? 'UNKNOWN';

            switch ($status) {
                case 'COMPLETED':
                    Log::info('Bulk mutation completed successfully', [
                        'operation_id' => $operation['id'],
                        'object_count' => $operation['objectCount'] ?? 0,
                    ]);
                    return $operation;

                case 'FAILED':
                case 'CANCELED':
                case 'EXPIRED':
                    $errorCode = $operation['errorCode'] ?? 'UNKNOWN_ERROR';
                    Log::error("Bulk mutation finished with status {$status}", ['operation' => $operation]);
                    throw new ShopifyBulkOperationException("Bulk mutation {$status}: {$errorCode}");

                case 'CREATED':
                case 'RUNNING':
                default:
                    sleep($pollIntervalSeconds);
                    break;
            }
        }

        throw new ShopifyBulkOperationException("Bulk mutation polling timed out after {$maxWaitSeconds} seconds.");
    }

    /**
     * Stream and summarize a bulk mutation result JSONL file.
     * Optionally correlates __lineNumber with the input variables JSONL so errors include title/handle.
     *
     * @return array{total_lines: int, succeeded_count: int, error_count: int, error_summary: array<string, int>, errors: array[], created_records: array[]}
     */
    public function parseBulkMutationResult(string $jsonlPath, ?string $inputJsonlPath = null): array
    {
        $inputMetaByLine = [];
        if ($inputJsonlPath && file_exists($inputJsonlPath)) {
            $idx = 0;
            foreach ($this->streamJsonl($inputJsonlPath) as $inputRow) {
                $entity = $inputRow['input'] ?? $inputRow['blog'] ?? $inputRow['article'] ?? [];
                $inputMetaByLine[$idx] = [
                    'title' => (string) ($entity['title'] ?? ''),
                    'handle' => (string) ($entity['handle'] ?? ''),
                ];
                $idx++;
            }
        }

        $totalLines = 0;
        $succeededCount = 0;
        $errorCount = 0;
        $errorSummary = [];
        $errors = [];
        $createdRecords = [];

        foreach ($this->streamJsonl($jsonlPath) as $record) {
            $totalLines++;
            $lineIndex = isset($record['__lineNumber']) ? (int) $record['__lineNumber'] : ($totalLines - 1);
            $meta = $inputMetaByLine[$lineIndex] ?? ['title' => '', 'handle' => ''];

            if (!empty($record['errors'])) {
                $errorCount++;
                $messages = array_map(fn ($e) => (string) ($e['message'] ?? json_encode($e)), (array) $record['errors']);
                $joined = implode('; ', $messages);
                $errorSummary[$joined] = ($errorSummary[$joined] ?? 0) + 1;

                if (count($errors) < 50) {
                    $errors[] = [
                        'line' => $lineIndex + 1,
                        'title' => $meta['title'],
                        'handle' => $meta['handle'],
                        'field' => '',
                        'message' => $joined,
                    ];
                }
                continue;
            }

            $data = $record['data'] ?? [];
            $lineHasUserErrors = false;

            foreach ($data as $mutationName => $payload) {
                if (!is_array($payload)) {
                    continue;
                }

                if (!empty($payload['userErrors'])) {
                    $lineHasUserErrors = true;
                    $errorCount++;

                    foreach ($payload['userErrors'] as $err) {
                        $msg = (string) ($err['message'] ?? 'Unknown Shopify error');
                        $errorSummary[$msg] = ($errorSummary[$msg] ?? 0) + 1;

                        if (count($errors) < 50) {
                            $field = is_array($err['field'] ?? null) ? implode('.', $err['field']) : (string) ($err['field'] ?? '');
                            $errors[] = [
                                'line' => $lineIndex + 1,
                                'mutation' => $mutationName,
                                'title' => $meta['title'],
                                'handle' => $meta['handle'],
                                'field' => $field,
                                'message' => $msg,
                            ];
                        }
                    }
                } else {
                    foreach (['collection', 'blog', 'article'] as $entityKey) {
                        if (!empty($payload[$entityKey]) && is_array($payload[$entityKey])) {
                            $createdRecords[] = [
                                'entity' => $entityKey,
                                'data' => $payload[$entityKey],
                            ];
                        }
                    }
                }
            }

            if (!$lineHasUserErrors) {
                $succeededCount++;
            }
        }

        arsort($errorSummary);

        return [
            'total_lines' => $totalLines,
            'succeeded_count' => $succeededCount,
            'error_count' => $errorCount,
            'error_summary' => $errorSummary,
            'errors' => $errors,
            'created_records' => $createdRecords,
        ];
    }

    /**
     * Full bulk import flow for Collections + Products CSV into Shopify.
     *
     * @throws ShopifyBulkOperationException
     */
    public function importCollectionsFromCsv(
        ?string $collectionsCsvPath = null,
        ?string $productsCsvPath = null,
        bool $resolveProductHandles = false,
        bool $dryRun = false,
        ?callable $onProgress = null
    ): array {
        $collectionsCsvPath = $collectionsCsvPath ?: $this->findLatestCsv('collections');
        if (!$collectionsCsvPath || !file_exists($collectionsCsvPath)) {
            throw new ShopifyBulkOperationException('No collections CSV file found to import.');
        }

        if (!$productsCsvPath) {
            $productsCsvPath = $this->matchPartnerCsv($collectionsCsvPath, 'collections', 'collection_products')
                ?: $this->findLatestCsv('collection_products');
        }

        $built = $this->buildCollectionsBulkJsonl(
            collectionsCsvPath: $collectionsCsvPath,
            productsCsvPath: $productsCsvPath,
            resolveProductHandles: $resolveProductHandles
        );

        if ($built['records_count'] === 0) {
            return [
                'status' => 'empty',
                'collections_csv' => $collectionsCsvPath,
                'products_csv' => $productsCsvPath,
                'jsonl_path' => $built['jsonl_path'],
                'records_count' => 0,
                'skipped_count' => $built['skipped_count'],
            ];
        }

        if ($dryRun) {
            return [
                'status' => 'dry_run',
                'collections_csv' => $collectionsCsvPath,
                'products_csv' => $productsCsvPath,
                'jsonl_path' => $built['jsonl_path'],
                'records_count' => $built['records_count'],
                'skipped_count' => $built['skipped_count'],
            ];
        }

        $stagedTarget = $this->createStagedUpload($built['jsonl_path']);
        $stagedPath = $this->uploadStagedFile($stagedTarget, $built['jsonl_path']);
        $operation = $this->startBulkMutation($this->getCollectionCreateMutation(), $stagedPath);

        $completed = $this->pollMutationUntilComplete(5, 600, $onProgress);

        $summary = ['total_lines' => 0, 'succeeded_count' => 0, 'error_count' => 0, 'error_summary' => [], 'errors' => []];
        if (!empty($completed['url'])) {
            $resultPath = $this->downloadResult($completed['url']);
            $summary = $this->parseBulkMutationResult($resultPath, $built['jsonl_path']);
        }

        return [
            'status' => 'completed',
            'operation_id' => $completed['id'] ?? $operation['id'] ?? null,
            'collections_csv' => $collectionsCsvPath,
            'products_csv' => $productsCsvPath,
            'jsonl_path' => $built['jsonl_path'],
            'records_count' => $built['records_count'],
            'skipped_count' => $built['skipped_count'],
            'result' => $summary,
        ];
    }

    /**
     * Full bulk import flow for Blogs + Articles CSV into Shopify.
     *
     * @throws ShopifyBulkOperationException
     */
    public function importBlogsFromCsv(
        ?string $blogsCsvPath = null,
        ?string $articlesCsvPath = null,
        bool $dryRun = false,
        ?callable $onProgress = null
    ): array {
        $blogsCsvPath = $blogsCsvPath ?: $this->findLatestCsv('blogs');
        if (!$blogsCsvPath || !file_exists($blogsCsvPath)) {
            throw new ShopifyBulkOperationException('No blogs CSV file found to import.');
        }

        if (!$articlesCsvPath) {
            $articlesCsvPath = $this->matchPartnerCsv($blogsCsvPath, 'blogs', 'articles')
                ?: $this->findLatestCsv('articles');
        }

        // Look up existing target store blogs by handle unless running dry-run offline
        $existingHandles = $dryRun ? [] : $this->fetchExistingBlogsByHandle();

        $blogsBuilt = $this->buildBlogsBulkJsonl($blogsCsvPath, existingHandlesToSkip: $existingHandles);

        $blogResult = [
            'records_count' => $blogsBuilt['records_count'],
            'skipped_count' => $blogsBuilt['skipped_count'],
            'jsonl_path' => $blogsBuilt['jsonl_path'],
            'result' => ['total_lines' => 0, 'succeeded_count' => 0, 'error_count' => 0, 'errors' => []],
        ];

        $handleToTargetBlogId = $existingHandles;

        if (!$dryRun && $blogsBuilt['records_count'] > 0) {
            $stagedTarget = $this->createStagedUpload($blogsBuilt['jsonl_path']);
            $stagedPath = $this->uploadStagedFile($stagedTarget, $blogsBuilt['jsonl_path']);
            $this->startBulkMutation($this->getBlogCreateMutation(), $stagedPath);
            $completedBlogs = $this->pollMutationUntilComplete(5, 600, $onProgress);

            if (!empty($completedBlogs['url'])) {
                $blogResultPath = $this->downloadResult($completedBlogs['url']);
                $parsedBlogs = $this->parseBulkMutationResult($blogResultPath, $blogsBuilt['jsonl_path']);
                $blogResult['result'] = $parsedBlogs;

                foreach ($parsedBlogs['created_records'] as $created) {
                    if ($created['entity'] === 'blog' && !empty($created['data']['id'])) {
                        $handle = strtolower((string) ($created['data']['handle'] ?? ''));
                        if ($handle !== '') {
                            $handleToTargetBlogId[$handle] = $created['data']['id'];
                        }
                    }
                }
            }
        }

        // Map source_blog_id => target_blog_id
        $blogIdMap = [];
        foreach ($blogsBuilt['source_blogs'] as $srcBlog) {
            $handle = $srcBlog['handle'];
            $sourceId = $srcBlog['source_id'];
            if ($sourceId !== '' && $handle !== '' && isset($handleToTargetBlogId[$handle])) {
                $blogIdMap[$sourceId] = $handleToTargetBlogId[$handle];
            }
        }

        $articleResult = null;
        if ($articlesCsvPath && file_exists($articlesCsvPath)) {
            $articlesBuilt = $this->buildArticlesBulkJsonl($articlesCsvPath, $blogIdMap);
            $articleResult = [
                'articles_csv' => $articlesCsvPath,
                'jsonl_path' => $articlesBuilt['jsonl_path'],
                'records_count' => $articlesBuilt['records_count'],
                'skipped_count' => $articlesBuilt['skipped_count'],
                'result' => ['total_lines' => 0, 'succeeded_count' => 0, 'error_count' => 0, 'errors' => []],
            ];

            if (!$dryRun && $articlesBuilt['records_count'] > 0) {
                $stagedTarget = $this->createStagedUpload($articlesBuilt['jsonl_path']);
                $stagedPath = $this->uploadStagedFile($stagedTarget, $articlesBuilt['jsonl_path']);
                $this->startBulkMutation($this->getArticleCreateMutation(), $stagedPath);
                $completedArticles = $this->pollMutationUntilComplete(5, 600, $onProgress);

                if (!empty($completedArticles['url'])) {
                    $artResultPath = $this->downloadResult($completedArticles['url']);
                    $articleResult['result'] = $this->parseBulkMutationResult($artResultPath, $articlesBuilt['jsonl_path']);
                }
            }
        }

        return [
            'status' => $dryRun ? 'dry_run' : 'completed',
            'blogs_csv' => $blogsCsvPath,
            'articles_csv' => $articlesCsvPath,
            'blogs' => $blogResult,
            'articles' => $articleResult,
        ];
    }

    /**
     * Import exported CSV files directly into the local database tables (upsert by shopify_id).
     *
     * @return array{collections: int, products: int, blogs: int, articles: int}
     */
    public function importCsvToDatabase(
        ?string $collectionsCsvPath = null,
        ?string $productsCsvPath = null,
        ?string $blogsCsvPath = null,
        ?string $articlesCsvPath = null
    ): array {
        $counts = ['collections' => 0, 'products' => 0, 'blogs' => 0, 'articles' => 0];

        if ($collectionsCsvPath && file_exists($collectionsCsvPath)) {
            foreach ($this->streamCsv($collectionsCsvPath) as $row) {
                if (empty($row['shopify_id'])) {
                    continue;
                }

                $ruleSet = !empty($row['rule_set_json']) ? json_decode($row['rule_set_json'], true) : null;

                ShopifyCollection::updateOrCreate(
                    ['shopify_id' => $row['shopify_id']],
                    [
                        'title' => $row['title'] ?? '',
                        'handle' => $row['handle'] ?: null,
                        'description_html' => $row['description_html'] ?: null,
                        'updated_at_shopify' => !empty($row['updated_at_shopify']) ? Carbon::parse($row['updated_at_shopify']) : null,
                        'sort_order' => $row['sort_order'] ?: null,
                        'seo_title' => $row['seo_title'] ?: null,
                        'seo_description' => $row['seo_description'] ?: null,
                        'image_url' => $row['image_url'] ?: null,
                        'image_alt' => $row['image_alt'] ?: null,
                        'rule_set' => is_array($ruleSet) ? $ruleSet : null,
                    ]
                );
                $counts['collections']++;
            }
        }

        if ($productsCsvPath && file_exists($productsCsvPath)) {
            foreach ($this->streamCsv($productsCsvPath) as $row) {
                if (empty($row['shopify_collection_id']) || empty($row['shopify_product_id'])) {
                    continue;
                }

                ShopifyCollectionProduct::updateOrCreate(
                    [
                        'shopify_collection_id' => $row['shopify_collection_id'],
                        'shopify_product_id' => $row['shopify_product_id'],
                    ],
                    [
                        'product_handle' => $row['product_handle'] ?: null,
                        'product_title' => $row['product_title'] ?: null,
                    ]
                );
                $counts['products']++;
            }
        }

        if ($blogsCsvPath && file_exists($blogsCsvPath)) {
            foreach ($this->streamCsv($blogsCsvPath) as $row) {
                if (empty($row['shopify_id'])) {
                    continue;
                }

                $tags = !empty($row['tags_json']) ? json_decode($row['tags_json'], true) : [];

                ShopifyBlog::updateOrCreate(
                    ['shopify_id' => $row['shopify_id']],
                    [
                        'title' => $row['title'] ?? '',
                        'handle' => $row['handle'] ?: null,
                        'comment_policy' => $row['comment_policy'] ?: null,
                        'tags' => is_array($tags) ? $tags : [],
                    ]
                );
                $counts['blogs']++;
            }
        }

        if ($articlesCsvPath && file_exists($articlesCsvPath)) {
            foreach ($this->streamCsv($articlesCsvPath) as $row) {
                if (empty($row['shopify_id']) || empty($row['shopify_blog_id'])) {
                    continue;
                }

                $tags = !empty($row['tags_json']) ? json_decode($row['tags_json'], true) : [];

                ShopifyArticle::updateOrCreate(
                    ['shopify_id' => $row['shopify_id']],
                    [
                        'shopify_blog_id' => $row['shopify_blog_id'],
                        'title' => $row['title'] ?? '',
                        'handle' => $row['handle'] ?: null,
                        'body' => $row['body'] ?: null,
                        'summary' => $row['summary'] ?: null,
                        'tags' => is_array($tags) ? $tags : [],
                        'published_at' => !empty($row['published_at']) ? Carbon::parse($row['published_at']) : null,
                        'is_published' => in_array(strtolower((string) ($row['is_published'] ?? '')), ['1', 'true'], true),
                        'author_name' => $row['author_name'] ?: null,
                        'image_url' => $row['image_url'] ?: null,
                        'image_alt' => $row['image_alt'] ?: null,
                    ]
                );
                $counts['articles']++;
            }
        }

        return $counts;
    }

    /**
     * Look up a product GID by handle on the target Shopify store.
     */
    protected function lookupProductIdByHandle(string $handle): ?string
    {
        $query = <<<'GRAPHQL'
query productByHandle($handle: String!) {
  productByHandle(handle: $handle) {
    id
  }
}
GRAPHQL;

        try {
            $response = $this->executeGraphql($query, ['handle' => $handle]);
            $data = $response->json();

            return $data['data']['productByHandle']['id'] ?? null;
        } catch (\Throwable $e) {
            Log::warning("Could not resolve product handle '{$handle}': " . $e->getMessage());
            return null;
        }
    }

    /**
     * Fetch existing blogs on the target store keyed by lowercase handle => Shopify Blog GID.
     *
     * @return array<string, string>
     */
    protected function fetchExistingBlogsByHandle(): array
    {
        $query = <<<'GRAPHQL'
query {
  blogs(first: 250) {
    edges {
      node {
        id
        handle
      }
    }
  }
}
GRAPHQL;

        $response = $this->executeGraphql($query);
        $data = $response->json();

        $map = [];
        $edges = $data['data']['blogs']['edges'] ?? [];
        foreach ($edges as $edge) {
            $node = $edge['node'] ?? [];
            $handle = strtolower((string) ($node['handle'] ?? ''));
            if ($handle !== '' && !empty($node['id'])) {
                $map[$handle] = $node['id'];
            }
        }

        return $map;
    }

    public function getCollectionCreateMutation(): string
    {
        return <<<'GRAPHQL'
mutation collectionCreate($input: CollectionInput!) {
  collectionCreate(input: $input) {
    collection {
      id
      title
      handle
    }
    userErrors {
      field
      message
    }
  }
}
GRAPHQL;
    }

    public function getBlogCreateMutation(): string
    {
        return <<<'GRAPHQL'
mutation blogCreate($blog: BlogCreateInput!) {
  blogCreate(blog: $blog) {
    blog {
      id
      title
      handle
    }
    userErrors {
      field
      message
    }
  }
}
GRAPHQL;
    }

    public function getArticleCreateMutation(): string
    {
        return <<<'GRAPHQL'
mutation articleCreate($article: ArticleCreateInput!) {
  articleCreate(article: $article) {
    article {
      id
      title
      handle
    }
    userErrors {
      field
      message
    }
  }
}
GRAPHQL;
    }

    protected function prepareImportJsonlPath(string $prefix, ?string $outputPath = null): string
    {
        if ($outputPath) {
            File::ensureDirectoryExists(dirname($outputPath));
            return $outputPath;
        }

        $dir = storage_path('app/shopify/imports');
        File::ensureDirectoryExists($dir);

        return $dir . DIRECTORY_SEPARATOR . $prefix . '_' . date('Ymd_His') . '_' . bin2hex(random_bytes(3)) . '.jsonl';
    }

    protected function normalizeSortOrder(string $sortOrder): string
    {
        $upper = strtoupper(trim($sortOrder));

        return match ($upper) {
            'TITLE_ASC' => 'ALPHA_ASC',
            'TITLE_DESC' => 'ALPHA_DESC',
            'CREATED_ASC' => 'CREATED',
            default => $upper,
        };
    }

    protected function matchPartnerCsv(string $primaryPath, string $primaryPrefix, string $partnerPrefix): ?string
    {
        $filename = basename($primaryPath);
        if (str_starts_with($filename, $primaryPrefix . '_')) {
            $suffix = substr($filename, strlen($primaryPrefix . '_'));
            $candidate = dirname($primaryPath) . DIRECTORY_SEPARATOR . $partnerPrefix . '_' . $suffix;
            if (file_exists($candidate)) {
                return $candidate;
            }
        }

        return null;
    }
}
