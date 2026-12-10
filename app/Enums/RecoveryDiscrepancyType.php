<?php

namespace App\Enums;

enum RecoveryDiscrepancyType: string
{
    // Category: missing
    case ORPHANED_EXTERNAL_RECEIPT = 'orphaned_external_receipt';
    case MISSING_DURABLE_OPERATION_LOG = 'missing_durable_operation_log';
    case MISSING_DATABASE_INVOICE = 'missing_database_invoice';
    case MISSING_EXTERNAL_RECEIPT = 'missing_external_receipt';

    // Category: duplicated
    case DUPLICATE_EXTERNAL_RECEIPT_DELIVERY = 'duplicate_external_receipt_delivery';
    case DUPLICATE_FINANCIAL_POSTING = 'duplicate_financial_posting';

    // Category: conflicting
    case AMOUNT_OR_WEIGHT_MISMATCH = 'amount_or_weight_mismatch';
    case CLOSING_STATEMENT_MISMATCH = 'closing_statement_mismatch';
    case RECEIPT_PAYLOAD_CONFLICT = 'receipt_payload_conflict';
    case RECEIPT_STATUS_MISMATCH = 'receipt_status_mismatch';
    case OPERATION_INVOICE_IDENTITY_CONFLICT = 'operation_invoice_identity_conflict';
    case INVENTORY_OR_LEDGER_UNBALANCED = 'inventory_or_ledger_unbalanced';

    // Category: unverifiable
    case EXTERNAL_RECEIPT_SERVICE_UNVERIFIABLE = 'external_receipt_service_unverifiable';
    case DURABLE_STORE_CORRUPTED = 'durable_store_corrupted';
    case DURABLE_LOG_CHECKSUM_INVALID = 'durable_log_checksum_invalid';
    case BACKUP_CHECKSUM_MISMATCH = 'backup_checksum_mismatch';
    case CLOSING_INTEGRITY_UNVERIFIED = 'closing_integrity_unverified';

    public function category(): RecoveryDiscrepancyCategory
    {
        return match ($this) {
            self::ORPHANED_EXTERNAL_RECEIPT,
            self::MISSING_DURABLE_OPERATION_LOG,
            self::MISSING_DATABASE_INVOICE,
            self::MISSING_EXTERNAL_RECEIPT => RecoveryDiscrepancyCategory::MISSING,

            self::DUPLICATE_EXTERNAL_RECEIPT_DELIVERY,
            self::DUPLICATE_FINANCIAL_POSTING => RecoveryDiscrepancyCategory::DUPLICATED,

            self::AMOUNT_OR_WEIGHT_MISMATCH,
            self::CLOSING_STATEMENT_MISMATCH,
            self::RECEIPT_PAYLOAD_CONFLICT,
            self::RECEIPT_STATUS_MISMATCH,
            self::OPERATION_INVOICE_IDENTITY_CONFLICT,
            self::INVENTORY_OR_LEDGER_UNBALANCED => RecoveryDiscrepancyCategory::CONFLICTING,

            self::EXTERNAL_RECEIPT_SERVICE_UNVERIFIABLE,
            self::DURABLE_STORE_CORRUPTED,
            self::DURABLE_LOG_CHECKSUM_INVALID,
            self::BACKUP_CHECKSUM_MISMATCH,
            self::CLOSING_INTEGRITY_UNVERIFIED => RecoveryDiscrepancyCategory::UNVERIFIABLE,
        };
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }
}
