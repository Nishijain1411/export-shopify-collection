<?php

namespace Tests\Feature;

use App\Exceptions\ShopifyBulkOperationException;
use App\Models\ShopifyArticle;
use App\Models\ShopifyBlog;
use App\Models\ShopifyCollection;
use App\Models\ShopifyCollectionProduct;
use App\Services\ShopifyBulkImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ShopifyBulkImporterServiceTest extends TestCase
{
    use RefreshDatabase;

    protected string $store = 'ds-demo-testing.myshopify.com';
    protected string $token = 'shpat_test_import_token';
    protected string $apiVersion = '2024-10';
    protected string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'shopify_import_test_' . uniqid();
        mkdir($this->tempDir, 0777, true);
    }

    protected function tearDown(): void
    {
        $this->deleteDirectory($this->tempDir);
        parent::tearDown();
    }

    protected function deleteDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            is_dir($path) ? $this->deleteDirectory($path) : @unlink($path);
        }
        @rmdir($dir);
    }

    protected function getImporter(): ShopifyBulkImporter
    {
        return new ShopifyBulkImporter($this->store, $this->token, $this->apiVersion);
    }

    public function test_build_collections_bulk_jsonl_handles_manual_and_smart_collections(): void
    {
        $collectionsCsv = $this->tempDir . DIRECTORY_SEPARATOR . 'collections_20261201.csv';
        $productsCsv = $this->tempDir . DIRECTORY_SEPARATOR . 'collection_products_20261201.csv';

        $fCol = fopen($collectionsCsv, 'w');
        fputcsv($fCol, ['shopify_id', 'title', 'handle', 'description_html', 'updated_at_shopify', 'sort_order', 'seo_title', 'seo_description', 'image_url', 'image_alt', 'rule_set_json']);
        // Manual collection
        fputcsv($fCol, [
            'gid://shopify/Collection/1',
            'Manual Picks',
            'manual-picks',
            '<p>Hand-picked</p>',
            '2026-12-01T00:00:00Z',
            'MANUAL',
            'Manual SEO',
            'SEO Desc',
            'https://cdn.shopify.com/col1.jpg',
            'Alt 1',
            '',
        ]);
        // Smart collection
        fputcsv($fCol, [
            'gid://shopify/Collection/2',
            'Automated Plush',
            'automated-plush',
            '',
            '',
            'BEST_SELLING',
            '',
            '',
            '',
            '',
            json_encode([
                'appliedDisjunctively' => false,
                'rules' => [['column' => 'TAG', 'relation' => 'EQUALS', 'condition' => 'plush']],
            ]),
        ]);
        fclose($fCol);

        $fProd = fopen($productsCsv, 'w');
        fputcsv($fProd, ['shopify_collection_id', 'shopify_product_id', 'product_handle', 'product_title']);
        fputcsv($fProd, ['gid://shopify/Collection/1', 'gid://shopify/Product/101', 'item-one', 'Item One']);
        fputcsv($fProd, ['gid://shopify/Collection/1', 'gid://shopify/Product/102', 'item-two', 'Item Two']);
        // Even if product is listed for smart collection, builder must omit products when ruleSet is present
        fputcsv($fProd, ['gid://shopify/Collection/2', 'gid://shopify/Product/201', 'plush-one', 'Plush One']);
        fclose($fProd);

        $jsonlOut = $this->tempDir . DIRECTORY_SEPARATOR . 'out_collections.jsonl';
        $built = $this->getImporter()->buildCollectionsBulkJsonl($collectionsCsv, $productsCsv, $jsonlOut);

        $this->assertSame(2, $built['records_count']);
        $this->assertSame(0, $built['skipped_count']);

        $lines = file($jsonlOut, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        $this->assertCount(2, $lines);

        $first = json_decode($lines[0], true);
        $this->assertSame('Manual Picks', $first['input']['title']);
        $this->assertSame(['gid://shopify/Product/101', 'gid://shopify/Product/102'], $first['input']['products']);
        $this->assertSame('https://cdn.shopify.com/col1.jpg', $first['input']['image']['src']);
        $this->assertArrayNotHasKey('ruleSet', $first['input']);

        $second = json_decode($lines[1], true);
        $this->assertSame('Automated Plush', $second['input']['title']);
        $this->assertArrayHasKey('ruleSet', $second['input']);
        $this->assertArrayNotHasKey('products', $second['input']);
    }

    public function test_import_collections_from_csv_runs_staged_upload_and_bulk_mutation(): void
    {
        $collectionsCsv = $this->tempDir . DIRECTORY_SEPARATOR . 'collections_20261201.csv';
        $fCol = fopen($collectionsCsv, 'w');
        fputcsv($fCol, ['shopify_id', 'title', 'handle', 'description_html', 'updated_at_shopify', 'sort_order', 'seo_title', 'seo_description', 'image_url', 'image_alt', 'rule_set_json']);
        fputcsv($fCol, ['gid://shopify/Collection/1', 'Imported Toys', 'imported-toys', '<p>Toys</p>', '', 'BEST_SELLING', '', '', '', '', '']);
        fclose($fCol);

        $graphqlEndpoint = "https://{$this->store}/admin/api/{$this->apiVersion}/graphql.json";
        $stagedUploadUrl = 'https://shopify-staged-uploads.storage.googleapis.com/';
        $resultDownloadUrl = 'https://shopify-bulk-results.s3.amazonaws.com/mutation_result.jsonl';

        $resultJsonl = json_encode([
            'data' => [
                'collectionCreate' => [
                    'collection' => ['id' => 'gid://shopify/Collection/9001', 'title' => 'Imported Toys', 'handle' => 'imported-toys'],
                    'userErrors' => [],
                ],
            ],
            '__lineNumber' => 0,
        ]) . "\n";

        Http::fake([
            $graphqlEndpoint => Http::sequence()
                ->push([
                    'data' => [
                        'stagedUploadsCreate' => [
                            'stagedTargets' => [[
                                'url' => $stagedUploadUrl,
                                'resourceUrl' => $stagedUploadUrl . 'tmp/123/bulk/vars.jsonl',
                                'parameters' => [
                                    ['name' => 'key', 'value' => 'tmp/123/bulk/vars.jsonl'],
                                    ['name' => 'policy', 'value' => 'abc123'],
                                ],
                            ]],
                            'userErrors' => [],
                        ],
                    ],
                ], 200)
                ->push([
                    'data' => [
                        'bulkOperationRunMutation' => [
                            'bulkOperation' => ['id' => 'gid://shopify/BulkOperation/5001', 'status' => 'CREATED', 'createdAt' => '2026-12-01T00:00:00Z'],
                            'userErrors' => [],
                        ],
                    ],
                ], 200)
                ->push([
                    'data' => [
                        'currentBulkOperation' => [
                            'id' => 'gid://shopify/BulkOperation/5001',
                            'status' => 'COMPLETED',
                            'objectCount' => 1,
                            'url' => $resultDownloadUrl,
                        ],
                    ],
                ], 200),
            $stagedUploadUrl => Http::response('', 204),
            $resultDownloadUrl => Http::response($resultJsonl, 200),
        ]);

        $res = $this->getImporter()->importCollectionsFromCsv($collectionsCsv);

        $this->assertSame('completed', $res['status']);
        $this->assertSame('gid://shopify/BulkOperation/5001', $res['operation_id']);
        $this->assertSame(1, $res['records_count']);
        $this->assertSame(1, $res['result']['succeeded_count']);
        $this->assertSame(0, $res['result']['error_count']);
    }

    public function test_import_blogs_from_csv_creates_blogs_and_maps_blog_ids_to_articles(): void
    {
        $blogsCsv = $this->tempDir . DIRECTORY_SEPARATOR . 'blogs_20261201.csv';
        $articlesCsv = $this->tempDir . DIRECTORY_SEPARATOR . 'articles_20261201.csv';

        $fBlog = fopen($blogsCsv, 'w');
        fputcsv($fBlog, ['shopify_id', 'title', 'handle', 'comment_policy', 'tags_json']);
        fputcsv($fBlog, ['gid://shopify/Blog/10', 'News', 'news', 'MODERATED', '["updates"]']);
        fclose($fBlog);

        $fArt = fopen($articlesCsv, 'w');
        fputcsv($fArt, ['shopify_id', 'shopify_blog_id', 'title', 'handle', 'body', 'summary', 'tags_json', 'published_at', 'is_published', 'author_name', 'image_url', 'image_alt']);
        fputcsv($fArt, [
            'gid://shopify/Article/20',
            'gid://shopify/Blog/10',
            'Grand Opening',
            'grand-opening',
            '<p>Welcome!</p>',
            'Intro',
            '["launch"]',
            '2026-12-01T10:00:00Z',
            '1',
            'Jane Doe',
            'https://cdn.shopify.com/art.jpg',
            'Banner',
        ]);
        fclose($fArt);

        $graphqlEndpoint = "https://{$this->store}/admin/api/{$this->apiVersion}/graphql.json";
        $stagedUploadUrl = 'https://shopify-staged-uploads.storage.googleapis.com/';
        $blogsResultUrl = 'https://shopify-bulk-results.s3.amazonaws.com/blogs_res.jsonl';
        $articlesResultUrl = 'https://shopify-bulk-results.s3.amazonaws.com/articles_res.jsonl';

        $blogsResJsonl = json_encode([
            'data' => [
                'blogCreate' => [
                    'blog' => ['id' => 'gid://shopify/Blog/999', 'title' => 'News', 'handle' => 'news'],
                    'userErrors' => [],
                ],
            ],
        ]) . "\n";

        $articlesResJsonl = json_encode([
            'data' => [
                'articleCreate' => [
                    'article' => ['id' => 'gid://shopify/Article/888', 'title' => 'Grand Opening', 'handle' => 'grand-opening'],
                    'userErrors' => [],
                ],
            ],
        ]) . "\n";

        Http::fake([
            $graphqlEndpoint => Http::sequence()
                // 1. fetchExistingBlogsByHandle
                ->push(['data' => ['blogs' => ['edges' => []]]], 200)
                // 2. stagedUploadsCreate (blogs)
                ->push(['data' => ['stagedUploadsCreate' => ['stagedTargets' => [['url' => $stagedUploadUrl, 'parameters' => [['name' => 'key', 'value' => 'tmp/blogs.jsonl']]]], 'userErrors' => []]]], 200)
                // 3. bulkOperationRunMutation (blogs)
                ->push(['data' => ['bulkOperationRunMutation' => ['bulkOperation' => ['id' => 'gid://shopify/BulkOperation/701', 'status' => 'CREATED'], 'userErrors' => []]]], 200)
                // 4. pollMutationUntilComplete (blogs)
                ->push(['data' => ['currentBulkOperation' => ['id' => 'gid://shopify/BulkOperation/701', 'status' => 'COMPLETED', 'url' => $blogsResultUrl]]], 200)
                // 5. stagedUploadsCreate (articles)
                ->push(['data' => ['stagedUploadsCreate' => ['stagedTargets' => [['url' => $stagedUploadUrl, 'parameters' => [['name' => 'key', 'value' => 'tmp/articles.jsonl']]]], 'userErrors' => []]]], 200)
                // 6. bulkOperationRunMutation (articles)
                ->push(['data' => ['bulkOperationRunMutation' => ['bulkOperation' => ['id' => 'gid://shopify/BulkOperation/702', 'status' => 'CREATED'], 'userErrors' => []]]], 200)
                // 7. pollMutationUntilComplete (articles)
                ->push(['data' => ['currentBulkOperation' => ['id' => 'gid://shopify/BulkOperation/702', 'status' => 'COMPLETED', 'url' => $articlesResultUrl]]], 200),
            $stagedUploadUrl => Http::response('', 204),
            $blogsResultUrl => Http::response($blogsResJsonl, 200),
            $articlesResultUrl => Http::response($articlesResJsonl, 200),
        ]);

        $res = $this->getImporter()->importBlogsFromCsv($blogsCsv, $articlesCsv);

        $this->assertSame('completed', $res['status']);
        $this->assertSame(1, $res['blogs']['result']['succeeded_count']);
        $this->assertSame(1, $res['articles']['result']['succeeded_count']);

        // Verify the generated articles JSONL mapped gid://shopify/Blog/10 => gid://shopify/Blog/999
        $articlesJsonlContent = file_get_contents($res['articles']['jsonl_path']);
        $articleVars = json_decode(trim($articlesJsonlContent), true);
        $this->assertSame('gid://shopify/Blog/999', $articleVars['article']['blogId']);
        $this->assertSame('Jane Doe', $articleVars['article']['author']['name']);
        $this->assertTrue($articleVars['article']['isPublished']);
    }

    public function test_import_csv_to_database_upserts_all_entities(): void
    {
        $collectionsCsv = $this->tempDir . DIRECTORY_SEPARATOR . 'collections.csv';
        $productsCsv = $this->tempDir . DIRECTORY_SEPARATOR . 'collection_products.csv';
        $blogsCsv = $this->tempDir . DIRECTORY_SEPARATOR . 'blogs.csv';
        $articlesCsv = $this->tempDir . DIRECTORY_SEPARATOR . 'articles.csv';

        $fCol = fopen($collectionsCsv, 'w');
        fputcsv($fCol, ['shopify_id', 'title', 'handle', 'description_html', 'updated_at_shopify', 'sort_order', 'seo_title', 'seo_description', 'image_url', 'image_alt', 'rule_set_json']);
        fputcsv($fCol, ['gid://shopify/Collection/1', 'DB Col', 'db-col', '<p>Desc</p>', '2026-12-01T00:00:00Z', 'MANUAL', '', '', '', '', '']);
        fclose($fCol);

        $fProd = fopen($productsCsv, 'w');
        fputcsv($fProd, ['shopify_collection_id', 'shopify_product_id', 'product_handle', 'product_title']);
        fputcsv($fProd, ['gid://shopify/Collection/1', 'gid://shopify/Product/11', 'prod-11', 'Prod 11']);
        fclose($fProd);

        $fBlog = fopen($blogsCsv, 'w');
        fputcsv($fBlog, ['shopify_id', 'title', 'handle', 'comment_policy', 'tags_json']);
        fputcsv($fBlog, ['gid://shopify/Blog/2', 'DB Blog', 'db-blog', 'MODERATED', '["news"]']);
        fclose($fBlog);

        $fArt = fopen($articlesCsv, 'w');
        fputcsv($fArt, ['shopify_id', 'shopify_blog_id', 'title', 'handle', 'body', 'summary', 'tags_json', 'published_at', 'is_published', 'author_name', 'image_url', 'image_alt']);
        fputcsv($fArt, ['gid://shopify/Article/22', 'gid://shopify/Blog/2', 'DB Article', 'db-article', '<p>Body</p>', 'Sum', '["tag1"]', '2026-12-01T08:00:00Z', '1', 'Author', '', '']);
        fclose($fArt);

        $counts = $this->getImporter()->importCsvToDatabase($collectionsCsv, $productsCsv, $blogsCsv, $articlesCsv);

        $this->assertSame(['collections' => 1, 'products' => 1, 'blogs' => 1, 'articles' => 1], $counts);
        $this->assertSame(1, ShopifyCollection::count());
        $this->assertSame(1, ShopifyCollectionProduct::count());
        $this->assertSame(1, ShopifyBlog::count());
        $this->assertSame(1, ShopifyArticle::count());
    }

    public function test_import_collections_throws_exception_when_csv_missing(): void
    {
        $this->expectException(ShopifyBulkOperationException::class);
        $this->expectExceptionMessage('No collections CSV file found');

        $this->getImporter()->importCollectionsFromCsv($this->tempDir . DIRECTORY_SEPARATOR . 'nonexistent.csv');
    }

    public function test_build_collections_bulk_jsonl_normalizes_sort_order_aliases(): void
    {
        $collectionsCsv = $this->tempDir . DIRECTORY_SEPARATOR . 'collections_sort.csv';
        $fCol = fopen($collectionsCsv, 'w');
        fputcsv($fCol, ['shopify_id', 'title', 'handle', 'sort_order']);
        fputcsv($fCol, ['1', 'Col A', 'col-a', 'TITLE_ASC']);
        fputcsv($fCol, ['2', 'Col B', 'col-b', 'TITLE_DESC']);
        fputcsv($fCol, ['3', 'Col C', 'col-c', 'CREATED_ASC']);
        fclose($fCol);

        $jsonlOut = $this->tempDir . DIRECTORY_SEPARATOR . 'out_sort.jsonl';
        $this->getImporter()->buildCollectionsBulkJsonl($collectionsCsv, null, $jsonlOut);

        $lines = file($jsonlOut, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        $this->assertSame('ALPHA_ASC', json_decode($lines[0], true)['input']['sortOrder']);
        $this->assertSame('ALPHA_DESC', json_decode($lines[1], true)['input']['sortOrder']);
        $this->assertSame('CREATED', json_decode($lines[2], true)['input']['sortOrder']);
    }

    public function test_parse_bulk_mutation_result_groups_reasons_and_correlates_titles(): void
    {
        $inputJsonl = $this->tempDir . DIRECTORY_SEPARATOR . 'input.jsonl';
        file_put_contents($inputJsonl, implode("\n", [
            json_encode(['input' => ['title' => 'First Collection', 'handle' => 'first-col']]),
            json_encode(['input' => ['title' => 'Second Collection', 'handle' => 'second-col']]),
        ]) . "\n");

        $resultJsonl = $this->tempDir . DIRECTORY_SEPARATOR . 'result.jsonl';
        file_put_contents($resultJsonl, implode("\n", [
            json_encode([
                'data' => ['collectionCreate' => ['collection' => null, 'userErrors' => [['field' => ['handle'], 'message' => 'Handle has already been taken']]]],
                '__lineNumber' => 0,
            ]),
            json_encode([
                'data' => ['collectionCreate' => ['collection' => null, 'userErrors' => [['field' => ['handle'], 'message' => 'Handle has already been taken']]]],
                '__lineNumber' => 1,
            ]),
        ]) . "\n");

        $parsed = $this->getImporter()->parseBulkMutationResult($resultJsonl, $inputJsonl);

        $this->assertSame(0, $parsed['succeeded_count']);
        $this->assertSame(2, $parsed['error_count']);
        $this->assertSame(['Handle has already been taken' => 2], $parsed['error_summary']);
        $this->assertSame('First Collection', $parsed['errors'][0]['title']);
        $this->assertSame('first-col', $parsed['errors'][0]['handle']);
        $this->assertSame('handle', $parsed['errors'][0]['field']);
    }
}
