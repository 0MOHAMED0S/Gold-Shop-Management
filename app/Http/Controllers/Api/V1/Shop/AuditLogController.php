<?php

namespace App\Http\Controllers\Api\V1\Shop;

use App\Http\Controllers\Controller;
use App\Http\Resources\AuditLogResource;
use App\Models\AuditLog;
use App\Support\Responses\ApiResponse;
use App\Support\Tenancy\OperatingContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use OpenApi\Attributes as OA;

class AuditLogController extends Controller
{
    #[OA\Get(
        path: '/v1/shops/audit-logs',
        tags: ['Tenant - Audit'],
        summary: 'List immutable audit logs for current shop (filtered by authorized branches when restricted)',
        security: [['sanctum' => []]],
        responses: [
            new OA\Response(response: 200, description: 'Paginated audit logs'),
            new OA\Response(response: 403, description: 'Forbidden'),
        ]
    )]
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', AuditLog::class);

        /** @var OperatingContext $context */
        $context = app(OperatingContext::class);
        $user = $request->user();

        $query = AuditLog::query()
            ->forShop($context->shopId)
            ->latest('id');

        if ($context->hasBranches && ! $user->hasAllBranchesAccess()) {
            $assignedBranchIds = $user->activeBranches()
                ->wherePivot('shop_id', $context->shopId)
                ->pluck('branches.id')
                ->all();

            $query->whereIn('branch_id', $assignedBranchIds);
        }

        $logs = $query->paginate((int) $request->integer('per_page', 20));

        return ApiResponse::success(AuditLogResource::collection($logs));
    }
}
