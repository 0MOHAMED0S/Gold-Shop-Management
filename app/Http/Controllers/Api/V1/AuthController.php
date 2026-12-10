<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\ForgotPasswordRequest;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Requests\Auth\ResetPasswordRequest;
use App\Http\Resources\UserResource;
use App\Services\Auth\AuthService;
use App\Services\Tenancy\OperatingContextResolver;
use App\Support\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use OpenApi\Attributes as OA;

class AuthController extends Controller
{
    public function __construct(
        private readonly AuthService $authService,
        private readonly OperatingContextResolver $contextResolver,
    ) {}

    #[OA\Post(
        path: '/auth/login',
        tags: ['Authentication'],
        summary: 'Authenticate user and issue Sanctum Bearer token',
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['email', 'password'],
                properties: [
                    new OA\Property(property: 'email', type: 'string', format: 'email', example: 'owner.a@goldshop.local'),
                    new OA\Property(property: 'password', type: 'string', example: 'Password123!'),
                    new OA\Property(property: 'device_name', type: 'string', example: 'pos-terminal-1'),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Authenticated successfully'),
            new OA\Response(response: 401, description: 'Invalid credentials'),
            new OA\Response(response: 403, description: 'Inactive user or shop'),
            new OA\Response(response: 429, description: 'Too many login attempts'),
        ]
    )]
    public function login(LoginRequest $request): JsonResponse
    {
        $result = $this->authService->login(
            email: strtolower(trim($request->string('email')->toString())),
            password: $request->string('password')->toString(),
            deviceName: $request->string('device_name', 'api-token')->toString(),
        );

        return ApiResponse::success([
            'token' => $result['token'],
            'token_type' => 'Bearer',
            'user' => new UserResource($result['user']),
            'operating_context' => $result['operating_context'],
        ], 'Authenticated successfully.');
    }

    #[OA\Post(
        path: '/auth/logout',
        tags: ['Authentication'],
        summary: 'Revoke current Sanctum token',
        security: [['sanctum' => []]],
        responses: [
            new OA\Response(response: 200, description: 'Logged out successfully'),
            new OA\Response(response: 401, description: 'Unauthenticated'),
        ]
    )]
    public function logout(Request $request): JsonResponse
    {
        $this->authService->logout($request->user());

        return ApiResponse::success(null, 'Logged out successfully.');
    }

    #[OA\Get(
        path: '/auth/me',
        tags: ['Authentication'],
        summary: 'Get authenticated user profile, roles, permissions, and resolved operating context',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'X-Branch-Id', in: 'header', required: false, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Profile retrieved'),
            new OA\Response(response: 401, description: 'Unauthenticated'),
        ]
    )]
    public function me(Request $request): JsonResponse
    {
        $user = $request->user()->load([
            'shop.settings',
            'roles',
            'permissions',
            'branches' => static function ($query): void {
                $query->wherePivot('is_active', true)->where('branches.is_active', true);
            },
        ]);
        $operatingContext = $user->isTenantUser()
            ? $this->contextResolver->resolveForRequest($user, $request)->toArray()
            : null;

        return ApiResponse::success([
            'user' => new UserResource($user),
            'operating_context' => $operatingContext,
        ]);
    }

    #[OA\Post(
        path: '/auth/forgot-password',
        tags: ['Authentication'],
        summary: 'Request password reset link',
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['email'],
                properties: [
                    new OA\Property(property: 'email', type: 'string', format: 'email'),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Reset link processed'),
            new OA\Response(response: 429, description: 'Rate limit exceeded'),
        ]
    )]
    public function forgotPassword(ForgotPasswordRequest $request): JsonResponse
    {
        $this->authService->sendPasswordResetLink(strtolower(trim($request->string('email')->toString())));

        return ApiResponse::success(
            null,
            'If an account exists for that email, a password reset link has been sent.'
        );
    }

    #[OA\Post(
        path: '/auth/reset-password',
        tags: ['Authentication'],
        summary: 'Reset password using reset token',
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['token', 'email', 'password', 'password_confirmation'],
                properties: [
                    new OA\Property(property: 'token', type: 'string'),
                    new OA\Property(property: 'email', type: 'string', format: 'email'),
                    new OA\Property(property: 'password', type: 'string'),
                    new OA\Property(property: 'password_confirmation', type: 'string'),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Password reset successful'),
            new OA\Response(response: 422, description: 'Invalid token or validation error'),
        ]
    )]
    public function resetPassword(ResetPasswordRequest $request): JsonResponse
    {
        $status = $this->authService->resetPassword($request->validated());

        if ($status !== Password::PASSWORD_RESET) {
            return ApiResponse::error(
                message: __($status),
                errorCode: 'PASSWORD_RESET_FAILED',
                status: 422,
            );
        }

        return ApiResponse::success(null, __($status));
    }
}
