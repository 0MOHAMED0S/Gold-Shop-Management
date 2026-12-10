<?php

namespace App\Http\Controllers\Api\V1\Sales;

use App\Enums\PaymentMethod;
use App\Http\Controllers\Concerns\HandlesIdempotentRequests;
use App\Http\Controllers\Concerns\ScopesInventoryQueries;
use App\Http\Controllers\Controller;
use App\Http\Requests\Sales\StoreSaleInvoiceRequest;
use App\Http\Resources\Sales\InvoiceResource;
use App\Models\Invoice;
use App\Services\Idempotency\IdempotencyService;
use App\Services\Sales\SaleService;
use App\Support\Responses\ApiResponse;
use App\Support\Tenancy\OperatingContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use OpenApi\Attributes as OA;

class SaleController extends Controller
{
    use HandlesIdempotentRequests;
    use ScopesInventoryQueries;

    public function __construct(
        private readonly SaleService $saleService,
        private readonly IdempotencyService $idempotencyService,
    ) {}

    #[OA\Get(
        path: '/v1/sales',
        tags: ['Sales'],
        summary: 'List sales invoices scoped to authenticated tenant and authorized branches',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(
                name: 'X-Branch-Id',
                in: 'header',
                required: false,
                description: 'Optional branch filter for branched-shop users with all-branch access.',
                schema: new OA\Schema(type: 'integer')
            ),
            new OA\Parameter(
                name: 'invoice_number',
                in: 'query',
                required: false,
                schema: new OA\Schema(type: 'string', maxLength: 64)
            ),
            new OA\Parameter(
                name: 'operation_number',
                in: 'query',
                required: false,
                description: 'Optional tenant-scoped cashier operation number filter (normalized to uppercase).',
                schema: new OA\Schema(type: 'string', maxLength: 64)
            ),
            new OA\Parameter(
                name: 'payment_method',
                in: 'query',
                required: false,
                schema: new OA\Schema(type: 'string', enum: ['cash', 'card', 'bank_transfer'])
            ),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Sales invoice list'),
            new OA\Response(response: 401, description: 'Unauthenticated'),
            new OA\Response(response: 403, description: 'Forbidden'),
        ]
    )]
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', Invoice::class);

        /** @var OperatingContext $context */
        $context = app(OperatingContext::class);

        $query = Invoice::query()
            ->with(['branch', 'treasury', 'items', 'treasuryMovements'])
            ->forShop($context->shopId)
            ->orderByDesc('id');

        $this->applyDirectBranchScope($query, $context, $request->user());

        if ($request->filled('invoice_number')) {
            $query->where('invoice_number', strtoupper(trim((string) $request->query('invoice_number'))));
        }

        if ($request->filled('operation_number')) {
            $query->where('operation_number', strtoupper(trim((string) $request->query('operation_number'))));
        }

        if ($request->filled('payment_method')) {
            $query->where('payment_method', strtolower(trim((string) $request->query('payment_method'))));
        }

        return ApiResponse::success(InvoiceResource::collection($query->get()));
    }

    #[OA\Post(
        path: '/v1/sales',
        tags: ['Sales'],
        summary: 'Create a single-transaction multi-item gold sale invoice (idempotent)',
        description: 'Resolves shop_id and operating branch_id strictly from the authenticated employee context. Canonicalizes item order so [P1, P2] and [P2, P1] produce the exact same idempotency request hash.',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(
                name: 'Idempotency-Key',
                in: 'header',
                required: true,
                description: 'Client-generated idempotency key scoped per shop and operation.',
                schema: new OA\Schema(type: 'string', maxLength: 128)
            ),
            new OA\Parameter(
                name: 'X-Branch-Id',
                in: 'header',
                required: false,
                description: 'Required for branched-shop users without a default or sole active branch; rejected for branchless shops.',
                schema: new OA\Schema(type: 'integer')
            ),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(
                        property: 'item_codes',
                        type: 'array',
                        minItems: 1,
                        description: 'Distinct business item codes to sell (mutually exclusive with item_ids). Order-insensitive for idempotency hashing.',
                        items: new OA\Items(type: 'string', maxLength: 64),
                        example: ['P1', 'P2']
                    ),
                    new OA\Property(
                        property: 'item_ids',
                        type: 'array',
                        minItems: 1,
                        description: 'Distinct gold item IDs to sell (mutually exclusive with item_codes). Order-insensitive for idempotency hashing.',
                        items: new OA\Items(type: 'integer', minimum: 1),
                        example: [1, 2]
                    ),
                    new OA\Property(
                        property: 'payment_method',
                        type: 'string',
                        enum: ['cash', 'card', 'bank_transfer'],
                        nullable: true,
                        example: 'cash'
                    ),
                    new OA\Property(
                        property: 'invoice_number',
                        type: 'string',
                        maxLength: 64,
                        pattern: '^[A-Z0-9_-]+$',
                        nullable: true,
                        description: 'Optional tenant-scoped invoice number (auto-generated as INV-000001 when omitted).',
                        example: 'INV-000001'
                    ),
                    new OA\Property(
                        property: 'operation_number',
                        type: 'string',
                        maxLength: 64,
                        pattern: '^[A-Z0-9_-]+$',
                        nullable: true,
                        description: 'Optional tenant-scoped cashier operation number for disaster recovery reconciliation (defaults to invoice_number when omitted; unique per shop).',
                        example: 'OP-500'
                    ),
                    new OA\Property(property: 'customer_name', type: 'string', maxLength: 150, nullable: true, example: 'Hassan Mohamed'),
                    new OA\Property(property: 'customer_phone', type: 'string', maxLength: 32, nullable: true, example: '+201012345678'),
                    new OA\Property(property: 'notes', type: 'string', maxLength: 500, nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(
                response: 201,
                description: 'Sale invoice created or replayed (see X-Idempotency-Replayed response header)'
            ),
            new OA\Response(response: 401, description: 'Unauthenticated'),
            new OA\Response(response: 403, description: 'Forbidden or invalid operating branch'),
            new OA\Response(response: 409, description: 'Idempotency conflict (different canonical payload for same key), duplicate invoice_number, or duplicate operation_number (OPERATION_NUMBER_ALREADY_EXISTS)'),
            new OA\Response(response: 422, description: 'Validation error, missing Idempotency-Key/branch context, item not found, unpriced item, pending_approval/in_transit/sold item, or inactive treasury'),
        ]
    )]
    public function store(StoreSaleInvoiceRequest $request): JsonResponse
    {
        Gate::authorize('create', Invoice::class);

        /** @var OperatingContext $context */
        $context = app(OperatingContext::class);
        $validated = $request->validated();

        $canonicalItemCodes = isset($validated['item_codes'])
            ? array_values(array_map(
                static fn (string $code): string => strtoupper(trim($code)),
                $validated['item_codes']
            ))
            : [];
        sort($canonicalItemCodes, SORT_STRING);

        $canonicalItemIds = isset($validated['item_ids'])
            ? array_values(array_map('intval', $validated['item_ids']))
            : [];
        sort($canonicalItemIds, SORT_NUMERIC);

        $canonicalPayload = [
            'branch_id' => $context->branchId,
            'item_codes' => $canonicalItemCodes,
            'item_ids' => $canonicalItemIds,
            'payment_method' => $validated['payment_method'] ?? PaymentMethod::CASH->value,
            'invoice_number' => $validated['invoice_number'] ?? null,
            'operation_number' => $validated['operation_number'] ?? null,
            'customer_name' => $validated['customer_name'] ?? null,
            'customer_phone' => $validated['customer_phone'] ?? null,
            'notes' => $validated['notes'] ?? null,
        ];

        $idempotencyKey = $this->extractIdempotencyKey($request);

        return $this->runIdempotent(
            idempotencyService: $this->idempotencyService,
            request: $request,
            shopId: $context->shopId,
            operationType: 'sales.invoice.create',
            canonicalPayload: $canonicalPayload,
            operation: function () use ($context, $validated, $request, $idempotencyKey): array {
                $invoice = $this->saleService->createSale(
                    context: $context,
                    data: $validated,
                    actor: $request->user(),
                    durableCaptureContext: [
                        'source_channel' => 'online_sale',
                        'idempotency_key' => $idempotencyKey,
                        'idempotency_operation_type' => 'sales.invoice.create',
                    ],
                );

                return [
                    'status' => 201,
                    'resource' => $invoice,
                    'body' => $this->idempotentBody(
                        (new InvoiceResource($invoice))->resolve($request),
                        'Sale invoice created successfully.'
                    ),
                ];
            }
        );
    }

    #[OA\Get(
        path: '/v1/sales/{invoice}',
        tags: ['Sales'],
        summary: 'Show sales invoice details including line items and treasury movement',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(
                name: 'invoice',
                in: 'path',
                required: true,
                schema: new OA\Schema(type: 'integer')
            ),
            new OA\Parameter(
                name: 'X-Branch-Id',
                in: 'header',
                required: false,
                schema: new OA\Schema(type: 'integer')
            ),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Sales invoice details'),
            new OA\Response(response: 401, description: 'Unauthenticated'),
            new OA\Response(response: 403, description: 'Forbidden (cross-tenant or unauthorized branch)'),
            new OA\Response(response: 404, description: 'Invoice not found'),
        ]
    )]
    public function show(Invoice $invoice): JsonResponse
    {
        Gate::authorize('view', $invoice);

        $invoice->load(['branch', 'treasury', 'items', 'soldBy', 'treasuryMovements']);

        return ApiResponse::success(new InvoiceResource($invoice));
    }
}
