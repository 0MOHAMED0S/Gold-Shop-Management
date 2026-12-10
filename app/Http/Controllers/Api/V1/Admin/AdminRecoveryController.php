<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Recovery\CreateShopBackupRequest;
use App\Http\Requests\Recovery\ReconcileRecoveryRequest;
use App\Http\Requests\Recovery\RunRecoveryRequest;
use App\Http\Resources\Recovery\RecoveryDiscrepancyResource;
use App\Http\Resources\Recovery\RecoveryRunResource;
use App\Http\Resources\Recovery\TenantBackupManifestResource;
use App\Models\RecoveryDiscrepancy;
use App\Models\RecoveryRun;
use App\Models\Shop;
use App\Services\Recovery\CrossSourceReconciler;
use App\Services\Recovery\DurableStoreMaintenanceService;
use App\Services\Recovery\ShopBackupService;
use App\Services\Recovery\ShopRecoveryService;
use App\Support\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use OpenApi\Attributes as OA;

/**
 * DR-Q2: Platform Admin disaster recovery control-plane APIs.
 *
 * Strictly excludes destructive selective tenant restore (ShopRestoreService),
 * which remains CLI/service-only in production.
 */
class AdminRecoveryController extends Controller
{
    public function __construct(
        private readonly ShopBackupService $backupService,
        private readonly ShopRecoveryService $recoveryService,
        private readonly CrossSourceReconciler $reconciler,
        private readonly DurableStoreMaintenanceService $durableMaintenanceService,
    ) {}

    #[OA\Get(
        path: '/v1/admin/recovery/durable-store/verify',
        tags: ['Platform Admin - Disaster Recovery'],
        summary: 'Verify SQLite WAL durable operation store health (PRAGMA integrity_check + row SHA-256/HMAC checksums) (Super Admin only)',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'shop_id', in: 'query', required: false, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Durable store verification report'),
            new OA\Response(response: 401, description: 'Unauthenticated'),
            new OA\Response(response: 403, description: 'Forbidden (Super Admin only)'),
        ]
    )]
    public function verifyDurableStore(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', Shop::class);

        $shopId = $request->filled('shop_id') ? (int) $request->query('shop_id') : null;
        $report = $this->durableMaintenanceService->verify(
            shopId: $shopId,
            actor: $request->user(),
            recordAudit: true,
        );

        return ApiResponse::success($report, 'Durable store integrity verification completed.');
    }

    #[OA\Get(
        path: '/v1/admin/shops/{shop}/recovery/backups',
        tags: ['Platform Admin - Disaster Recovery'],
        summary: 'List verified tenant-scoped backup snapshots for a target shop (Super Admin only)',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'shop', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Shop backup manifests list'),
            new OA\Response(response: 401, description: 'Unauthenticated'),
            new OA\Response(response: 403, description: 'Forbidden (Super Admin only)'),
            new OA\Response(response: 404, description: 'Shop not found'),
        ]
    )]
    public function indexBackups(Shop $shop): JsonResponse
    {
        Gate::authorize('view', $shop);

        $manifests = $this->backupService->listBackupsForShop((int) $shop->id);

        return ApiResponse::success(TenantBackupManifestResource::collection($manifests));
    }

    #[OA\Post(
        path: '/v1/admin/shops/{shop}/recovery/backups',
        tags: ['Platform Admin - Disaster Recovery'],
        summary: 'Capture a non-locking consistent tenant-scoped snapshot backup for a target shop (Super Admin only)',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'shop', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(
            required: false,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'snapshot_id', type: 'string', maxLength: 100, nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 201, description: 'Tenant backup snapshot created'),
            new OA\Response(response: 401, description: 'Unauthenticated'),
            new OA\Response(response: 403, description: 'Forbidden (Super Admin only)'),
            new OA\Response(response: 404, description: 'Shop not found'),
            new OA\Response(response: 422, description: 'Validation error'),
        ]
    )]
    public function storeBackup(CreateShopBackupRequest $request, Shop $shop): JsonResponse
    {
        Gate::authorize('view', $shop);

        $manifest = $this->backupService->createBackup(
            shopId: (int) $shop->id,
            snapshotId: $request->validated()['snapshot_id'] ?? null,
            actor: $request->user(),
        );

        return ApiResponse::created(
            new TenantBackupManifestResource($manifest),
            'Tenant backup snapshot created successfully.'
        );
    }

    #[OA\Get(
        path: '/v1/admin/shops/{shop}/recovery/runs',
        tags: ['Platform Admin - Disaster Recovery'],
        summary: 'List disaster recovery runs for a target shop (Super Admin only)',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'shop', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'status', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'verdict', in: 'query', required: false, schema: new OA\Schema(type: 'string', enum: ['pending', 'matched', 'discrepancies_detected', 'unverifiable'])),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Recovery runs list'),
            new OA\Response(response: 401, description: 'Unauthenticated'),
            new OA\Response(response: 403, description: 'Forbidden (Super Admin only)'),
            new OA\Response(response: 404, description: 'Shop not found'),
        ]
    )]
    public function indexRuns(Request $request, Shop $shop): JsonResponse
    {
        Gate::authorize('view', $shop);

        $query = RecoveryRun::query()
            ->with(['triggeredBy'])
            ->forShop($shop->id)
            ->orderByDesc('id');

        if ($request->filled('status')) {
            $query->where('status', strtolower(trim((string) $request->query('status'))));
        }

        if ($request->filled('verdict')) {
            $query->where('verdict', strtolower(trim((string) $request->query('verdict'))));
        }

        return ApiResponse::success(RecoveryRunResource::collection($query->get()));
    }

    #[OA\Post(
        path: '/v1/admin/shops/{shop}/recovery/runs',
        tags: ['Platform Admin - Disaster Recovery'],
        summary: 'Initiate a checkpointed cross-source disaster recovery run for a target shop (Super Admin only)',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'shop', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(
            required: false,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'backup_snapshot_id', type: 'string', maxLength: 128, nullable: true),
                    new OA\Property(property: 'run_key', type: 'string', maxLength: 128, nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 201, description: 'Recovery run executed'),
            new OA\Response(response: 401, description: 'Unauthenticated'),
            new OA\Response(response: 403, description: 'Forbidden (Super Admin only)'),
            new OA\Response(response: 404, description: 'Shop not found'),
            new OA\Response(response: 409, description: 'Recovery run already in progress for target shop'),
            new OA\Response(response: 422, description: 'Validation error'),
        ]
    )]
    public function storeRun(RunRecoveryRequest $request, Shop $shop): JsonResponse
    {
        Gate::authorize('view', $shop);

        $validated = $request->validated();

        $run = $this->recoveryService->execute(
            shopId: (int) $shop->id,
            backupSnapshotId: $validated['backup_snapshot_id'] ?? null,
            runKey: $validated['run_key'] ?? null,
            actor: $request->user(),
        );

        return ApiResponse::created(
            new RecoveryRunResource($run),
            'Shop disaster recovery run finished.'
        );
    }

    #[OA\Get(
        path: '/v1/admin/shops/{shop}/recovery/runs/{recoveryRun}',
        tags: ['Platform Admin - Disaster Recovery'],
        summary: 'Show recovery run steps and discrepancies for a target shop (Super Admin only)',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'shop', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'recoveryRun', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Recovery run details'),
            new OA\Response(response: 401, description: 'Unauthenticated'),
            new OA\Response(response: 403, description: 'Forbidden (Super Admin only)'),
            new OA\Response(response: 404, description: 'Not found'),
        ]
    )]
    public function showRun(Shop $shop, RecoveryRun $recoveryRun): JsonResponse
    {
        Gate::authorize('view', $shop);

        if ((int) $recoveryRun->shop_id !== (int) $shop->id) {
            return ApiResponse::error('Recovery run does not belong to this shop.', 'NOT_FOUND', 404);
        }

        $recoveryRun->load(['steps', 'discrepancies.branch', 'discrepancies.reviewedBy', 'discrepancies.reviews.actor', 'triggeredBy']);

        return ApiResponse::success(new RecoveryRunResource($recoveryRun));
    }

    #[OA\Post(
        path: '/v1/admin/shops/{shop}/recovery/runs/{recoveryRun}/resume',
        tags: ['Platform Admin - Disaster Recovery'],
        summary: 'Resume an interrupted, failed, or expired-lease recovery run for a target shop (Super Admin only)',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'shop', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'recoveryRun', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Recovery run resumed'),
            new OA\Response(response: 401, description: 'Unauthenticated'),
            new OA\Response(response: 403, description: 'Forbidden (Super Admin only)'),
            new OA\Response(response: 404, description: 'Not found'),
            new OA\Response(response: 409, description: 'Recovery run actively leased'),
            new OA\Response(response: 422, description: 'Recovery run type cannot be resumed through cross-source recovery'),
        ]
    )]
    public function resumeRun(Request $request, Shop $shop, RecoveryRun $recoveryRun): JsonResponse
    {
        Gate::authorize('view', $shop);

        if ((int) $recoveryRun->shop_id !== (int) $shop->id) {
            return ApiResponse::error('Recovery run does not belong to this shop.', 'NOT_FOUND', 404);
        }

        $resumed = $this->recoveryService->resume($recoveryRun, $request->user());

        return ApiResponse::success(
            new RecoveryRunResource($resumed),
            'Shop disaster recovery run resumed.'
        );
    }

    #[OA\Post(
        path: '/v1/admin/shops/{shop}/recovery/reconcile',
        tags: ['Platform Admin - Disaster Recovery'],
        summary: 'Run 3-way cross-source reconciliation report for a target shop (Super Admin only)',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'shop', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(
            required: false,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'recovery_run_id', type: 'integer', minimum: 1, nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: '3-way reconciliation report'),
            new OA\Response(response: 401, description: 'Unauthenticated'),
            new OA\Response(response: 403, description: 'Forbidden (Super Admin only)'),
            new OA\Response(response: 404, description: 'Shop or recovery run not found'),
        ]
    )]
    public function reconcile(ReconcileRecoveryRequest $request, Shop $shop): JsonResponse
    {
        Gate::authorize('view', $shop);

        $validated = $request->validated();
        $run = null;
        if (! empty($validated['recovery_run_id'])) {
            $run = RecoveryRun::query()
                ->where('shop_id', $shop->id)
                ->where('id', (int) $validated['recovery_run_id'])
                ->first();

            if ($run === null) {
                return ApiResponse::error('Recovery run does not belong to this shop.', 'NOT_FOUND', 404);
            }
        }

        $report = $this->reconciler->reconcile(
            shopId: (int) $shop->id,
            run: $run,
            actor: $request->user(),
            persistDiscrepancies: false,
            recordAudit: true,
        );

        return ApiResponse::success($report->toArray(), 'Cross-source reconciliation completed.');
    }

    #[OA\Get(
        path: '/v1/admin/shops/{shop}/recovery/discrepancies',
        tags: ['Platform Admin - Disaster Recovery'],
        summary: 'List recovery discrepancies for a target shop (Super Admin only)',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'shop', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'category', in: 'query', required: false, schema: new OA\Schema(type: 'string', enum: ['missing', 'duplicated', 'conflicting', 'unverifiable'])),
            new OA\Parameter(name: 'status', in: 'query', required: false, schema: new OA\Schema(type: 'string', enum: ['manual_review_required', 'reviewed_acknowledged', 'resolved'])),
            new OA\Parameter(name: 'recovery_run_id', in: 'query', required: false, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Discrepancies list'),
            new OA\Response(response: 401, description: 'Unauthenticated'),
            new OA\Response(response: 403, description: 'Forbidden (Super Admin only)'),
            new OA\Response(response: 404, description: 'Shop not found'),
        ]
    )]
    public function indexDiscrepancies(Request $request, Shop $shop): JsonResponse
    {
        Gate::authorize('view', $shop);

        $query = RecoveryDiscrepancy::query()
            ->with(['branch', 'reviewedBy', 'reviews.actor'])
            ->forShop($shop->id)
            ->orderByDesc('id');

        if ($request->filled('category')) {
            $query->where('category', strtolower(trim((string) $request->query('category'))));
        }

        if ($request->filled('status')) {
            $query->where('status', strtolower(trim((string) $request->query('status'))));
        }

        if ($request->filled('recovery_run_id')) {
            $query->where('recovery_run_id', (int) $request->query('recovery_run_id'));
        }

        return ApiResponse::success(RecoveryDiscrepancyResource::collection($query->get()));
    }

    #[OA\Get(
        path: '/v1/admin/shops/{shop}/recovery/discrepancies/{recoveryDiscrepancy}',
        tags: ['Platform Admin - Disaster Recovery'],
        summary: 'Show recovery discrepancy details for a target shop (Super Admin only)',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'shop', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'recoveryDiscrepancy', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Discrepancy details'),
            new OA\Response(response: 401, description: 'Unauthenticated'),
            new OA\Response(response: 403, description: 'Forbidden (Super Admin only)'),
            new OA\Response(response: 404, description: 'Not found'),
        ]
    )]
    public function showDiscrepancy(Shop $shop, RecoveryDiscrepancy $recoveryDiscrepancy): JsonResponse
    {
        Gate::authorize('view', $shop);

        if ((int) $recoveryDiscrepancy->shop_id !== (int) $shop->id) {
            return ApiResponse::error('Recovery discrepancy does not belong to this shop.', 'NOT_FOUND', 404);
        }

        $recoveryDiscrepancy->load(['branch', 'reviewedBy', 'reviews.actor']);

        return ApiResponse::success(new RecoveryDiscrepancyResource($recoveryDiscrepancy));
    }
}
