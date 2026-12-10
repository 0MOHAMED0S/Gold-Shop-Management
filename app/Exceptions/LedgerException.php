<?php

namespace App\Exceptions;

final class LedgerException extends DomainException
{
    public static function unbalancedJournal(
        int $debitPiasters,
        int $creditPiasters,
        int $debitMg,
        int $creditMg,
    ): self {
        return new self(
            sprintf(
                'Journal entry is unbalanced (money debit=%d vs credit=%d piasters; gold debit=%d vs credit=%d mg).',
                $debitPiasters,
                $creditPiasters,
                $debitMg,
                $creditMg
            ),
            'UNBALANCED_JOURNAL_ENTRY',
            422,
            [
                'debit_piasters' => $debitPiasters,
                'credit_piasters' => $creditPiasters,
                'debit_mg' => $debitMg,
                'credit_mg' => $creditMg,
            ]
        );
    }

    public static function invalidJournalLines(string $message): self
    {
        return new self($message, 'INVALID_JOURNAL_LINES', 422);
    }

    public static function selfOffsettingJournal(string $accountCode, string $unitDetail): self
    {
        return new self(
            "Manual journal entry cannot both debit and credit account '{$accountCode}' in {$unitDetail} within the same entry.",
            'SELF_OFFSETTING_JOURNAL_ENTRY',
            422,
            [
                'account_code' => $accountCode,
                'unit' => $unitDetail,
            ]
        );
    }

    public static function treasuryInactive(string $treasuryCode): self
    {
        return new self(
            "Operating treasury '{$treasuryCode}' is inactive or deleted and cannot process merchant payment movements.",
            'TREASURY_INACTIVE',
            422,
            [
                'treasury_code' => $treasuryCode,
            ]
        );
    }

    public static function invalidAccountUnit(string $accountCode, string $expectedUnit): self
    {
        return new self(
            "Ledger account '{$accountCode}' accepts strictly '{$expectedUnit}' unit postings.",
            'INVALID_ACCOUNT_UNIT',
            422,
            [
                'account_code' => $accountCode,
                'expected_unit' => $expectedUnit,
            ]
        );
    }

    public static function protectedLedgerAccount(string $accountCode, string $role): self
    {
        return new self(
            "Ledger account '{$accountCode}' ({$role}) is managed exclusively by business workflows and cannot be posted to via manual journal entries.",
            'PROTECTED_LEDGER_ACCOUNT',
            422,
            [
                'account_code' => $accountCode,
                'account_role' => $role,
            ]
        );
    }

    public static function unbalancedKaratJournal(int $karat, int $debitMg, int $creditMg): self
    {
        return new self(
            "Journal entry gold lines for {$karat}k purity are unbalanced (debit={$debitMg} mg vs credit={$creditMg} mg).",
            'UNBALANCED_JOURNAL_ENTRY',
            422,
            [
                'karat' => $karat,
                'debit_mg' => $debitMg,
                'credit_mg' => $creditMg,
            ]
        );
    }

    public static function mixedKaratSettlement(): self
    {
        return new self(
            'A single settlement cannot combine consignment items of different karats.',
            'MIXED_KARAT_SETTLEMENT',
            422
        );
    }

    public static function karatMismatch(int $expectedKarat, int $providedKarat): self
    {
        return new self(
            "Requested settlement karat ({$providedKarat}k) does not match selected items karat ({$expectedKarat}k).",
            'KARAT_MISMATCH',
            422,
            [
                'expected_karat' => $expectedKarat,
                'provided_karat' => $providedKarat,
            ]
        );
    }

    public static function goldReservedForConsignment(int $karat, int $availableGenericMg, int $reservedConsignmentMg, int $requestedMg): self
    {
        return new self(
            "Requested generic {$karat}k settlement weight ({$requestedMg} mg) exceeds unreserved {$karat}k gold payable ({$availableGenericMg} mg); {$reservedConsignmentMg} mg is reserved for pending consignment item settlements.",
            'GOLD_RESERVED_FOR_CONSIGNMENT_SETTLEMENT',
            422,
            [
                'karat' => $karat,
                'available_unreserved_gold_mg' => $availableGenericMg,
                'reserved_consignment_gold_mg' => $reservedConsignmentMg,
                'requested_weight_mg' => $requestedMg,
            ]
        );
    }

    public static function insufficientMoneyForReversal(int $availablePiasters, int $requiredPiasters): self
    {
        return new self(
            "Cannot reverse document: merchant money payable balance ({$availablePiasters} piasters) is less than required reversal amount ({$requiredPiasters} piasters). Reverse dependent payment(s) first.",
            'INSUFFICIENT_MONEY_PAYABLE_FOR_REVERSAL',
            409,
            [
                'available_money_piasters' => $availablePiasters,
                'required_reversal_piasters' => $requiredPiasters,
            ]
        );
    }

    public static function insufficientGoldForReversal(int $karat, int $availableUnreservedMg, int $requiredMg): self
    {
        return new self(
            "Cannot reverse document: merchant unreserved {$karat}k gold payable balance ({$availableUnreservedMg} mg) is less than required reversal weight ({$requiredMg} mg). Reverse dependent settlement(s) first.",
            'INSUFFICIENT_GOLD_PAYABLE_FOR_REVERSAL',
            409,
            [
                'karat' => $karat,
                'available_unreserved_gold_mg' => $availableUnreservedMg,
                'required_reversal_mg' => $requiredMg,
            ]
        );
    }

    public static function businessPeriodClosed(string $message = 'The business period is closed. Open a new business day before posting transactions.'): self
    {
        return new self($message, 'BUSINESS_PERIOD_CLOSED', 409);
    }

    public static function noOpenBusinessPeriod(string $message = 'No open business period exists for this shop. Open a business day first.'): self
    {
        return new self($message, 'NO_OPEN_BUSINESS_PERIOD', 409);
    }

    public static function openBusinessPeriodExists(int $periodNumber): self
    {
        return new self(
            "Business period #{$periodNumber} is currently open. Close it before opening a new period.",
            'OPEN_BUSINESS_PERIOD_EXISTS',
            409
        );
    }

    public static function periodAlreadyClosed(int $periodNumber): self
    {
        return new self(
            "Business period #{$periodNumber} is already closed.",
            'PERIOD_ALREADY_CLOSED',
            409
        );
    }

    public static function invalidPeriodDate(string $message): self
    {
        return new self($message, 'INVALID_BUSINESS_PERIOD_DATE', 422);
    }

    public static function settlementHasActivePayments(string $settlementNumber, int $activeCount): self
    {
        return new self(
            "Settlement '{$settlementNumber}' cannot be reversed while {$activeCount} active linked payment(s) exist. Reverse linked payment(s) first.",
            'SETTLEMENT_HAS_ACTIVE_PAYMENTS',
            409,
            ['active_payments_count' => $activeCount]
        );
    }

    public static function alreadyReversed(string $documentLabel): self
    {
        return new self(
            "{$documentLabel} has already been reversed.",
            'ALREADY_REVERSED',
            409
        );
    }

    public static function settlementAlreadyReversed(string $settlementNumber): self
    {
        return new self(
            "Settlement '{$settlementNumber}' is reversed and cannot accept new linked payments.",
            'SETTLEMENT_ALREADY_REVERSED',
            409
        );
    }

    public static function cannotReverseReversalEntry(): self
    {
        return new self(
            'A reversal journal entry cannot itself be reversed.',
            'CANNOT_REVERSE_REVERSAL_ENTRY',
            409
        );
    }

    public static function useDocumentReversalEndpoint(string $entryType): self
    {
        return new self(
            "Journal entries of type '{$entryType}' must be reversed through their dedicated document reversal endpoint.",
            'USE_DOCUMENT_REVERSAL_ENDPOINT',
            409
        );
    }

    public static function insufficientMerchantGoldBalance(int $availableMg, int $requestedMg, ?int $karat = null): self
    {
        $karatLabel = $karat !== null ? "{$karat}k " : '';

        return new self(
            "Requested {$karatLabel}settlement weight ({$requestedMg} mg) exceeds merchant's available {$karatLabel}gold payable balance ({$availableMg} mg).",
            'INSUFFICIENT_MERCHANT_GOLD_BALANCE',
            422,
            array_filter([
                'karat' => $karat,
                'available_gold_mg' => $availableMg,
                'requested_weight_mg' => $requestedMg,
            ], static fn ($v): bool => $v !== null)
        );
    }

    public static function insufficientMerchantMoneyBalance(int $availablePiasters, int $requestedPiasters): self
    {
        return new self(
            "Requested payment ({$requestedPiasters} piasters) exceeds merchant's available money payable balance ({$availablePiasters} piasters).",
            'INSUFFICIENT_MERCHANT_MONEY_BALANCE',
            422,
            [
                'available_money_piasters' => $availablePiasters,
                'requested_amount_piasters' => $requestedPiasters,
            ]
        );
    }

    public static function paymentExceedsSettlementAmount(
        string $settlementNumber,
        int $remainingPiasters,
        int $requestedPiasters,
    ): self {
        return new self(
            "Requested payment ({$requestedPiasters} piasters) exceeds remaining unpaid balance ({$remainingPiasters} piasters) on settlement '{$settlementNumber}'.",
            'PAYMENT_EXCEEDS_SETTLEMENT_AMOUNT',
            422,
            [
                'settlement_number' => $settlementNumber,
                'remaining_settlement_piasters' => $remainingPiasters,
                'requested_amount_piasters' => $requestedPiasters,
            ]
        );
    }

    public static function insufficientTreasuryBalance(string $treasuryCode, int $balancePiasters, int $requestedPiasters): self
    {
        return new self(
            "Treasury '{$treasuryCode}' balance ({$balancePiasters} piasters) is insufficient for outflow of {$requestedPiasters} piasters.",
            'INSUFFICIENT_TREASURY_BALANCE',
            422,
            [
                'treasury_code' => $treasuryCode,
                'balance_piasters' => $balancePiasters,
                'requested_amount_piasters' => $requestedPiasters,
            ]
        );
    }

    public static function merchantNotFound(): self
    {
        return new self(
            'Merchant does not exist in this shop.',
            'MERCHANT_NOT_FOUND',
            422
        );
    }

    public static function merchantInactive(string $code): self
    {
        return new self(
            "Merchant '{$code}' is inactive and cannot record new financial operations.",
            'MERCHANT_INACTIVE',
            422
        );
    }

    public static function duplicateDocumentNumber(string $label, string $number): self
    {
        return new self(
            "{$label} '{$number}' already exists in this shop.",
            'DUPLICATE_DOCUMENT_NUMBER',
            409
        );
    }

    public static function consignmentItemAlreadySettled(string $code): self
    {
        return new self(
            "Consignment gold item '{$code}' has already been settled.",
            'CONSIGNMENT_ITEM_ALREADY_SETTLED',
            409
        );
    }

    public static function consignmentItemNotSettlable(string $code, string $reason): self
    {
        return new self(
            "Consignment gold item '{$code}' cannot be settled: {$reason}.",
            'CONSIGNMENT_ITEM_NOT_SETTLABLE',
            422
        );
    }

    public static function invalidOperation(string $message, int $statusCode = 422): self
    {
        return new self($message, 'INVALID_LEDGER_OPERATION', $statusCode);
    }
}
