<?php

namespace App\Http\Controllers\Api\V1\Inventory;

use App\Exceptions\InventoryException;
use App\Http\Controllers\Concerns\HandlesIdempotentRequests;
use App\Http\Controllers\Concerns\ScopesInventoryQueries;
use App\Http\Controllers\Controller;
use App\Http\Requests\Inventory\AcceptBranchTransferRequest;
use App\Http\Requests\Inventory\CancelBranchTransferRequest;
use App\Http\Requests\Inventory\StoreBranchTransferRequest;
use App\Http\Resources\Inventory\BranchTransferReceiptResource;
use App\Http\Resources\Inventory\BranchTransferResource;
use App\Models\BranchTransfer;
use App\Services\Idempotency\IdempotencyService;
use App\Services\Inventory\BranchTransferService;
use App\Support\Responses\ApiResponse;
use App\Support\Tenancy\OperatingContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use OpenApi\Attributes as OA;

class BranchTransferController extends Controller
{
    use HandlesIdempotentRequests;
    use ScopesInventoryQueries;

    public function __construct(
        private readonly BranchTransferService $branchTransferService,
        private readonly IdempotencyService $idempotencyService,
    ) {}

    #[OA\Get(
        path: '/v1/inventory/transfers',
        tags: ['Inventory - Transfers'],
        summary: 'List inter-branch transfers involving authorized branches',
        security: [['sanctum' => []]],
        parameters: [new OA\Parameter(name: 'X-Branch-Id', in: 'header', required: false, schema: new OA\Schema(type: 'integer'))],
        responses: [
            new OA\Response(response: 200, description: 'Transfer list'),
            new OA\Response(response: 403, description: 'Forbidden'),
        ]
    )]
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', BranchTransfer::class);

        /** @var OperatingContext $context */
        $context = app(OperatingContext::class);

        $query = BranchTransfer::query()
            ->with([
                'fromBranch',
                'toBranch',
                'items.goldItem.inTransitTransfer:id,shop_id,from_branch_id,to_branch_id',
                'receipts.items.goldItem.inTransitTransfer:id,shop_id,from_branch_id,to_branch_id',
            ])
            ->forShop($context->shopId)
            ->orderByDesc('id');

        $this->applyBranchPairScope($query, $context, $request->user(), 'from_branch_id', 'to_branch_id');

        return ApiResponse::success(BranchTransferResource::collection($query->get()));
    }

    #[OA\Post(
        path: '/v1/inventory/transfers',
        tags: ['Inventory - Transfers'],
        summary: 'Create and dispatch an inter-branch transfer from active branch (idempotent)',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'Idempotency-Key', in: 'header', required: true, schema: new OA\Schema(type: 'string', maxLength: 128)),
            new OA\Parameter(
                name: 'X-Branch-Id',
                in: 'header',
                required: false,
                description: 'Required for branched-shop users without a default or sole active branch; inter-branch transfers are not supported for branchless shops.',
                schema: new OA\Schema(type: 'integer')
            ),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['transfer_number', 'to_branch_id', 'item_ids'],
                properties: [
                    new OA\Property(property: 'transfer_number', type: 'string', maxLength: 64, example: 'TRN-001'),
                    new OA\Property(property: 'to_branch_id', type: 'integer', minimum: 1, example: 2),
                    new OA\Property(
                        property: 'item_ids',
                        type: 'array',
                        minItems: 1,
                        items: new OA\Items(type: 'integer', minimum: 1)
                    ),
                    new OA\Property(property: 'notes', type: 'string', maxLength: 500, nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 201, description: 'Transfer dispatched or replayed'),
            new OA\Response(response: 403, description: 'Forbidden or invalid operating/destination branch'),
            new OA\Response(response: 409, description: 'Idempotency conflict or duplicate transfer number'),
            new OA\Response(response: 422, description: 'Invalid item state, branchless shop, missing branch context/Idempotency-Key, or validation failure'),
        ]
    )]
    public function store(StoreBranchTransferRequest $request): JsonResponse
    {
        Gate::authorize('create', BranchTransfer::class);

        /** @var OperatingContext $context */
        $context = app(OperatingContext::class);
        $validated = $request->validated();
        $sortedItemIds = array_values(array_map('intval', $validated['item_ids']));
        sort($sortedItemIds);

        return $this->runIdempotent(
            idempotencyService: $this->idempotencyService,
            request: $request,
            shopId: $context->shopId,
            operationType: 'inventory.transfer.create',
            canonicalPayload: [
                'from_branch_id' => $context->branchId,
                'transfer_number' => $validated['transfer_number'],
                'to_branch_id' => (int) $validated['to_branch_id'],
                'item_ids' => $sortedItemIds,
                'notes' => $validated['notes'] ?? null,
            ],
            operation: function () use ($context, $validated, $request): array {
                $transfer = $this->branchTransferService->createTransfer($context, $validated, $request->user());

                return [
                    'status' => 201,
                    'resource' => $transfer,
                    'body' => $this->idempotentBody(
                        (new BranchTransferResource($transfer))->resolve($request),
                        'Branch transfer dispatched.'
                    ),
                ];
            }
        );
    }

    #[OA\Get(
        path: '/v1/inventory/transfers/{branchTransfer}',
        tags: ['Inventory - Transfers'],
        summary: 'Show transfer details including items and partial receipts',
        security: [['sanctum' => []]],
        parameters: [new OA\Parameter(name: 'branchTransfer', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [
            new OA\Response(response: 200, description: 'Transfer details'),
            new OA\Response(response: 403, description: 'Forbidden'),
            new OA\Response(response: 404, description: 'Not found'),
        ]
    )]
    public function show(BranchTransfer $branchTransfer): JsonResponse
    {
        Gate::authorize('view', $branchTransfer);

        $branchTransfer->load([
            'fromBranch',
            'toBranch',
            'items.goldItem.inTransitTransfer:id,shop_id,from_branch_id,to_branch_id',
            'receipts.items.goldItem.inTransitTransfer:id,shop_id,from_branch_id,to_branch_id',
        ]);

        return ApiResponse::success(new BranchTransferResource($branchTransfer));
    }

    #[OA\Post(
        path: '/v1/inventory/transfers/{branchTransfer}/accept',
        tags: ['Inventory - Transfers'],
        summary: 'Accept all or selected items of a branch transfer at destination branch (idempotent)',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'branchTransfer', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'Idempotency-Key', in: 'header', required: true, schema: new OA\Schema(type: 'string', maxLength: 128)),
            new OA\Parameter(
                name: 'X-Branch-Id',
                in: 'header',
                required: false,
                description: 'Optional branch context header; when supplied, must match the transfer destination branch.',
                schema: new OA\Schema(type: 'integer')
            ),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['receipt_number', 'item_ids'],
                properties: [
                    new OA\Property(property: 'receipt_number', type: 'string', maxLength: 64, example: 'TR-001'),
                    new OA\Property(
                        property: 'item_ids',
                        type: 'array',
                        minItems: 1,
                        items: new OA\Items(type: 'integer', minimum: 1)
                    ),
                    new OA\Property(property: 'notes', type: 'string', maxLength: 500, nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Transfer items accepted or replayed'),
            new OA\Response(response: 403, description: 'Forbidden for source, inactive, or unrelated branch'),
            new OA\Response(response: 404, description: 'Branch transfer not found'),
            new OA\Response(response: 409, description: 'Item already accepted, transfer cancelled, lineage mismatch, or idempotency conflict'),
            new OA\Response(response: 422, description: 'Item not in transfer, missing Idempotency-Key, or validation error'),
        ]
    )]
    public function accept(AcceptBranchTransferRequest $request, BranchTransfer $branchTransfer): JsonResponse
    {
        Gate::authorize('accept', $branchTransfer);

        /** @var OperatingContext $context */
        $context = app(OperatingContext::class);
        if ($context->hasBranches && $context->isBranchScoped() && (int) $branchTransfer->to_branch_id !== (int) $context->branchId) {
            throw InventoryException::invalidBranchForOperation(
                'Transfer items can only be accepted while operating in the destination branch.'
            );
        }

        $validated = $request->validated();
        $sortedItemIds = array_values(array_map('intval', $validated['item_ids']));
        sort($sortedItemIds);

        return $this->runIdempotent(
            idempotencyService: $this->idempotencyService,
            request: $request,
            shopId: $context->shopId,
            operationType: 'inventory.transfer.accept',
            canonicalPayload: [
                'branch_transfer_id' => $branchTransfer->id,
                'branch_id' => $branchTransfer->to_branch_id,
                'receipt_number' => $validated['receipt_number'],
                'item_ids' => $sortedItemIds,
                'notes' => $validated['notes'] ?? null,
            ],
            operation: function () use ($context, $branchTransfer, $validated, $request): array {
                $receipt = $this->branchTransferService->acceptItems($context, $branchTransfer, $validated, $request->user());

                return [
                    'status' => 200,
                    'resource' => $receipt,
                    'body' => $this->idempotentBody(
                        (new BranchTransferReceiptResource($receipt))->resolve($request),
                        'Transfer items accepted.'
                    ),
                ];
            }
        );
    }

    #[OA\Post(
        path: '/v1/inventory/transfers/{branchTransfer}/cancel',
        tags: ['Inventory - Transfers'],
        summary: 'Cancel an unaccepted transfer and return items to source branch (idempotent)',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'branchTransfer', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'Idempotency-Key', in: 'header', required: true, schema: new OA\Schema(type: 'string', maxLength: 128)),
            new OA\Parameter(
                name: 'X-Branch-Id',
                in: 'header',
                required: false,
                description: 'Optional branch context header; when supplied, must match the transfer source branch.',
                schema: new OA\Schema(type: 'integer')
            ),
        ],
        requestBody: new OA\RequestBody(
            required: false,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'reason', type: 'string', maxLength: 500, nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Transfer cancelled or replayed'),
            new OA\Response(response: 403, description: 'Forbidden or invalid operating branch'),
            new OA\Response(response: 404, description: 'Branch transfer not found'),
            new OA\Response(response: 409, description: 'Transfer already partially accepted, finalized, lineage mismatch, or idempotency conflict'),
            new OA\Response(response: 422, description: 'Validation error or missing Idempotency-Key'),
        ]
    )]
    public function cancel(CancelBranchTransferRequest $request, BranchTransfer $branchTransfer): JsonResponse
    {
        Gate::authorize('cancel', $branchTransfer);

        /** @var OperatingContext $context */
        $context = app(OperatingContext::class);
        if ($context->hasBranches && $context->isBranchScoped() && (int) $branchTransfer->from_branch_id !== (int) $context->branchId) {
            throw InventoryException::invalidBranchForOperation(
                'Transfer can only be cancelled from the source branch or by an authorized shop-wide user.'
            );
        }

        $validated = $request->validated();

        return $this->runIdempotent(
            idempotencyService: $this->idempotencyService,
            request: $request,
            shopId: $context->shopId,
            operationType: 'inventory.transfer.cancel',
            canonicalPayload: [
                'branch_transfer_id' => $branchTransfer->id,
                'branch_id' => $branchTransfer->from_branch_id,
                'reason' => $validated['reason'] ?? null,
            ],
            operation: function () use ($context, $branchTransfer, $validated, $request): array {
                $cancelled = $this->branchTransferService->cancelTransfer(
                    $context,
                    $branchTransfer,
                    $validated['reason'] ?? null,
                    $request->user()
                );

                return [
                    'status' => 200,
                    'resource' => $cancelled,
                    'body' => $this->idempotentBody(
                        (new BranchTransferResource($cancelled))->resolve($request),
                        'Branch transfer cancelled.'
                    ),
                ];
            }
        );
    }
}
