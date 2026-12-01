<?php

namespace App\Services\Concerns;

use App\Exceptions\ShopifyBulkOperationException;
use Generator;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

trait InteractsWithShopifyApi
{
    protected string $store;
    protected string $adminToken;
    protected ?string $clientId;
    protected ?string $clientSecret;
    protected string $apiVersion;
    protected ?string $webhookSecret;

    protected function initShopifyCredentials(
        ?string $store = null,
        ?string $adminToken = null,
        ?string $apiVersion = null,
        ?string $webhookSecret = null,
        ?string $clientId = null,
        ?string $clientSecret = null
    ): void {
        $rawStore = trim((string) ($store ?: config('services.shopify.store', 'noodoll.myshopify.com')));
        $this->store = preg_replace('#^https?://#', '', rtrim($rawStore, '/'));
        $this->adminToken = trim((string) ($adminToken ?: config('services.shopify.admin_token')));
        $rawClientId = $clientId ?: config('services.shopify.client_id');
        $rawClientSecret = $clientSecret ?: config('services.shopify.client_secret');
        $this->clientId = $rawClientId !== null ? trim((string) $rawClientId) : null;
        $this->clientSecret = $rawClientSecret !== null ? trim((string) $rawClientSecret) : null;
        $this->apiVersion = trim((string) ($apiVersion ?: config('services.shopify.api_version', '2024-10')));
        $rawWebhookSecret = $webhookSecret ?: config('services.shopify.webhook_secret');
        $this->webhookSecret = $rawWebhookSecret !== null ? trim((string) $rawWebhookSecret) : null;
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
     * Resolve the Shopify Admin API access token.
     * Uses SHOPIFY_ADMIN_TOKEN if present, or exchanges SHOPIFY_CLIENT_ID and SHOPIFY_CLIENT_SECRET
     * via the Client Credentials Grant (cached for up to 24 hours).
     *
     * @throws ShopifyBulkOperationException
     */
    public function resolveAccessToken(bool $forceRefresh = false): string
    {
        if (!empty($this->adminToken)) {
            return $this->adminToken;
        }

        if (empty($this->clientId) || empty($this->clientSecret)) {
            throw new ShopifyBulkOperationException(
                'Shopify Admin API credentials are missing. Set SHOPIFY_ADMIN_TOKEN or both SHOPIFY_CLIENT_ID and SHOPIFY_CLIENT_SECRET in .env.'
            );
        }

        $cacheKey = 'shopify_admin_token_' . md5($this->store . '|' . $this->clientId);

        if (!$forceRefresh && ($cached = Cache::get($cacheKey))) {
            return (string) $cached;
        }

        $tokenUrl = "https://{$this->store}/admin/oauth/access_token";

        try {
            $response = Http::asForm()
                ->acceptJson()
                ->timeout(30)
                ->post($tokenUrl, [
                    'client_id' => $this->clientId,
                    'client_secret' => $this->clientSecret,
                    'grant_type' => 'client_credentials',
                ]);

            if (!$response->successful()) {
                Log::error('Failed to obtain Shopify access token via client_credentials', [
                    'store' => $this->store,
                    'status' => $response->status(),
                    'body' => $response->body(),
                ]);
                throw new ShopifyBulkOperationException(
                    "Failed to obtain Shopify access token (HTTP {$response->status()}): {$response->body()}"
                );
            }

            $data = $response->json();
            $token = $data['access_token'] ?? null;

            if (empty($token)) {
                throw new ShopifyBulkOperationException('Shopify OAuth response did not contain an access_token.');
            }

            $ttlSeconds = max(60, ((int) ($data['expires_in'] ?? 86400)) - 300);
            Cache::put($cacheKey, $token, $ttlSeconds);

            Log::info('Obtained Shopify Admin API token via client_credentials grant', [
                'store' => $this->store,
                'expires_in' => $data['expires_in'] ?? null,
            ]);

            return $token;
        } catch (\Exception $e) {
            if ($e instanceof ShopifyBulkOperationException) {
                throw $e;
            }
            Log::error('Shopify OAuth token request exception: ' . $e->getMessage());
            throw new ShopifyBulkOperationException('Failed requesting Shopify OAuth token: ' . $e->getMessage(), 0, $e);
        }
    }

    /**
     * Execute a GraphQL query or mutation against Shopify Admin API.
     *
     * @throws ShopifyBulkOperationException
     */
    protected function executeGraphql(string $query, array $variables = []): Response
    {
        $token = $this->resolveAccessToken();
        $endpoint = "https://{$this->store}/admin/api/{$this->apiVersion}/graphql.json";

        $sendRequest = function (string $accessToken) use ($endpoint, $query, $variables): Response {
            return Http::withHeaders([
                'X-Shopify-Access-Token' => $accessToken,
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
            ])
            ->timeout(60)
            ->retry(3, 1000, function ($exception) {
                return $exception instanceof \Illuminate\Http\Client\ConnectionException
                    || ($exception instanceof \Illuminate\Http\Client\RequestException && $exception->response->status() === 429);
            }, throw: false)
            ->post($endpoint, [
                'query' => $query,
                'variables' => (object) $variables,
            ]);
        };

        try {
            $response = $sendRequest($token);

            if ($response->status() === 401 && empty($this->adminToken) && !empty($this->clientId) && !empty($this->clientSecret)) {
                Log::warning('Shopify returned 401; refreshing client_credentials token', ['store' => $this->store]);
                $token = $this->resolveAccessToken(forceRefresh: true);
                $response = $sendRequest($token);
            }

            if ($response->status() === 429) {
                Log::warning('Shopify API rate limit encountered', ['store' => $this->store]);
                throw new ShopifyBulkOperationException('Shopify API rate limit exceeded (HTTP 429).');
            }

            if (!$response->successful()) {
                Log::error('Shopify GraphQL request failed', [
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
            Log::error('Shopify GraphQL client exception: ' . $e->getMessage());
            throw new ShopifyBulkOperationException('Failed communicating with Shopify GraphQL API: ' . $e->getMessage(), 0, $e);
        }
    }

    /**
     * Query the status of the current bulk operation (QUERY or MUTATION).
     *
     * @throws ShopifyBulkOperationException
     */
    public function getCurrentBulkOperation(string $type = 'QUERY'): ?array
    {
        $normalizedType = strtoupper($type) === 'MUTATION' ? 'MUTATION' : 'QUERY';

        $query = <<<GRAPHQL
query {
  currentBulkOperation(type: {$normalizedType}) {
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
     * Download the JSONL result file from Shopify's signed URL into local storage.
     *
     * @throws ShopifyBulkOperationException
     */
    public function downloadResult(string $url, ?string $destinationPath = null): string
    {
        if (empty($url)) {
            throw new ShopifyBulkOperationException('Cannot download bulk result: URL is empty (likely 0 records produced).');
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
            Log::error('Exception downloading bulk result file: ' . $e->getMessage());
            throw new ShopifyBulkOperationException('Download failed: ' . $e->getMessage(), 0, $e);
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
}
