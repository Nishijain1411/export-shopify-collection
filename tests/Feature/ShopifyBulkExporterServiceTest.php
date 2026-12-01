<?php

namespace Tests\Feature;

use App\Exceptions\ShopifyBulkOperationException;
use App\Models\ShopifyArticle;
use App\Models\ShopifyBlog;
use App\Models\ShopifyCollection;
use App\Models\ShopifyCollectionProduct;
use App\Services\ShopifyBulkExporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ShopifyBulkExporterServiceTest extends TestCase
{
    use RefreshDatabase;

    protected string $store = 'noodoll.myshopify.com';
    protected string $token = 'shpat_test_token_123';
    protected string $apiVersion = '2024-10';

    protected function getExporter(): ShopifyBulkExporter
    {
        return new ShopifyBulkExporter($this->store, $this->token, $this->apiVersion);
    }

    public function test_start_export_collections_sends_mutation_and_returns_operation(): void
    {
        Http::fake([
            "https://{$this->store}/admin/api/{$this->apiVersion}/graphql.json" => Http::response([
                'data' => [
                    'bulkOperationRunQuery' => [
                        'bulkOperation' => [
                            'id' => 'gid://shopify/BulkOperation/999111',
                            'status' => 'CREATED',
                            'createdAt' => '2024-01-01T00:00:00Z',
                        ],
                        'userErrors' => [],
                    ],
                ],
            ], 200),
        ]);

        $exporter = $this->getExporter();
        $operation = $exporter->startExport('collections');

        $this->assertEquals('gid://shopify/BulkOperation/999111', $operation['id']);
        $this->assertEquals('CREATED', $operation['status']);

        Http::assertSent(function ($request) {
            $variables = (array) $request['variables'];
            return str_contains($request['query'], 'bulkOperationRunQuery')
                && str_contains($variables['query'], 'collections')
                && $request->hasHeader('X-Shopify-Access-Token', $this->token);
        });
    }

    public function test_start_export_throws_exception_on_graphql_user_errors(): void
    {
        Http::fake([
            "https://{$this->store}/admin/api/{$this->apiVersion}/graphql.json" => Http::response([
                'data' => [
                    'bulkOperationRunQuery' => [
                        'bulkOperation' => null,
                        'userErrors' => [
                            [
                                'field' => null,
                                'message' => 'A bulk query operation for this app and shop is already in progress: gid://shopify/BulkOperation/12345.',
                            ],
                        ],
                    ],
                ],
            ], 200),
        ]);

        $this->expectException(ShopifyBulkOperationException::class);
        $this->expectExceptionMessage('already in progress');

        $exporter = $this->getExporter();
        $exporter->startExport('collections');
    }

    public function test_get_current_bulk_operation_returns_status(): void
    {
        Http::fake([
            "https://{$this->store}/admin/api/{$this->apiVersion}/graphql.json" => Http::response([
                'data' => [
                    'currentBulkOperation' => [
                        'id' => 'gid://shopify/BulkOperation/999111',
                        'status' => 'RUNNING',
                        'errorCode' => null,
                        'createdAt' => '2024-01-01T00:00:00Z',
                        'completedAt' => null,
                        'objectCount' => 125,
                        'fileSize' => 50000,
                        'url' => null,
                        'partialDataUrl' => null,
                    ],
                ],
            ], 200),
        ]);

        $exporter = $this->getExporter();
        $current = $exporter->getCurrentBulkOperation();

        $this->assertNotNull($current);
        $this->assertEquals('gid://shopify/BulkOperation/999111', $current['id']);
        $this->assertEquals('RUNNING', $current['status']);
        $this->assertEquals(125, $current['objectCount']);
    }

    public function test_poll_until_complete_returns_completed_operation(): void
    {
        Http::fake([
            "https://{$this->store}/admin/api/{$this->apiVersion}/graphql.json" => Http::response([
                'data' => [
                    'currentBulkOperation' => [
                        'id' => 'gid://shopify/BulkOperation/999111',
                        'status' => 'COMPLETED',
                        'errorCode' => null,
                        'createdAt' => '2024-01-01T00:00:00Z',
                        'completedAt' => '2024-01-01T00:02:00Z',
                        'objectCount' => 200,
                        'fileSize' => 123456,
                        'url' => 'https://shopify-bulk.s3.amazonaws.com/results.jsonl',
                    ],
                ],
            ], 200),
        ]);

        $exporter = $this->getExporter();
        $result = $exporter->pollUntilComplete('collections', pollIntervalSeconds: 1, maxWaitSeconds: 5);

        $this->assertEquals('COMPLETED', $result['status']);
        $this->assertEquals('https://shopify-bulk.s3.amazonaws.com/results.jsonl', $result['url']);
    }

    public function test_poll_until_complete_throws_on_failed_status(): void
    {
        Http::fake([
            "https://{$this->store}/admin/api/{$this->apiVersion}/graphql.json" => Http::response([
                'data' => [
                    'currentBulkOperation' => [
                        'id' => 'gid://shopify/BulkOperation/999111',
                        'status' => 'FAILED',
                        'errorCode' => 'INTERNAL_SERVER_ERROR',
                    ],
                ],
            ], 200),
        ]);

        $this->expectException(ShopifyBulkOperationException::class);
        $this->expectExceptionMessage('Bulk operation FAILED: INTERNAL_SERVER_ERROR');

        $exporter = $this->getExporter();
        $exporter->pollUntilComplete('collections', pollIntervalSeconds: 1, maxWaitSeconds: 5);
    }

    public function test_download_result_writes_file_locally(): void
    {
        $downloadUrl = 'https://shopify-bulk.s3.amazonaws.com/test_download.jsonl';
        $jsonlContent = json_encode(['id' => '1', 'title' => 'Test']) . "\n";

        Http::fake([
            $downloadUrl => Http::response($jsonlContent, 200),
        ]);

        $tempFile = tempnam(sys_get_temp_dir(), 'shopify_dl_');

        $exporter = $this->getExporter();
        $savedPath = $exporter->downloadResult($downloadUrl, $tempFile);

        $this->assertEquals($tempFile, $savedPath);
        $this->assertFileExists($savedPath);
        $this->assertStringContainsString('Test', file_get_contents($savedPath));

        @unlink($tempFile);
    }

    public function test_persist_collections_upserts_database_records(): void
    {
        $tempFile = tempnam(sys_get_temp_dir(), 'col_db_');
        $lines = [
            json_encode([
                'id' => 'gid://shopify/Collection/555',
                'title' => 'Monsters Collection',
                'handle' => 'monsters',
                'descriptionHtml' => '<p>Cute monsters</p>',
                'updatedAt' => '2024-03-01T12:00:00Z',
                'sortOrder' => 'BEST_SELLING',
                'seo' => ['title' => 'Monsters SEO', 'description' => 'SEO Desc'],
                'image' => ['url' => 'https://img.shopify.com/monsters.jpg', 'altText' => 'Monster Pic'],
                'ruleSet' => ['appliedDisjunctively' => true, 'rules' => [['column' => 'TAG', 'relation' => 'EQUALS', 'condition' => 'monster']]],
            ]),
            json_encode([
                'id' => 'gid://shopify/Product/777',
                'handle' => 'ricepudding',
                'title' => 'Ricepudding Monster',
                '__parentId' => 'gid://shopify/Collection/555',
            ]),
        ];
        file_put_contents($tempFile, implode("\n", $lines));

        $exporter = $this->getExporter();
        $counts = $exporter->persistCollections($tempFile);

        $this->assertEquals(1, $counts['collections_count']);
        $this->assertEquals(1, $counts['products_count']);

        // Verify in database
        $this->assertDatabaseHas('shopify_collections', [
            'shopify_id' => 'gid://shopify/Collection/555',
            'title' => 'Monsters Collection',
            'handle' => 'monsters',
        ]);

        $this->assertDatabaseHas('shopify_collection_products', [
            'shopify_collection_id' => 'gid://shopify/Collection/555',
            'shopify_product_id' => 'gid://shopify/Product/777',
            'product_handle' => 'ricepudding',
            'product_title' => 'Ricepudding Monster',
        ]);

        // Test upsert: run again with updated title
        $lines[0] = json_encode([
            'id' => 'gid://shopify/Collection/555',
            'title' => 'Updated Monsters Collection',
            'handle' => 'monsters-updated',
        ]);
        file_put_contents($tempFile, implode("\n", $lines));

        $exporter->persistCollections($tempFile);

        $this->assertEquals(1, ShopifyCollection::count());
        $this->assertEquals('Updated Monsters Collection', ShopifyCollection::first()->title);

        @unlink($tempFile);
    }

    public function test_persist_blogs_upserts_database_records(): void
    {
        $tempFile = tempnam(sys_get_temp_dir(), 'blog_db_');
        $lines = [
            json_encode([
                'id' => 'gid://shopify/Blog/888',
                'title' => 'Noodoll Stories',
                'handle' => 'noodoll-stories',
                'commentPolicy' => 'MODERATED',
                'tags' => ['news', 'stories'],
            ]),
            json_encode([
                'id' => 'gid://shopify/Article/999',
                'title' => 'Meet Our Characters',
                'handle' => 'meet-our-characters',
                'body' => '<p>Introducing Ricemonster</p>',
                'summary' => 'Character intro',
                'tags' => ['characters'],
                'publishedAt' => '2024-02-15T08:00:00Z',
                'isPublished' => true,
                'author' => ['name' => 'Noodoll Team'],
                'image' => ['url' => 'https://img.shopify.com/art.jpg', 'altText' => 'Art Alt'],
                '__parentId' => 'gid://shopify/Blog/888',
            ]),
        ];
        file_put_contents($tempFile, implode("\n", $lines));

        $exporter = $this->getExporter();
        $counts = $exporter->persistBlogs($tempFile);

        $this->assertEquals(1, $counts['blogs_count']);
        $this->assertEquals(1, $counts['articles_count']);

        $this->assertDatabaseHas('shopify_blogs', [
            'shopify_id' => 'gid://shopify/Blog/888',
            'title' => 'Noodoll Stories',
            'handle' => 'noodoll-stories',
        ]);

        $this->assertDatabaseHas('shopify_articles', [
            'shopify_id' => 'gid://shopify/Article/999',
            'shopify_blog_id' => 'gid://shopify/Blog/888',
            'title' => 'Meet Our Characters',
            'is_published' => 1,
            'author_name' => 'Noodoll Team',
        ]);

        @unlink($tempFile);
    }

    public function test_client_credentials_exchanges_client_id_and_secret_for_admin_token(): void
    {
        Http::fake([
            "https://{$this->store}/admin/oauth/access_token" => Http::response([
                'access_token' => 'shpca_generated_token_abc',
                'scope' => 'read_products,read_content',
                'expires_in' => 86400,
            ], 200),
            "https://{$this->store}/admin/api/{$this->apiVersion}/graphql.json" => Http::response([
                'data' => [
                    'currentBulkOperation' => [
                        'id' => 'gid://shopify/BulkOperation/555',
                        'status' => 'COMPLETED',
                        'url' => null,
                    ],
                ],
            ], 200),
        ]);

        $exporter = new ShopifyBulkExporter(
            store: $this->store,
            adminToken: null,
            apiVersion: $this->apiVersion,
            webhookSecret: null,
            clientId: 'test_client_id',
            clientSecret: 'test_client_secret'
        );

        $current = $exporter->getCurrentBulkOperation();

        $this->assertSame('COMPLETED', $current['status']);

        Http::assertSent(function ($request) {
            if ($request->url() === "https://{$this->store}/admin/oauth/access_token") {
                return $request['client_id'] === 'test_client_id'
                    && $request['client_secret'] === 'test_client_secret'
                    && $request['grant_type'] === 'client_credentials';
            }

            return $request->hasHeader('X-Shopify-Access-Token', 'shpca_generated_token_abc');
        });
    }

    public function test_client_credentials_refreshes_token_once_on_401(): void
    {
        Http::fake([
            "https://{$this->store}/admin/oauth/access_token" => Http::sequence()
                ->push(['access_token' => 'shpca_stale_token', 'expires_in' => 86400], 200)
                ->push(['access_token' => 'shpca_fresh_token', 'expires_in' => 86400], 200),
            "https://{$this->store}/admin/api/{$this->apiVersion}/graphql.json" => Http::sequence()
                ->push(['errors' => 'Invalid API key or access token'], 401)
                ->push(['data' => ['currentBulkOperation' => ['id' => 'gid://shopify/BulkOperation/777', 'status' => 'RUNNING']]], 200),
        ]);

        $exporter = new ShopifyBulkExporter(
            store: $this->store,
            adminToken: null,
            apiVersion: $this->apiVersion,
            webhookSecret: null,
            clientId: 'test_client_id_refresh',
            clientSecret: 'test_client_secret_refresh'
        );

        $current = $exporter->getCurrentBulkOperation();

        $this->assertSame('RUNNING', $current['status']);
        $this->assertSame('gid://shopify/BulkOperation/777', $current['id']);
    }
}
