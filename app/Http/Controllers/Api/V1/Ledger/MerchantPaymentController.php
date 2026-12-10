<?php

namespace App\Http\Controllers\Api\V1\Ledger;

use App\Http\Controllers\Concerns\HandlesIdempotentRequests;
use App\Http\Controllers\Controller;
use App\Http\Requests\Ledger\ReverseLedgerDocumentRequest;
use App\Http\Requests\Ledger\StoreMerchantPaymentRequest;
use App\Http\Resources\Ledger\MerchantPaymentResource;
use App\Models\Merchant;
use App\Models\MerchantPayment;
use App\Services\Idempotency\IdempotencyService;
use App\Services\Ledger\MerchantLedgerOperationService;
use App\Support\Ledger\LedgerBranchProvenance;
use App\Support\Responses\ApiResponse;
use App\Support\Tenancy\OperatingContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use OpenApi\Attributes as OA;

class MerchantPaymentController extends Controller
{
    use HandlesIdempotentRequests;

    public function __construct(
        private readonly MerchantLedgerOperationService $operationService,
        private readonly IdempotencyService $idempotencyService,
    ) {}

    #[OA\Get(
        path: '/v1/merchants/{merchant}/payments',
        tags: ['Merchant Ledger'],
        summary: 'List money payments recorded for a merchant',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'merchant', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Merchant payment list'),
            new OA\Response(response: 403, description: 'Forbidden'),
        ]
    )]
    public function index(Request $request, Merchant $merchant): JsonResponse
    {
        Gate::authorize('viewStatement', $merchant);

        /** @var OperatingContext $context */
        $context = app(OperatingContext::class);
        $user = $request->user();

        $query = MerchantPayment::query()
            ->with(['treasury', 'treasuryMovement', 'reversalTreasuryMovement', 'journalEntry.lines.ledgerAccount', 'reversedByJournal.lines.ledgerAccount'])
            ->forShop($context->shopId)
            ->where('merchant_id', $merchant->id)
            ->orderByDesc('id');

        $restrictByBranch = $context->hasBranches && ! $user->hasAllBranchesAccess();
        $authorizedBranchIds = $restrictByBranch
            ? LedgerBranchProvenance::authorizedBranchIdsForUser($user, $context->shopId)
            : [];

        if ($restrictByBranch) {
            $query->where(function ($builder) use ($authorizedBranchIds): void {
                $builder->whereNull('branch_id');
                if ($authorizedBranchIds !== []) {
                    $builder->orWhereIn('branch_id', $authorizedBranchIds);
                }
            });
        }

        $payments = $query->get();

        // F-P3-10: Also exclude shop-level payments whose linked settlement originates from an unauthorized branch.
        if ($restrictByBranch && $payments->isNotEmpty()) {
            $settlementIds = $payments->pluck('settlement_id')
                ->filter(static fn ($id): bool => $id !== null)
                ->map(static fn ($id): int => (int) $id)
                ->unique()
                ->values()
                ->all();

            $settlementBranchMap = LedgerBranchProvenance::resolveSettlementsBranchIds($context->shopId, $settlementIds);

            $payments = $payments->filter(static function (MerchantPayment $payment) use ($user, $authorizedBranchIds, $settlementBranchMap): bool {
                $requiredBranchIds = [];
                if ($payment->branch_id !== null) {
                    $requiredBranchIds[] = (int) $payment->branch_id;
                }
                if ($payment->settlement_id !== null) {
                    $requiredBranchIds = array_merge($requiredBranchIds, $settlementBranchMap[(int) $payment->settlement_id] ?? []);
                }

                return LedgerBranchProvenance::userCanAccessBranches(
                    user: $user,
                    shopHasBranches: true,
                    requiredBranchIds: array_values(array_unique($requiredBranchIds)),
                    preloadedAuthorizedBranchIds: $authorizedBranchIds,
                );
            })->values();
        }

        return ApiResponse::success(MerchantPaymentResource::collection($payments));
    }

    #[OA\Post(
        path: '/v1/merchants/{merchant}/payments',
        tags: ['Merchant Ledger'],
        summary: 'Record a merchant payment optionally linked to a settlement and/or operating treasury (idempotent)',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'merchant', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'Idempotency-Key', in: 'header', required: true, schema: new OA\Schema(type: 'string', maxLength: 128)),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['amount_piasters'],
                properties: [
                    new OA\Property(property: 'payment_number', type: 'string', maxLength: 64, nullable: true),
                    new OA\Property(property: 'amount_piasters', type: 'integer', minimum: 1, example: 15000000),
                    new OA\Property(property: 'settlement_id', type: 'integer', minimum: 1, nullable: true, example: 1),
                    new OA\Property(property: 'treasury_id', type: 'integer', minimum: 1, nullable: true),
                    new OA\Property(property: 'business_period_id', type: 'integer', minimum: 1, nullable: true),
                    new OA\Property(property: 'payment_method', type: 'string', enum: ['cash', 'card', 'bank_transfer'], nullable: true, example: 'cash'),
                    new OA\Property(property: 'notes', type: 'string', maxLength: 500, nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 201, description: 'Payment recorded or replayed'),
            new OA\Response(response: 403, description: 'Forbidden or unauthorized branch treasury'),
            new OA\Response(response: 409, description: 'Business period closed, reversed settlement, duplicate number, or idempotency conflict'),
            new OA\Response(response: 422, description: 'Validation error, exceeds settlement/payable balance, or insufficient treasury balance'),
        ]
    )]
    public function store(StoreMerchantPaymentRequest $request, Merchant $merchant): JsonResponse
    {
        Gate::authorize('postLedger', $merchant);

        /** @var OperatingContext $context */
        $context = app(OperatingContext::class);
        $validated = $request->validated();

        return $this->runIdempotent(
            idempotencyService: $this->idempotencyService,
            request: $request,
            shopId: $context->shopId,
            operationType: 'ledger.merchant_payment.create',
            canonicalPayload: [
                'merchant_id' => (int) $merchant->id,
                'payment_number' => $validated['payment_number'] ?? null,
                'amount_piasters' => (int) $validated['amount_piasters'],
                'settlement_id' => isset($validated['settlement_id']) ? (int) $validated['settlement_id'] : null,
                'treasury_id' => isset($validated['treasury_id']) ? (int) $validated['treasury_id'] : null,
                'business_period_id' => isset($validated['business_period_id']) ? (int) $validated['business_period_id'] : null,
                'payment_method' => $validated['payment_method'] ?? 'cash',
                'notes' => $validated['notes'] ?? null,
            ],
            operation: function () use ($context, $merchant, $validated, $request): array {
                $payment = $this->operationService->recordPayment($context, $merchant, $validated, $request->user());

                return [
                    'status' => 201,
                    'resource' => $payment,
                    'body' => $this->idempotentBody(
                        (new MerchantPaymentResource($payment))->resolve($request),
                        'Merchant payment recorded successfully.'
                    ),
                ];
            }
        );
    }

    #[OA\Get(
        path: '/v1/payments/{merchantPayment}',
        tags: ['Merchant Ledger'],
        summary: 'Show merchant payment details, linked settlement, treasury movement, and journal entry',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'merchantPayment', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Payment details'),
            new OA\Response(response: 403, description: 'Forbidden'),
            new OA\Response(response: 404, description: 'Not found'),
        ]
    )]
    public function show(MerchantPayment $merchantPayment): JsonResponse
    {
        Gate::authorize('view', $merchantPayment);

        $merchantPayment->load([
            'treasury',
            'treasuryMovement',
            'reversalTreasuryMovement',
            'journalEntry.lines.ledgerAccount',
            'reversedByJournal.lines.ledgerAccount',
        ]);

        return ApiResponse::success(new MerchantPaymentResource($merchantPayment));
    }

    #[OA\Post(
        path: '/v1/payments/{merchantPayment}/reverse',
        tags: ['Merchant Ledger'],
        summary: 'Reverse an active merchant payment in the active open period (concurrency-safe single reversal, idempotent)',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'merchantPayment', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'Idempotency-Key', in: 'header', required: true, schema: new OA\Schema(type: 'string', maxLength: 128)),
        ],
        requestBody: new OA\RequestBody(
            required: false,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'reason', type: 'string', maxLength: 500, nullable: true, example: 'Reversing Day 1 payment on Day 2'),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Payment reversed or replayed'),
            new OA\Response(response: 403, description: 'Forbidden'),
            new OA\Response(response: 409, description: 'Payment already reversed, period closed, or idempotency conflict'),
        ]
    )]
    public function reverse(ReverseLedgerDocumentRequest $request, MerchantPayment $merchantPayment): JsonResponse
    {
        Gate::authorize('reverse', $merchantPayment);

        /** @var OperatingContext $context */
        $context = app(OperatingContext::class);
        $validated = $request->validated();

        return $this->runIdempotent(
            idempotencyService: $this->idempotencyService,
            request: $request,
            shopId: $context->shopId,
            operationType: 'ledger.merchant_payment.reverse',
            canonicalPayload: [
                'merchant_payment_id' => (int) $merchantPayment->id,
                'reason' => $validated['reason'] ?? null,
            ],
            operation: function () use ($context, $merchantPayment, $validated, $request): array {
                $reversed = $this->operationService->reversePayment($context, $merchantPayment, $validated, $request->user());

                return [
                    'status' => 200,
                    'resource' => $reversed,
                    'body' => $this->idempotentBody(
                        (new MerchantPaymentResource($reversed))->resolve($request),
                        'Merchant payment reversed successfully.'
                    ),
                ];
            }
        );
    }
}
