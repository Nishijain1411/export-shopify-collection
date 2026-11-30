<?php

namespace App\Http\Controllers;

use App\Jobs\DownloadAndProcessShopifyBulkResultJob;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class ShopifyWebhookController extends Controller
{
    /**
     * Handle incoming bulk_operations/finish webhook from Shopify.
     */
    public function handleBulkOperationFinish(Request $request): JsonResponse
    {
        $topic = $request->header('X-Shopify-Topic', 'bulk_operations/finish');
        $shopDomain = $request->header('X-Shopify-Shop-Domain');
        $payload = $request->all();

        $operationId = $payload['admin_graphql_api_id'] ?? null;
        $status = strtolower((string) ($payload['status'] ?? ''));
        $downloadUrl = $payload['response_data_url'] ?? null;
        $errorCode = $payload['error_code'] ?? null;

        Log::info("Received Shopify bulk operation webhook", [
            'topic' => $topic,
            'shop' => $shopDomain,
            'operation_id' => $operationId,
            'status' => $status,
            'error_code' => $errorCode,
        ]);

        if ($status !== 'completed') {
            Log::warning("Shopify bulk operation did not complete successfully", [
                'operation_id' => $operationId,
                'status' => $status,
                'error_code' => $errorCode,
            ]);

            return response()->json([
                'status' => 'acknowledged',
                'message' => "Bulk operation status was '{$status}'. No processing required.",
            ], 200);
        }

        // Dispatch queued job to download and stream-process the JSONL
        DownloadAndProcessShopifyBulkResultJob::dispatch(
            bulkOperationId: $operationId,
            downloadUrl: $downloadUrl,
            persistToDb: true,
            exportToCsv: true
        );

        Log::info("Dispatched DownloadAndProcessShopifyBulkResultJob from webhook", [
            'operation_id' => $operationId,
        ]);

        return response()->json([
            'status' => 'queued',
            'message' => 'Bulk operation result processing has been queued.',
            'operation_id' => $operationId,
        ], 200);
    }
}
