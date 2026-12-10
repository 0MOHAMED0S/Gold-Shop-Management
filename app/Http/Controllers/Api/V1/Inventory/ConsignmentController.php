<?php

namespace App\Http\Controllers\Api\V1\Inventory;

use App\Http\Controllers\Concerns\HandlesIdempotentRequests;
use App\Http\Controllers\Concerns\ScopesInventoryQueries;
use App\Http\Controllers\Controller;
use App\Http\Requests\Inventory\StoreConsignmentReceiptRequest;
use App\Http\Resources\Inventory\ConsignmentReceiptResource;
use App\Models\ConsignmentReceipt;
use App\Services\Idempotency\IdempotencyService;
use App\Services\Inventory\ConsignmentService;
use App\Support\Responses\ApiResponse;
use App\Support\Tenancy\OperatingContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use OpenApi\Attributes as OA;

class ConsignmentController extends Controller
{
    use HandlesIdempotentRequests;
    use ScopesInventoryQueries;

    public function __construct(
        private readonly ConsignmentService $consignmentService,
        private readonly IdempotencyService $idempotencyService,
    ) {}

    #[OA\Get(
        path: '/v1/inventory/consignments',
        tags: ['Inventory - Consignment'],
        summary: 'List consignment receipts in authorized branches',
        security: [['sanctum' => []]],
        parameters: [new OA\Parameter(name: 'X-Branch-Id', in: 'header', required: false, schema: new OA\Schema(type: 'integer'))],
        responses: [
            new OA\Response(response: 200, description: 'Consignment receipt list'),
            new OA\Response(response: 403, description: 'Forbidden'),
        ]
    )]
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', ConsignmentReceipt::class);

        /** @var OperatingContext $context */
        $context = app(OperatingContext::class);

        $query = ConsignmentReceipt::query()
            ->with(['branch', 'items.inTransitTransfer:id,shop_id,from_branch_id,to_branch_id'])
            ->forShop($context->shopId)
            ->orderByDesc('id');

        $this->applyDirectBranchScope($query, $context, $request->user());

        return ApiResponse::success(ConsignmentReceiptResource::collection($query->get()));
    }

    #[OA\Post(
        path: '/v1/inventory/consignments',
        tags: ['Inventory - Consignment'],
        summary: 'Receive merchant consigned gold items separate from shop-owned totals (idempotent)',
        security: [['sanctum' => []]],
        parameters: [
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
                required: ['receipt_number', 'merchant_code', 'merchant_name', 'items'],
                properties: [
                    new OA\Property(property: 'receipt_number', type: 'string', maxLength: 64, example: 'CON-001'),
                    new OA\Property(property: 'merchant_id', type: 'integer', minimum: 1, nullable: true),
                    new OA\Property(property: 'merchant_code', type: 'string', maxLength: 64, example: 'MRC-900'),
                    new OA\Property(property: 'merchant_name', type: 'string', maxLength: 150, example: 'Cairo Bullion Traders'),
                    new OA\Property(property: 'notes', type: 'string', maxLength: 500, nullable: true),
                    new OA\Property(
                        property: 'items',
                        type: 'array',
                        minItems: 1,
                        items: new OA\Items(
                            required: ['code', 'name', 'karat', 'weight_mg'],
                            properties: [
                                new OA\Property(property: 'code', type: 'string', maxLength: 64, example: 'CON-5G'),
                                new OA\Property(property: 'name', type: 'string', maxLength: 150, example: 'Consigned 21k Ring'),
                                new OA\Property(property: 'karat', type: 'integer', minimum: 1, maximum: 24, example: 21),
                                new OA\Property(property: 'weight_mg', type: 'integer', minimum: 1, maximum: 100000000000, example: 5000),
                                new OA\Property(property: 'price_piasters', type: 'integer', minimum: 0, nullable: true),
                            ],
                            type: 'object'
                        )
                    ),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 201, description: 'Consignment receipt recorded or replayed'),
            new OA\Response(response: 403, description: 'Forbidden or inactive/unauthorized branch'),
            new OA\Response(response: 409, description: 'Idempotency conflict or duplicate code/receipt'),
            new OA\Response(response: 422, description: 'Validation error, missing branch context, or missing Idempotency-Key'),
        ]
    )]
    public function store(StoreConsignmentReceiptRequest $request): JsonResponse
    {
        Gate::authorize('create', ConsignmentReceipt::class);

        /** @var OperatingContext $context */
        $context = app(OperatingContext::class);
        $validated = $request->validated();
        $normalizedItems = collect($validated['items'])
            ->map(static fn (array $item): array => [
                'code' => strtoupper(trim((string) $item['code'])),
                'name' => trim((string) $item['name']),
                'karat' => (int) $item['karat'],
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
            operationType: 'inventory.consignment.receive',
            canonicalPayload: [
                'branch_id' => $context->branchId,
                'receipt_number' => $validated['receipt_number'],
                'merchant_id' => isset($validated['merchant_id']) ? (int) $validated['merchant_id'] : null,
                'merchant_code' => $validated['merchant_code'],
                'merchant_name' => trim((string) $validated['merchant_name']),
                'notes' => $validated['notes'] ?? null,
                'items' => $normalizedItems,
            ],
            operation: function () use ($context, $validated, $request): array {
                $receipt = $this->consignmentService->receiveConsignment($context, $validated, $request->user());

                return [
                    'status' => 201,
                    'resource' => $receipt,
                    'body' => $this->idempotentBody(
                        (new ConsignmentReceiptResource($receipt))->resolve($request),
                        'Consigned gold received successfully.'
                    ),
                ];
            }
        );
    }

    #[OA\Get(
        path: '/v1/inventory/consignments/{consignmentReceipt}',
        tags: ['Inventory - Consignment'],
        summary: 'Show details for a consignment receipt',
        security: [['sanctum' => []]],
        parameters: [new OA\Parameter(name: 'consignmentReceipt', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [
            new OA\Response(response: 200, description: 'Consignment receipt details'),
            new OA\Response(response: 403, description: 'Forbidden'),
            new OA\Response(response: 404, description: 'Not found'),
        ]
    )]
    public function show(ConsignmentReceipt $consignmentReceipt): JsonResponse
    {
        Gate::authorize('view', $consignmentReceipt);

        $consignmentReceipt->load(['branch', 'items.inTransitTransfer:id,shop_id,from_branch_id,to_branch_id']);

        return ApiResponse::success(new ConsignmentReceiptResource($consignmentReceipt));
    }
}
