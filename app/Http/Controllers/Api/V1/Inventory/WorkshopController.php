<?php

namespace App\Http\Controllers\Api\V1\Inventory;

use App\Exceptions\InventoryException;
use App\Http\Controllers\Concerns\HandlesIdempotentRequests;
use App\Http\Controllers\Concerns\ScopesInventoryQueries;
use App\Http\Controllers\Controller;
use App\Http\Requests\Inventory\ApproveWastageRequest;
use App\Http\Requests\Inventory\StoreWorkshopOrderRequest;
use App\Http\Requests\Inventory\StoreWorkshopReceiptRequest;
use App\Http\Resources\Inventory\WastageRecordResource;
use App\Http\Resources\Inventory\WorkshopOrderResource;
use App\Http\Resources\Inventory\WorkshopReceiptResource;
use App\Models\ScrapGoldLot;
use App\Models\WastageRecord;
use App\Models\WorkshopOrder;
use App\Services\Idempotency\IdempotencyService;
use App\Services\Inventory\WorkshopService;
use App\Support\Responses\ApiResponse;
use App\Support\Tenancy\OperatingContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use OpenApi\Attributes as OA;

class WorkshopController extends Controller
{
    use HandlesIdempotentRequests;
    use ScopesInventoryQueries;

    public function __construct(
        private readonly WorkshopService $workshopService,
        private readonly IdempotencyService $idempotencyService,
    ) {}

    #[OA\Get(
        path: '/v1/inventory/workshop-orders',
        tags: ['Inventory - Workshop'],
        summary: 'List workshop orders within authorized locations',
        security: [['sanctum' => []]],
        parameters: [new OA\Parameter(name: 'X-Branch-Id', in: 'header', required: false, schema: new OA\Schema(type: 'integer'))],
        responses: [
            new OA\Response(response: 200, description: 'Workshop orders list'),
            new OA\Response(response: 403, description: 'Forbidden'),
        ]
    )]
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', WorkshopOrder::class);

        /** @var OperatingContext $context */
        $context = app(OperatingContext::class);

        $query = WorkshopOrder::query()
            ->with(['branch', 'scrapLot', 'receipt', 'wastageRecord', 'returnedItems.inTransitTransfer:id,shop_id,from_branch_id,to_branch_id'])
            ->forShop($context->shopId)
            ->orderByDesc('id');

        $this->applyDirectBranchScope($query, $context, $request->user());

        return ApiResponse::success(WorkshopOrderResource::collection($query->get()));
    }

    #[OA\Post(
        path: '/v1/inventory/scrap-lots/{scrapGoldLot}/workshop-orders',
        tags: ['Inventory - Workshop'],
        summary: 'Dispatch scrap gold weight to a workshop (idempotent)',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'scrapGoldLot', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'Idempotency-Key', in: 'header', required: true, schema: new OA\Schema(type: 'string', maxLength: 128)),
            new OA\Parameter(
                name: 'X-Branch-Id',
                in: 'header',
                required: false,
                description: 'Required for branched-shop users without a default or sole active branch; omit for branchless shops.',
                schema: new OA\Schema(type: 'integer')
            ),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['order_number', 'workshop_name', 'sent_weight_mg'],
                properties: [
                    new OA\Property(property: 'order_number', type: 'string', maxLength: 64, example: 'WKS-001'),
                    new OA\Property(property: 'workshop_name', type: 'string', maxLength: 150, example: 'Al-Haramain Workshop'),
                    new OA\Property(property: 'sent_weight_mg', type: 'integer', minimum: 1, maximum: 100000000000, example: 20000),
                    new OA\Property(property: 'notes', type: 'string', maxLength: 500, nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 201, description: 'Workshop order dispatched or replayed'),
            new OA\Response(response: 403, description: 'Forbidden or invalid operating branch'),
            new OA\Response(response: 404, description: 'Scrap gold lot not found'),
            new OA\Response(response: 409, description: 'Idempotency conflict, lineage mismatch, or duplicate order number'),
            new OA\Response(response: 422, description: 'Insufficient scrap weight, missing Idempotency-Key, or validation error'),
        ]
    )]
    public function storeOrder(StoreWorkshopOrderRequest $request, ScrapGoldLot $scrapGoldLot): JsonResponse
    {
        Gate::authorize('dispatchToWorkshop', $scrapGoldLot);

        /** @var OperatingContext $context */
        $context = app(OperatingContext::class);
        $validated = $request->validated();

        return $this->runIdempotent(
            idempotencyService: $this->idempotencyService,
            request: $request,
            shopId: $context->shopId,
            operationType: 'inventory.workshop.dispatch',
            canonicalPayload: [
                'scrap_lot_id' => $scrapGoldLot->id,
                'branch_id' => $scrapGoldLot->branch_id,
                'order_number' => $validated['order_number'],
                'workshop_name' => trim((string) $validated['workshop_name']),
                'sent_weight_mg' => (int) $validated['sent_weight_mg'],
                'notes' => $validated['notes'] ?? null,
            ],
            operation: function () use ($context, $scrapGoldLot, $validated, $request): array {
                $order = $this->workshopService->dispatchToWorkshop($context, $scrapGoldLot, $validated, $request->user());

                return [
                    'status' => 201,
                    'resource' => $order,
                    'body' => $this->idempotentBody(
                        (new WorkshopOrderResource($order))->resolve($request),
                        'Scrap gold dispatched to workshop.'
                    ),
                ];
            }
        );
    }

    #[OA\Get(
        path: '/v1/inventory/workshop-orders/{workshopOrder}',
        tags: ['Inventory - Workshop'],
        summary: 'Get a single workshop order with receipt, wastage record, and returned pieces',
        security: [['sanctum' => []]],
        parameters: [new OA\Parameter(name: 'workshopOrder', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [
            new OA\Response(response: 200, description: 'Workshop order details'),
            new OA\Response(response: 403, description: 'Forbidden'),
            new OA\Response(response: 404, description: 'Not found'),
        ]
    )]
    public function showOrder(WorkshopOrder $workshopOrder): JsonResponse
    {
        Gate::authorize('view', $workshopOrder);

        $workshopOrder->load(['branch', 'scrapLot', 'receipt', 'wastageRecord', 'returnedItems.inTransitTransfer:id,shop_id,from_branch_id,to_branch_id']);

        return ApiResponse::success(new WorkshopOrderResource($workshopOrder));
    }

    #[OA\Post(
        path: '/v1/inventory/workshop-orders/{workshopOrder}/receipts',
        tags: ['Inventory - Workshop'],
        summary: 'Receive finished pieces from workshop and enforce wastage threshold (idempotent)',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'workshopOrder', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'Idempotency-Key', in: 'header', required: true, schema: new OA\Schema(type: 'string', maxLength: 128)),
            new OA\Parameter(
                name: 'X-Branch-Id',
                in: 'header',
                required: false,
                description: 'Optional branch context header; when supplied on a branched shop, must match the workshop order branch.',
                schema: new OA\Schema(type: 'integer')
            ),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['receipt_number', 'items'],
                properties: [
                    new OA\Property(property: 'receipt_number', type: 'string', maxLength: 64, example: 'WR-001'),
                    new OA\Property(property: 'notes', type: 'string', maxLength: 500, nullable: true),
                    new OA\Property(
                        property: 'items',
                        type: 'array',
                        minItems: 1,
                        items: new OA\Items(
                            required: ['code', 'name', 'weight_mg'],
                            properties: [
                                new OA\Property(property: 'code', type: 'string', maxLength: 64, example: 'P1-12G'),
                                new OA\Property(property: 'name', type: 'string', maxLength: 150, example: '21k Necklace'),
                                new OA\Property(property: 'karat', type: 'integer', minimum: 1, maximum: 24, example: 21),
                                new OA\Property(property: 'weight_mg', type: 'integer', minimum: 1, maximum: 100000000000, example: 12000),
                                new OA\Property(property: 'price_piasters', type: 'integer', minimum: 0, nullable: true),
                            ],
                            type: 'object'
                        )
                    ),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 201, description: 'Workshop receipt recorded or replayed'),
            new OA\Response(response: 403, description: 'Forbidden or invalid operating branch'),
            new OA\Response(response: 404, description: 'Workshop order not found'),
            new OA\Response(response: 409, description: 'Order already received, lineage mismatch, insufficient in-workshop weight, or idempotency conflict'),
            new OA\Response(response: 422, description: 'Returned weight exceeds sent weight, karat mismatch, missing Idempotency-Key, or validation error'),
        ]
    )]
    public function receiveOrder(StoreWorkshopReceiptRequest $request, WorkshopOrder $workshopOrder): JsonResponse
    {
        Gate::authorize('receive', $workshopOrder);

        /** @var OperatingContext $context */
        $context = app(OperatingContext::class);
        if ($context->hasBranches && $context->isBranchScoped() && (int) $workshopOrder->branch_id !== (int) $context->branchId) {
            throw InventoryException::invalidBranchForOperation(
                'Workshop order belongs to a different branch than your active operating context.'
            );
        }

        $validated = $request->validated();
        $normalizedItems = collect($validated['items'])
            ->map(static fn (array $item): array => [
                'code' => strtoupper(trim((string) $item['code'])),
                'name' => trim((string) $item['name']),
                'karat' => isset($item['karat']) ? (int) $item['karat'] : (int) $workshopOrder->karat,
                'weight_mg' => (int) $item['weight_mg'],
                'price_piasters' => isset($item['price_piasters']) ? (int) $item['price_piasters'] : null,
            ])
            ->sortBy([
                ['code', 'asc'],
                ['name', 'asc'],
                ['karat', 'asc'],
                ['weight_mg', 'asc'],
            ])
            ->values()
            ->all();

        return $this->runIdempotent(
            idempotencyService: $this->idempotencyService,
            request: $request,
            shopId: $context->shopId,
            operationType: 'inventory.workshop.receive',
            canonicalPayload: [
                'workshop_order_id' => $workshopOrder->id,
                'branch_id' => $workshopOrder->branch_id,
                'receipt_number' => $validated['receipt_number'],
                'notes' => $validated['notes'] ?? null,
                'items' => $normalizedItems,
            ],
            operation: function () use ($context, $workshopOrder, $validated, $request): array {
                $receipt = $this->workshopService->receiveFromWorkshop($context, $workshopOrder, $validated, $request->user());

                return [
                    'status' => 201,
                    'resource' => $receipt,
                    'body' => $this->idempotentBody(
                        (new WorkshopReceiptResource($receipt))->resolve($request),
                        'Workshop receipt recorded.'
                    ),
                ];
            }
        );
    }

    #[OA\Post(
        path: '/v1/inventory/wastages/{wastageRecord}/approve',
        tags: ['Inventory - Workshop'],
        summary: 'Approve excess workshop wastage (Owner only, concurrency-safe, idempotent)',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'wastageRecord', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'Idempotency-Key', in: 'header', required: true, schema: new OA\Schema(type: 'string', maxLength: 128)),
            new OA\Parameter(
                name: 'X-Branch-Id',
                in: 'header',
                required: false,
                description: 'Optional branch context header; when supplied on a branched shop, must match the wastage record branch.',
                schema: new OA\Schema(type: 'integer')
            ),
        ],
        requestBody: new OA\RequestBody(
            required: false,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'notes', type: 'string', maxLength: 500, nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Wastage approved and pending pieces activated, or idempotently replayed'),
            new OA\Response(response: 403, description: 'Only authorized approver (Owner) in valid branch context may approve wastage'),
            new OA\Response(response: 404, description: 'Wastage record not found'),
            new OA\Response(response: 409, description: 'Wastage already approved, lineage/state mismatch, or idempotency conflict'),
            new OA\Response(response: 422, description: 'Validation error or missing Idempotency-Key'),
        ]
    )]
    public function approveWastage(ApproveWastageRequest $request, WastageRecord $wastageRecord): JsonResponse
    {
        Gate::authorize('approve', $wastageRecord);

        /** @var OperatingContext $context */
        $context = app(OperatingContext::class);
        if ($context->hasBranches && $context->isBranchScoped() && (int) $wastageRecord->branch_id !== (int) $context->branchId) {
            throw InventoryException::invalidBranchForOperation(
                'Wastage record belongs to a different branch than your active operating context.'
            );
        }

        $validated = $request->validated();

        return $this->runIdempotent(
            idempotencyService: $this->idempotencyService,
            request: $request,
            shopId: $context->shopId,
            operationType: 'inventory.wastage.approve',
            canonicalPayload: [
                'wastage_record_id' => $wastageRecord->id,
                'branch_id' => $wastageRecord->branch_id,
                'notes' => $validated['notes'] ?? null,
            ],
            operation: function () use ($context, $wastageRecord, $validated, $request): array {
                $approved = $this->workshopService->approveWastage(
                    $context,
                    $wastageRecord,
                    $validated['notes'] ?? null,
                    $request->user()
                );

                return [
                    'status' => 200,
                    'resource' => $approved,
                    'body' => $this->idempotentBody(
                        (new WastageRecordResource($approved))->resolve($request),
                        'Excess wastage approved and gold pieces activated.'
                    ),
                ];
            }
        );
    }
}
