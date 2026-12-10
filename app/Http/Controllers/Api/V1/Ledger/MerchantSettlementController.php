<?php

namespace App\Http\Controllers\Api\V1\Ledger;

use App\Http\Controllers\Concerns\HandlesIdempotentRequests;
use App\Http\Controllers\Controller;
use App\Http\Requests\Ledger\ReverseLedgerDocumentRequest;
use App\Http\Requests\Ledger\StoreMerchantSettlementRequest;
use App\Http\Resources\Ledger\MerchantSettlementResource;
use App\Models\Merchant;
use App\Models\MerchantSettlement;
use App\Services\Idempotency\IdempotencyService;
use App\Services\Ledger\MerchantLedgerOperationService;
use App\Support\Ledger\LedgerBranchProvenance;
use App\Support\Responses\ApiResponse;
use App\Support\Tenancy\OperatingContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use OpenApi\Attributes as OA;

class MerchantSettlementController extends Controller
{
    use HandlesIdempotentRequests;

    public function __construct(
        private readonly MerchantLedgerOperationService $operationService,
        private readonly IdempotencyService $idempotencyService,
    ) {}

    #[OA\Get(
        path: '/v1/merchants/{merchant}/settlements',
        tags: ['Merchant Ledger'],
        summary: 'List gold-to-money settlements for a merchant',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'merchant', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Merchant settlements list'),
            new OA\Response(response: 403, description: 'Forbidden'),
        ]
    )]
    public function index(Request $request, Merchant $merchant): JsonResponse
    {
        Gate::authorize('viewStatement', $merchant);

        /** @var OperatingContext $context */
        $context = app(OperatingContext::class);
        $user = $request->user();
        $restrictByBranch = $context->hasBranches && ! $user->hasAllBranchesAccess();
        $authorizedBranchIds = $restrictByBranch
            ? LedgerBranchProvenance::authorizedBranchIdsForUser($user, $context->shopId)
            : [];

        $settlements = MerchantSettlement::query()
            ->with([
                'journalEntry.lines.ledgerAccount',
                'reversedByJournal.lines.ledgerAccount',
                'settlementItems.goldItem',
                'payments' => static function ($query) use ($restrictByBranch, $authorizedBranchIds): void {
                    if ($restrictByBranch) {
                        $query->where(static function ($builder) use ($authorizedBranchIds): void {
                            $builder->whereNull('branch_id');
                            if ($authorizedBranchIds !== []) {
                                $builder->orWhereIn('branch_id', $authorizedBranchIds);
                            }
                        });
                    }
                },
            ])
            ->forShop($context->shopId)
            ->where('merchant_id', $merchant->id)
            ->orderByDesc('id')
            ->get();

        if ($restrictByBranch && $settlements->isNotEmpty()) {
            $settlementBranchMap = LedgerBranchProvenance::resolveSettlementsBranchIds(
                $context->shopId,
                $settlements->pluck('id')->map(static fn ($id): int => (int) $id)->all()
            );

            $settlements = $settlements->filter(static fn (MerchantSettlement $settlement): bool => LedgerBranchProvenance::userCanAccessBranches(
                user: $user,
                shopHasBranches: true,
                requiredBranchIds: $settlementBranchMap[(int) $settlement->id] ?? [],
                preloadedAuthorizedBranchIds: $authorizedBranchIds,
            ))->values();
        }

        return ApiResponse::success(MerchantSettlementResource::collection($settlements));
    }

    #[OA\Post(
        path: '/v1/merchants/{merchant}/settlements',
        tags: ['Merchant Ledger'],
        summary: 'Convert merchant gold payable (mg) into money payable (piasters) using exact HALF_UP rounding, optionally settling sold consignment items (idempotent)',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'merchant', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'Idempotency-Key', in: 'header', required: true, schema: new OA\Schema(type: 'string', maxLength: 128)),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['rate_piasters_per_gram'],
                properties: [
                    new OA\Property(property: 'settlement_number', type: 'string', maxLength: 64, nullable: true),
                    new OA\Property(property: 'karat', type: 'integer', minimum: 1, maximum: 24, example: 21),
                    new OA\Property(property: 'weight_mg', type: 'integer', minimum: 1, example: 37125),
                    new OA\Property(property: 'rate_piasters_per_gram', type: 'integer', minimum: 1, example: 420004),
                    new OA\Property(
                        property: 'gold_item_ids',
                        type: 'array',
                        description: 'Optional sold consignment gold item IDs to transition from pending_settlement to settled.',
                        items: new OA\Items(type: 'integer', minimum: 1)
                    ),
                    new OA\Property(property: 'notes', type: 'string', maxLength: 500, nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 201, description: 'Settlement created or replayed'),
            new OA\Response(response: 403, description: 'Forbidden'),
            new OA\Response(response: 409, description: 'Business period closed, consignment item already settled, or idempotency conflict'),
            new OA\Response(response: 422, description: 'Validation error or insufficient merchant gold payable balance'),
        ]
    )]
    public function store(StoreMerchantSettlementRequest $request, Merchant $merchant): JsonResponse
    {
        Gate::authorize('postLedger', $merchant);

        /** @var OperatingContext $context */
        $context = app(OperatingContext::class);
        $validated = $request->validated();

        $canonicalItemIds = isset($validated['gold_item_ids'])
            ? array_values(array_map('intval', $validated['gold_item_ids']))
            : [];
        sort($canonicalItemIds, SORT_NUMERIC);

        return $this->runIdempotent(
            idempotencyService: $this->idempotencyService,
            request: $request,
            shopId: $context->shopId,
            operationType: 'ledger.merchant_settlement.create',
            canonicalPayload: [
                'merchant_id' => (int) $merchant->id,
                'settlement_number' => $validated['settlement_number'] ?? null,
                'karat' => isset($validated['karat']) ? (int) $validated['karat'] : null,
                'weight_mg' => isset($validated['weight_mg']) ? (int) $validated['weight_mg'] : null,
                'rate_piasters_per_gram' => (int) $validated['rate_piasters_per_gram'],
                'gold_item_ids' => $canonicalItemIds,
                'notes' => $validated['notes'] ?? null,
            ],
            operation: function () use ($context, $merchant, $validated, $request): array {
                $settlement = $this->operationService->createSettlement($context, $merchant, $validated, $request->user());

                return [
                    'status' => 201,
                    'resource' => $settlement,
                    'body' => $this->idempotentBody(
                        (new MerchantSettlementResource($settlement))->resolve($request),
                        'Merchant gold-to-money settlement created successfully.'
                    ),
                ];
            }
        );
    }

    #[OA\Get(
        path: '/v1/settlements/{merchantSettlement}',
        tags: ['Merchant Ledger'],
        summary: 'Show merchant settlement details, journal entries, and linked payments',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'merchantSettlement', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Settlement details'),
            new OA\Response(response: 403, description: 'Forbidden'),
            new OA\Response(response: 404, description: 'Not found'),
        ]
    )]
    public function show(Request $request, MerchantSettlement $merchantSettlement): JsonResponse
    {
        Gate::authorize('view', $merchantSettlement);

        /** @var OperatingContext $context */
        $context = app(OperatingContext::class);
        $user = $request->user();
        $restrictByBranch = $context->hasBranches && ! $user->hasAllBranchesAccess();
        $authorizedBranchIds = $restrictByBranch
            ? LedgerBranchProvenance::authorizedBranchIdsForUser($user, $context->shopId)
            : [];

        $merchantSettlement->load([
            'journalEntry.lines.ledgerAccount',
            'reversedByJournal.lines.ledgerAccount',
            'settlementItems.goldItem',
            'payments' => static function ($query) use ($restrictByBranch, $authorizedBranchIds): void {
                if ($restrictByBranch) {
                    $query->where(static function ($builder) use ($authorizedBranchIds): void {
                        $builder->whereNull('branch_id');
                        if ($authorizedBranchIds !== []) {
                            $builder->orWhereIn('branch_id', $authorizedBranchIds);
                        }
                    });
                }
            },
        ]);

        return ApiResponse::success(new MerchantSettlementResource($merchantSettlement));
    }

    #[OA\Post(
        path: '/v1/settlements/{merchantSettlement}/reverse',
        tags: ['Merchant Ledger'],
        summary: 'Reverse a merchant settlement in the active open period using exact original weight & piasters (idempotent)',
        description: 'Blocked with 409 SETTLEMENT_HAS_ACTIVE_PAYMENTS if any active linked payment exists. Exact historical amounts are copied regardless of market gold price changes.',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'merchantSettlement', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'Idempotency-Key', in: 'header', required: true, schema: new OA\Schema(type: 'string', maxLength: 128)),
        ],
        requestBody: new OA\RequestBody(
            required: false,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'reason', type: 'string', maxLength: 500, nullable: true, example: 'Reversing Day 1 settlement on Day 2'),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Settlement reversed or replayed'),
            new OA\Response(response: 403, description: 'Forbidden'),
            new OA\Response(response: 409, description: 'Settlement has active payments, already reversed, period closed, or idempotency conflict'),
        ]
    )]
    public function reverse(ReverseLedgerDocumentRequest $request, MerchantSettlement $merchantSettlement): JsonResponse
    {
        Gate::authorize('reverse', $merchantSettlement);

        /** @var OperatingContext $context */
        $context = app(OperatingContext::class);
        $validated = $request->validated();

        return $this->runIdempotent(
            idempotencyService: $this->idempotencyService,
            request: $request,
            shopId: $context->shopId,
            operationType: 'ledger.merchant_settlement.reverse',
            canonicalPayload: [
                'merchant_settlement_id' => (int) $merchantSettlement->id,
                'reason' => $validated['reason'] ?? null,
            ],
            operation: function () use ($context, $merchantSettlement, $validated, $request): array {
                $reversed = $this->operationService->reverseSettlement($context, $merchantSettlement, $validated, $request->user());

                return [
                    'status' => 200,
                    'resource' => $reversed,
                    'body' => $this->idempotentBody(
                        (new MerchantSettlementResource($reversed))->resolve($request),
                        'Merchant settlement reversed successfully.'
                    ),
                ];
            }
        );
    }
}
