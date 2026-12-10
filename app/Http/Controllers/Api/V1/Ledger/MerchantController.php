<?php

namespace App\Http\Controllers\Api\V1\Ledger;

use App\Http\Controllers\Concerns\HandlesIdempotentRequests;
use App\Http\Controllers\Controller;
use App\Http\Requests\Ledger\StoreMerchantRequest;
use App\Http\Requests\Ledger\UpdateMerchantRequest;
use App\Http\Resources\Ledger\MerchantResource;
use App\Models\BusinessPeriod;
use App\Models\Merchant;
use App\Services\Idempotency\IdempotencyService;
use App\Services\Ledger\LedgerAccountService;
use App\Services\Ledger\MerchantService;
use App\Support\Responses\ApiResponse;
use App\Support\Tenancy\OperatingContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use OpenApi\Attributes as OA;

class MerchantController extends Controller
{
    use HandlesIdempotentRequests;

    public function __construct(
        private readonly MerchantService $merchantService,
        private readonly LedgerAccountService $ledgerAccountService,
        private readonly IdempotencyService $idempotencyService,
    ) {}

    #[OA\Get(
        path: '/v1/merchants',
        tags: ['Merchant Ledger'],
        summary: 'List shop merchants with live ledger-derived gold (mg) and money (piasters) balances',
        security: [['sanctum' => []]],
        responses: [
            new OA\Response(response: 200, description: 'Merchant list with derived balances'),
            new OA\Response(response: 401, description: 'Unauthenticated'),
            new OA\Response(response: 403, description: 'Forbidden'),
        ]
    )]
    public function index(): JsonResponse
    {
        Gate::authorize('viewAny', Merchant::class);

        /** @var OperatingContext $context */
        $context = app(OperatingContext::class);

        $merchants = Merchant::query()
            ->with('ledgerAccounts')
            ->forShop($context->shopId)
            ->orderBy('id')
            ->get();

        $allBalances = $this->ledgerAccountService->deriveAllMerchantBalancesForShop($context->shopId);

        foreach ($merchants as $merchant) {
            $merchant->setAttribute('derived_balances', $allBalances[(int) $merchant->id] ?? [
                'gold_payable_mg' => 0,
                'gold_payable_by_karat' => [],
                'money_payable_piasters' => 0,
            ]);
        }

        return ApiResponse::success(MerchantResource::collection($merchants));
    }

    #[OA\Post(
        path: '/v1/merchants',
        tags: ['Merchant Ledger'],
        summary: 'Create a shop-level merchant and auto-provision its gold & money payable accounts (idempotent)',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'Idempotency-Key', in: 'header', required: true, schema: new OA\Schema(type: 'string', maxLength: 128)),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['code', 'name'],
                properties: [
                    new OA\Property(property: 'code', type: 'string', maxLength: 64, example: 'MRC-001'),
                    new OA\Property(property: 'name', type: 'string', maxLength: 150, example: 'Al-Fatah Bullion'),
                    new OA\Property(property: 'phone', type: 'string', maxLength: 32, nullable: true),
                    new OA\Property(property: 'email', type: 'string', maxLength: 191, nullable: true),
                    new OA\Property(property: 'address', type: 'string', maxLength: 255, nullable: true),
                    new OA\Property(property: 'notes', type: 'string', maxLength: 500, nullable: true),
                    new OA\Property(property: 'is_active', type: 'boolean', nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 201, description: 'Merchant created or replayed'),
            new OA\Response(response: 403, description: 'Forbidden'),
            new OA\Response(response: 409, description: 'Duplicate merchant code or idempotency conflict'),
            new OA\Response(response: 422, description: 'Validation error'),
        ]
    )]
    public function store(StoreMerchantRequest $request): JsonResponse
    {
        Gate::authorize('create', Merchant::class);

        /** @var OperatingContext $context */
        $context = app(OperatingContext::class);
        $validated = $request->validated();

        return $this->runIdempotent(
            idempotencyService: $this->idempotencyService,
            request: $request,
            shopId: $context->shopId,
            operationType: 'ledger.merchant.create',
            canonicalPayload: [
                'code' => $validated['code'],
                'name' => trim((string) $validated['name']),
                'phone' => $validated['phone'] ?? null,
                'email' => $validated['email'] ?? null,
                'address' => $validated['address'] ?? null,
                'notes' => $validated['notes'] ?? null,
                'is_active' => array_key_exists('is_active', $validated) ? (bool) $validated['is_active'] : true,
            ],
            operation: function () use ($context, $validated, $request): array {
                $merchant = $this->merchantService->createMerchant($context, $validated, $request->user());
                $merchant->setAttribute('derived_balances', [
                    'gold_payable_mg' => 0,
                    'gold_payable_by_karat' => [],
                    'money_payable_piasters' => 0,
                ]);

                return [
                    'status' => 201,
                    'resource' => $merchant,
                    'body' => $this->idempotentBody(
                        (new MerchantResource($merchant))->resolve($request),
                        'Merchant created successfully.'
                    ),
                ];
            }
        );
    }

    #[OA\Get(
        path: '/v1/merchants/{merchant}',
        tags: ['Merchant Ledger'],
        summary: 'Show merchant details, payable accounts, and live ledger-derived balances',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'merchant', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Merchant details'),
            new OA\Response(response: 403, description: 'Forbidden'),
            new OA\Response(response: 404, description: 'Not found'),
        ]
    )]
    public function show(Merchant $merchant): JsonResponse
    {
        Gate::authorize('view', $merchant);

        /** @var OperatingContext $context */
        $context = app(OperatingContext::class);

        $merchant->load('ledgerAccounts');
        $merchant->setAttribute(
            'derived_balances',
            $this->ledgerAccountService->deriveMerchantBalances($context->shopId, (int) $merchant->id)
        );

        return ApiResponse::success(new MerchantResource($merchant));
    }

    #[OA\Patch(
        path: '/v1/merchants/{merchant}',
        tags: ['Merchant Ledger'],
        summary: 'Update merchant profile or active status',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'merchant', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'name', type: 'string', maxLength: 150),
                    new OA\Property(property: 'phone', type: 'string', maxLength: 32, nullable: true),
                    new OA\Property(property: 'email', type: 'string', maxLength: 191, nullable: true),
                    new OA\Property(property: 'address', type: 'string', maxLength: 255, nullable: true),
                    new OA\Property(property: 'notes', type: 'string', maxLength: 500, nullable: true),
                    new OA\Property(property: 'is_active', type: 'boolean'),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Merchant updated'),
            new OA\Response(response: 403, description: 'Forbidden'),
            new OA\Response(response: 422, description: 'Validation error'),
        ]
    )]
    public function update(UpdateMerchantRequest $request, Merchant $merchant): JsonResponse
    {
        Gate::authorize('update', $merchant);

        /** @var OperatingContext $context */
        $context = app(OperatingContext::class);

        $updated = $this->merchantService->updateMerchant($context, $merchant, $request->validated(), $request->user());
        $updated->setAttribute(
            'derived_balances',
            $this->ledgerAccountService->deriveMerchantBalances($context->shopId, (int) $updated->id)
        );

        return ApiResponse::success(new MerchantResource($updated), 'Merchant updated successfully.');
    }

    #[OA\Get(
        path: '/v1/merchants/{merchant}/statement',
        tags: ['Merchant Ledger'],
        summary: 'Generate a 100% ledger-derived merchant statement from immutable journal lines',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'merchant', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(
                name: 'business_period_id',
                in: 'query',
                required: false,
                description: 'Optional business period ID to retrieve exact cumulative statement as of that period.',
                schema: new OA\Schema(type: 'integer')
            ),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Ledger-derived merchant statement'),
            new OA\Response(response: 403, description: 'Forbidden'),
            new OA\Response(response: 404, description: 'Not found'),
        ]
    )]
    public function statement(Request $request, Merchant $merchant): JsonResponse
    {
        Gate::authorize('viewStatement', $merchant);

        /** @var OperatingContext $context */
        $context = app(OperatingContext::class);

        $asOfPeriod = null;
        if ($request->filled('business_period_id')) {
            $asOfPeriod = BusinessPeriod::query()
                ->forShop($context->shopId)
                ->findOrFail((int) $request->query('business_period_id'));
        }

        $statement = $this->merchantService->getStatement($context, $merchant, $asOfPeriod, $request->user());

        return ApiResponse::success($statement);
    }
}
