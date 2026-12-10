<?php

namespace App\Http\Controllers\Api\V1\Ledger;

use App\Http\Controllers\Controller;
use App\Http\Resources\Ledger\LedgerAccountResource;
use App\Models\JournalEntry;
use App\Models\LedgerAccount;
use App\Services\Ledger\LedgerAccountService;
use App\Support\Responses\ApiResponse;
use App\Support\Tenancy\OperatingContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;
use OpenApi\Attributes as OA;

class LedgerAccountController extends Controller
{
    public function __construct(
        private readonly LedgerAccountService $ledgerAccountService,
    ) {}

    #[OA\Get(
        path: '/v1/ledger/accounts',
        tags: ['Merchant Ledger'],
        summary: 'List shop chart of accounts with live ledger-derived debit/credit totals',
        security: [['sanctum' => []]],
        responses: [
            new OA\Response(response: 200, description: 'Ledger accounts list'),
            new OA\Response(response: 403, description: 'Forbidden'),
        ]
    )]
    public function index(): JsonResponse
    {
        Gate::authorize('viewAny', JournalEntry::class);

        /** @var OperatingContext $context */
        $context = app(OperatingContext::class);

        $accounts = LedgerAccount::query()
            ->forShop($context->shopId)
            ->orderBy('id')
            ->get();

        $totals = $this->ledgerAccountService->deriveAccountTotalsForShop($context->shopId);

        foreach ($accounts as $account) {
            $account->setAttribute('derived_totals', $totals[(int) $account->id] ?? [
                'debit_piasters' => 0,
                'credit_piasters' => 0,
                'debit_mg' => 0,
                'credit_mg' => 0,
            ]);
        }

        return ApiResponse::success([
            'trial_balance' => $this->ledgerAccountService->verifyShopTrialBalance($context->shopId),
            'accounts' => LedgerAccountResource::collection($accounts),
        ]);
    }
}
