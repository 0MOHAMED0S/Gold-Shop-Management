<?php

namespace App\Support\Recovery;

use App\Enums\RecoveryDiscrepancyCategory;
use App\Enums\RecoveryVerdict;

/**
 * Structured 3-way cross-source reconciliation report (Ticket 05, Mandatory Invariants #5 & #6, DR-Q3).
 *
 * Explicitly categorizes anomalies into missing, duplicated, conflicting, and unverifiable,
 * tracks holistic semantic checks (never relying on PK equality alone), and formats exact diffs.
 */
final readonly class RecoveryReconciliationReport
{
    /**
     * @param  array{missing: int, duplicated: int, conflicting: int, unverifiable: int}  $countsByCategory
     * @param  array<string, mixed>  $summary
     * @param  array<string, mixed>  $semanticChecks
     * @param  list<array<string, mixed>>  $discrepancies
     * @param  array<string, array<int, int>>  $idRemaps
     */
    public function __construct(
        public int $shopId,
        public string $shopCode,
        public RecoveryVerdict $verdict,
        public bool $matched,
        public array $countsByCategory,
        public array $summary,
        public array $semanticChecks,
        public array $discrepancies,
        public array $idRemaps,
        public string $checkedAt,
    ) {}

    public function totalDiscrepancies(): int
    {
        return count($this->discrepancies);
    }

    public function countForCategory(RecoveryDiscrepancyCategory $category): int
    {
        return (int) ($this->countsByCategory[$category->value] ?? 0);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'shop_id' => $this->shopId,
            'shop_code' => $this->shopCode,
            'verdict' => $this->verdict->value,
            'matched' => $this->matched,
            'total_discrepancies' => $this->totalDiscrepancies(),
            'counts_by_category' => $this->countsByCategory,
            'summary' => $this->summary,
            'semantic_checks' => $this->semanticChecks,
            'id_remaps' => $this->idRemaps,
            'discrepancies' => $this->discrepancies,
            'checked_at' => $this->checkedAt,
        ];
    }

    /**
     * Render a deterministic human-readable diff report for CLI output and E2E test diagnostics (Ticket 05).
     */
    public function formatDiffReport(): string
    {
        $lines = [
            sprintf(
                'Reconciliation Report [shop=%s (#%d)] verdict=%s matched=%s total_discrepancies=%d (missing=%d, duplicated=%d, conflicting=%d, unverifiable=%d)',
                $this->shopCode,
                $this->shopId,
                $this->verdict->value,
                $this->matched ? 'true' : 'false',
                $this->totalDiscrepancies(),
                $this->countsByCategory['missing'] ?? 0,
                $this->countsByCategory['duplicated'] ?? 0,
                $this->countsByCategory['conflicting'] ?? 0,
                $this->countsByCategory['unverifiable'] ?? 0,
            ),
        ];

        if ($this->discrepancies === []) {
            $lines[] = 'No cross-source discrepancies detected.';

            return implode("\n", $lines);
        }

        foreach ($this->discrepancies as $idx => $disc) {
            $lines[] = sprintf(
                '  #%d [%s / %s] op=%s inv=%s rcpt_key=%s ext_ref=%s details=%s',
                $idx + 1,
                (string) ($disc['category'] ?? 'unknown'),
                (string) ($disc['discrepancy_type'] ?? 'unknown'),
                (string) ($disc['operation_number'] ?? '-'),
                (string) ($disc['invoice_number'] ?? '-'),
                (string) ($disc['receipt_idempotency_key'] ?? '-'),
                (string) ($disc['external_receipt_ref'] ?? '-'),
                json_encode($disc['details'] ?? [], JSON_UNESCAPED_SLASHES)
            );
        }

        return implode("\n", $lines);
    }
}
