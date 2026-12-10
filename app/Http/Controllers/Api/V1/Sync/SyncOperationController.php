<?php

namespace App\Http\Controllers\Api\V1\Sync;

use App\Enums\SyncPeriodResolutionAction;
use App\Enums\SyncTreasuryResolutionAction;
use App\Http\Controllers\Concerns\HandlesIdempotentRequests;
use App\Http\Controllers\Concerns\ScopesInventoryQueries;
use App\Http\Controllers\Controller;
use App\Http\Requests\Sync\ResolveSyncPeriodRequest;
use App\Http\Requests\Sync\ResolveSyncTreasuryRequest;
use App\Http\Requests\Sync\StoreSyncBatchRequest;
use App\Http\Requests\Sync\StoreSyncOperationRequest;
use App\Http\Resources\Sync\SyncOperationResource;
use App\Models\SyncOperation;
use App\Services\Idempotency\IdempotencyService;
use App\Services\Sync\SyncDeviceDrainService;
use App\Services\Sync\SyncIngestionService;
use App\Services\Sync\SyncPeriodResolutionService;
use App\Services\Sync\SyncTreasuryResolutionService;
use App\Support\Responses\ApiResponse;
use App\Support\Tenancy\OperatingContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use OpenApi\Attributes as OA;

class SyncOperationController extends Controller
{
    use HandlesIdempotentRequests;
    use ScopesInventoryQueries;

    public function __construct(
        private readonly SyncIngestionService $ingestionService,
        private readonly SyncDeviceDrainService $drainService,
        private readonly SyncPeriodResolutionService $periodResolutionService,
        private readonly SyncTreasuryResolutionService $treasuryResolutionService,
        private readonly IdempotencyService $idempotencyService,
    ) {}

    #[OA\Get(
        path: '/v1/sync/operations',
        tags: ['Offline Sync - Operations'],
        summary: 'List offline sync operations scoped to authenticated shop and authorized branches (sync.view, period.close, or treasury.manage)',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'X-Branch-Id', in: 'header', required: false, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'device_id', in: 'query', required: false, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'device_code', in: 'query', required: false, schema: new OA\Schema(type: 'string', maxLength: 64)),
            new OA\Parameter(name: 'status', in: 'query', required: false, schema: new OA\Schema(type: 'string', enum: ['waiting', 'processing', 'succeeded', 'rejected', 'retry_wait', 'awaiting_resolution'])),
            new OA\Parameter(name: 'resolution_type', in: 'query', required: false, schema: new OA\Schema(type: 'string', enum: ['closed_period', 'treasury_retired'])),
            new OA\Parameter(name: 'sequence_number', in: 'query', required: false, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'intended_business_date', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'date')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Sync operations list'),
            new OA\Response(response: 401, description: 'Unauthenticated'),
            new OA\Response(response: 403, description: 'Forbidden'),
        ]
    )]
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', SyncOperation::class);

        /** @var OperatingContext $context */
        $context = app(OperatingContext::class);

        $query = SyncOperation::query()
            ->with(['device', 'branch'])
            ->forShop($context->shopId)
            ->orderByDesc('id');

        $this->applyDirectBranchScope($query, $context, $request->user());

        if ($request->filled('device_id')) {
            $query->where('device_id', (int) $request->query('device_id'));
        }

        if ($request->filled('device_code')) {
            $code = strtoupper(trim((string) $request->query('device_code')));
            $query->whereHas('device', static fn ($q) => $q->where('shop_id', $context->shopId)->where('device_code', $code));
        }

        if ($request->filled('status')) {
            $query->where('status', strtolower(trim((string) $request->query('status'))));
        }

        if ($request->filled('resolution_type')) {
            $query->where('resolution_type', strtolower(trim((string) $request->query('resolution_type'))));
        }

        if ($request->filled('sequence_number')) {
            $query->where('sequence_number', (int) $request->query('sequence_number'));
        }

        if ($request->filled('intended_business_date')) {
            $query->whereDate('intended_business_date', trim((string) $request->query('intended_business_date')));
        }

        return ApiResponse::success(SyncOperationResource::collection($query->get()));
    }

    #[OA\Post(
        path: '/v1/sync/operations',
        tags: ['Offline Sync - Operations'],
        summary: 'Submit a single sequenced offline POS sale operation (idempotent per device sequence)',
        description: 'Persists operation durably before bounded inline drain. Mandatory ISO-8601 client_created_at with timezone is validated and preserved on invoices.sold_at. Identical (device, sequence, payload) replays return original outcome; altered payload returns 409 SYNC_SEQUENCE_CONFLICT.',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'X-Branch-Id', in: 'header', required: false, schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['sequence_number', 'client_created_at', 'payload'],
                properties: [
                    new OA\Property(property: 'device_id', type: 'integer', minimum: 1, nullable: true),
                    new OA\Property(property: 'device_code', type: 'string', maxLength: 64, nullable: true, example: 'POS-A'),
                    new OA\Property(property: 'sequence_number', type: 'integer', minimum: 1, example: 1),
                    new OA\Property(property: 'operation_type', type: 'string', enum: ['sale'], nullable: true, example: 'sale'),
                    new OA\Property(property: 'client_operation_id', type: 'string', maxLength: 128, nullable: true, example: 'offline-op-a-001'),
                    new OA\Property(property: 'client_created_at', type: 'string', format: 'date-time', example: '2026-12-07T16:15:00+02:00'),
                    new OA\Property(
                        property: 'payload',
                        type: 'object',
                        properties: [
                            new OA\Property(property: 'item_codes', type: 'array', items: new OA\Items(type: 'string'), example: ['P1']),
                            new OA\Property(property: 'item_ids', type: 'array', items: new OA\Items(type: 'integer')),
                            new OA\Property(property: 'payment_method', type: 'string', enum: ['cash', 'card', 'bank_transfer'], nullable: true, example: 'cash'),
                            new OA\Property(property: 'invoice_number', type: 'string', maxLength: 64, pattern: '^[A-Z0-9_-]+$', nullable: true),
                            new OA\Property(
                                property: 'operation_number',
                                type: 'string',
                                maxLength: 64,
                                pattern: '^[A-Z0-9_-]+$',
                                nullable: true,
                                description: 'Optional tenant-scoped cashier operation number (defaults to invoice_number when omitted; unique per shop).',
                                example: 'OP-500'
                            ),
                            new OA\Property(property: 'customer_name', type: 'string', maxLength: 150, nullable: true),
                            new OA\Property(property: 'customer_phone', type: 'string', maxLength: 32, nullable: true),
                            new OA\Property(property: 'notes', type: 'string', maxLength: 500, nullable: true),
                        ]
                    ),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Operation processed or replayed (see X-Sync-Replayed header)'),
            new OA\Response(response: 202, description: 'Operation durably queued (waiting, retry_wait, or awaiting_resolution)'),
            new OA\Response(response: 401, description: 'Unauthenticated'),
            new OA\Response(response: 403, description: 'Forbidden, revoked device, or device branch mismatch'),
            new OA\Response(response: 404, description: 'POS device not found'),
            new OA\Response(response: 409, description: 'SYNC_SEQUENCE_CONFLICT (different payload for existing sequence)'),
            new OA\Response(response: 422, description: 'Validation error or SYNC_CLIENT_TIMESTAMP_IN_FUTURE'),
        ]
    )]
    public function store(StoreSyncOperationRequest $request): JsonResponse
    {
        Gate::authorize('submit', SyncOperation::class);

        /** @var OperatingContext $context */
        $context = app(OperatingContext::class);

        $result = $this->ingestionService->ingestSingle(
            context: $context,
            data: $request->validated(),
            actor: $request->user(),
        );

        $data = (new SyncOperationResource($result['operation']))->resolve($request);
        $data['device_last_processed_sequence'] = (int) $result['device']->last_processed_sequence;
        $data['replayed'] = $result['replayed'];
        $data['drained_sequences'] = $result['drained_sequences'];
        $data['inline_drain_truncated'] = $result['inline_drain_truncated'];
        $data['remaining_queued_count'] = $result['remaining_queued_count'];

        $message = match ($result['operation']->status->value) {
            'succeeded' => 'Sync operation processed successfully.',
            'rejected' => 'Sync operation processed with terminal business rejection.',
            'awaiting_resolution' => 'Sync operation held awaiting explicit manual resolution.',
            'retry_wait' => 'Sync operation scheduled for retry after transient error.',
            default => 'Sync operation queued waiting for prior sequence numbers.',
        };

        return ApiResponse::success($data, $message, $result['http_status'])
            ->header('X-Sync-Replayed', $result['replayed'] ? 'true' : 'false');
    }

    #[OA\Post(
        path: '/v1/sync/batches',
        tags: ['Offline Sync - Operations'],
        summary: 'Submit a batch of sequenced offline POS sale operations with partial-failure isolation and two-tier idempotency',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'Idempotency-Key', in: 'header', required: false, description: 'Optional batch-level idempotency key; returns 409 IDEMPOTENCY_CONFLICT if reused with altered operations.', schema: new OA\Schema(type: 'string', maxLength: 128)),
            new OA\Parameter(name: 'X-Branch-Id', in: 'header', required: false, schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['operations'],
                properties: [
                    new OA\Property(property: 'device_id', type: 'integer', minimum: 1, nullable: true),
                    new OA\Property(property: 'device_code', type: 'string', maxLength: 64, nullable: true, example: 'POS-A'),
                    new OA\Property(
                        property: 'operations',
                        type: 'array',
                        minItems: 1,
                        maxItems: 100,
                        items: new OA\Items(
                            type: 'object',
                            required: ['sequence_number', 'client_created_at', 'payload'],
                            properties: [
                                new OA\Property(property: 'sequence_number', type: 'integer', minimum: 1),
                                new OA\Property(property: 'operation_type', type: 'string', enum: ['sale'], nullable: true),
                                new OA\Property(property: 'client_operation_id', type: 'string', maxLength: 128, nullable: true),
                                new OA\Property(property: 'client_created_at', type: 'string', format: 'date-time'),
                                new OA\Property(
                                    property: 'payload',
                                    type: 'object',
                                    properties: [
                                        new OA\Property(property: 'item_codes', type: 'array', items: new OA\Items(type: 'string', maxLength: 64), example: ['P1']),
                                        new OA\Property(property: 'item_ids', type: 'array', items: new OA\Items(type: 'integer', minimum: 1)),
                                        new OA\Property(property: 'payment_method', type: 'string', enum: ['cash', 'card', 'bank_transfer'], nullable: true, example: 'cash'),
                                        new OA\Property(property: 'invoice_number', type: 'string', maxLength: 64, pattern: '^[A-Z0-9_-]+$', nullable: true),
                                        new OA\Property(
                                            property: 'operation_number',
                                            type: 'string',
                                            maxLength: 64,
                                            pattern: '^[A-Z0-9_-]+$',
                                            nullable: true,
                                            description: 'Optional tenant-scoped cashier operation number (defaults to invoice_number when omitted; unique per shop).',
                                            example: 'OP-500'
                                        ),
                                        new OA\Property(property: 'customer_name', type: 'string', maxLength: 150, nullable: true),
                                        new OA\Property(property: 'customer_phone', type: 'string', maxLength: 32, nullable: true),
                                        new OA\Property(property: 'notes', type: 'string', maxLength: 500, nullable: true),
                                    ]
                                ),
                            ]
                        )
                    ),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Batch processed with independent per-operation outcomes'),
            new OA\Response(response: 401, description: 'Unauthenticated'),
            new OA\Response(response: 403, description: 'Forbidden, revoked device, or device branch mismatch'),
            new OA\Response(response: 404, description: 'POS device not found'),
            new OA\Response(response: 409, description: 'IDEMPOTENCY_CONFLICT (batch key reused with altered operations) or IDEMPOTENCY_IN_PROGRESS (concurrent in-flight batch with same key)'),
            new OA\Response(response: 422, description: 'Validation error or SYNC_CLIENT_TIMESTAMP_IN_FUTURE'),
        ]
    )]
    public function storeBatch(StoreSyncBatchRequest $request): JsonResponse
    {
        Gate::authorize('submit', SyncOperation::class);

        /** @var OperatingContext $context */
        $context = app(OperatingContext::class);

        $rawBatchKey = $request->header('Idempotency-Key');
        $batchKey = is_string($rawBatchKey) && trim($rawBatchKey) !== '' ? trim($rawBatchKey) : null;

        if ($batchKey !== null && mb_strlen($batchKey) > 128) {
            return ApiResponse::error(
                message: 'The Idempotency-Key header may not exceed 128 characters.',
                errorCode: 'INVALID_IDEMPOTENCY_KEY',
                status: 422
            );
        }

        $result = $this->ingestionService->ingestBatch(
            context: $context,
            data: $request->validated(),
            actor: $request->user(),
            batchIdempotencyKey: $batchKey,
        );

        $data = [
            'device_id' => (int) $result['device']->id,
            'device_code' => $result['device']->device_code,
            'device_last_processed_sequence' => (int) $result['device']->last_processed_sequence,
            'inline_drain_truncated' => $result['inline_drain_truncated'],
            'remaining_queued_count' => $result['remaining_queued_count'],
            'summary' => $result['summary'],
            'results' => $result['results'],
        ];

        $response = ApiResponse::success($data, 'Sync batch processed.', 200)
            ->header('X-Sync-Replayed', $result['batch_replayed'] ? 'true' : 'false');

        if ($batchKey !== null) {
            $response->header('X-Idempotency-Replayed', $result['batch_replayed'] ? 'true' : 'false');
        }

        return $response;
    }

    #[OA\Get(
        path: '/v1/sync/operations/{syncOperation}',
        tags: ['Offline Sync - Operations'],
        summary: 'Show single sync operation details including period/treasury provenance and linked invoice (sync.view, period.close, or treasury.manage)',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'syncOperation', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Sync operation details'),
            new OA\Response(response: 401, description: 'Unauthenticated'),
            new OA\Response(response: 403, description: 'Forbidden'),
            new OA\Response(response: 404, description: 'Sync operation not found'),
        ]
    )]
    public function show(SyncOperation $syncOperation): JsonResponse
    {
        Gate::authorize('view', $syncOperation);

        $syncOperation->load(['device', 'branch', 'resultInvoice.receiptDelivery', 'resultInvoice.treasury', 'resultInvoice.items']);

        return ApiResponse::success(new SyncOperationResource($syncOperation));
    }

    #[OA\Post(
        path: '/v1/sync/operations/{syncOperation}/resolve-period',
        tags: ['Offline Sync - Operations'],
        summary: 'Explicitly resolve a closed-period sync hold (Owner/Accountant period.close required)',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'syncOperation', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'Idempotency-Key', in: 'header', required: true, schema: new OA\Schema(type: 'string', maxLength: 128)),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['action', 'reason'],
                properties: [
                    new OA\Property(property: 'action', type: 'string', enum: ['post_to_current_open_period', 'reject']),
                    new OA\Property(property: 'reason', type: 'string', minLength: 3, maxLength: 500),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Closed-period hold resolved or replayed'),
            new OA\Response(response: 401, description: 'Unauthenticated'),
            new OA\Response(response: 403, description: 'Forbidden'),
            new OA\Response(response: 404, description: 'Sync operation not found'),
            new OA\Response(response: 409, description: 'Not awaiting resolution, resolution type mismatch, retired treasury, or idempotency conflict'),
            new OA\Response(response: 422, description: 'Validation error or no open business period'),
        ]
    )]
    public function resolvePeriod(ResolveSyncPeriodRequest $request, SyncOperation $syncOperation): JsonResponse
    {
        Gate::authorize('resolvePeriod', $syncOperation);

        /** @var OperatingContext $context */
        $context = app(OperatingContext::class);
        $validated = $request->validated();
        $action = SyncPeriodResolutionAction::from((string) $validated['action']);

        $idempotencyKey = $this->extractIdempotencyKey($request);
        $resolvedDeviceId = null;

        $result = $this->idempotencyService->execute(
            shopId: $context->shopId,
            operationType: 'sync.operation.resolve_period',
            idempotencyKey: $idempotencyKey,
            canonicalPayload: [
                'sync_operation_id' => (int) $syncOperation->id,
                'action' => $action->value,
                'reason' => (string) $validated['reason'],
            ],
            operation: function () use ($context, $syncOperation, $action, $validated, $request, &$resolvedDeviceId): array {
                $outcome = $this->periodResolutionService->resolve(
                    context: $context,
                    operation: $syncOperation,
                    action: $action,
                    reason: (string) $validated['reason'],
                    resolver: $request->user(),
                );
                $resolvedDeviceId = (int) $outcome['device']->id;

                $data = (new SyncOperationResource($outcome['operation']))->resolve($request);
                $data['device_last_processed_sequence'] = (int) $outcome['device']->last_processed_sequence;

                return [
                    'status' => 200,
                    'resource' => $outcome['operation'],
                    'body' => $this->idempotentBody($data, 'Closed-period sync operation resolved successfully.'),
                ];
            }
        );

        // After commit, drain any subsequent waiting sequences queued behind this resolved operation.
        if (! $result['replayed'] && $resolvedDeviceId !== null && (bool) config('sync.inline_drain_enabled', true)) {
            $this->drainService->drainDevice(
                shopId: $context->shopId,
                deviceId: $resolvedDeviceId,
                maxOperations: (int) config('sync.inline_drain_max_operations', 25),
                maxDurationMs: (int) config('sync.inline_drain_max_duration_ms', 2500),
            );
        }

        return response()
            ->json($result['body'], $result['status'])
            ->header('X-Idempotency-Replayed', $result['replayed'] ? 'true' : 'false');
    }

    #[OA\Post(
        path: '/v1/sync/operations/{syncOperation}/resolve-treasury',
        tags: ['Offline Sync - Operations'],
        summary: 'Explicitly resolve a retired/soft-deleted treasury sync hold (Owner/Accountant treasury.manage required)',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'syncOperation', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'Idempotency-Key', in: 'header', required: true, schema: new OA\Schema(type: 'string', maxLength: 128)),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['action', 'reason'],
                properties: [
                    new OA\Property(property: 'action', type: 'string', enum: ['post_with_treasury', 'reject']),
                    new OA\Property(property: 'target_treasury_id', type: 'integer', minimum: 1, nullable: true),
                    new OA\Property(property: 'reason', type: 'string', minLength: 3, maxLength: 500),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Retired-treasury hold resolved or replayed'),
            new OA\Response(response: 401, description: 'Unauthenticated'),
            new OA\Response(response: 403, description: 'Forbidden or central treasury access required'),
            new OA\Response(response: 404, description: 'Sync operation not found'),
            new OA\Response(response: 409, description: 'Not awaiting resolution, resolution type mismatch, closed period conflict, or idempotency conflict'),
            new OA\Response(response: 422, description: 'Validation error, target treasury unavailable, or cross-branch treasury prohibited'),
        ]
    )]
    public function resolveTreasury(ResolveSyncTreasuryRequest $request, SyncOperation $syncOperation): JsonResponse
    {
        Gate::authorize('resolveTreasury', $syncOperation);

        /** @var OperatingContext $context */
        $context = app(OperatingContext::class);
        $validated = $request->validated();
        $action = SyncTreasuryResolutionAction::from((string) $validated['action']);
        $targetTreasuryId = isset($validated['target_treasury_id']) ? (int) $validated['target_treasury_id'] : null;

        $idempotencyKey = $this->extractIdempotencyKey($request);
        $resolvedDeviceId = null;

        $result = $this->idempotencyService->execute(
            shopId: $context->shopId,
            operationType: 'sync.operation.resolve_treasury',
            idempotencyKey: $idempotencyKey,
            canonicalPayload: [
                'sync_operation_id' => (int) $syncOperation->id,
                'action' => $action->value,
                'target_treasury_id' => $targetTreasuryId,
                'reason' => (string) $validated['reason'],
            ],
            operation: function () use ($context, $syncOperation, $action, $targetTreasuryId, $validated, $request, &$resolvedDeviceId): array {
                $outcome = $this->treasuryResolutionService->resolve(
                    context: $context,
                    operation: $syncOperation,
                    action: $action,
                    reason: (string) $validated['reason'],
                    targetTreasuryId: $targetTreasuryId,
                    resolver: $request->user(),
                );
                $resolvedDeviceId = (int) $outcome['device']->id;

                $data = (new SyncOperationResource($outcome['operation']))->resolve($request);
                $data['device_last_processed_sequence'] = (int) $outcome['device']->last_processed_sequence;

                return [
                    'status' => 200,
                    'resource' => $outcome['operation'],
                    'body' => $this->idempotentBody($data, 'Retired-treasury sync operation resolved successfully.'),
                ];
            }
        );

        if (! $result['replayed'] && $resolvedDeviceId !== null && (bool) config('sync.inline_drain_enabled', true)) {
            $this->drainService->drainDevice(
                shopId: $context->shopId,
                deviceId: $resolvedDeviceId,
                maxOperations: (int) config('sync.inline_drain_max_operations', 25),
                maxDurationMs: (int) config('sync.inline_drain_max_duration_ms', 2500),
            );
        }

        return response()
            ->json($result['body'], $result['status'])
            ->header('X-Idempotency-Replayed', $result['replayed'] ? 'true' : 'false');
    }
}
