<?php

namespace App\Services\Treasury;

use App\Enums\TreasuryMovementDirection;
use App\Enums\TreasuryMovementType;
use App\Exceptions\LedgerException;
use App\Exceptions\SaleException;
use App\Models\Branch;
use App\Models\Invoice;
use App\Models\MerchantPayment;
use App\Models\Shop;
use App\Models\Treasury;
use App\Models\TreasuryMovement;
use App\Models\User;
use InvalidArgumentException;

class TreasuryMovementRecorder
{
    /**
     * Resolve and lock the operating-location treasury (auto-provisioning an active treasury on first use
     * inside the already-locked Shop/Branch transaction boundary).
     *
     * Explicitly inspects soft-deleted treasuries via withTrashed() so a retired/deleted treasury is
     * never silently recreated or collided on unique constraints (AUD-P2-04).
     */
    public function resolveAndLockTreasury(Shop $lockedShop, ?Branch $lockedBranch): Treasury
    {
        $branchScopeId = $lockedBranch?->id ?? 0;

        /** @var Treasury|null $treasury */
        $treasury = Treasury::withTrashed()
            ->where('shop_id', $lockedShop->id)
            ->where('branch_scope_id', $branchScopeId)
            ->lockForUpdate()
            ->first();

        if ($treasury !== null) {
            if ($treasury->trashed() || ! $treasury->is_active) {
                throw SaleException::treasuryInactive(
                    code: $treasury->code,
                    isRetired: $treasury->trashed(),
                    treasuryId: (int) $treasury->id,
                );
            }

            return $treasury;
        }

        $code = substr(
            strtoupper($lockedBranch !== null ? 'TRS-'.$lockedBranch->code : 'TRS-MAIN'),
            0,
            64
        );

        /** @var Treasury|null $codeConflict */
        $codeConflict = Treasury::withTrashed()
            ->where('shop_id', $lockedShop->id)
            ->where('code', $code)
            ->lockForUpdate()
            ->first();

        if ($codeConflict !== null) {
            throw SaleException::treasuryInactive(
                code: $codeConflict->code,
                isRetired: $codeConflict->trashed(),
                treasuryId: (int) $codeConflict->id,
            );
        }

        $name = $lockedBranch !== null
            ? $lockedBranch->name.' Treasury'
            : $lockedShop->name.' Main Treasury';

        return Treasury::query()->create([
            'shop_id' => $lockedShop->id,
            'branch_id' => $lockedBranch?->id,
            'code' => $code,
            'name' => substr($name, 0, 150),
            'currency_code' => $lockedShop->currency_code,
            'balance_piasters' => 0,
            'is_active' => true,
        ]);
    }

    /**
     * Atomically credit the locked treasury and persist an immutable sale_inflow treasury movement.
     *
     * @param  array<string, mixed>  $metadata
     */
    public function recordSaleInflow(
        Treasury $lockedTreasury,
        Invoice $invoice,
        User $actor,
        array $metadata = [],
    ): TreasuryMovement {
        $amountPiasters = (int) $invoice->total_piasters;

        if ($amountPiasters <= 0) {
            throw new InvalidArgumentException('Sale inflow amount must be a positive integer in piasters.');
        }

        $balanceBefore = (int) $lockedTreasury->balance_piasters;
        $balanceAfter = $balanceBefore + $amountPiasters;

        $lockedTreasury->update([
            'balance_piasters' => $balanceAfter,
        ]);

        $sourceType = $invoice->getMorphClass();
        $sourceId = (int) $invoice->getKey();

        return TreasuryMovement::query()->create([
            'shop_id' => $lockedTreasury->shop_id,
            'branch_id' => $lockedTreasury->branch_id,
            'treasury_id' => $lockedTreasury->id,
            'movement_key' => TreasuryMovement::buildMovementKey(
                $sourceType,
                $sourceId,
                TreasuryMovementType::SALE_INFLOW,
                (int) $lockedTreasury->id,
            ),
            'movement_type' => TreasuryMovementType::SALE_INFLOW,
            'direction' => TreasuryMovementDirection::IN,
            'amount_piasters' => $amountPiasters,
            'balance_before_piasters' => $balanceBefore,
            'balance_after_piasters' => $balanceAfter,
            'source_type' => $sourceType,
            'source_id' => $sourceId,
            'actor_user_id' => $actor->getKey(),
            'metadata' => $metadata !== [] ? $metadata : null,
            'created_at' => now(),
        ]);
    }

    /**
     * Atomically debit the locked treasury and persist an immutable merchant_payment_outflow movement.
     *
     * @param  array<string, mixed>  $metadata
     */
    public function recordMerchantPaymentOutflow(
        Treasury $lockedTreasury,
        MerchantPayment $payment,
        User $actor,
        array $metadata = [],
    ): TreasuryMovement {
        $amountPiasters = (int) $payment->amount_piasters;

        if ($amountPiasters <= 0) {
            throw new InvalidArgumentException('Merchant payment outflow amount must be a positive integer in piasters.');
        }

        $balanceBefore = (int) $lockedTreasury->balance_piasters;
        if ($balanceBefore < $amountPiasters) {
            throw LedgerException::insufficientTreasuryBalance(
                treasuryCode: $lockedTreasury->code,
                balancePiasters: $balanceBefore,
                requestedPiasters: $amountPiasters,
            );
        }

        $balanceAfter = $balanceBefore - $amountPiasters;

        $lockedTreasury->update([
            'balance_piasters' => $balanceAfter,
        ]);

        $sourceType = $payment->getMorphClass();
        $sourceId = (int) $payment->getKey();

        return TreasuryMovement::query()->create([
            'shop_id' => $lockedTreasury->shop_id,
            'branch_id' => $lockedTreasury->branch_id,
            'treasury_id' => $lockedTreasury->id,
            'movement_key' => TreasuryMovement::buildMovementKey(
                $sourceType,
                $sourceId,
                TreasuryMovementType::MERCHANT_PAYMENT_OUTFLOW,
                (int) $lockedTreasury->id,
            ),
            'movement_type' => TreasuryMovementType::MERCHANT_PAYMENT_OUTFLOW,
            'direction' => TreasuryMovementDirection::OUT,
            'amount_piasters' => $amountPiasters,
            'balance_before_piasters' => $balanceBefore,
            'balance_after_piasters' => $balanceAfter,
            'source_type' => $sourceType,
            'source_id' => $sourceId,
            'actor_user_id' => $actor->getKey(),
            'metadata' => $metadata !== [] ? $metadata : null,
            'created_at' => now(),
        ]);
    }

    /**
     * Atomically credit the locked treasury back when a treasury-funded merchant payment is reversed.
     *
     * @param  array<string, mixed>  $metadata
     */
    public function recordMerchantPaymentReversalInflow(
        Treasury $lockedTreasury,
        MerchantPayment $payment,
        User $actor,
        array $metadata = [],
    ): TreasuryMovement {
        $amountPiasters = (int) $payment->amount_piasters;

        if ($amountPiasters <= 0) {
            throw new InvalidArgumentException('Merchant payment reversal inflow amount must be a positive integer in piasters.');
        }

        $balanceBefore = (int) $lockedTreasury->balance_piasters;
        $balanceAfter = $balanceBefore + $amountPiasters;

        $lockedTreasury->update([
            'balance_piasters' => $balanceAfter,
        ]);

        $sourceType = $payment->getMorphClass();
        $sourceId = (int) $payment->getKey();

        return TreasuryMovement::query()->create([
            'shop_id' => $lockedTreasury->shop_id,
            'branch_id' => $lockedTreasury->branch_id,
            'treasury_id' => $lockedTreasury->id,
            'movement_key' => TreasuryMovement::buildMovementKey(
                $sourceType,
                $sourceId,
                TreasuryMovementType::MERCHANT_PAYMENT_REVERSAL_INFLOW,
                (int) $lockedTreasury->id,
            ),
            'movement_type' => TreasuryMovementType::MERCHANT_PAYMENT_REVERSAL_INFLOW,
            'direction' => TreasuryMovementDirection::IN,
            'amount_piasters' => $amountPiasters,
            'balance_before_piasters' => $balanceBefore,
            'balance_after_piasters' => $balanceAfter,
            'source_type' => $sourceType,
            'source_id' => $sourceId,
            'actor_user_id' => $actor->getKey(),
            'metadata' => $metadata !== [] ? $metadata : null,
            'created_at' => now(),
        ]);
    }
}
