<?php

namespace App\Services;

use App\Exceptions\ShopifyBulkOperationException;
use App\Models\ShopifyArticle;
use App\Models\ShopifyBlog;
use App\Models\ShopifyCollection;
use App\Models\ShopifyCollectionProduct;
use Carbon\Carbon;
use Generator;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class ShopifyBulkExporter
{
    protected string $store;
    protected string $adminToken;
    protected string $apiVersion;
    protected ?string $webhookSecret;

    public function __construct(
        ?string $store = null,
        ?string $adminToken = null,
        ?string $apiVersion = null,
        ?string $webhookSecret = null
    ) {
        $rawStore = $store ?: config('services.shopify.store', 'noodoll.myshopify.com');
        // Normalize store domain: strip http://, https://, and trailing slashes
        $this->store = preg_replace('#^https?://#', '', rtrim((string) $rawStore, '/'));
        $this->adminToken = (string) ($adminToken ?: config('services.shopify.admin_token'));
        $this->apiVersion = (string) ($apiVersion ?: config('services.shopify.api_version', '2024-10'));
        $this->webhookSecret = $webhookSecret ?: config('services.shopify.webhook_secret');
    }

    public function getStore(): string
    {
        return $this->store;
    }

    public function getApiVersion(): string
    {
        return $this->apiVersion;
    }

    /**
     * Start a bulk query export for the specified type ('collections' or 'blogs').
     *
     * @throws ShopifyBulkOperationException
     */
    public function startExport(string $type): array
    {
        $graphqlQuery = match (strtolower($type)) {
            'collections' => $this->getCollectionsBulkQuery(),
            'blogs' => $this->getBlogsBulkQuery(),
            default => throw new ShopifyBulkOperationException("Unsupported bulk export type: {$type}"),
        };

        Log::info("Starting Shopify bulk operation for {$type}", [
            'store' => $this->store,
            'api_version' => $this->apiVersion,
            'type' => $type,
        ]);

        $mutation = <<<'GRAPHQL'
mutation BulkOperationRunQuery($query: String!) {
  bulkOperationRunQuery(query: $query) {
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

        $response = $this->executeGraphql($mutation, ['query' => $graphqlQuery]);
        $data = $response->json();

        if (!empty($data['errors'])) {
            $errorMessage = collect($data['errors'])->pluck('message')->implode('; ');
            Log::error("Shopify GraphQL errors while starting bulk operation for {$type}: {$errorMessage}");
            throw new ShopifyBulkOperationException("GraphQL errors: {$errorMessage}");
        }

        $result = $data['data']['bulkOperationRunQuery'] ?? null;
        if (!$result) {
            throw new ShopifyBulkOperationException("Invalid GraphQL response structure from bulkOperationRunQuery");
        }

        if (!empty($result['userErrors'])) {
            $errorMessage = collect($result['userErrors'])->pluck('message')->implode('; ');
            Log::warning("Shopify bulk operation userErrors for {$type}: {$errorMessage}", [
                'userErrors' => $result['userErrors'],
            ]);
            throw new ShopifyBulkOperationException("Shopify bulk operation error: {$errorMessage}", 0, null, $result['userErrors']);
        }

        $operation = $result['bulkOperation'] ?? [];
        Log::info("Shopify bulk operation successfully initiated", [
            'operation_id' => $operation['id'] ?? null,
            'status' => $operation['status'] ?? null,
            'type' => $type,
        ]);

        return $operation;
    }

    /**
     * Query the status of the current bulk operation.
     *
     * @return array|null Returns bulk operation details or null if none
     * @throws ShopifyBulkOperationException
     */
    public function getCurrentBulkOperation(): ?array
    {
        $query = <<<'GRAPHQL'
query {
  currentBulkOperation {
    id
    status
    errorCode
    createdAt
    completedAt
    objectCount
    fileSize
    url
    partialDataUrl
  }
}
GRAPHQL;

        $response = $this->executeGraphql($query);
        $data = $response->json();

        if (!empty($data['errors'])) {
            $errorMessage = collect($data['errors'])->pluck('message')->implode('; ');
            throw new ShopifyBulkOperationException("GraphQL errors checking current bulk operation: {$errorMessage}");
        }

        return $data['data']['currentBulkOperation'] ?? null;
    }

    /**
     * Cancel the current bulk operation.
     *
     * @throws ShopifyBulkOperationException
     */
    public function cancelCurrentBulkOperation(?string $id = null): array
    {
        if (!$id) {
            $current = $this->getCurrentBulkOperation();
            $id = $current['id'] ?? null;
            if (!$id) {
                return ['status' => 'NO_OPERATION_ACTIVE'];
            }
        }

        $mutation = <<<'GRAPHQL'
mutation CancelBulkOperation($id: ID!) {
  bulkOperationCancel(id: $id) {
    bulkOperation {
      id
      status
    }
    userErrors {
      field
      message
    }
  }
}
GRAPHQL;

        $response = $this->executeGraphql($mutation, ['id' => $id]);
        $data = $response->json();

        if (!empty($data['errors'])) {
            $errorMessage = collect($data['errors'])->pluck('message')->implode('; ');
            throw new ShopifyBulkOperationException("GraphQL errors cancelling bulk operation: {$errorMessage}");
        }

        $result = $data['data']['bulkOperationCancel'] ?? null;
        if (!empty($result['userErrors'])) {
            $errorMessage = collect($result['userErrors'])->pluck('message')->implode('; ');
            throw new ShopifyBulkOperationException("Cancel error: {$errorMessage}", 0, null, $result['userErrors']);
        }

        Log::info("Shopify bulk operation cancelled", ['operation_id' => $id]);
        return $result['bulkOperation'] ?? [];
    }

    /**
     * Poll current bulk operation until it reaches COMPLETED, FAILED, CANCELED, or EXPIRED.
     *
     * @param string $type
     * @param int $pollIntervalSeconds
     * @param int $maxWaitSeconds
     * @param callable|null $onProgress function(array $operation): void
     * @return array
     * @throws ShopifyBulkOperationException
     */
    public function pollUntilComplete(
        string $type,
        int $pollIntervalSeconds = 5,
        int $maxWaitSeconds = 600,
        ?callable $onProgress = null
    ): array {
        $startTime = time();

        while ((time() - $startTime) < $maxWaitSeconds) {
            $operation = $this->getCurrentBulkOperation();

            if (!$operation) {
                throw new ShopifyBulkOperationException("No active bulk operation found during polling.");
            }

            if ($onProgress) {
                $onProgress($operation);
            }

            $status = $operation['status'] ?? 'UNKNOWN';

            switch ($status) {
                case 'COMPLETED':
                    Log::info("Bulk operation completed successfully", [
                        'operation_id' => $operation['id'],
                        'object_count' => $operation['objectCount'] ?? 0,
                        'file_size' => $operation['fileSize'] ?? 0,
                    ]);
                    return $operation;

                case 'FAILED':
                case 'CANCELED':
                case 'EXPIRED':
                    $errorCode = $operation['errorCode'] ?? 'UNKNOWN_ERROR';
                    Log::error("Bulk operation finished with status {$status}", [
                        'operation' => $operation,
                    ]);
                    throw new ShopifyBulkOperationException("Bulk operation {$status}: {$errorCode}");

                case 'CREATED':
                case 'RUNNING':
                default:
                    sleep($pollIntervalSeconds);
                    break;
            }
        }

        throw new ShopifyBulkOperationException("Bulk operation polling timed out after {$maxWaitSeconds} seconds.");
    }

    /**
     * Download the JSONL result file from Shopify's signed URL into local storage.
     *
     * @throws ShopifyBulkOperationException
     */
    public function downloadResult(string $url, ?string $destinationPath = null): string
    {
        if (empty($url)) {
            throw new ShopifyBulkOperationException("Cannot download bulk export: URL is empty (likely 0 records produced).");
        }

        if (!$destinationPath) {
            $dir = storage_path('app/shopify/raw');
            File::ensureDirectoryExists($dir);
            $destinationPath = $dir . DIRECTORY_SEPARATOR . 'bulk_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.jsonl';
        } else {
            File::ensureDirectoryExists(dirname($destinationPath));
        }

        Log::info("Downloading Shopify bulk operation result to {$destinationPath}");

        try {
            $response = Http::timeout(300)
                ->withOptions(['sink' => $destinationPath])
                ->get($url);

            if (!$response->successful()) {
                if ($response->status() === 403 || $response->status() === 410) {
                    throw new ShopifyBulkOperationException("Download URL has expired or access denied (HTTP {$response->status()}).");
                }
                throw new ShopifyBulkOperationException("Failed to download JSONL result file: HTTP {$response->status()}");
            }
        } catch (\Exception $e) {
            if ($e instanceof ShopifyBulkOperationException) {
                throw $e;
            }
            Log::error("Exception downloading bulk result file: " . $e->getMessage());
            throw new ShopifyBulkOperationException("Download failed: " . $e->getMessage(), 0, $e);
        }

        if (!file_exists($destinationPath) || filesize($destinationPath) === 0) {
            Log::warning("Downloaded JSONL file is empty or does not exist at {$destinationPath}");
        }

        return $destinationPath;
    }

    /**
     * Memory-efficient stream generator reading JSONL line-by-line.
     *
     * @return Generator<int, array>
     */
    public function streamJsonl(string $filePath): Generator
    {
        if (!file_exists($filePath)) {
            throw new RuntimeException("JSONL file not found at: {$filePath}");
        }

        $handle = fopen($filePath, 'r');
        if ($handle === false) {
            throw new RuntimeException("Failed to open JSONL file for reading: {$filePath}");
        }

        try {
            $lineNumber = 0;
            while (($line = fgets($handle)) !== false) {
                $lineNumber++;
                $trimmed = trim($line);
                if ($trimmed === '') {
                    continue;
                }

                $decoded = json_decode($trimmed, true);
                if (json_last_error() !== JSON_ERROR_NONE) {
                    Log::warning("Malformed JSON on line {$lineNumber}: " . json_last_error_msg());
                    continue;
                }

                yield $decoded;
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * Stream records hierarchically using __parentId so large JSONL files consume minimal memory.
     * Yields ['parent' => array, 'children' => array[]] for each parent record.
     *
     * @return Generator<int, array{parent: array, children: array[]}>
     */
    public function streamHierarchical(string $filePath): Generator
    {
        $currentParent = null;
        $currentChildren = [];

        foreach ($this->streamJsonl($filePath) as $record) {
            if (isset($record['__parentId'])) {
                // Child record belonging to the current parent
                $currentChildren[] = $record;
            } else {
                // When a new parent arrives, yield the previous parent with its accumulated children
                if ($currentParent !== null) {
                    yield [
                        'parent' => $currentParent,
                        'children' => $currentChildren,
                    ];
                }

                $currentParent = $record;
                $currentChildren = [];
            }
        }

        // Yield final parent and children
        if ($currentParent !== null) {
            yield [
                'parent' => $currentParent,
                'children' => $currentChildren,
            ];
        }
    }

    /**
     * Persist collections and their nested products to the database with upsert.
     *
     * @return array{collections_count: int, products_count: int}
     */
    public function persistCollections(string $filePath): array
    {
        $collectionsCount = 0;
        $productsCount = 0;

        foreach ($this->streamHierarchical($filePath) as $item) {
            $parent = $item['parent'];
            $children = $item['children'];

            // Upsert Collection
            ShopifyCollection::updateOrCreate(
                ['shopify_id' => $parent['id']],
                [
                    'title' => $parent['title'] ?? '',
                    'handle' => $parent['handle'] ?? null,
                    'description_html' => $parent['descriptionHtml'] ?? null,
                    'updated_at_shopify' => !empty($parent['updatedAt']) ? Carbon::parse($parent['updatedAt']) : null,
                    'sort_order' => $parent['sortOrder'] ?? null,
                    'seo_title' => $parent['seo']['title'] ?? null,
                    'seo_description' => $parent['seo']['description'] ?? null,
                    'image_url' => $parent['image']['url'] ?? null,
                    'image_alt' => $parent['image']['altText'] ?? null,
                    'rule_set' => $parent['ruleSet'] ?? null,
                ]
            );
            $collectionsCount++;

            // Upsert Children Products
            foreach ($children as $child) {
                ShopifyCollectionProduct::updateOrCreate(
                    [
                        'shopify_collection_id' => $parent['id'],
                        'shopify_product_id' => $child['id'],
                    ],
                    [
                        'product_handle' => $child['handle'] ?? null,
                        'product_title' => $child['title'] ?? null,
                    ]
                );
                $productsCount++;
            }
        }

        Log::info("Persisted Shopify collections to database", [
            'collections_count' => $collectionsCount,
            'products_count' => $productsCount,
        ]);

        return [
            'collections_count' => $collectionsCount,
            'products_count' => $productsCount,
        ];
    }

    /**
     * Persist blogs and their articles to the database with upsert.
     *
     * @return array{blogs_count: int, articles_count: int}
     */
    public function persistBlogs(string $filePath): array
    {
        $blogsCount = 0;
        $articlesCount = 0;

        foreach ($this->streamHierarchical($filePath) as $item) {
            $parent = $item['parent'];
            $children = $item['children'];

            // Upsert Blog
            ShopifyBlog::updateOrCreate(
                ['shopify_id' => $parent['id']],
                [
                    'title' => $parent['title'] ?? '',
                    'handle' => $parent['handle'] ?? null,
                    'comment_policy' => $parent['commentPolicy'] ?? null,
                    'tags' => $parent['tags'] ?? [],
                ]
            );
            $blogsCount++;

            // Upsert Children Articles
            foreach ($children as $child) {
                ShopifyArticle::updateOrCreate(
                    ['shopify_id' => $child['id']],
                    [
                        'shopify_blog_id' => $parent['id'],
                        'title' => $child['title'] ?? '',
                        'handle' => $child['handle'] ?? null,
                        'body' => $child['body'] ?? null,
                        'summary' => $child['summary'] ?? null,
                        'tags' => $child['tags'] ?? [],
                        'published_at' => !empty($child['publishedAt']) ? Carbon::parse($child['publishedAt']) : null,
                        'is_published' => (bool) ($child['isPublished'] ?? false),
                        'author_name' => $child['author']['name'] ?? null,
                        'image_url' => $child['image']['url'] ?? null,
                        'image_alt' => $child['image']['altText'] ?? null,
                    ]
                );
                $articlesCount++;
            }
        }

        Log::info("Persisted Shopify blogs to database", [
            'blogs_count' => $blogsCount,
            'articles_count' => $articlesCount,
        ]);

        return [
            'blogs_count' => $blogsCount,
            'articles_count' => $articlesCount,
        ];
    }

    /**
     * Export collections and collection products to CSV files in storage/app/shopify/.
     *
     * @return array{collections_csv: string, products_csv: string, collections_count: int, products_count: int}
     */
    public function exportCollectionsToCsv(string $filePath, ?string $outputDir = null): array
    {
        $dir = $outputDir ?: storage_path('app/shopify');
        File::ensureDirectoryExists($dir);

        $timestamp = date('Ymd_His');
        $collectionsCsv = $dir . DIRECTORY_SEPARATOR . "collections_{$timestamp}.csv";
        $productsCsv = $dir . DIRECTORY_SEPARATOR . "collection_products_{$timestamp}.csv";

        $fCol = fopen($collectionsCsv, 'w');
        $fProd = fopen($productsCsv, 'w');

        fputcsv($fCol, [
            'shopify_id',
            'title',
            'handle',
            'description_html',
            'updated_at_shopify',
            'sort_order',
            'seo_title',
            'seo_description',
            'image_url',
            'image_alt',
            'rule_set_json',
        ]);

        fputcsv($fProd, [
            'shopify_collection_id',
            'shopify_product_id',
            'product_handle',
            'product_title',
        ]);

        $collectionsCount = 0;
        $productsCount = 0;

        foreach ($this->streamHierarchical($filePath) as $item) {
            $parent = $item['parent'];
            $children = $item['children'];

            fputcsv($fCol, [
                $parent['id'] ?? '',
                $parent['title'] ?? '',
                $parent['handle'] ?? '',
                $parent['descriptionHtml'] ?? '',
                $parent['updatedAt'] ?? '',
                $parent['sortOrder'] ?? '',
                $parent['seo']['title'] ?? '',
                $parent['seo']['description'] ?? '',
                $parent['image']['url'] ?? '',
                $parent['image']['altText'] ?? '',
                isset($parent['ruleSet']) ? json_encode($parent['ruleSet']) : '',
            ]);
            $collectionsCount++;

            foreach ($children as $child) {
                fputcsv($fProd, [
                    $parent['id'] ?? '',
                    $child['id'] ?? '',
                    $child['handle'] ?? '',
                    $child['title'] ?? '',
                ]);
                $productsCount++;
            }
        }

        fclose($fCol);
        fclose($fProd);

        Log::info("Exported collections to CSV files", [
            'collections_csv' => $collectionsCsv,
            'products_csv' => $productsCsv,
            'collections_count' => $collectionsCount,
            'products_count' => $productsCount,
        ]);

        return [
            'collections_csv' => $collectionsCsv,
            'products_csv' => $productsCsv,
            'collections_count' => $collectionsCount,
            'products_count' => $productsCount,
        ];
    }

    /**
     * Export blogs and articles to CSV files in storage/app/shopify/.
     *
     * @return array{blogs_csv: string, articles_csv: string, blogs_count: int, articles_count: int}
     */
    public function exportBlogsToCsv(string $filePath, ?string $outputDir = null): array
    {
        $dir = $outputDir ?: storage_path('app/shopify');
        File::ensureDirectoryExists($dir);

        $timestamp = date('Ymd_His');
        $blogsCsv = $dir . DIRECTORY_SEPARATOR . "blogs_{$timestamp}.csv";
        $articlesCsv = $dir . DIRECTORY_SEPARATOR . "articles_{$timestamp}.csv";

        $fBlog = fopen($blogsCsv, 'w');
        $fArt = fopen($articlesCsv, 'w');

        fputcsv($fBlog, [
            'shopify_id',
            'title',
            'handle',
            'comment_policy',
            'tags_json',
        ]);

        fputcsv($fArt, [
            'shopify_id',
            'shopify_blog_id',
            'title',
            'handle',
            'body',
            'summary',
            'tags_json',
            'published_at',
            'is_published',
            'author_name',
            'image_url',
            'image_alt',
        ]);

        $blogsCount = 0;
        $articlesCount = 0;

        foreach ($this->streamHierarchical($filePath) as $item) {
            $parent = $item['parent'];
            $children = $item['children'];

            fputcsv($fBlog, [
                $parent['id'] ?? '',
                $parent['title'] ?? '',
                $parent['handle'] ?? '',
                $parent['commentPolicy'] ?? '',
                isset($parent['tags']) ? json_encode($parent['tags']) : '',
            ]);
            $blogsCount++;

            foreach ($children as $child) {
                fputcsv($fArt, [
                    $child['id'] ?? '',
                    $parent['id'] ?? '',
                    $child['title'] ?? '',
                    $child['handle'] ?? '',
                    $child['body'] ?? '',
                    $child['summary'] ?? '',
                    isset($child['tags']) ? json_encode($child['tags']) : '',
                    $child['publishedAt'] ?? '',
                    !empty($child['isPublished']) ? '1' : '0',
                    $child['author']['name'] ?? '',
                    $child['image']['url'] ?? '',
                    $child['image']['altText'] ?? '',
                ]);
                $articlesCount++;
            }
        }

        fclose($fBlog);
        fclose($fArt);

        Log::info("Exported blogs and articles to CSV files", [
            'blogs_csv' => $blogsCsv,
            'articles_csv' => $articlesCsv,
            'blogs_count' => $blogsCount,
            'articles_count' => $articlesCount,
        ]);

        return [
            'blogs_csv' => $blogsCsv,
            'articles_csv' => $articlesCsv,
            'blogs_count' => $blogsCount,
            'articles_count' => $articlesCount,
        ];
    }

    /**
     * GraphQL query string for Collections Bulk Export.
     */
    public function getCollectionsBulkQuery(): string
    {
        return <<<'GRAPHQL'
{
  collections {
    edges {
      node {
        id
        title
        handle
        descriptionHtml
        updatedAt
        sortOrder
        seo {
          title
          description
        }
        image {
          url
          altText
          width
          height
        }
        ruleSet {
          appliedDisjunctively
          rules {
            column
            relation
            condition
          }
        }
        products {
          edges {
            node {
              id
              handle
              title
            }
          }
        }
      }
    }
  }
}
GRAPHQL;
    }

    /**
     * GraphQL query string for Blogs Bulk Export.
     */
    public function getBlogsBulkQuery(): string
    {
        return <<<'GRAPHQL'
{
  blogs {
    edges {
      node {
        id
        title
        handle
        commentPolicy
        tags
        articles {
          edges {
            node {
              id
              title
              handle
              body
              summary
              tags
              publishedAt
              isPublished
              author {
                name
              }
              image {
                url
                altText
                width
                height
              }
            }
          }
        }
      }
    }
  }
}
GRAPHQL;
    }

    /**
     * Execute a GraphQL query against Shopify Admin API.
     *
     * @throws ShopifyBulkOperationException
     */
    protected function executeGraphql(string $query, array $variables = []): Response
    {
        if (empty($this->adminToken)) {
            throw new ShopifyBulkOperationException("Shopify Admin API token is missing. Please set SHOPIFY_ADMIN_TOKEN in .env.");
        }

        $endpoint = "https://{$this->store}/admin/api/{$this->apiVersion}/graphql.json";

        try {
            $response = Http::withHeaders([
                'X-Shopify-Access-Token' => $this->adminToken,
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
            ])
            ->timeout(60)
            ->retry(3, 1000, function ($exception, $request) {
                // Retry on connection errors or HTTP 429
                return $exception instanceof \Illuminate\Http\Client\ConnectionException
                    || ($exception instanceof \Illuminate\Http\Client\RequestException && $exception->response->status() === 429);
            })
            ->post($endpoint, [
                'query' => $query,
                'variables' => (object) $variables,
            ]);

            if ($response->status() === 429) {
                Log::warning("Shopify API rate limit encountered", ['store' => $this->store]);
                throw new ShopifyBulkOperationException("Shopify API rate limit exceeded (HTTP 429).");
            }

            if (!$response->successful()) {
                Log::error("Shopify GraphQL request failed", [
                    'status' => $response->status(),
                    'body' => $response->body(),
                ]);
                throw new ShopifyBulkOperationException("Shopify API request failed with status {$response->status()}: {$response->body()}");
            }

            return $response;
        } catch (\Exception $e) {
            if ($e instanceof ShopifyBulkOperationException) {
                throw $e;
            }
            Log::error("Shopify GraphQL client exception: " . $e->getMessage());
            throw new ShopifyBulkOperationException("Failed communicating with Shopify GraphQL API: " . $e->getMessage(), 0, $e);
        }
    }
}
