<?php

namespace App\Http\Controllers\Api\V1\Recovery;

use App\Enums\RecoveryDiscrepancyStatus;
use App\Http\Controllers\Concerns\ScopesInventoryQueries;
use App\Http\Controllers\Controller;
use App\Http\Requests\Recovery\ReconcileRecoveryRequest;
use App\Http\Requests\Recovery\ReviewRecoveryDiscrepancyRequest;
use App\Http\Requests\Recovery\RunRecoveryRequest;
use App\Http\Resources\Recovery\RecoveryDiscrepancyResource;
use App\Http\Resources\Recovery\RecoveryRunResource;
use App\Models\RecoveryDiscrepancy;
use App\Models\RecoveryRun;
use App\Services\Recovery\CrossSourceReconciler;
use App\Services\Recovery\RecoveryDiscrepancyService;
use App\Services\Recovery\ShopRecoveryService;
use App\Support\Responses\ApiResponse;
use App\Support\Tenancy\OperatingContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use OpenApi\Attributes as OA;

class RecoveryController extends Controller
{
    use ScopesInventoryQueries;

    public function __construct(
        private readonly ShopRecoveryService $recoveryService,
        private readonly CrossSourceReconciler $reconciler,
        private readonly RecoveryDiscrepancyService $discrepancyService,
    ) {}

    #[OA\Get(
        path: '/v1/recovery/runs',
        tags: ['Disaster Recovery - Tenant'],
        summary: 'List disaster recovery runs scoped strictly to the authenticated shop',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'status', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'verdict', in: 'query', required: false, schema: new OA\Schema(type: 'string', enum: ['pending', 'matched', 'discrepancies_detected', 'unverifiable'])),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Recovery runs list'),
            new OA\Response(response: 401, description: 'Unauthenticated'),
            new OA\Response(response: 403, description: 'Forbidden'),
        ]
    )]
    public function indexRuns(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', RecoveryRun::class);

        /** @var OperatingContext $context */
        $context = app(OperatingContext::class);

        $query = RecoveryRun::query()
            ->with(['triggeredBy'])
            ->forShop($context->shopId)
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
        path: '/v1/recovery/runs',
        tags: ['Disaster Recovery - Tenant'],
        summary: 'Initiate a checkpointed cross-source disaster recovery run for the authenticated shop (Shop Owner with recovery.execute & shop-wide scope)',
        security: [['sanctum' => []]],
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
            new OA\Response(response: 403, description: 'Forbidden (requires recovery.execute + shop-wide scope)'),
            new OA\Response(response: 409, description: 'Another recovery run is already actively executing for this shop'),
            new OA\Response(response: 422, description: 'Validation error'),
        ]
    )]
    public function storeRun(RunRecoveryRequest $request): JsonResponse
    {
        Gate::authorize('execute', RecoveryRun::class);

        /** @var OperatingContext $context */
        $context = app(OperatingContext::class);

        $validated = $request->validated();

        $run = $this->recoveryService->execute(
            shopId: $context->shopId,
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
        path: '/v1/recovery/runs/{recoveryRun}',
        tags: ['Disaster Recovery - Tenant'],
        summary: 'Inspect details, checkpoint steps, and permitted discrepancies for a recovery run in the authenticated shop',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'recoveryRun', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Recovery run details'),
            new OA\Response(response: 401, description: 'Unauthenticated'),
            new OA\Response(response: 403, description: 'Forbidden or cross-tenant denied'),
            new OA\Response(response: 404, description: 'Recovery run not found'),
        ]
    )]
    public function showRun(Request $request, RecoveryRun $recoveryRun): JsonResponse
    {
        Gate::authorize('view', $recoveryRun);

        /** @var OperatingContext $context */
        $context = app(OperatingContext::class);
        $user = $request->user();

        $recoveryRun->load([
            'steps',
            'triggeredBy',
            'discrepancies' => function ($query) use ($context, $user): void {
                $this->applyStrictDiscrepancyBranchScope($query, $context, $user);
                $query->with(['branch', 'reviewedBy', 'reviews.actor'])->orderBy('id');
            },
        ]);

        return ApiResponse::success(new RecoveryRunResource($recoveryRun));
    }

    #[OA\Post(
        path: '/v1/recovery/runs/{recoveryRun}/resume',
        tags: ['Disaster Recovery - Tenant'],
        summary: 'Resume a failed, discrepancy-stopped, or expired-lease recovery run from its last committed checkpoint (Shop Owner only)',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'recoveryRun', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Recovery run resumed'),
            new OA\Response(response: 401, description: 'Unauthenticated'),
            new OA\Response(response: 403, description: 'Forbidden or cross-tenant denied'),
            new OA\Response(response: 404, description: 'Recovery run not found'),
            new OA\Response(response: 409, description: 'Recovery run is currently actively leased'),
            new OA\Response(response: 422, description: 'Recovery run type cannot be resumed through cross-source recovery'),
        ]
    )]
    public function resumeRun(Request $request, RecoveryRun $recoveryRun): JsonResponse
    {
        Gate::authorize('resume', $recoveryRun);

        $resumed = $this->recoveryService->resume($recoveryRun, $request->user());

        return ApiResponse::success(
            new RecoveryRunResource($resumed),
            'Shop disaster recovery run resumed.'
        );
    }

    #[OA\Post(
        path: '/v1/recovery/reconcile',
        tags: ['Disaster Recovery - Tenant'],
        summary: 'Run 3-way cross-source reconciliation report (missing, duplicated, conflicting, unverifiable) for the authenticated shop (Owner & Accountant)',
        security: [['sanctum' => []]],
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
            new OA\Response(response: 403, description: 'Forbidden (requires recovery.reconcile)'),
            new OA\Response(response: 404, description: 'Recovery run not found in authenticated shop'),
            new OA\Response(response: 422, description: 'Validation error'),
        ]
    )]
    public function reconcile(ReconcileRecoveryRequest $request): JsonResponse
    {
        Gate::authorize('reconcile', RecoveryRun::class);

        /** @var OperatingContext $context */
        $context = app(OperatingContext::class);
        $user = $request->user();
        $validated = $request->validated();

        $run = null;
        if (! empty($validated['recovery_run_id'])) {
            $run = RecoveryRun::query()
                ->where('shop_id', $context->shopId)
                ->where('id', (int) $validated['recovery_run_id'])
                ->first();

            if ($run === null) {
                return ApiResponse::error(
                    message: 'Recovery run was not found in your shop.',
                    errorCode: 'NOT_FOUND',
                    status: 404,
                );
            }
        }

        $report = $this->reconciler->reconcile(
            shopId: $context->shopId,
            run: $run,
            actor: $user,
            persistDiscrepancies: false,
            recordAudit: true,
        );

        $payload = $report->toArray();

        // DR-Q2 / DR-Q5: Restrict branch-level discrepancy visibility for branch-scoped viewers (e.g. branch-restricted Accountant).
        if ($context->hasBranches && ! $user->hasAllBranchesAccess()) {
            $authorizedBranchIds = $this->authorizedBranchIds($user, $context->shopId);
            $filtered = array_values(array_filter(
                $payload['discrepancies'],
                static fn (array $disc): bool => isset($disc['branch_id'])
                    && $disc['branch_id'] !== null
                    && in_array((int) $disc['branch_id'], $authorizedBranchIds, true)
            ));
            $payload['branch_scope_filtered'] = true;
            $payload['redacted_discrepancies_count'] = count($payload['discrepancies']) - count($filtered);
            $payload['discrepancies'] = $filtered;
        } else {
            $payload['branch_scope_filtered'] = false;
            $payload['redacted_discrepancies_count'] = 0;
        }

        return ApiResponse::success($payload, 'Cross-source reconciliation completed.');
    }

    #[OA\Get(
        path: '/v1/recovery/discrepancies',
        tags: ['Disaster Recovery - Tenant'],
        summary: 'List recovery discrepancies scoped strictly to authenticated shop and authorized branches',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'X-Branch-Id', in: 'header', required: false, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'category', in: 'query', required: false, schema: new OA\Schema(type: 'string', enum: ['missing', 'duplicated', 'conflicting', 'unverifiable'])),
            new OA\Parameter(name: 'status', in: 'query', required: false, schema: new OA\Schema(type: 'string', enum: ['manual_review_required', 'reviewed_acknowledged', 'resolved'])),
            new OA\Parameter(name: 'recovery_run_id', in: 'query', required: false, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'operation_number', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Discrepancies list'),
            new OA\Response(response: 401, description: 'Unauthenticated'),
            new OA\Response(response: 403, description: 'Forbidden'),
        ]
    )]
    public function indexDiscrepancies(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', RecoveryDiscrepancy::class);

        /** @var OperatingContext $context */
        $context = app(OperatingContext::class);

        $query = RecoveryDiscrepancy::query()
            ->with(['branch', 'reviewedBy', 'reviews.actor'])
            ->forShop($context->shopId)
            ->orderByDesc('id');

        $this->applyStrictDiscrepancyBranchScope($query, $context, $request->user());

        if ($request->filled('category')) {
            $query->where('category', strtolower(trim((string) $request->query('category'))));
        }

        if ($request->filled('status')) {
            $query->where('status', strtolower(trim((string) $request->query('status'))));
        }

        if ($request->filled('recovery_run_id')) {
            $query->where('recovery_run_id', (int) $request->query('recovery_run_id'));
        }

        if ($request->filled('operation_number')) {
            $query->where('operation_number', strtoupper(trim((string) $request->query('operation_number'))));
        }

        return ApiResponse::success(RecoveryDiscrepancyResource::collection($query->get()));
    }

    #[OA\Get(
        path: '/v1/recovery/discrepancies/{recoveryDiscrepancy}',
        tags: ['Disaster Recovery - Tenant'],
        summary: 'Show recovery discrepancy details and immutable manual review history',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'recoveryDiscrepancy', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Recovery discrepancy details'),
            new OA\Response(response: 401, description: 'Unauthenticated'),
            new OA\Response(response: 403, description: 'Forbidden, cross-branch, or cross-tenant denied'),
            new OA\Response(response: 404, description: 'Recovery discrepancy not found'),
        ]
    )]
    public function showDiscrepancy(RecoveryDiscrepancy $recoveryDiscrepancy): JsonResponse
    {
        Gate::authorize('view', $recoveryDiscrepancy);

        $recoveryDiscrepancy->load(['branch', 'reviewedBy', 'reviews.actor']);

        return ApiResponse::success(new RecoveryDiscrepancyResource($recoveryDiscrepancy));
    }

    #[OA\Post(
        path: '/v1/recovery/discrepancies/{recoveryDiscrepancy}/review',
        tags: ['Disaster Recovery - Tenant'],
        summary: 'Record auditable manual review status transition and investigation notes without fabricating financial records (DR-Q5, Shop Owner only)',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'recoveryDiscrepancy', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['new_status', 'reason'],
                properties: [
                    new OA\Property(property: 'new_status', type: 'string', enum: ['reviewed_acknowledged', 'resolved']),
                    new OA\Property(property: 'reason', type: 'string', minLength: 3, maxLength: 500),
                    new OA\Property(property: 'notes', type: 'string', maxLength: 2000, nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Discrepancy review recorded'),
            new OA\Response(response: 401, description: 'Unauthenticated'),
            new OA\Response(response: 403, description: 'Forbidden (requires recovery.review-discrepancies + shop/branch access)'),
            new OA\Response(response: 404, description: 'Recovery discrepancy not found'),
            new OA\Response(response: 409, description: 'Invalid status transition'),
            new OA\Response(response: 422, description: 'Validation error'),
        ]
    )]
    public function reviewDiscrepancy(
        ReviewRecoveryDiscrepancyRequest $request,
        RecoveryDiscrepancy $recoveryDiscrepancy,
    ): JsonResponse {
        Gate::authorize('review', $recoveryDiscrepancy);

        /** @var OperatingContext $context */
        $context = app(OperatingContext::class);
        $validated = $request->validated();

        $updated = $this->discrepancyService->review(
            context: $context,
            discrepancy: $recoveryDiscrepancy,
            newStatus: RecoveryDiscrepancyStatus::from((string) $validated['new_status']),
            reason: (string) $validated['reason'],
            notes: $validated['notes'] ?? null,
            actor: $request->user(),
        );

        return ApiResponse::success(
            new RecoveryDiscrepancyResource($updated),
            'Recovery discrepancy review recorded.'
        );
    }

    private function applyStrictDiscrepancyBranchScope($query, OperatingContext $context, $user): void
    {
        if (! $context->hasBranches) {
            return;
        }

        if (! $user->hasAllBranchesAccess()) {
            $authorizedBranchIds = $this->authorizedBranchIds($user, $context->shopId);
            $query->whereNotNull('branch_id')->whereIn('branch_id', $authorizedBranchIds);

            return;
        }

        if ($context->isBranchScoped()) {
            $query->where('branch_id', $context->branchId);
        }
    }
}
