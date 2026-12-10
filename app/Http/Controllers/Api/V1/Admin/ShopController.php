<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreShopEmployeeRequest;
use App\Http\Requests\Admin\StoreShopRequest;
use App\Http\Requests\Admin\TransferShopOwnershipRequest;
use App\Http\Requests\Admin\UpdateShopRequest;
use App\Http\Resources\ShopResource;
use App\Http\Resources\UserResource;
use App\Models\Shop;
use App\Services\Branch\EmployeeAssignmentService;
use App\Services\Shop\ShopService;
use App\Support\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use OpenApi\Attributes as OA;

class ShopController extends Controller
{
    public function __construct(
        private readonly ShopService $shopService,
        private readonly EmployeeAssignmentService $employeeService,
    ) {}

    #[OA\Get(
        path: '/v1/admin/shops',
        tags: ['Platform Admin - Shops'],
        summary: 'List all shops (Super Admin only)',
        security: [['sanctum' => []]],
        responses: [
            new OA\Response(response: 200, description: 'Paginated shop list'),
            new OA\Response(response: 403, description: 'Forbidden'),
        ]
    )]
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', Shop::class);

        $shops = Shop::query()
            ->with(['settings', 'owner'])
            ->latest('id')
            ->paginate((int) $request->integer('per_page', 15));

        return ApiResponse::success(ShopResource::collection($shops));
    }

    #[OA\Post(
        path: '/v1/admin/shops',
        tags: ['Platform Admin - Shops'],
        summary: 'Create a new shop (branched or branchless)',
        security: [['sanctum' => []]],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['code', 'name', 'has_branches'],
                properties: [
                    new OA\Property(property: 'code', type: 'string', maxLength: 64),
                    new OA\Property(property: 'name', type: 'string', maxLength: 150),
                    new OA\Property(property: 'slug', type: 'string', maxLength: 120),
                    new OA\Property(property: 'has_branches', type: 'boolean'),
                    new OA\Property(property: 'status', type: 'string', enum: ['active', 'suspended', 'inactive']),
                    new OA\Property(property: 'currency_code', type: 'string', minLength: 3, maxLength: 3),
                    new OA\Property(property: 'timezone', type: 'string', maxLength: 64),
                    new OA\Property(
                        property: 'settings',
                        type: 'object',
                        properties: [
                            new OA\Property(property: 'default_karat', type: 'integer', minimum: 14, maximum: 24),
                            new OA\Property(property: 'allowed_wastage_mg', type: 'integer', minimum: 0),
                            new OA\Property(property: 'wastage_limit_mode', type: 'string', enum: ['fixed_mg', 'per_gram_mg']),
                            new OA\Property(property: 'require_owner_approval_above_wastage', type: 'boolean'),
                            new OA\Property(property: 'allow_sale_on_closed_day', type: 'boolean'),
                            new OA\Property(property: 'auto_open_next_period_on_close', type: 'boolean'),
                            new OA\Property(property: 'receipt_delivery_enabled', type: 'boolean'),
                            new OA\Property(property: 'extra_settings', type: 'object', nullable: true),
                        ]
                    ),
                    new OA\Property(
                        property: 'owner',
                        type: 'object',
                        properties: [
                            new OA\Property(property: 'name', type: 'string', maxLength: 255),
                            new OA\Property(property: 'email', type: 'string', format: 'email', maxLength: 255),
                            new OA\Property(property: 'phone', type: 'string', maxLength: 32, nullable: true),
                            new OA\Property(property: 'employee_code', type: 'string', maxLength: 64),
                            new OA\Property(property: 'password', type: 'string', minLength: 8),
                        ]
                    ),
                    new OA\Property(
                        property: 'initial_branch',
                        type: 'object',
                        description: 'Allowed only when has_branches is true.',
                        properties: [
                            new OA\Property(property: 'code', type: 'string', maxLength: 64),
                            new OA\Property(property: 'name', type: 'string', maxLength: 150),
                            new OA\Property(property: 'phone', type: 'string', maxLength: 32, nullable: true),
                            new OA\Property(property: 'address', type: 'string', maxLength: 255, nullable: true),
                            new OA\Property(property: 'is_main', type: 'boolean'),
                        ]
                    ),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 201, description: 'Shop created'),
            new OA\Response(response: 403, description: 'Forbidden'),
            new OA\Response(response: 422, description: 'Validation error'),
        ]
    )]
    public function store(StoreShopRequest $request): JsonResponse
    {
        Gate::authorize('create', Shop::class);

        $shop = $this->shopService->createShop($request->validated(), $request->user());

        return ApiResponse::created(new ShopResource($shop), 'Shop created successfully.');
    }

    #[OA\Get(
        path: '/v1/admin/shops/{shop}',
        tags: ['Platform Admin - Shops'],
        summary: 'Get shop details (Super Admin only)',
        security: [['sanctum' => []]],
        parameters: [new OA\Parameter(name: 'shop', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [
            new OA\Response(response: 200, description: 'Shop details'),
            new OA\Response(response: 403, description: 'Forbidden'),
            new OA\Response(response: 404, description: 'Not found'),
        ]
    )]
    public function show(Shop $shop): JsonResponse
    {
        Gate::authorize('view', $shop);

        return ApiResponse::success(new ShopResource($shop->load(['settings', 'owner', 'branches'])));
    }

    #[OA\Patch(
        path: '/v1/admin/shops/{shop}',
        tags: ['Platform Admin - Shops'],
        summary: 'Update shop configuration (Super Admin only)',
        security: [['sanctum' => []]],
        parameters: [new OA\Parameter(name: 'shop', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        requestBody: new OA\RequestBody(
            required: false,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'name', type: 'string', maxLength: 150),
                    new OA\Property(property: 'has_branches', type: 'boolean'),
                    new OA\Property(property: 'status', type: 'string', enum: ['active', 'suspended', 'inactive']),
                    new OA\Property(property: 'currency_code', type: 'string', minLength: 3, maxLength: 3),
                    new OA\Property(property: 'timezone', type: 'string', maxLength: 64),
                    new OA\Property(
                        property: 'settings',
                        type: 'object',
                        properties: [
                            new OA\Property(property: 'default_karat', type: 'integer', minimum: 14, maximum: 24),
                            new OA\Property(property: 'allowed_wastage_mg', type: 'integer', minimum: 0),
                            new OA\Property(property: 'wastage_limit_mode', type: 'string', enum: ['fixed_mg', 'per_gram_mg']),
                            new OA\Property(property: 'require_owner_approval_above_wastage', type: 'boolean'),
                            new OA\Property(property: 'allow_sale_on_closed_day', type: 'boolean'),
                            new OA\Property(property: 'auto_open_next_period_on_close', type: 'boolean'),
                            new OA\Property(property: 'receipt_delivery_enabled', type: 'boolean'),
                            new OA\Property(property: 'extra_settings', type: 'object', nullable: true),
                        ]
                    ),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Shop updated'),
            new OA\Response(response: 403, description: 'Forbidden'),
            new OA\Response(response: 404, description: 'Not found'),
            new OA\Response(response: 422, description: 'Business rule or validation failure'),
        ]
    )]
    public function update(UpdateShopRequest $request, Shop $shop): JsonResponse
    {
        Gate::authorize('update', $shop);

        $updated = $this->shopService->updateShop($shop, $request->validated(), $request->user());

        return ApiResponse::success(new ShopResource($updated), 'Shop updated successfully.');
    }

    #[OA\Post(
        path: '/v1/admin/shops/{shop}/transfer-ownership',
        tags: ['Platform Admin - Shops'],
        summary: 'Transfer shop ownership to an employee of that shop',
        security: [['sanctum' => []]],
        parameters: [new OA\Parameter(name: 'shop', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['owner_user_id'],
                properties: [
                    new OA\Property(property: 'owner_user_id', type: 'integer', minimum: 1),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Ownership transferred'),
            new OA\Response(response: 403, description: 'Cross-tenant or unauthorized'),
            new OA\Response(response: 404, description: 'Shop not found'),
            new OA\Response(response: 422, description: 'Inactive target user or validation error'),
        ]
    )]
    public function transferOwnership(TransferShopOwnershipRequest $request, Shop $shop): JsonResponse
    {
        Gate::authorize('transferOwnership', $shop);

        $updated = $this->shopService->transferOwnership(
            $shop,
            $request->integer('owner_user_id'),
            $request->user()
        );

        return ApiResponse::success(new ShopResource($updated), 'Shop ownership transferred successfully.');
    }

    #[OA\Post(
        path: '/v1/admin/shops/{shop}/employees',
        tags: ['Platform Admin - Shops'],
        summary: 'Assign/create an employee inside a target shop (Super Admin onboarding)',
        security: [['sanctum' => []]],
        parameters: [new OA\Parameter(name: 'shop', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['name', 'email', 'password', 'roles'],
                properties: [
                    new OA\Property(property: 'employee_code', type: 'string', maxLength: 64, nullable: true),
                    new OA\Property(property: 'name', type: 'string', maxLength: 255),
                    new OA\Property(property: 'email', type: 'string', format: 'email', maxLength: 255),
                    new OA\Property(property: 'phone', type: 'string', maxLength: 32, nullable: true),
                    new OA\Property(property: 'password', type: 'string', minLength: 8),
                    new OA\Property(property: 'is_active', type: 'boolean'),
                    new OA\Property(property: 'all_branches_access', type: 'boolean'),
                    new OA\Property(property: 'roles', type: 'array', minItems: 1, items: new OA\Items(type: 'string')),
                    new OA\Property(
                        property: 'branches',
                        type: 'array',
                        items: new OA\Items(
                            required: ['branch_id'],
                            properties: [
                                new OA\Property(property: 'branch_id', type: 'integer'),
                                new OA\Property(property: 'is_default', type: 'boolean'),
                                new OA\Property(property: 'is_active', type: 'boolean'),
                            ],
                            type: 'object'
                        )
                    ),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 201, description: 'Employee assigned to shop'),
            new OA\Response(response: 403, description: 'Forbidden'),
            new OA\Response(response: 404, description: 'Shop not found'),
            new OA\Response(response: 422, description: 'Validation error or invalid branch assignment'),
        ]
    )]
    public function storeEmployee(StoreShopEmployeeRequest $request, Shop $shop): JsonResponse
    {
        Gate::authorize('update', $shop);

        $employee = $this->employeeService->createEmployee($shop, $request->validated(), $request->user());

        return ApiResponse::created(new UserResource($employee), 'Employee assigned to shop successfully.');
    }
}
