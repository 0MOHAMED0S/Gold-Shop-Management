<?php

namespace App\Http\Resources\Ledger;

use App\Models\DailyClosing;
use App\Services\Ledger\BusinessPeriodService;
use App\Support\Tenancy\OperatingContext;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin DailyClosing
 */
class DailyClosingResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $rawStatements = is_array($this->merchant_statements) ? $this->merchant_statements : [];
        $viewer = $request->user();
        $context = app()->bound(OperatingContext::class) ? app(OperatingContext::class) : null;
        $shopHasBranches = $context !== null
            ? $context->hasBranches
            : (bool) ($this->businessPeriod?->shop?->has_branches ?? false);

        [$statements, $branchScopeFiltered, $redactedCount] = app(BusinessPeriodService::class)
            ->redactMerchantStatementsForViewer(
                shopId: (int) $this->shop_id,
                shopHasBranches: $shopHasBranches,
                statements: $rawStatements,
                viewer: $viewer,
            );

        return [
            'id' => $this->id,
            'uuid' => $this->uuid,
            'shop_id' => $this->shop_id,
            'business_period_id' => $this->business_period_id,
            'period_number' => $this->period_number,
            'business_date' => $this->business_date?->toDateString(),
            'journal_entries_count' => $this->journal_entries_count,
            'invoices_count' => $this->invoices_count,
            'invoices_total_piasters' => $this->invoices_total_piasters,
            'total_merchant_payable_gold_mg' => $this->total_merchant_payable_gold_mg,
            'total_merchant_payable_money_piasters' => $this->total_merchant_payable_money_piasters,
            'snapshot_checksum' => $this->snapshot_checksum,
            'branch_scope_filtered' => $branchScopeFiltered,
            'redacted_other_branch_entries_count' => $redactedCount,
            'summary_payload' => $this->summary_payload,
            'merchant_statements' => $statements,
            'closed_by' => $this->closed_by,
            'closed_at' => $this->closed_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
