<?php

namespace App\Http\Controllers\Api\V1\Ledger;

use App\Http\Controllers\Concerns\HandlesIdempotentRequests;
use App\Http\Controllers\Controller;
use App\Http\Requests\Ledger\ReverseLedgerDocumentRequest;
use App\Http\Requests\Ledger\StoreJournalEntryRequest;
use App\Http\Resources\Ledger\JournalEntryResource;
use App\Models\JournalEntry;
use App\Services\Idempotency\IdempotencyService;
use App\Services\Ledger\JournalPostingService;
use App\Support\Ledger\LedgerBranchProvenance;
use App\Support\Responses\ApiResponse;
use App\Support\Tenancy\OperatingContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use OpenApi\Attributes as OA;

class JournalEntryController extends Controller
{
    use HandlesIdempotentRequests;

    public function __construct(
        private readonly JournalPostingService $journalPostingService,
        private readonly IdempotencyService $idempotencyService,
    ) {}

    #[OA\Get(
        path: '/v1/ledger/journals',
        tags: ['Merchant Ledger'],
        summary: 'List immutable dual-unit journal entries scoped to authenticated shop',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'merchant_id', in: 'query', required: false, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'business_period_id', in: 'query', required: false, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'entry_type', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Journal entries list'),
            new OA\Response(response: 403, description: 'Forbidden'),
        ]
    )]
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', JournalEntry::class);

        /** @var OperatingContext $context */
        $context = app(OperatingContext::class);
        $user = $request->user();

        $query = JournalEntry::query()
            ->with('lines.ledgerAccount')
            ->forShop($context->shopId)
            ->orderByDesc('id');

        $restrictByBranch = $context->hasBranches && ! $user->hasAllBranchesAccess();
        $authorizedBranchIds = $restrictByBranch
            ? LedgerBranchProvenance::authorizedBranchIdsForUser($user, $context->shopId)
            : [];

        if ($restrictByBranch) {
            $query->where(function ($builder) use ($authorizedBranchIds): void {
                $builder->whereNull('branch_id');
                if ($authorizedBranchIds !== []) {
                    $builder->orWhereIn('branch_id', $authorizedBranchIds);
                }
            });
        }

        if ($request->filled('merchant_id')) {
            $query->where('merchant_id', (int) $request->query('merchant_id'));
        }

        if ($request->filled('business_period_id')) {
            $query->where('business_period_id', (int) $request->query('business_period_id'));
        }

        if ($request->filled('entry_type')) {
            $query->where('entry_type', strtolower(trim((string) $request->query('entry_type'))));
        }

        $entries = $query->get();

        // F-P3-10: Also enforce authoritative linked-document branch provenance (multi-branch consignment settlements & linked payments).
        if ($restrictByBranch && $entries->isNotEmpty()) {
            $entryBranchMap = LedgerBranchProvenance::resolveJournalEntriesBranchIds(
                $context->shopId,
                $entries->pluck('id')->map(static fn ($id): int => (int) $id)->all()
            );

            $entries = $entries->filter(static fn (JournalEntry $entry): bool => LedgerBranchProvenance::userCanAccessBranches(
                user: $user,
                shopHasBranches: true,
                requiredBranchIds: $entryBranchMap[(int) $entry->id] ?? [],
                preloadedAuthorizedBranchIds: $authorizedBranchIds,
            ))->values();
        }

        return ApiResponse::success(JournalEntryResource::collection($entries));
    }

    #[OA\Post(
        path: '/v1/ledger/journals',
        tags: ['Merchant Ledger'],
        summary: 'Post a manual dual-unit balanced journal entry (rejects any 1 piaster or 1 mg imbalance, idempotent)',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'Idempotency-Key', in: 'header', required: true, schema: new OA\Schema(type: 'string', maxLength: 128)),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['description', 'lines'],
                properties: [
                    new OA\Property(property: 'entry_number', type: 'string', maxLength: 64, nullable: true),
                    new OA\Property(property: 'description', type: 'string', maxLength: 500, example: 'Manual dual-unit ledger adjustment'),
                    new OA\Property(property: 'merchant_id', type: 'integer', minimum: 1, nullable: true),
                    new OA\Property(property: 'branch_id', type: 'integer', minimum: 1, nullable: true),
                    new OA\Property(
                        property: 'lines',
                        type: 'array',
                        minItems: 2,
                        items: new OA\Items(
                            required: ['ledger_account_id'],
                            properties: [
                                new OA\Property(property: 'ledger_account_id', type: 'integer', minimum: 1),
                                new OA\Property(property: 'debit_piasters', type: 'integer', minimum: 0),
                                new OA\Property(property: 'credit_piasters', type: 'integer', minimum: 0),
                                new OA\Property(property: 'debit_mg', type: 'integer', minimum: 0),
                                new OA\Property(property: 'credit_mg', type: 'integer', minimum: 0),
                                new OA\Property(property: 'karat', type: 'integer', minimum: 1, maximum: 24, nullable: true),
                                new OA\Property(property: 'memo', type: 'string', maxLength: 255, nullable: true),
                            ],
                            type: 'object'
                        )
                    ),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 201, description: 'Journal entry posted or replayed'),
            new OA\Response(response: 403, description: 'Forbidden'),
            new OA\Response(response: 409, description: 'Business period closed or idempotency conflict'),
            new OA\Response(response: 422, description: 'Unbalanced journal entry (1 mg / 1 piaster mismatch) or validation error'),
        ]
    )]
    public function store(StoreJournalEntryRequest $request): JsonResponse
    {
        Gate::authorize('create', JournalEntry::class);

        /** @var OperatingContext $context */
        $context = app(OperatingContext::class);
        $validated = $request->validated();

        $normalizedLines = array_map(static fn (array $line): array => [
            'ledger_account_id' => (int) $line['ledger_account_id'],
            'debit_piasters' => (int) ($line['debit_piasters'] ?? 0),
            'credit_piasters' => (int) ($line['credit_piasters'] ?? 0),
            'debit_mg' => (int) ($line['debit_mg'] ?? 0),
            'credit_mg' => (int) ($line['credit_mg'] ?? 0),
            'karat' => isset($line['karat']) ? (int) $line['karat'] : null,
            'memo' => $line['memo'] ?? null,
        ], $validated['lines']);

        return $this->runIdempotent(
            idempotencyService: $this->idempotencyService,
            request: $request,
            shopId: $context->shopId,
            operationType: 'ledger.journal.create',
            canonicalPayload: [
                'entry_number' => $validated['entry_number'] ?? null,
                'description' => trim((string) $validated['description']),
                'merchant_id' => isset($validated['merchant_id']) ? (int) $validated['merchant_id'] : null,
                'branch_id' => isset($validated['branch_id']) ? (int) $validated['branch_id'] : null,
                'lines' => $normalizedLines,
            ],
            operation: function () use ($context, $validated, $request): array {
                $entry = $this->journalPostingService->postManualEntry($context, $validated, $request->user());

                return [
                    'status' => 201,
                    'resource' => $entry,
                    'body' => $this->idempotentBody(
                        (new JournalEntryResource($entry))->resolve($request),
                        'Journal entry posted successfully.'
                    ),
                ];
            }
        );
    }

    #[OA\Get(
        path: '/v1/ledger/journals/{journalEntry}',
        tags: ['Merchant Ledger'],
        summary: 'Show immutable journal entry and its lines',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'journalEntry', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Journal entry details'),
            new OA\Response(response: 403, description: 'Forbidden'),
            new OA\Response(response: 404, description: 'Not found'),
        ]
    )]
    public function show(JournalEntry $journalEntry): JsonResponse
    {
        Gate::authorize('view', $journalEntry);

        $journalEntry->load('lines.ledgerAccount');

        return ApiResponse::success(new JournalEntryResource($journalEntry));
    }

    #[OA\Post(
        path: '/v1/ledger/journals/{journalEntry}/reverse',
        tags: ['Merchant Ledger'],
        summary: 'Reverse a manual journal entry in the active open period (idempotent)',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'journalEntry', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'Idempotency-Key', in: 'header', required: true, schema: new OA\Schema(type: 'string', maxLength: 128)),
        ],
        requestBody: new OA\RequestBody(
            required: false,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'reason', type: 'string', maxLength: 500, nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 201, description: 'Reversal journal entry posted or replayed'),
            new OA\Response(response: 403, description: 'Forbidden'),
            new OA\Response(response: 409, description: 'Already reversed, managed by document endpoint, or period closed'),
        ]
    )]
    public function reverse(ReverseLedgerDocumentRequest $request, JournalEntry $journalEntry): JsonResponse
    {
        Gate::authorize('reverse', $journalEntry);

        /** @var OperatingContext $context */
        $context = app(OperatingContext::class);
        $validated = $request->validated();

        return $this->runIdempotent(
            idempotencyService: $this->idempotencyService,
            request: $request,
            shopId: $context->shopId,
            operationType: 'ledger.journal.reverse',
            canonicalPayload: [
                'journal_entry_id' => (int) $journalEntry->id,
                'reason' => $validated['reason'] ?? null,
            ],
            operation: function () use ($context, $journalEntry, $validated, $request): array {
                $reversal = $this->journalPostingService->reverseManualEntry($context, $journalEntry, $validated, $request->user());

                return [
                    'status' => 201,
                    'resource' => $reversal,
                    'body' => $this->idempotentBody(
                        (new JournalEntryResource($reversal))->resolve($request),
                        'Journal entry reversed successfully.'
                    ),
                ];
            }
        );
    }
}
