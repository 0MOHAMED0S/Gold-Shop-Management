<?php

namespace App\Http\Controllers\Api\V1\Sales;

use App\Http\Controllers\Concerns\ScopesInventoryQueries;
use App\Http\Controllers\Controller;
use App\Http\Resources\Sales\TreasuryMovementResource;
use App\Http\Resources\Sales\TreasuryResource;
use App\Models\Treasury;
use App\Models\TreasuryMovement;
use App\Support\Responses\ApiResponse;
use App\Support\Tenancy\OperatingContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use OpenApi\Attributes as OA;

class TreasuryController extends Controller
{
    use ScopesInventoryQueries;

    #[OA\Get(
        path: '/v1/treasuries',
        tags: ['Sales - Treasury'],
        summary: 'List operating treasuries for the authenticated shop and authorized branches',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(
                name: 'X-Branch-Id',
                in: 'header',
                required: false,
                schema: new OA\Schema(type: 'integer')
            ),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Treasury list'),
            new OA\Response(response: 401, description: 'Unauthenticated'),
            new OA\Response(response: 403, description: 'Forbidden'),
        ]
    )]
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', Treasury::class);

        /** @var OperatingContext $context */
        $context = app(OperatingContext::class);

        $query = Treasury::query()
            ->with('branch')
            ->forShop($context->shopId)
            ->orderBy('id');

        $this->applyDirectBranchScope($query, $context, $request->user());

        return ApiResponse::success(TreasuryResource::collection($query->get()));
    }

    #[OA\Get(
        path: '/v1/treasuries/movements',
        tags: ['Sales - Treasury'],
        summary: 'List immutable treasury movements scoped to authenticated shop and authorized branches',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(
                name: 'X-Branch-Id',
                in: 'header',
                required: false,
                schema: new OA\Schema(type: 'integer')
            ),
            new OA\Parameter(
                name: 'treasury_id',
                in: 'query',
                required: false,
                schema: new OA\Schema(type: 'integer')
            ),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Treasury movement ledger'),
            new OA\Response(response: 401, description: 'Unauthenticated'),
            new OA\Response(response: 403, description: 'Forbidden'),
        ]
    )]
    public function movements(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', Treasury::class);

        /** @var OperatingContext $context */
        $context = app(OperatingContext::class);

        $query = TreasuryMovement::query()
            ->with(['branch', 'treasury'])
            ->forShop($context->shopId)
            ->orderByDesc('id');

        $this->applyDirectBranchScope($query, $context, $request->user());

        if ($request->filled('treasury_id')) {
            $query->where('treasury_id', (int) $request->query('treasury_id'));
        }

        return ApiResponse::success(TreasuryMovementResource::collection($query->get()));
    }
}
