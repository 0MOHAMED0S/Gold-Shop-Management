<?php

namespace App\Http\Controllers\Api\V1\Inventory;

use App\Http\Controllers\Concerns\HandlesIdempotentRequests;
use App\Http\Controllers\Concerns\ScopesInventoryQueries;
use App\Http\Controllers\Controller;
use App\Http\Requests\Inventory\StoreScrapLotRequest;
use App\Http\Resources\Inventory\ScrapGoldLotResource;
use App\Models\ScrapGoldLot;
use App\Services\Idempotency\IdempotencyService;
use App\Services\Inventory\ScrapGoldService;
use App\Support\Responses\ApiResponse;
use App\Support\Tenancy\OperatingContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use OpenApi\Attributes as OA;

class ScrapGoldLotController extends Controller
{
    use HandlesIdempotentRequests;
    use ScopesInventoryQueries;

    public function __construct(
        private readonly ScrapGoldService $scrapGoldService,
        private readonly IdempotencyService $idempotencyService,
    ) {}

    #[OA\Get(
        path: '/v1/inventory/scrap-lots',
        tags: ['Inventory - Scrap'],
        summary: 'List scrap gold lots within authorized operating locations',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'X-Branch-Id', in: 'header', required: false, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'status', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Scrap lot list'),
            new OA\Response(response: 403, description: 'Forbidden'),
        ]
    )]
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', ScrapGoldLot::class);

        /** @var OperatingContext $context */
        $context = app(OperatingContext::class);

        $query = ScrapGoldLot::query()
            ->with('branch')
            ->forShop($context->shopId)
            ->orderByDesc('id');

        $this->applyDirectBranchScope($query, $context, $request->user());

        if ($request->filled('status')) {
            $query->where('status', (string) $request->query('status'));
        }

        return ApiResponse::success(ScrapGoldLotResource::collection($query->get()));
    }

    #[OA\Post(
        path: '/v1/inventory/scrap-lots',
        tags: ['Inventory - Scrap'],
        summary: 'Receive scrap gold into current branch or branchless shop (idempotent)',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'Idempotency-Key', in: 'header', required: true, schema: new OA\Schema(type: 'string', maxLength: 128)),
            new OA\Parameter(
                name: 'X-Branch-Id',
                in: 'header',
                required: false,
                description: 'Required for branched-shop users without a default or sole active branch; omit for branchless shops.',
                schema: new OA\Schema(type: 'integer')
            ),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['lot_code', 'karat', 'weight_mg'],
                properties: [
                    new OA\Property(property: 'lot_code', type: 'string', maxLength: 64, example: 'SCRAP-20G'),
                    new OA\Property(property: 'karat', type: 'integer', minimum: 1, maximum: 24, example: 21),
                    new OA\Property(property: 'weight_mg', type: 'integer', minimum: 1, maximum: 100000000000, example: 20000),
                    new OA\Property(property: 'notes', type: 'string', maxLength: 500, nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 201, description: 'Scrap gold lot created or idempotently replayed'),
            new OA\Response(response: 403, description: 'Forbidden or inactive/unauthorized branch'),
            new OA\Response(response: 409, description: 'Idempotency conflict or duplicate lot code'),
            new OA\Response(response: 422, description: 'Validation error, missing branch context, or missing Idempotency-Key'),
        ]
    )]
    public function store(StoreScrapLotRequest $request): JsonResponse
    {
        Gate::authorize('create', ScrapGoldLot::class);

        /** @var OperatingContext $context */
        $context = app(OperatingContext::class);
        $validated = $request->validated();

        return $this->runIdempotent(
            idempotencyService: $this->idempotencyService,
            request: $request,
            shopId: $context->shopId,
            operationType: 'inventory.scrap.receive',
            canonicalPayload: [
                'branch_id' => $context->branchId,
                'payload' => $validated,
            ],
            operation: function () use ($context, $validated, $request): array {
                $lot = $this->scrapGoldService->receiveScrap($context, $validated, $request->user());

                return [
                    'status' => 201,
                    'resource' => $lot,
                    'body' => $this->idempotentBody(
                        (new ScrapGoldLotResource($lot))->resolve($request),
                        'Scrap gold lot received successfully.'
                    ),
                ];
            }
        );
    }

    #[OA\Get(
        path: '/v1/inventory/scrap-lots/{scrapGoldLot}',
        tags: ['Inventory - Scrap'],
        summary: 'Show a single scrap gold lot',
        security: [['sanctum' => []]],
        parameters: [new OA\Parameter(name: 'scrapGoldLot', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [
            new OA\Response(response: 200, description: 'Scrap gold lot details'),
            new OA\Response(response: 403, description: 'Forbidden'),
            new OA\Response(response: 404, description: 'Not found'),
        ]
    )]
    public function show(ScrapGoldLot $scrapGoldLot): JsonResponse
    {
        Gate::authorize('view', $scrapGoldLot);

        return ApiResponse::success(new ScrapGoldLotResource($scrapGoldLot->load('branch')));
    }
}
