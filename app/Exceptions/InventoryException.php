<?php

namespace App\Exceptions;

final class InventoryException extends DomainException
{
    public static function insufficientScrapWeight(int $availableMg, int $requestedMg): self
    {
        return new self(
            "Insufficient available scrap weight ({$availableMg} mg available, {$requestedMg} mg requested).",
            'INSUFFICIENT_SCRAP_WEIGHT',
            422
        );
    }

    public static function workshopOrderNotDispatched(): self
    {
        return new self(
            'Workshop order is not awaiting receipt or has already been received.',
            'WORKSHOP_ORDER_ALREADY_RECEIVED',
            409
        );
    }

    public static function returnedWeightExceedsSentWeight(int $returnedMg, int $sentMg): self
    {
        return new self(
            "Returned gold weight ({$returnedMg} mg) cannot exceed dispatched scrap weight ({$sentMg} mg).",
            'RETURNED_WEIGHT_EXCEEDS_SENT',
            422
        );
    }

    public static function wastageAlreadyApproved(): self
    {
        return new self(
            'This wastage record has already been approved.',
            'WASTAGE_ALREADY_APPROVED',
            409
        );
    }

    public static function itemPendingApproval(string $code): self
    {
        return new self(
            "Item '{$code}' is pending owner approval and cannot be sold or transferred.",
            'ITEM_PENDING_APPROVAL',
            422
        );
    }

    public static function itemInTransit(string $code): self
    {
        return new self(
            "Item '{$code}' is currently in transit and cannot be sold or transferred.",
            'ITEM_IN_TRANSIT',
            422
        );
    }

    public static function itemNotAvailable(string $code, string $status): self
    {
        return new self(
            "Item '{$code}' is not available in the active operating location (current status: {$status}).",
            'ITEM_NOT_AVAILABLE',
            422
        );
    }

    public static function branchTransferRequiresBranchedShop(): self
    {
        return new self(
            'Inter-branch transfers are only supported for shops with branches enabled.',
            'BRANCH_TRANSFER_NOT_SUPPORTED',
            422
        );
    }

    public static function sameSourceAndDestinationBranch(): self
    {
        return new self(
            'Source and destination branches must be different.',
            'SAME_SOURCE_AND_DESTINATION_BRANCH',
            422
        );
    }

    public static function invalidBranchForOperation(string $message): self
    {
        return new self($message, 'INVALID_OPERATING_BRANCH', 403);
    }

    public static function transferAlreadyPartiallyAccepted(): self
    {
        return new self(
            'Cannot cancel a branch transfer that has already been partially accepted.',
            'TRANSFER_ALREADY_PARTIALLY_ACCEPTED',
            409
        );
    }

    public static function transferAlreadyFinalized(string $status): self
    {
        return new self(
            "Branch transfer cannot be modified in its current state ({$status}).",
            'TRANSFER_ALREADY_FINALIZED',
            409
        );
    }

    public static function transferItemAlreadyAccepted(string $code): self
    {
        return new self(
            "Transfer item '{$code}' has already been accepted.",
            'TRANSFER_ITEM_ALREADY_ACCEPTED',
            409
        );
    }

    public static function transferItemNotInTransfer(int $itemId): self
    {
        return new self(
            "Gold item #{$itemId} does not belong to this branch transfer.",
            'TRANSFER_ITEM_NOT_FOUND',
            422
        );
    }

    public static function workshopKaratMismatch(string $itemCode, int $expectedKarat, int $actualKarat): self
    {
        return new self(
            "Returned item '{$itemCode}' karat ({$actualKarat}k) does not match dispatched workshop order karat ({$expectedKarat}k).",
            'WORKSHOP_KARAT_MISMATCH',
            422
        );
    }

    public static function insufficientInWorkshopWeight(int $inWorkshopMg, int $sentMg): self
    {
        return new self(
            "Inconsistent workshop lot balance ({$inWorkshopMg} mg in workshop is less than dispatched order weight {$sentMg} mg).",
            'INSUFFICIENT_IN_WORKSHOP_WEIGHT',
            409
        );
    }

    public static function workshopLineageMismatch(string $message): self
    {
        return new self($message, 'WORKSHOP_LINEAGE_MISMATCH', 409);
    }

    public static function transferLineageMismatch(string $message): self
    {
        return new self($message, 'TRANSFER_LINEAGE_MISMATCH', 409);
    }
}
