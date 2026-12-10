<?php

namespace App\Http\Controllers\Api\V1\Shop;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\TransferShopOwnershipRequest;
use App\Http\Requests\Shop\UpdateCurrentShopRequest;
use App\Http\Resources\ShopResource;
use App\Models\Shop;
use App\Models\User;
use App\Services\Shop\ShopService;
use App\Support\Responses\ApiResponse;
use App\Support\Tenancy\OperatingContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use OpenApi\Attributes as OA;

class CurrentShopController extends Controller
{
    public function __construct(
        private readonly ShopService $shopService,
    ) {}

    #[OA\Get(
        path: '/v1/shops/current',
        tags: ['Tenant - Shop'],
        summary: 'Get authenticated employee\'s current shop details',
        security: [['sanctum' => []]],
        responses: [
            new OA\Response(response: 200, description: 'Current shop details'),
            new OA\Response(response: 403, description: 'Forbidden'),
        ]
    )]
    public function showCurrent(Request $request): JsonResponse
    {
        /** @var OperatingContext $context */
        $context = app(OperatingContext::class);
        Gate::authorize('view', $context->shop);

        return ApiResponse::success(
            new ShopResource($this->loadVisibleShopRelations($context->shop, $request->user()))
        );
    }

    #[OA\Patch(
        path: '/v1/shops/current',
        tags: ['Tenant - Shop'],
        summary: 'Update authenticated employee\'s current shop details and settings',
        security: [['sanctum' => []]],
        requestBody: new OA\RequestBody(
            required: false,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'name', type: 'string', maxLength: 150),
                    new OA\Property(property: 'has_branches', type: 'boolean'),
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
            new OA\Response(response: 422, description: 'Validation error'),
        ]
    )]
    public function updateCurrent(UpdateCurrentShopRequest $request): JsonResponse
    {
        /** @var OperatingContext $context */
        $context = app(OperatingContext::class);
        $validated = $request->validated();

        $this->authorizeShopMutation($context->shop, $validated);

        $updated = $this->shopService->updateShop($context->shop, $validated, $request->user());

        return ApiResponse::success(new ShopResource($updated), 'Shop updated successfully.');
    }

    #[OA\Post(
        path: '/v1/shops/current/transfer-ownership',
        tags: ['Tenant - Shop'],
        summary: 'Transfer ownership of current shop to another employee in the same shop',
        security: [['sanctum' => []]],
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
            new OA\Response(response: 403, description: 'Unauthorized or cross-tenant target user'),
            new OA\Response(response: 422, description: 'Inactive target user or validation error'),
        ]
    )]
    public function transferOwnership(TransferShopOwnershipRequest $request): JsonResponse
    {
        /** @var OperatingContext $context */
        $context = app(OperatingContext::class);
        Gate::authorize('transferOwnership', $context->shop);

        $updated = $this->shopService->transferOwnership(
            $context->shop,
            $request->integer('owner_user_id'),
            $request->user()
        );

        return ApiResponse::success(new ShopResource($updated), 'Shop ownership transferred successfully.');
    }

    #[OA\Get(
        path: '/v1/shops/{shop}',
        tags: ['Tenant - Shop'],
        summary: 'Get shop by ID (strictly restricted to authenticated user\'s shop)',
        security: [['sanctum' => []]],
        parameters: [new OA\Parameter(name: 'shop', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [
            new OA\Response(response: 200, description: 'Shop details'),
            new OA\Response(response: 403, description: 'Cross-tenant access denied'),
        ]
    )]
    public function showById(Request $request, Shop $shop): JsonResponse
    {
        Gate::authorize('view', $shop);

        return ApiResponse::success(
            new ShopResource($this->loadVisibleShopRelations($shop, $request->user()))
        );
    }

    #[OA\Patch(
        path: '/v1/shops/{shop}',
        tags: ['Tenant - Shop'],
        summary: 'Update shop by ID (strictly restricted to authenticated user\'s shop)',
        security: [['sanctum' => []]],
        parameters: [new OA\Parameter(name: 'shop', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        requestBody: new OA\RequestBody(
            required: false,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'name', type: 'string', maxLength: 150),
                    new OA\Property(property: 'has_branches', type: 'boolean'),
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
            new OA\Response(response: 403, description: 'Cross-tenant access denied'),
            new OA\Response(response: 404, description: 'Shop not found'),
            new OA\Response(response: 422, description: 'Validation error'),
        ]
    )]
    public function updateById(UpdateCurrentShopRequest $request, Shop $shop): JsonResponse
    {
        $validated = $request->validated();

        $this->authorizeShopMutation($shop, $validated);

        $updated = $this->shopService->updateShop($shop, $validated, $request->user());

        return ApiResponse::success(new ShopResource($updated), 'Shop updated successfully.');
    }

    #[OA\Get(
        path: '/v1/shops/operating-context',
        tags: ['Tenant - Shop'],
        summary: 'Inspect resolved OperatingContext (shop + optional branch)',
        security: [['sanctum' => []]],
        parameters: [new OA\Parameter(name: 'X-Branch-Id', in: 'header', required: false, schema: new OA\Schema(type: 'integer'))],
        responses: [
            new OA\Response(response: 200, description: 'Operating context details'),
            new OA\Response(response: 403, description: 'Unauthorized branch or missing tenant context'),
        ]
    )]
    public function operatingContext(): JsonResponse
    {
        return ApiResponse::success(app(OperatingContext::class)->toArray());
    }

    #[OA\Get(
        path: '/v1/shops/branch-context',
        tags: ['Tenant - Shop'],
        summary: 'Inspect branch-required OperatingContext (enforces branch selection for Type A shops; allows branchless Type B)',
        security: [['sanctum' => []]],
        parameters: [new OA\Parameter(name: 'X-Branch-Id', in: 'header', required: false, schema: new OA\Schema(type: 'integer'))],
        responses: [
            new OA\Response(response: 200, description: 'Resolved operating branch context'),
            new OA\Response(response: 403, description: 'Unauthorized branch or missing tenant context'),
            new OA\Response(response: 422, description: 'Branch selection required or not supported'),
        ]
    )]
    public function branchContext(): JsonResponse
    {
        return $this->operatingContext();
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function authorizeShopMutation(Shop $shop, array $validated): void
    {
        $shopFields = array_diff_key($validated, ['settings' => true]);

        if ($shopFields !== [] || $validated === []) {
            Gate::authorize('update', $shop);
        }

        if (array_key_exists('settings', $validated)) {
            Gate::authorize('updateSettings', $shop);
        }
    }

    private function loadVisibleShopRelations(Shop $shop, User $user): Shop
    {
        return $shop->load([
            'settings',
            'owner',
            'branches' => static function ($query) use ($shop, $user): void {
                if (! $user->hasAllBranchesAccess()) {
                    $query->whereHas('users', static function ($userQuery) use ($shop, $user): void {
                        $userQuery->where('users.id', $user->id)
                            ->where('branch_user.shop_id', $shop->id)
                            ->where('branch_user.is_active', true);
                    });
                }
            },
        ]);
    }
}
