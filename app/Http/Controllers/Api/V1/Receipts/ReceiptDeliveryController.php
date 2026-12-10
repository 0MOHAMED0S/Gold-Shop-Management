<?php

namespace App\Http\Controllers\Api\V1\Receipts;

use App\Http\Controllers\Concerns\ScopesInventoryQueries;
use App\Http\Controllers\Controller;
use App\Http\Resources\Receipts\ReceiptDeliveryResource;
use App\Models\ReceiptDelivery;
use App\Services\Receipts\ReceiptDeliveryRetryService;
use App\Support\Responses\ApiResponse;
use App\Support\Tenancy\OperatingContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use OpenApi\Attributes as OA;

class ReceiptDeliveryController extends Controller
{
    use ScopesInventoryQueries;

    public function __construct(
        private readonly ReceiptDeliveryRetryService $retryService,
    ) {}

    #[OA\Get(
        path: '/v1/receipts/deliveries',
        tags: ['Offline Sync - Receipt Outbox'],
        summary: 'List transactional receipt delivery outbox jobs scoped to authenticated shop and authorized branches',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'X-Branch-Id', in: 'header', required: false, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'status', in: 'query', required: false, schema: new OA\Schema(type: 'string', enum: ['pending', 'sending', 'delivered', 'failed_permanent'])),
            new OA\Parameter(name: 'invoice_id', in: 'query', required: false, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Receipt delivery outbox list'),
            new OA\Response(response: 401, description: 'Unauthenticated'),
            new OA\Response(response: 403, description: 'Forbidden'),
        ]
    )]
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', ReceiptDelivery::class);

        /** @var OperatingContext $context */
        $context = app(OperatingContext::class);

        $query = ReceiptDelivery::query()
            ->with(['branch'])
            ->forShop($context->shopId)
            ->orderByDesc('id');

        $this->applyDirectBranchScope($query, $context, $request->user());

        if ($request->filled('status')) {
            $query->where('status', strtolower(trim((string) $request->query('status'))));
        }

        if ($request->filled('invoice_id')) {
            $query->where('invoice_id', (int) $request->query('invoice_id'));
        }

        return ApiResponse::success(ReceiptDeliveryResource::collection($query->get()));
    }

    #[OA\Get(
        path: '/v1/receipts/deliveries/{receiptDelivery}',
        tags: ['Offline Sync - Receipt Outbox'],
        summary: 'Show receipt outbox delivery details, attempt count, and external receipt reference',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'receiptDelivery', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Receipt delivery details'),
            new OA\Response(response: 401, description: 'Unauthenticated'),
            new OA\Response(response: 403, description: 'Forbidden'),
            new OA\Response(response: 404, description: 'Receipt delivery not found'),
        ]
    )]
    public function show(ReceiptDelivery $receiptDelivery): JsonResponse
    {
        Gate::authorize('view', $receiptDelivery);

        $receiptDelivery->load(['branch']);

        return ApiResponse::success(new ReceiptDeliveryResource($receiptDelivery));
    }

    #[OA\Post(
        path: '/v1/receipts/deliveries/{receiptDelivery}/retry',
        tags: ['Offline Sync - Receipt Outbox'],
        summary: 'Manually re-queue a failed or delayed receipt delivery reusing its exact original idempotency key (receipts.retry required)',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'receiptDelivery', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Receipt delivery re-queued'),
            new OA\Response(response: 401, description: 'Unauthenticated'),
            new OA\Response(response: 403, description: 'Forbidden (requires receipts.retry)'),
            new OA\Response(response: 404, description: 'Receipt delivery not found'),
            new OA\Response(response: 409, description: 'Already delivered or actively in progress under valid lease'),
        ]
    )]
    public function retry(Request $request, ReceiptDelivery $receiptDelivery): JsonResponse
    {
        Gate::authorize('retry', $receiptDelivery);

        /** @var OperatingContext $context */
        $context = app(OperatingContext::class);

        $requeued = $this->retryService->retry($context, $receiptDelivery, $request->user());

        return ApiResponse::success(
            new ReceiptDeliveryResource($requeued),
            'Receipt delivery re-queued for worker processing.'
        );
    }
}
