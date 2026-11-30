<?php

namespace Tests\Feature;

use App\Jobs\DownloadAndProcessShopifyBulkResultJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ShopifyWebhookHmacTest extends TestCase
{
    use RefreshDatabase;

    protected string $secret = 'shpss_test_secret_key_12345';

    protected function setUp(): void
    {
        parent::setUp();
        Config::set('services.shopify.webhook_secret', $this->secret);
    }

    public function test_valid_hmac_signature_accepts_webhook_and_dispatches_job(): void
    {
        Queue::fake();

        $payload = [
            'admin_graphql_api_id' => 'gid://shopify/BulkOperation/10001',
            'status' => 'completed',
            'error_code' => null,
            'created_at' => '2024-01-01T00:00:00Z',
            'completed_at' => '2024-01-01T00:05:00Z',
            'object_count' => '50',
            'response_data_url' => 'https://shopify-bulk.s3.amazonaws.com/result.jsonl',
        ];

        $rawBody = json_encode($payload);
        $hmac = base64_encode(hash_hmac('sha256', $rawBody, $this->secret, true));

        $response = $this->call(
            'POST',
            '/api/webhooks/shopify/bulk-finish',
            [],
            [],
            [],
            [
                'HTTP_X_SHOPIFY_HMAC_SHA256' => $hmac,
                'HTTP_X_SHOPIFY_TOPIC' => 'bulk_operations/finish',
                'HTTP_X_SHOPIFY_SHOP_DOMAIN' => 'noodoll.myshopify.com',
                'CONTENT_TYPE' => 'application/json',
            ],
            $rawBody
        );

        $response->assertStatus(200);
        $response->assertJson([
            'status' => 'queued',
            'operation_id' => 'gid://shopify/BulkOperation/10001',
        ]);

        Queue::assertPushed(DownloadAndProcessShopifyBulkResultJob::class, function ($job) {
            return $job->bulkOperationId === 'gid://shopify/BulkOperation/10001'
                && $job->downloadUrl === 'https://shopify-bulk.s3.amazonaws.com/result.jsonl';
        });
    }

    public function test_invalid_hmac_signature_returns_401_unauthorized(): void
    {
        Queue::fake();

        $rawBody = json_encode(['admin_graphql_api_id' => 'gid://shopify/BulkOperation/10001']);
        $badHmac = base64_encode(hash_hmac('sha256', $rawBody, 'wrong-secret', true));

        $response = $this->call(
            'POST',
            '/api/webhooks/shopify/bulk-finish',
            [],
            [],
            [],
            [
                'HTTP_X_SHOPIFY_HMAC_SHA256' => $badHmac,
                'HTTP_X_SHOPIFY_TOPIC' => 'bulk_operations/finish',
                'CONTENT_TYPE' => 'application/json',
            ],
            $rawBody
        );

        $response->assertStatus(401);
        Queue::assertNothingPushed();
    }

    public function test_missing_hmac_header_returns_401(): void
    {
        Queue::fake();

        $response = $this->postJson('/api/webhooks/shopify/bulk-finish', [
            'admin_graphql_api_id' => 'gid://shopify/BulkOperation/10001',
        ]);

        $response->assertStatus(401);
        Queue::assertNothingPushed();
    }

    public function test_webhook_returns_200_without_dispatching_when_status_is_failed(): void
    {
        Queue::fake();

        $payload = [
            'admin_graphql_api_id' => 'gid://shopify/BulkOperation/10001',
            'status' => 'failed',
            'error_code' => 'ACCESS_DENIED',
        ];

        $rawBody = json_encode($payload);
        $hmac = base64_encode(hash_hmac('sha256', $rawBody, $this->secret, true));

        $response = $this->call(
            'POST',
            '/api/webhooks/shopify/bulk-finish',
            [],
            [],
            [],
            [
                'HTTP_X_SHOPIFY_HMAC_SHA256' => $hmac,
                'HTTP_X_SHOPIFY_TOPIC' => 'bulk_operations/finish',
                'CONTENT_TYPE' => 'application/json',
            ],
            $rawBody
        );

        $response->assertStatus(200);
        $response->assertJson([
            'status' => 'acknowledged',
        ]);
        Queue::assertNothingPushed();
    }
}
