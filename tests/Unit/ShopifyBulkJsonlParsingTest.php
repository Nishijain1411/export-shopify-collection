<?php

namespace Tests\Unit;

use App\Services\ShopifyBulkExporter;
use Tests\TestCase;

class ShopifyBulkJsonlParsingTest extends TestCase
{
    protected string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'shopify_test_' . uniqid();
        mkdir($this->tempDir, 0777, true);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tempDir)) {
            $files = glob($this->tempDir . DIRECTORY_SEPARATOR . '*');
            foreach ($files as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
            rmdir($this->tempDir);
        }
        parent::tearDown();
    }

    public function test_stream_jsonl_reads_records_line_by_line(): void
    {
        $filePath = $this->tempDir . DIRECTORY_SEPARATOR . 'sample.jsonl';
        $lines = [
            json_encode(['id' => '1', 'title' => 'Alpha']),
            json_encode(['id' => '2', 'title' => 'Beta']),
            json_encode(['id' => '3', 'title' => 'Gamma']),
        ];
        file_put_contents($filePath, implode("\n", $lines));

        $exporter = new ShopifyBulkExporter('test-store.myshopify.com', 'token123');
        $records = iterator_to_array($exporter->streamJsonl($filePath));

        $this->assertCount(3, $records);
        $this->assertEquals('Alpha', $records[0]['title']);
        $this->assertEquals('Beta', $records[1]['title']);
        $this->assertEquals('Gamma', $records[2]['title']);
    }

    public function test_stream_hierarchical_reconstructs_parent_child_relationships_via_parent_id(): void
    {
        $filePath = $this->tempDir . DIRECTORY_SEPARATOR . 'collections_with_products.jsonl';
        $jsonlLines = [
            // Parent Collection 1
            json_encode([
                'id' => 'gid://shopify/Collection/100',
                'title' => 'Summer Collection',
                'handle' => 'summer-collection',
                'descriptionHtml' => '<p>Warm weather essentials</p>',
                'updatedAt' => '2024-06-01T10:00:00Z',
                'sortOrder' => 'BEST_SELLING',
            ]),
            // Child Product 1 for Collection 1
            json_encode([
                'id' => 'gid://shopify/Product/1',
                'handle' => 'sunglasses',
                'title' => 'Polarized Sunglasses',
                '__parentId' => 'gid://shopify/Collection/100',
            ]),
            // Child Product 2 for Collection 1
            json_encode([
                'id' => 'gid://shopify/Product/2',
                'handle' => 'beach-towel',
                'title' => 'Beach Towel',
                '__parentId' => 'gid://shopify/Collection/100',
            ]),
            // Parent Collection 2
            json_encode([
                'id' => 'gid://shopify/Collection/200',
                'title' => 'Winter Collection',
                'handle' => 'winter-collection',
            ]),
            // Child Product 1 for Collection 2
            json_encode([
                'id' => 'gid://shopify/Product/3',
                'handle' => 'wool-coat',
                'title' => 'Wool Coat',
                '__parentId' => 'gid://shopify/Collection/200',
            ]),
        ];
        file_put_contents($filePath, implode("\n", $jsonlLines));

        $exporter = new ShopifyBulkExporter('test-store.myshopify.com', 'token123');
        $hierarchical = iterator_to_array($exporter->streamHierarchical($filePath));

        $this->assertCount(2, $hierarchical);

        // Verify first parent & its 2 children
        $first = $hierarchical[0];
        $this->assertEquals('gid://shopify/Collection/100', $first['parent']['id']);
        $this->assertEquals('Summer Collection', $first['parent']['title']);
        $this->assertCount(2, $first['children']);
        $this->assertEquals('gid://shopify/Product/1', $first['children'][0]['id']);
        $this->assertEquals('gid://shopify/Product/2', $first['children'][1]['id']);

        // Verify second parent & its 1 child
        $second = $hierarchical[1];
        $this->assertEquals('gid://shopify/Collection/200', $second['parent']['id']);
        $this->assertEquals('Winter Collection', $second['parent']['title']);
        $this->assertCount(1, $second['children']);
        $this->assertEquals('gid://shopify/Product/3', $second['children'][0]['id']);
    }

    public function test_export_collections_to_csv_generates_valid_csv_files(): void
    {
        $filePath = $this->tempDir . DIRECTORY_SEPARATOR . 'collections_sample.jsonl';
        $jsonlLines = [
            json_encode([
                'id' => 'gid://shopify/Collection/100',
                'title' => 'Plush Toys',
                'handle' => 'plush-toys',
                'descriptionHtml' => '<p>Soft toys</p>',
                'updatedAt' => '2024-01-01T00:00:00Z',
                'sortOrder' => 'MANUAL',
                'seo' => ['title' => 'Plush SEO', 'description' => 'Plush Meta'],
                'image' => ['url' => 'https://example.com/img.jpg', 'altText' => 'Image Alt'],
                'ruleSet' => ['appliedDisjunctively' => false, 'rules' => []],
            ]),
            json_encode([
                'id' => 'gid://shopify/Product/999',
                'handle' => 'ricemonster',
                'title' => 'Ricemonster Plush',
                '__parentId' => 'gid://shopify/Collection/100',
            ]),
        ];
        file_put_contents($filePath, implode("\n", $jsonlLines));

        $exporter = new ShopifyBulkExporter('test-store.myshopify.com', 'token123');
        $csvResult = $exporter->exportCollectionsToCsv($filePath, $this->tempDir);

        $this->assertFileExists($csvResult['collections_csv']);
        $this->assertFileExists($csvResult['products_csv']);
        $this->assertEquals(1, $csvResult['collections_count']);
        $this->assertEquals(1, $csvResult['products_count']);

        $collectionsCsvContent = file_get_contents($csvResult['collections_csv']);
        $this->assertStringContainsString('Plush Toys', $collectionsCsvContent);
        $this->assertStringContainsString('gid://shopify/Collection/100', $collectionsCsvContent);

        $productsCsvContent = file_get_contents($csvResult['products_csv']);
        $this->assertStringContainsString('Ricemonster Plush', $productsCsvContent);
        $this->assertStringContainsString('gid://shopify/Product/999', $productsCsvContent);
    }
}
