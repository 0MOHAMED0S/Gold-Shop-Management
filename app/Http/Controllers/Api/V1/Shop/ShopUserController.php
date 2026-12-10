<?php

namespace App\Http\Controllers\Api\V1\Shop;

use App\Http\Controllers\Controller;
use App\Http\Requests\User\AssignEmployeeBranchesRequest;
use App\Http\Requests\User\AssignEmployeeRolesRequest;
use App\Http\Requests\User\StoreEmployeeRequest;
use App\Http\Requests\User\UpdateEmployeeRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Services\Branch\EmployeeAssignmentService;
use App\Support\Responses\ApiResponse;
use App\Support\Tenancy\OperatingContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use OpenApi\Attributes as OA;

class ShopUserController extends Controller
{
    public function __construct(
        private readonly EmployeeAssignmentService $employeeService,
    ) {}

    #[OA\Get(
        path: '/v1/shops/users',
        tags: ['Tenant - Employees'],
        summary: 'List employees belonging to current shop',
        security: [['sanctum' => []]],
        responses: [
            new OA\Response(response: 200, description: 'Paginated employees'),
            new OA\Response(response: 403, description: 'Forbidden'),
        ]
    )]
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', User::class);

        /** @var OperatingContext $context */
        $context = app(OperatingContext::class);

        $users = User::query()
            ->forShop($context->shopId)
            ->with(['roles', 'branches'])
            ->orderBy('id')
            ->paginate((int) $request->integer('per_page', 15));

        return ApiResponse::success(UserResource::collection($users));
    }

    #[OA\Post(
        path: '/v1/shops/users',
        tags: ['Tenant - Employees'],
        summary: 'Create employee inside current shop with roles and optional branch assignments',
        security: [['sanctum' => []]],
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
            new OA\Response(response: 201, description: 'Employee created'),
            new OA\Response(response: 403, description: 'Forbidden'),
            new OA\Response(response: 422, description: 'Validation error'),
        ]
    )]
    public function store(StoreEmployeeRequest $request): JsonResponse
    {
        Gate::authorize('create', User::class);

        /** @var OperatingContext $context */
        $context = app(OperatingContext::class);
        $employee = $this->employeeService->createEmployee($context->shop, $request->validated(), $request->user());

        return ApiResponse::created(new UserResource($employee), 'Employee created successfully.');
    }

    #[OA\Get(
        path: '/v1/shops/users/{user}',
        tags: ['Tenant - Employees'],
        summary: 'Show employee inside current shop',
        security: [['sanctum' => []]],
        parameters: [new OA\Parameter(name: 'user', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [
            new OA\Response(response: 200, description: 'Employee details'),
            new OA\Response(response: 403, description: 'Cross-tenant access denied'),
        ]
    )]
    public function show(User $user): JsonResponse
    {
        Gate::authorize('view', $user);

        return ApiResponse::success(new UserResource($user->load(['roles', 'permissions', 'branches'])));
    }

    #[OA\Patch(
        path: '/v1/shops/users/{user}',
        tags: ['Tenant - Employees'],
        summary: 'Update employee inside current shop',
        security: [['sanctum' => []]],
        parameters: [new OA\Parameter(name: 'user', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        requestBody: new OA\RequestBody(
            required: false,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'employee_code', type: 'string', maxLength: 64, nullable: true),
                    new OA\Property(property: 'name', type: 'string', maxLength: 255),
                    new OA\Property(property: 'phone', type: 'string', maxLength: 32, nullable: true),
                    new OA\Property(property: 'password', type: 'string', minLength: 8),
                    new OA\Property(property: 'is_active', type: 'boolean'),
                    new OA\Property(property: 'all_branches_access', type: 'boolean'),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Employee updated'),
            new OA\Response(response: 403, description: 'Forbidden'),
            new OA\Response(response: 404, description: 'Employee not found'),
            new OA\Response(response: 422, description: 'Validation error'),
        ]
    )]
    public function update(UpdateEmployeeRequest $request, User $user): JsonResponse
    {
        Gate::authorize('update', $user);

        $updated = $this->employeeService->updateEmployee($user, $request->validated(), $request->user());

        return ApiResponse::success(new UserResource($updated), 'Employee updated successfully.');
    }

    #[OA\Put(
        path: '/v1/shops/users/{user}/branches',
        tags: ['Tenant - Employees'],
        summary: 'Assign authorized branches to an employee within the same shop',
        security: [['sanctum' => []]],
        parameters: [new OA\Parameter(name: 'user', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['branches'],
                properties: [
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
            new OA\Response(response: 200, description: 'Branch assignments updated'),
            new OA\Response(response: 403, description: 'Forbidden'),
            new OA\Response(response: 404, description: 'Employee not found'),
            new OA\Response(response: 422, description: 'Invalid branch assignment or branchless shop'),
        ]
    )]
    public function assignBranches(AssignEmployeeBranchesRequest $request, User $user): JsonResponse
    {
        Gate::authorize('assignBranches', $user);

        $updated = $this->employeeService->assignBranches(
            $user,
            $request->validated('branches'),
            $request->user()
        );

        return ApiResponse::success(new UserResource($updated), 'Employee branch assignments updated.');
    }

    #[OA\Put(
        path: '/v1/shops/users/{user}/roles',
        tags: ['Tenant - Employees'],
        summary: 'Assign tenant roles to an employee within the same shop',
        security: [['sanctum' => []]],
        parameters: [new OA\Parameter(name: 'user', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['roles'],
                properties: [
                    new OA\Property(property: 'roles', type: 'array', minItems: 1, items: new OA\Items(type: 'string')),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Roles updated'),
            new OA\Response(response: 403, description: 'Forbidden'),
            new OA\Response(response: 404, description: 'Employee not found'),
            new OA\Response(response: 422, description: 'Invalid role'),
        ]
    )]
    public function assignRoles(AssignEmployeeRolesRequest $request, User $user): JsonResponse
    {
        Gate::authorize('assignRoles', $user);

        $updated = $this->employeeService->assignRoles(
            $user,
            $request->validated('roles'),
            $request->user()
        );

        return ApiResponse::success(new UserResource($updated), 'Employee roles updated.');
    }
}
