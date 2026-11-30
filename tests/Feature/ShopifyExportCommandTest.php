<?php

namespace Tests\Feature;

use App\Jobs\ProcessShopifyBulkExportJob;
use App\Services\ShopifyBulkExporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Mockery\MockInterface;
use Tests\TestCase;

class ShopifyExportCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_artisan_command_status_option(): void
    {
        $this->mock(ShopifyBulkExporter::class, function (MockInterface $mock) {
            $mock->shouldReceive('getStore')->andReturn('noodoll.myshopify.com');
            $mock->shouldReceive('getApiVersion')->andReturn('2024-10');
            $mock->shouldReceive('getCurrentBulkOperation')->once()->andReturn([
                'id' => 'gid://shopify/BulkOperation/12345',
                'status' => 'COMPLETED',
                'createdAt' => '2024-01-01T00:00:00Z',
                'completedAt' => '2024-01-01T00:05:00Z',
                'objectCount' => 350,
                'fileSize' => 84000,
                'url' => 'https://shopify.com/result.jsonl',
                'errorCode' => null,
            ]);
        });

        $this->artisan('shopify:export --status')
            ->expectsOutputToContain('Shopify Bulk Exporter')
            ->expectsOutputToContain('COMPLETED')
            ->assertExitCode(0);
    }

    public function test_artisan_command_dispatches_queued_job(): void
    {
        Queue::fake();

        $this->mock(ShopifyBulkExporter::class, function (MockInterface $mock) {
            $mock->shouldReceive('getStore')->andReturn('noodoll.myshopify.com');
            $mock->shouldReceive('getApiVersion')->andReturn('2024-10');
        });

        $this->artisan('shopify:export collections --queue')
            ->expectsOutputToContain("Export job for 'collections' successfully dispatched to the queue.")
            ->assertExitCode(0);

        Queue::assertPushed(ProcessShopifyBulkExportJob::class, function ($job) {
            return $job->type === 'collections' && $job->persistToDb === true && $job->exportToCsv === true;
        });
    }

    public function test_artisan_command_validates_invalid_export_type(): void
    {
        $this->mock(ShopifyBulkExporter::class, function (MockInterface $mock) {
            $mock->shouldReceive('getStore')->andReturn('noodoll.myshopify.com');
            $mock->shouldReceive('getApiVersion')->andReturn('2024-10');
        });

        $this->artisan('shopify:export invalid_type')
            ->expectsOutputToContain("Invalid export type 'invalid_type'")
            ->assertExitCode(1);
    }
}
