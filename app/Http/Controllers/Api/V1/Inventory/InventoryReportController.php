<?php

namespace App\Http\Controllers\Api\V1\Inventory;

use App\Http\Controllers\Concerns\ScopesInventoryQueries;
use App\Http\Controllers\Controller;
use App\Http\Resources\Inventory\InventoryMovementResource;
use App\Models\GoldItem;
use App\Models\InventoryMovement;
use App\Services\Inventory\InventoryReconciliationService;
use App\Support\Responses\ApiResponse;
use App\Support\Tenancy\OperatingContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use OpenApi\Attributes as OA;

class InventoryReportController extends Controller
{
    use ScopesInventoryQueries;

    public function __construct(
        private readonly InventoryReconciliationService $reconciliationService,
    ) {}

    #[OA\Get(
        path: '/v1/inventory/reconciliation',
        tags: ['Inventory - Reporting'],
        summary: 'Generate full gold weight and movement reconciliation report for current shop or authorized branches',
        security: [['sanctum' => []]],
        responses: [
            new OA\Response(response: 200, description: 'Reconciliation report'),
            new OA\Response(response: 403, description: 'Forbidden'),
        ]
    )]
    public function reconciliation(Request $request): JsonResponse
    {
        Gate::authorize('viewReconciliation', GoldItem::class);

        /** @var OperatingContext $context */
        $context = app(OperatingContext::class);
        $report = $this->reconciliationService->generate($context, $request->user());

        return ApiResponse::success($report);
    }

    #[OA\Get(
        path: '/v1/inventory/movements',
        tags: ['Inventory - Reporting'],
        summary: 'List immutable inventory movement ledger entries within authorized scope',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(
                name: 'X-Branch-Id',
                in: 'header',
                required: false,
                description: 'Optional branch filter for shop-wide users; branch-restricted users are automatically constrained to authorized branches.',
                schema: new OA\Schema(type: 'integer')
            ),
            new OA\Parameter(name: 'movement_type', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'ownership_type', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Movement ledger list'),
            new OA\Response(response: 403, description: 'Forbidden'),
        ]
    )]
    public function movements(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', GoldItem::class);

        /** @var OperatingContext $context */
        $context = app(OperatingContext::class);

        $query = InventoryMovement::query()
            ->forShop($context->shopId)
            ->orderByDesc('id');

        $this->applyBranchPairScope($query, $context, $request->user(), 'from_branch_id', 'to_branch_id');

        if ($request->filled('movement_type')) {
            $query->where('movement_type', (string) $request->query('movement_type'));
        }

        if ($request->filled('ownership_type')) {
            $query->where('ownership_type', (string) $request->query('ownership_type'));
        }

        return ApiResponse::success(InventoryMovementResource::collection($query->limit(200)->get()));
    }
}
