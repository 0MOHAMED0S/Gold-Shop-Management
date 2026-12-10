<?php

namespace App\Http\Controllers\Api\V1\Ledger;

use App\Http\Controllers\Concerns\HandlesIdempotentRequests;
use App\Http\Controllers\Controller;
use App\Http\Requests\Ledger\ReverseLedgerDocumentRequest;
use App\Http\Requests\Ledger\StoreMerchantPurchaseRequest;
use App\Http\Resources\Ledger\MerchantPurchaseResource;
use App\Models\Merchant;
use App\Models\MerchantPurchase;
use App\Services\Idempotency\IdempotencyService;
use App\Services\Ledger\MerchantLedgerOperationService;
use App\Support\Responses\ApiResponse;
use App\Support\Tenancy\OperatingContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;
use OpenApi\Attributes as OA;

class MerchantPurchaseController extends Controller
{
    use HandlesIdempotentRequests;

    public function __construct(
        private readonly MerchantLedgerOperationService $operationService,
        private readonly IdempotencyService $idempotencyService,
    ) {}

    #[OA\Get(
        path: '/v1/merchants/{merchant}/purchases',
        tags: ['Merchant Ledger'],
        summary: 'List purchases recorded for a merchant',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'merchant', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Merchant purchase list'),
            new OA\Response(response: 403, description: 'Forbidden'),
        ]
    )]
    public function index(Merchant $merchant): JsonResponse
    {
        Gate::authorize('viewStatement', $merchant);

        /** @var OperatingContext $context */
        $context = app(OperatingContext::class);

        $purchases = MerchantPurchase::query()
            ->with(['journalEntry.lines.ledgerAccount', 'reversedByJournal.lines.ledgerAccount'])
            ->forShop($context->shopId)
            ->where('merchant_id', $merchant->id)
            ->orderByDesc('id')
            ->get();

        return ApiResponse::success(MerchantPurchaseResource::collection($purchases));
    }

    #[OA\Post(
        path: '/v1/merchants/{merchant}/purchases',
        tags: ['Merchant Ledger'],
        summary: 'Record a gold & making-charges purchase from a merchant with atomic dual-unit journal posting (idempotent)',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'merchant', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'Idempotency-Key', in: 'header', required: true, schema: new OA\Schema(type: 'string', maxLength: 128)),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'purchase_number', type: 'string', maxLength: 64, nullable: true, example: 'PUR-000001'),
                    new OA\Property(property: 'karat', type: 'integer', minimum: 1, maximum: 24, example: 21),
                    new OA\Property(property: 'gold_weight_mg', type: 'integer', minimum: 0, example: 100000),
                    new OA\Property(property: 'making_charges_piasters', type: 'integer', minimum: 0, example: 700000),
                    new OA\Property(property: 'notes', type: 'string', maxLength: 500, nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 201, description: 'Purchase recorded or replayed'),
            new OA\Response(response: 403, description: 'Forbidden'),
            new OA\Response(response: 409, description: 'Business period closed, duplicate number, or idempotency conflict'),
            new OA\Response(response: 422, description: 'Validation error'),
        ]
    )]
    public function store(StoreMerchantPurchaseRequest $request, Merchant $merchant): JsonResponse
    {
        Gate::authorize('postLedger', $merchant);

        /** @var OperatingContext $context */
        $context = app(OperatingContext::class);
        $validated = $request->validated();

        return $this->runIdempotent(
            idempotencyService: $this->idempotencyService,
            request: $request,
            shopId: $context->shopId,
            operationType: 'ledger.merchant_purchase.create',
            canonicalPayload: [
                'merchant_id' => (int) $merchant->id,
                'purchase_number' => $validated['purchase_number'] ?? null,
                'karat' => isset($validated['karat']) ? (int) $validated['karat'] : null,
                'gold_weight_mg' => (int) ($validated['gold_weight_mg'] ?? 0),
                'making_charges_piasters' => (int) ($validated['making_charges_piasters'] ?? 0),
                'notes' => $validated['notes'] ?? null,
            ],
            operation: function () use ($context, $merchant, $validated, $request): array {
                $purchase = $this->operationService->recordPurchase($context, $merchant, $validated, $request->user());

                return [
                    'status' => 201,
                    'resource' => $purchase,
                    'body' => $this->idempotentBody(
                        (new MerchantPurchaseResource($purchase))->resolve($request),
                        'Merchant purchase recorded successfully.'
                    ),
                ];
            }
        );
    }

    #[OA\Get(
        path: '/v1/purchases/{merchantPurchase}',
        tags: ['Merchant Ledger'],
        summary: 'Show merchant purchase details and posted journal entries',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'merchantPurchase', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Merchant purchase details'),
            new OA\Response(response: 403, description: 'Forbidden'),
            new OA\Response(response: 404, description: 'Not found'),
        ]
    )]
    public function show(MerchantPurchase $merchantPurchase): JsonResponse
    {
        Gate::authorize('view', $merchantPurchase);

        $merchantPurchase->load([
            'journalEntry.lines.ledgerAccount',
            'reversedByJournal.lines.ledgerAccount',
        ]);

        return ApiResponse::success(new MerchantPurchaseResource($merchantPurchase));
    }

    #[OA\Post(
        path: '/v1/purchases/{merchantPurchase}/reverse',
        tags: ['Merchant Ledger'],
        summary: 'Reverse an active merchant purchase in the current open period (idempotent)',
        description: 'Blocked with 409 if already reversed or if gold/money payable from this purchase has already been settled, paid, or reserved for pending consignment items.',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'merchantPurchase', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'Idempotency-Key', in: 'header', required: true, schema: new OA\Schema(type: 'string', maxLength: 128)),
        ],
        requestBody: new OA\RequestBody(
            required: false,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'reason', type: 'string', maxLength: 500, nullable: true, example: 'Reversing erroneous purchase entry'),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Purchase reversed or replayed'),
            new OA\Response(response: 403, description: 'Forbidden'),
            new OA\Response(response: 409, description: 'Already reversed, insufficient payable balance for reversal, period closed, or idempotency conflict'),
        ]
    )]
    public function reverse(ReverseLedgerDocumentRequest $request, MerchantPurchase $merchantPurchase): JsonResponse
    {
        Gate::authorize('reverse', $merchantPurchase);

        /** @var OperatingContext $context */
        $context = app(OperatingContext::class);
        $validated = $request->validated();

        return $this->runIdempotent(
            idempotencyService: $this->idempotencyService,
            request: $request,
            shopId: $context->shopId,
            operationType: 'ledger.merchant_purchase.reverse',
            canonicalPayload: [
                'merchant_purchase_id' => (int) $merchantPurchase->id,
                'reason' => $validated['reason'] ?? null,
            ],
            operation: function () use ($context, $merchantPurchase, $validated, $request): array {
                $reversed = $this->operationService->reversePurchase($context, $merchantPurchase, $validated, $request->user());

                return [
                    'status' => 200,
                    'resource' => $reversed,
                    'body' => $this->idempotentBody(
                        (new MerchantPurchaseResource($reversed))->resolve($request),
                        'Merchant purchase reversed successfully.'
                    ),
                ];
            }
        );
    }
}
