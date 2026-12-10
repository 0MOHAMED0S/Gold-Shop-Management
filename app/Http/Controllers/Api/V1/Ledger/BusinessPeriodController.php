<?php

namespace App\Http\Controllers\Api\V1\Ledger;

use App\Http\Controllers\Concerns\HandlesIdempotentRequests;
use App\Http\Controllers\Controller;
use App\Http\Requests\Ledger\CloseBusinessPeriodRequest;
use App\Http\Requests\Ledger\OpenBusinessPeriodRequest;
use App\Http\Resources\Ledger\BusinessPeriodResource;
use App\Http\Resources\Ledger\DailyClosingResource;
use App\Models\BusinessPeriod;
use App\Services\Idempotency\IdempotencyService;
use App\Services\Ledger\BusinessPeriodService;
use App\Support\Responses\ApiResponse;
use App\Support\Tenancy\OperatingContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use OpenApi\Attributes as OA;

class BusinessPeriodController extends Controller
{
    use HandlesIdempotentRequests;

    public function __construct(
        private readonly BusinessPeriodService $businessPeriodService,
        private readonly IdempotencyService $idempotencyService,
    ) {}

    #[OA\Get(
        path: '/v1/periods',
        tags: ['Business Periods'],
        summary: 'List business periods and daily closing snapshots for the authenticated shop',
        security: [['sanctum' => []]],
        responses: [
            new OA\Response(response: 200, description: 'Business periods list'),
            new OA\Response(response: 403, description: 'Forbidden'),
        ]
    )]
    public function index(): JsonResponse
    {
        Gate::authorize('viewAny', BusinessPeriod::class);

        /** @var OperatingContext $context */
        $context = app(OperatingContext::class);

        $periods = BusinessPeriod::query()
            ->with('dailyClosing')
            ->forShop($context->shopId)
            ->orderByDesc('period_number')
            ->get();

        return ApiResponse::success(BusinessPeriodResource::collection($periods));
    }

    #[OA\Post(
        path: '/v1/periods',
        tags: ['Business Periods'],
        summary: 'Open a new business period (requires no currently open period, idempotent)',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'Idempotency-Key', in: 'header', required: true, schema: new OA\Schema(type: 'string', maxLength: 128)),
        ],
        requestBody: new OA\RequestBody(
            required: false,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'business_date', type: 'string', format: 'date', nullable: true, example: '2026-12-07'),
                    new OA\Property(property: 'notes', type: 'string', maxLength: 500, nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 201, description: 'Business period opened or replayed'),
            new OA\Response(response: 403, description: 'Forbidden'),
            new OA\Response(response: 409, description: 'An open business period already exists or idempotency conflict'),
            new OA\Response(response: 422, description: 'Invalid business date or validation error'),
        ]
    )]
    public function store(OpenBusinessPeriodRequest $request): JsonResponse
    {
        Gate::authorize('create', BusinessPeriod::class);

        /** @var OperatingContext $context */
        $context = app(OperatingContext::class);
        $validated = $request->validated();

        return $this->runIdempotent(
            idempotencyService: $this->idempotencyService,
            request: $request,
            shopId: $context->shopId,
            operationType: 'ledger.period.open',
            canonicalPayload: [
                'business_date' => $validated['business_date'] ?? null,
                'notes' => $validated['notes'] ?? null,
            ],
            operation: function () use ($context, $validated, $request): array {
                $period = $this->businessPeriodService->openPeriod($context, $validated, $request->user());

                return [
                    'status' => 201,
                    'resource' => $period,
                    'body' => $this->idempotentBody(
                        (new BusinessPeriodResource($period))->resolve($request),
                        'Business period opened successfully.'
                    ),
                ];
            }
        );
    }

    #[OA\Get(
        path: '/v1/periods/{businessPeriod}',
        tags: ['Business Periods'],
        summary: 'Show business period details and immutable daily closing snapshot if closed',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'businessPeriod', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Business period details'),
            new OA\Response(response: 403, description: 'Forbidden'),
            new OA\Response(response: 404, description: 'Not found'),
        ]
    )]
    public function show(BusinessPeriod $businessPeriod): JsonResponse
    {
        Gate::authorize('view', $businessPeriod);

        $businessPeriod->load('dailyClosing');

        return ApiResponse::success(new BusinessPeriodResource($businessPeriod));
    }

    #[OA\Post(
        path: '/v1/periods/close',
        tags: ['Business Periods'],
        summary: 'Close the currently open business period and generate an immutable daily closing snapshot (idempotent)',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'Idempotency-Key', in: 'header', required: true, schema: new OA\Schema(type: 'string', maxLength: 128)),
        ],
        requestBody: new OA\RequestBody(
            required: false,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'notes', type: 'string', maxLength: 500, nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Active business period closed or replayed'),
            new OA\Response(response: 403, description: 'Forbidden'),
            new OA\Response(response: 409, description: 'No open period, already closed, or idempotency conflict'),
        ]
    )]
    public function closeCurrent(CloseBusinessPeriodRequest $request): JsonResponse
    {
        Gate::authorize('create', BusinessPeriod::class);

        /** @var OperatingContext $context */
        $context = app(OperatingContext::class);
        $validated = $request->validated();

        return $this->runIdempotentClose(
            request: $request,
            context: $context,
            operationType: 'ledger.period.close_current',
            canonicalPayload: [
                'notes' => $validated['notes'] ?? null,
            ],
            operation: function () use ($context, $validated, $request): array {
                $result = $this->businessPeriodService->closePeriod($context, null, $validated, $request->user());

                return [
                    'status' => 200,
                    'resource' => $result['closed_period'],
                    'body' => $this->idempotentBody([
                        'closed_period' => (new BusinessPeriodResource($result['closed_period']))->resolve($request),
                        'daily_closing' => (new DailyClosingResource($result['daily_closing']))->resolve($request),
                        'next_period' => $result['next_period'] !== null
                            ? (new BusinessPeriodResource($result['next_period']))->resolve($request)
                            : null,
                    ], 'Business period closed successfully.'),
                ];
            }
        );
    }

    #[OA\Post(
        path: '/v1/periods/{businessPeriod}/close',
        tags: ['Business Periods'],
        summary: 'Close a specific open business period by ID and generate its immutable daily closing snapshot (idempotent)',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'businessPeriod', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'Idempotency-Key', in: 'header', required: true, schema: new OA\Schema(type: 'string', maxLength: 128)),
        ],
        requestBody: new OA\RequestBody(
            required: false,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'notes', type: 'string', maxLength: 500, nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Business period closed or replayed'),
            new OA\Response(response: 403, description: 'Forbidden'),
            new OA\Response(response: 409, description: 'Period already closed or idempotency conflict'),
        ]
    )]
    public function close(CloseBusinessPeriodRequest $request, BusinessPeriod $businessPeriod): JsonResponse
    {
        Gate::authorize('close', $businessPeriod);

        /** @var OperatingContext $context */
        $context = app(OperatingContext::class);
        $validated = $request->validated();

        return $this->runIdempotentClose(
            request: $request,
            context: $context,
            operationType: 'ledger.period.close',
            canonicalPayload: [
                'business_period_id' => (int) $businessPeriod->id,
                'notes' => $validated['notes'] ?? null,
            ],
            operation: function () use ($context, $businessPeriod, $validated, $request): array {
                $result = $this->businessPeriodService->closePeriod($context, $businessPeriod, $validated, $request->user());

                return [
                    'status' => 200,
                    'resource' => $result['closed_period'],
                    'body' => $this->idempotentBody([
                        'closed_period' => (new BusinessPeriodResource($result['closed_period']))->resolve($request),
                        'daily_closing' => (new DailyClosingResource($result['daily_closing']))->resolve($request),
                        'next_period' => $result['next_period'] !== null
                            ? (new BusinessPeriodResource($result['next_period']))->resolve($request)
                            : null,
                    ], 'Business period closed successfully.'),
                ];
            }
        );
    }

    #[OA\Get(
        path: '/v1/periods/{businessPeriod}/statement',
        tags: ['Business Periods'],
        summary: 'Retrieve the immutable closed-day statement snapshot (verified against journal lines) or live open period statement',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'businessPeriod', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'merchant_id', in: 'query', required: false, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Business period closing statement'),
            new OA\Response(response: 403, description: 'Forbidden'),
            new OA\Response(response: 404, description: 'Not found'),
        ]
    )]
    public function statement(Request $request, BusinessPeriod $businessPeriod): JsonResponse
    {
        Gate::authorize('view', $businessPeriod);

        /** @var OperatingContext $context */
        $context = app(OperatingContext::class);
        $merchantId = $request->filled('merchant_id') ? (int) $request->query('merchant_id') : null;

        return ApiResponse::success(
            $this->businessPeriodService->getPeriodStatement($context, $businessPeriod, $merchantId, $request->user())
        );
    }

    /**
     * Execute period closing idempotently while enforcing viewer-scoped redaction on BOTH live and replayed responses (F-P3-13).
     *
     * @param  array<string, mixed>  $canonicalPayload
     */
    private function runIdempotentClose(
        Request $request,
        OperatingContext $context,
        string $operationType,
        array $canonicalPayload,
        callable $operation,
    ): JsonResponse {
        $idempotencyKey = $this->extractIdempotencyKey($request);

        $result = $this->idempotencyService->execute(
            shopId: $context->shopId,
            operationType: $operationType,
            idempotencyKey: $idempotencyKey,
            canonicalPayload: $canonicalPayload,
            operation: $operation,
        );

        $body = $this->businessPeriodService->redactCloseResponseBodyForViewer(
            context: $context,
            body: $result['body'],
            viewer: $request->user(),
        );

        return response()
            ->json($body, $result['status'])
            ->header('X-Idempotency-Replayed', $result['replayed'] ? 'true' : 'false');
    }
}
