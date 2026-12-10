<?php

namespace App\Http\Controllers\Api\V1\Shop;

use App\Http\Controllers\Controller;
use App\Http\Requests\Branch\StoreBranchRequest;
use App\Http\Requests\Branch\UpdateBranchRequest;
use App\Http\Resources\BranchResource;
use App\Models\Branch;
use App\Services\Branch\BranchService;
use App\Support\Responses\ApiResponse;
use App\Support\Tenancy\OperatingContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use OpenApi\Attributes as OA;

class BranchController extends Controller
{
    public function __construct(
        private readonly BranchService $branchService,
    ) {}

    #[OA\Get(
        path: '/v1/shops/branches',
        tags: ['Tenant - Branches'],
        summary: 'List authorized branches for current shop',
        security: [['sanctum' => []]],
        responses: [
            new OA\Response(response: 200, description: 'Branch list'),
            new OA\Response(response: 403, description: 'Forbidden'),
        ]
    )]
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', Branch::class);

        /** @var OperatingContext $context */
        $context = app(OperatingContext::class);
        $user = $request->user();

        $query = Branch::query()->forShop($context->shopId)->orderBy('id');

        if (! $user->hasAllBranchesAccess()) {
            $query->whereHas('users', function ($builder) use ($user, $context): void {
                $builder->where('users.id', $user->id)
                    ->where('branch_user.shop_id', $context->shopId)
                    ->where('branch_user.is_active', true);
            });
        }

        return ApiResponse::success(BranchResource::collection($query->get()));
    }

    #[OA\Post(
        path: '/v1/shops/branches',
        tags: ['Tenant - Branches'],
        summary: 'Create a new branch inside current shop (only if has_branches = true)',
        security: [['sanctum' => []]],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['code', 'name'],
                properties: [
                    new OA\Property(property: 'code', type: 'string', maxLength: 64),
                    new OA\Property(property: 'name', type: 'string', maxLength: 150),
                    new OA\Property(property: 'phone', type: 'string', maxLength: 32, nullable: true),
                    new OA\Property(property: 'address', type: 'string', maxLength: 255, nullable: true),
                    new OA\Property(property: 'is_main', type: 'boolean'),
                    new OA\Property(property: 'is_active', type: 'boolean'),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 201, description: 'Branch created'),
            new OA\Response(response: 403, description: 'Forbidden'),
            new OA\Response(response: 422, description: 'Shop does not support branches or validation failed'),
        ]
    )]
    public function store(StoreBranchRequest $request): JsonResponse
    {
        Gate::authorize('create', Branch::class);

        /** @var OperatingContext $context */
        $context = app(OperatingContext::class);
        $branch = $this->branchService->createBranch($context->shop, $request->validated(), $request->user());

        return ApiResponse::created(new BranchResource($branch), 'Branch created successfully.');
    }

    #[OA\Get(
        path: '/v1/shops/branches/{branch}',
        tags: ['Tenant - Branches'],
        summary: 'Get branch details within current shop',
        security: [['sanctum' => []]],
        parameters: [new OA\Parameter(name: 'branch', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [
            new OA\Response(response: 200, description: 'Branch details'),
            new OA\Response(response: 403, description: 'Cross-tenant or unauthorized branch'),
        ]
    )]
    public function show(Branch $branch): JsonResponse
    {
        Gate::authorize('view', $branch);

        return ApiResponse::success(new BranchResource($branch));
    }

    #[OA\Patch(
        path: '/v1/shops/branches/{branch}',
        tags: ['Tenant - Branches'],
        summary: 'Update branch within current shop',
        security: [['sanctum' => []]],
        parameters: [new OA\Parameter(name: 'branch', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        requestBody: new OA\RequestBody(
            required: false,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'code', type: 'string', maxLength: 64),
                    new OA\Property(property: 'name', type: 'string', maxLength: 150),
                    new OA\Property(property: 'phone', type: 'string', maxLength: 32, nullable: true),
                    new OA\Property(property: 'address', type: 'string', maxLength: 255, nullable: true),
                    new OA\Property(property: 'is_main', type: 'boolean'),
                    new OA\Property(property: 'is_active', type: 'boolean'),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Branch updated'),
            new OA\Response(response: 403, description: 'Forbidden'),
            new OA\Response(response: 404, description: 'Branch not found'),
            new OA\Response(response: 422, description: 'Validation failed'),
        ]
    )]
    public function update(UpdateBranchRequest $request, Branch $branch): JsonResponse
    {
        Gate::authorize('update', $branch);

        $updated = $this->branchService->updateBranch($branch, $request->validated(), $request->user());

        return ApiResponse::success(new BranchResource($updated), 'Branch updated successfully.');
    }
}
