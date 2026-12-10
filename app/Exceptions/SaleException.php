<?php

namespace App\Exceptions;

final class SaleException extends DomainException
{
    private bool $retiredTreasury = false;

    private ?int $retiredTreasuryId = null;

    private ?string $retiredTreasuryCode = null;

    /**
     * @param  list<int|string>  $missingIdentifiers
     */
    public static function itemsNotFound(array $missingIdentifiers): self
    {
        $list = implode(', ', array_map('strval', $missingIdentifiers));

        return new self(
            "One or more requested items do not exist in this shop: {$list}.",
            'SALE_ITEM_NOT_FOUND',
            422,
            ['missing_items' => $missingIdentifiers]
        );
    }

    public static function duplicateItemsInRequest(): self
    {
        return new self(
            'A sale invoice cannot include the same gold item more than once.',
            'DUPLICATE_SALE_ITEM',
            422
        );
    }

    public static function itemPriceNotSet(string $code): self
    {
        return new self(
            "Item '{$code}' does not have a valid sale price configured.",
            'ITEM_PRICE_NOT_SET',
            422
        );
    }

    public static function treasuryInactive(string $code, bool $isRetired = false, ?int $treasuryId = null): self
    {
        $exception = new self(
            "Operating treasury '{$code}' is inactive and cannot record sales.",
            'TREASURY_INACTIVE',
            422
        );
        $exception->retiredTreasury = $isRetired;
        $exception->retiredTreasuryId = $treasuryId;
        $exception->retiredTreasuryCode = $code;

        return $exception;
    }

    public function isRetiredTreasury(): bool
    {
        return $this->retiredTreasury;
    }

    public function blockedTreasuryId(): ?int
    {
        return $this->retiredTreasuryId;
    }

    public function blockedTreasuryCode(): ?string
    {
        return $this->retiredTreasuryCode;
    }

    public static function invoiceNumberAlreadyExists(string $invoiceNumber): self
    {
        return new self(
            "Invoice number '{$invoiceNumber}' already exists in this shop.",
            'INVOICE_NUMBER_ALREADY_EXISTS',
            409
        );
    }
}
