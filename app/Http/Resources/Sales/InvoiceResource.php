<?php

namespace App\Http\Resources\Sales;

use App\Http\Resources\BranchResource;
use App\Http\Resources\Receipts\ReceiptDeliveryResource;
use App\Models\Invoice;
use App\Models\TreasuryMovement;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Invoice
 */
class InvoiceResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $viewer = $request->user();
        $isBranchRestrictedViewer = $viewer !== null && $this->branch_id !== null && ! $viewer->hasAllBranchesAccess();
        $redactCentralTreasuryBalances = $this->shouldRedactCentralTreasuryBalances($viewer);

        $treasuryPayload = $this->whenLoaded('treasury', function () use ($request, $redactCentralTreasuryBalances): ?array {
            if ($this->treasury === null) {
                return null;
            }

            $data = (new TreasuryResource($this->treasury))->resolve($request);
            if ($redactCentralTreasuryBalances) {
                $data['balance_piasters'] = null;
                $data['is_balance_redacted'] = true;
            }

            return $data;
        });

        $movementsPayload = $this->whenLoaded('treasuryMovements', function () use ($request, $isBranchRestrictedViewer): array {
            return $this->treasuryMovements->map(function (TreasuryMovement $movement) use ($request, $isBranchRestrictedViewer): array {
                $data = (new TreasuryMovementResource($movement))->resolve($request);
                // F-P4-12: Unconditionally redact central-treasury movement balances for branch-restricted viewers
                // regardless of whether the invoice's `treasury` relation was eager-loaded.
                if ($isBranchRestrictedViewer && $movement->branch_id === null) {
                    $data['balance_before_piasters'] = null;
                    $data['balance_after_piasters'] = null;
                    $data['is_balance_redacted'] = true;
                }

                return $data;
            })->values()->all();
        });

        return [
            'id' => $this->id,
            'uuid' => $this->uuid,
            'shop_id' => $this->shop_id,
            'branch_id' => $this->branch_id,
            'treasury_id' => $this->treasury_id,
            'business_period_id' => $this->business_period_id,
            'invoice_number' => $this->invoice_number,
            'operation_number' => $this->operation_number,
            'status' => $this->status->value,
            'currency_code' => $this->currency_code,
            'subtotal_piasters' => $this->subtotal_piasters,
            'total_piasters' => $this->total_piasters,
            'total_weight_mg' => $this->total_weight_mg,
            'payment_method' => $this->payment_method->value,
            'customer_name' => $this->customer_name,
            'customer_phone' => $this->customer_phone,
            'notes' => $this->notes,
            'sold_by' => $this->sold_by,
            'sold_at' => $this->sold_at?->toIso8601String(),
            'branch' => new BranchResource($this->whenLoaded('branch')),
            'treasury' => $treasuryPayload,
            'items' => InvoiceItemResource::collection($this->whenLoaded('items')),
            'treasury_movements' => $movementsPayload,
            'receipt_delivery' => new ReceiptDeliveryResource($this->whenLoaded('receiptDelivery')),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }

    private function shouldRedactCentralTreasuryBalances(?User $viewer): bool
    {
        if ($viewer === null || $this->branch_id === null || $viewer->hasAllBranchesAccess()) {
            return false;
        }

        if ($this->relationLoaded('treasury') && $this->treasury !== null) {
            return $this->treasury->branch_id === null;
        }

        return false;
    }
}
