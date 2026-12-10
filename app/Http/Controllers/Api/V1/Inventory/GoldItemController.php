<?php

namespace App\Http\Controllers\Api\V1\Inventory;

use App\Http\Controllers\Concerns\ScopesInventoryQueries;
use App\Http\Controllers\Controller;
use App\Http\Resources\Inventory\GoldItemResource;
use App\Models\GoldItem;
use App\Support\Responses\ApiResponse;
use App\Support\Tenancy\OperatingContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use OpenApi\Attributes as OA;

class GoldItemController extends Controller
{
    use ScopesInventoryQueries;

    #[OA\Get(
        path: '/v1/inventory/items',
        tags: ['Inventory - Items'],
        summary: 'List gold pieces (shop-owned and consignment) within authorized operating scope',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'X-Branch-Id', in: 'header', required: false, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'status', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'ownership_type', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Gold item list'),
            new OA\Response(response: 403, description: 'Forbidden'),
        ]
    )]
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', GoldItem::class);

        /** @var OperatingContext $context */
        $context = app(OperatingContext::class);
        $user = $request->user();

        $query = GoldItem::query()
            ->with(['branch', 'inTransitTransfer:id,shop_id,from_branch_id,to_branch_id'])
            ->forShop($context->shopId)
            ->orderByDesc('id');

        if ($context->hasBranches && ! $user->hasAllBranchesAccess()) {
            $authorizedBranchIds = $this->authorizedBranchIds($user, $context->shopId);

            $query->where(function ($builder) use ($authorizedBranchIds): void {
                $builder->whereIn('branch_id', $authorizedBranchIds)
                    ->orWhereHas('inTransitTransfer', function ($transferQuery) use ($authorizedBranchIds): void {
                        $transferQuery->whereIn('from_branch_id', $authorizedBranchIds)
                            ->orWhereIn('to_branch_id', $authorizedBranchIds);
                    });
            });
        } elseif ($context->hasBranches && $context->isBranchScoped()) {
            $branchId = $context->branchId;
            $query->where(function ($builder) use ($branchId): void {
                $builder->where('branch_id', $branchId)
                    ->orWhereHas('inTransitTransfer', function ($transferQuery) use ($branchId): void {
                        $transferQuery->where('from_branch_id', $branchId)
                            ->orWhere('to_branch_id', $branchId);
                    });
            });
        }

        if ($request->filled('status')) {
            $query->where('status', (string) $request->query('status'));
        }

        if ($request->filled('ownership_type')) {
            $query->where('ownership_type', (string) $request->query('ownership_type'));
        }

        return ApiResponse::success(GoldItemResource::collection($query->get()));
    }

    #[OA\Get(
        path: '/v1/inventory/items/{goldItem}',
        tags: ['Inventory - Items'],
        summary: 'Show details for a single gold piece',
        security: [['sanctum' => []]],
        parameters: [new OA\Parameter(name: 'goldItem', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [
            new OA\Response(response: 200, description: 'Gold item details'),
            new OA\Response(response: 403, description: 'Forbidden'),
            new OA\Response(response: 404, description: 'Not found'),
        ]
    )]
    public function show(GoldItem $goldItem): JsonResponse
    {
        $goldItem->load(['branch', 'inTransitTransfer', 'shop']);
        Gate::authorize('view', $goldItem);

        return ApiResponse::success(new GoldItemResource($goldItem));
    }
}
