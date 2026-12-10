<?php

namespace App\Enums;

enum InventoryMovementType: string
{
    case SCRAP_RECEIVED = 'scrap_received';
    case WORKSHOP_DISPATCH = 'workshop_dispatch';
    case WORKSHOP_RETURN_PENDING = 'workshop_return_pending';
    case WORKSHOP_RETURN_APPROVED = 'workshop_return_approved';
    case WORKSHOP_WASTAGE = 'workshop_wastage';
    case TRANSFER_DISPATCH = 'transfer_dispatch';
    case TRANSFER_ACCEPTED = 'transfer_accepted';
    case TRANSFER_CANCELLED = 'transfer_cancelled';
    case CONSIGNMENT_RECEIVED = 'consignment_received';

    // Future-ready item outflow movements for Phase 2 (Sales) & Phase 3 (Merchant Returns/Melting)
    case SALE = 'sale';
    case ITEM_MELTED_SCRAP = 'item_melted_scrap';
    case CONSIGNMENT_RETURNED = 'consignment_returned';

    public function expectedItemStatus(): ?GoldItemStatus
    {
        return match ($this) {
            self::WORKSHOP_RETURN_PENDING => GoldItemStatus::PENDING_APPROVAL,
            self::WORKSHOP_RETURN_APPROVED,
            self::TRANSFER_ACCEPTED,
            self::TRANSFER_CANCELLED,
            self::CONSIGNMENT_RECEIVED => GoldItemStatus::AVAILABLE,
            self::TRANSFER_DISPATCH => GoldItemStatus::IN_TRANSIT,
            self::SALE => GoldItemStatus::SOLD,
            self::ITEM_MELTED_SCRAP => GoldItemStatus::MELTED_SCRAP,
            self::CONSIGNMENT_RETURNED => GoldItemStatus::RETURNED_TO_MERCHANT,
            self::SCRAP_RECEIVED,
            self::WORKSHOP_DISPATCH,
            self::WORKSHOP_WASTAGE => null,
        };
    }

    public function isItemOutflow(): bool
    {
        return match ($this) {
            self::SALE,
            self::ITEM_MELTED_SCRAP,
            self::CONSIGNMENT_RETURNED => true,
            default => false,
        };
    }
}
