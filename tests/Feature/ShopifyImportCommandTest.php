<?php

namespace Tests\Feature;

use App\Jobs\ProcessShopifyBulkImportJob;
use App\Services\ShopifyBulkImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Mockery\MockInterface;
use Tests\TestCase;

class ShopifyImportCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_import_command_status_option(): void
    {
        $this->mock(ShopifyBulkImporter::class, function (MockInterface $mock) {
            $mock->shouldReceive('getStore')->andReturn('ds-demo-testing.myshopify.com');
            $mock->shouldReceive('getApiVersion')->andReturn('2024-10');
            $mock->shouldReceive('getCurrentBulkOperation')->with('MUTATION')->once()->andReturn([
                'id' => 'gid://shopify/BulkOperation/9901',
                'status' => 'COMPLETED',
                'createdAt' => '2026-12-01T00:00:00Z',
                'completedAt' => '2026-12-01T00:02:00Z',
                'objectCount' => 15,
                'url' => 'https://shopify.com/mutation-result.jsonl',
                'errorCode' => null,
            ]);
        });

        $this->artisan('shopify:import --status')
            ->expectsOutputToContain('Shopify Bulk Importer')
            ->expectsOutputToContain('COMPLETED')
            ->assertExitCode(0);
    }

    public function test_import_command_dispatches_queued_job(): void
    {
        Queue::fake();

        $this->mock(ShopifyBulkImporter::class, function (MockInterface $mock) {
            $mock->shouldReceive('getStore')->andReturn('ds-demo-testing.myshopify.com');
            $mock->shouldReceive('getApiVersion')->andReturn('2024-10');
        });

        $this->artisan('shopify:import collections --queue --resolve-handles')
            ->expectsOutputToContain("Import job for 'collections' successfully dispatched to the queue.")
            ->assertExitCode(0);

        Queue::assertPushed(ProcessShopifyBulkImportJob::class, function ($job) {
            return $job->type === 'collections' && $job->resolveProductHandles === true && $job->toDb === false;
        });
    }

    public function test_import_command_validates_invalid_type(): void
    {
        $this->mock(ShopifyBulkImporter::class, function (MockInterface $mock) {
            $mock->shouldReceive('getStore')->andReturn('ds-demo-testing.myshopify.com');
            $mock->shouldReceive('getApiVersion')->andReturn('2024-10');
        });

        $this->artisan('shopify:import invalid_type')
            ->expectsOutputToContain("Invalid import type 'invalid_type'")
            ->assertExitCode(1);
    }

    public function test_import_command_dry_run_generates_jsonl_without_mutating_shopify(): void
    {
        $this->mock(ShopifyBulkImporter::class, function (MockInterface $mock) {
            $mock->shouldReceive('getStore')->andReturn('ds-demo-testing.myshopify.com');
            $mock->shouldReceive('getApiVersion')->andReturn('2024-10');
            $mock->shouldReceive('importCollectionsFromCsv')
                ->once()
                ->with(null, null, false, true, \Mockery::type('callable'))
                ->andReturn([
                    'status' => 'dry_run',
                    'collections_csv' => 'storage/app/shopify/collections.csv',
                    'products_csv' => 'storage/app/shopify/collection_products.csv',
                    'jsonl_path' => 'storage/app/shopify/imports/collections_vars.jsonl',
                    'records_count' => 12,
                    'skipped_count' => 0,
                ]);
        });

        $this->artisan('shopify:import collections --dry-run')
            ->expectsOutputToContain('Records prepared: 12')
            ->expectsOutputToContain('Dry-run completed')
            ->assertExitCode(0);
    }
}
