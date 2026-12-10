<?php

namespace App\Http\Controllers\Api\V1\Sync;

use App\Enums\SyncOperationStatus;
use App\Http\Controllers\Concerns\ScopesInventoryQueries;
use App\Http\Controllers\Controller;
use App\Http\Requests\Sync\RevokePosDeviceRequest;
use App\Http\Requests\Sync\StorePosDeviceRequest;
use App\Http\Requests\Sync\UpdatePosDeviceRequest;
use App\Http\Resources\Sync\PosDeviceResource;
use App\Models\PosDevice;
use App\Services\Sync\PosDeviceService;
use App\Support\Responses\ApiResponse;
use App\Support\Tenancy\OperatingContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use OpenApi\Attributes as OA;

class PosDeviceController extends Controller
{
    use ScopesInventoryQueries;

    public function __construct(
        private readonly PosDeviceService $deviceService,
    ) {}

    #[OA\Get(
        path: '/v1/sync/devices',
        tags: ['Offline Sync - Devices'],
        summary: 'List registered offline POS devices scoped to authenticated shop and authorized branches',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'X-Branch-Id', in: 'header', required: false, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'device_code', in: 'query', required: false, schema: new OA\Schema(type: 'string', maxLength: 64)),
            new OA\Parameter(name: 'is_active', in: 'query', required: false, schema: new OA\Schema(type: 'boolean')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'POS devices list'),
            new OA\Response(response: 401, description: 'Unauthenticated'),
            new OA\Response(response: 403, description: 'Forbidden'),
        ]
    )]
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', PosDevice::class);

        /** @var OperatingContext $context */
        $context = app(OperatingContext::class);

        $query = PosDevice::query()
            ->with(['branch'])
            ->withCount([
                'syncOperations as waiting_operations_count' => static fn ($q) => $q->where('status', SyncOperationStatus::WAITING->value),
                'syncOperations as retry_wait_operations_count' => static fn ($q) => $q->where('status', SyncOperationStatus::RETRY_WAIT->value),
                'syncOperations as awaiting_resolution_operations_count' => static fn ($q) => $q->where('status', SyncOperationStatus::AWAITING_RESOLUTION->value),
            ])
            ->forShop($context->shopId)
            ->orderBy('id');

        $this->applyDirectBranchScope($query, $context, $request->user());

        if ($request->filled('device_code')) {
            $query->where('device_code', strtoupper(trim((string) $request->query('device_code'))));
        }

        if ($request->has('is_active') && $request->query('is_active') !== '') {
            $query->where('is_active', filter_var($request->query('is_active'), FILTER_VALIDATE_BOOLEAN));
        }

        return ApiResponse::success(PosDeviceResource::collection($query->get()));
    }

    #[OA\Post(
        path: '/v1/sync/devices',
        tags: ['Offline Sync - Devices'],
        summary: 'Register an offline POS device (Owner/Manager sync.devices.manage required)',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'X-Branch-Id', in: 'header', required: false, description: 'Required for branched-shop users without a default or sole branch; rejected for branchless shops.', schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['device_code', 'name'],
                properties: [
                    new OA\Property(property: 'device_code', type: 'string', maxLength: 64, example: 'POS-A'),
                    new OA\Property(property: 'name', type: 'string', maxLength: 150, example: 'Branch 1 Counter A'),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 201, description: 'POS device registered'),
            new OA\Response(response: 401, description: 'Unauthenticated'),
            new OA\Response(response: 403, description: 'Forbidden (requires sync.devices.manage and branch authorization)'),
            new OA\Response(response: 409, description: 'Duplicate device_code within shop'),
            new OA\Response(response: 422, description: 'Validation error or missing branch context'),
        ]
    )]
    public function store(StorePosDeviceRequest $request): JsonResponse
    {
        Gate::authorize('create', PosDevice::class);

        /** @var OperatingContext $context */
        $context = app(OperatingContext::class);

        $device = $this->deviceService->register($context, $request->validated(), $request->user());

        return ApiResponse::created(new PosDeviceResource($device), 'POS device registered successfully.');
    }

    #[OA\Get(
        path: '/v1/sync/devices/{posDevice}',
        tags: ['Offline Sync - Devices'],
        summary: 'Show POS device details, sequence cursor, and queued operation counts',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'posDevice', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'X-Branch-Id', in: 'header', required: false, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'POS device details'),
            new OA\Response(response: 401, description: 'Unauthenticated'),
            new OA\Response(response: 403, description: 'Forbidden'),
            new OA\Response(response: 404, description: 'POS device not found'),
        ]
    )]
    public function show(PosDevice $posDevice): JsonResponse
    {
        Gate::authorize('view', $posDevice);

        $posDevice->load(['branch'])
            ->loadCount([
                'syncOperations as waiting_operations_count' => static fn ($q) => $q->where('status', SyncOperationStatus::WAITING->value),
                'syncOperations as retry_wait_operations_count' => static fn ($q) => $q->where('status', SyncOperationStatus::RETRY_WAIT->value),
                'syncOperations as awaiting_resolution_operations_count' => static fn ($q) => $q->where('status', SyncOperationStatus::AWAITING_RESOLUTION->value),
            ]);

        return ApiResponse::success(new PosDeviceResource($posDevice));
    }

    #[OA\Patch(
        path: '/v1/sync/devices/{posDevice}',
        tags: ['Offline Sync - Devices'],
        summary: 'Update POS device display name (shop and branch binding remain immutable)',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'posDevice', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['name'],
                properties: [
                    new OA\Property(property: 'name', type: 'string', maxLength: 150, example: 'Branch 1 Main Counter A'),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'POS device updated'),
            new OA\Response(response: 401, description: 'Unauthenticated'),
            new OA\Response(response: 403, description: 'Forbidden'),
            new OA\Response(response: 404, description: 'POS device not found'),
            new OA\Response(response: 422, description: 'Validation error'),
        ]
    )]
    public function update(UpdatePosDeviceRequest $request, PosDevice $posDevice): JsonResponse
    {
        Gate::authorize('manage', $posDevice);

        /** @var OperatingContext $context */
        $context = app(OperatingContext::class);

        $updated = $this->deviceService->update($context, $posDevice, $request->validated(), $request->user());

        return ApiResponse::success(new PosDeviceResource($updated), 'POS device updated successfully.');
    }

    #[OA\Post(
        path: '/v1/sync/devices/{posDevice}/revoke',
        tags: ['Offline Sync - Devices'],
        summary: 'Revoke/suspend an active POS device with mandatory auditable reason',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'posDevice', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['reason'],
                properties: [
                    new OA\Property(property: 'reason', type: 'string', minLength: 3, maxLength: 500, example: 'Tablet lost at Branch 1 front desk.'),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'POS device revoked'),
            new OA\Response(response: 401, description: 'Unauthenticated'),
            new OA\Response(response: 403, description: 'Forbidden'),
            new OA\Response(response: 404, description: 'POS device not found'),
            new OA\Response(response: 409, description: 'POS device already revoked'),
            new OA\Response(response: 422, description: 'Validation error'),
        ]
    )]
    public function revoke(RevokePosDeviceRequest $request, PosDevice $posDevice): JsonResponse
    {
        Gate::authorize('manage', $posDevice);

        /** @var OperatingContext $context */
        $context = app(OperatingContext::class);

        $revoked = $this->deviceService->revoke(
            context: $context,
            device: $posDevice,
            reason: (string) $request->validated('reason'),
            actor: $request->user(),
        );

        return ApiResponse::success(new PosDeviceResource($revoked), 'POS device revoked successfully.');
    }

    #[OA\Post(
        path: '/v1/sync/devices/{posDevice}/activate',
        tags: ['Offline Sync - Devices'],
        summary: 'Reactivate a revoked POS device so queued operations resume draining',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'posDevice', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'POS device reactivated'),
            new OA\Response(response: 401, description: 'Unauthenticated'),
            new OA\Response(response: 403, description: 'Forbidden'),
            new OA\Response(response: 404, description: 'POS device not found'),
            new OA\Response(response: 409, description: 'POS device already active'),
        ]
    )]
    public function activate(Request $request, PosDevice $posDevice): JsonResponse
    {
        Gate::authorize('manage', $posDevice);

        /** @var OperatingContext $context */
        $context = app(OperatingContext::class);

        $activated = $this->deviceService->activate($context, $posDevice, $request->user());

        return ApiResponse::success(new PosDeviceResource($activated), 'POS device reactivated successfully.');
    }
}
