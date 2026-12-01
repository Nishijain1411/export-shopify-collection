<?php

namespace Tests\Feature;

use App\Services\ShopifyBulkExporter;
use App\Services\ShopifyBulkImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Mockery\MockInterface;
use Tests\TestCase;

class ShopifyDashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_renders_simple_export_and_file_upload_import_ui(): void
    {
        $response = $this->get('/');

        $response->assertStatus(200);
        $response->assertSee('Export Collections');
        $response->assertSee('Export Blogs &amp; Articles', false);
        $response->assertSee('Import Collections');
        $response->assertSee('Import Blogs &amp; Articles', false);
        $response->assertSee('type="file"', false);
        $response->assertSee('Save to Computer');
    }

    public function test_dashboard_export_saves_csv_and_sets_download_links(): void
    {
        $tempJsonl = tempnam(sys_get_temp_dir(), 'jsonl_');
        file_put_contents($tempJsonl, json_encode(['id' => 'gid://shopify/Collection/1', 'title' => 'Demo']) . "\n");

        $this->mock(ShopifyBulkExporter::class, function (MockInterface $mock) use ($tempJsonl) {
            $mock->shouldReceive('getStore')->andReturn('ds-demo-testing.myshopify.com');
            $mock->shouldReceive('startExport')->with('collections')->once()->andReturn(['id' => 'op1']);
            $mock->shouldReceive('pollUntilComplete')->once()->andReturn(['id' => 'op1', 'status' => 'COMPLETED', 'url' => 'https://example.com/out.jsonl']);
            $mock->shouldReceive('downloadResult')->with('https://example.com/out.jsonl')->once()->andReturn($tempJsonl);
            $mock->shouldReceive('persistCollections')->with($tempJsonl)->once()->andReturn(['collections_count' => 1, 'products_count' => 0]);
            $mock->shouldReceive('exportCollectionsToCsv')->with($tempJsonl)->once()->andReturn([
                'collections_csv' => storage_path('app/shopify/collections_20261201_160000_dummy.csv'),
                'products_csv' => storage_path('app/shopify/collection_products_20261201_160000_dummy.csv'),
                'collections_count' => 1,
                'products_count' => 0,
            ]);
        });

        $response = $this->post('/shopify/export', ['type' => 'collections']);

        $response->assertRedirect(route('shopify.dashboard'));
        $response->assertSessionHas('status', 'Collections exported (1 collections, 0 product links).');
        $response->assertSessionHas('exported_files', [
            'collections_20261201_160000_dummy.csv',
            'collection_products_20261201_160000_dummy.csv',
        ]);

        @unlink($tempJsonl);
    }

    public function test_dashboard_import_accepts_uploaded_csv_from_local_system(): void
    {
        $csvContent = "shopify_id,title,handle\ngid://shopify/Collection/1,Test Col,test-col\n";
        $uploadedFile = UploadedFile::fake()->createWithContent('my_collections.csv', $csvContent);

        $this->mock(ShopifyBulkImporter::class, function (MockInterface $mock) {
            $mock->shouldReceive('importCollectionsFromCsv')
                ->once()
                ->withArgs(function (string $colPath, ?string $prodPath) {
                    return file_exists($colPath) && $prodPath === null;
                })
                ->andReturn([
                    'status' => 'completed',
                    'result' => ['succeeded_count' => 1, 'error_count' => 0, 'errors' => []],
                ]);
        });

        $response = $this->post('/shopify/import', [
            'import_type' => 'collections',
            'collections_file' => $uploadedFile,
        ]);

        $response->assertRedirect(route('shopify.dashboard'));
        $response->assertSessionHasNoErrors();
        $this->assertNull(session('error'), (string) session('error'));
        $response->assertSessionHas('status', 'Collections import finished: 1 succeeded, 0 failed.');
    }

    public function test_dashboard_import_displays_failure_reasons_clearly(): void
    {
        $csvContent = "shopify_id,title,handle\ngid://shopify/Collection/1,Test Col,test-col\n";
        $uploadedFile = UploadedFile::fake()->createWithContent('dup.csv', $csvContent);

        $this->mock(ShopifyBulkImporter::class, function (MockInterface $mock) {
            $mock->shouldReceive('importCollectionsFromCsv')
                ->once()
                ->andReturn([
                    'status' => 'completed',
                    'result' => [
                        'succeeded_count' => 0,
                        'error_count' => 2,
                        'error_summary' => ['Handle has already been taken' => 2],
                        'errors' => [
                            [
                                'line' => 1,
                                'title' => 'Test Col',
                                'handle' => 'test-col',
                                'field' => 'handle',
                                'message' => 'Handle has already been taken',
                            ],
                        ],
                    ],
                ]);
        });

        $response = $this->followingRedirects()->post('/shopify/import', [
            'import_type' => 'collections',
            'collections_file' => $uploadedFile,
        ]);

        $response->assertStatus(200);
        $response->assertSee('Collections import finished: 0 succeeded, 2 failed. Reason: Handle has already been taken (2).');
        $response->assertSee('Failure Reasons:');
        $response->assertSee('Test Col');
        $response->assertSee('test-col');
    }

    public function test_dashboard_csv_download_returns_file_and_blocks_invalid_paths(): void
    {
        $this->get('/shopify/csv/collections_20261201_160000_dummy.csv')
            ->assertStatus(200)
            ->assertHeader('content-disposition');

        $this->get('/shopify/csv/nonexistent.csv')->assertStatus(404);
        $this->get('/shopify/csv/.env')->assertStatus(404);
    }
}
