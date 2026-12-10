<?php

namespace App\Models;

use App\Enums\GoldItemStatus;
use App\Enums\InventoryLocationType;
use App\Enums\OwnershipType;
use App\Exceptions\InventoryException;
use App\Models\Concerns\BelongsToShop;
use App\Models\Concerns\GeneratesUuid;
use App\Support\Tenancy\OperatingContext;
use Database\Factories\GoldItemFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class GoldItem extends Model
{
    use BelongsToShop;
    use GeneratesUuid;

    /** @use HasFactory<GoldItemFactory> */
    use HasFactory;

    use SoftDeletes;

    protected $fillable = [
        'uuid',
        'shop_id',
        'code',
        'name',
        'karat',
        'weight_mg',
        'price_piasters',
        'ownership_type',
        'status',
        'location_type',
        'branch_id',
        'in_transit_transfer_id',
        'source_scrap_lot_id',
        'workshop_order_id',
        'workshop_receipt_id',
        'consignment_receipt_id',
        'merchant_id',
        'merchant_code',
        'merchant_name',
        'consignment_settlement_status',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'shop_id' => 'integer',
            'karat' => 'integer',
            'weight_mg' => 'integer',
            'price_piasters' => 'integer',
            'ownership_type' => OwnershipType::class,
            'status' => GoldItemStatus::class,
            'location_type' => InventoryLocationType::class,
            'branch_id' => 'integer',
            'in_transit_transfer_id' => 'integer',
            'source_scrap_lot_id' => 'integer',
            'workshop_order_id' => 'integer',
            'workshop_receipt_id' => 'integer',
            'consignment_receipt_id' => 'integer',
            'merchant_id' => 'integer',
            'created_by' => 'integer',
        ];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function inTransitTransfer(): BelongsTo
    {
        return $this->belongsTo(BranchTransfer::class, 'in_transit_transfer_id');
    }

    public function sourceScrapLot(): BelongsTo
    {
        return $this->belongsTo(ScrapGoldLot::class, 'source_scrap_lot_id');
    }

    public function workshopOrder(): BelongsTo
    {
        return $this->belongsTo(WorkshopOrder::class);
    }

    public function workshopReceipt(): BelongsTo
    {
        return $this->belongsTo(WorkshopReceipt::class);
    }

    public function consignmentReceipt(): BelongsTo
    {
        return $this->belongsTo(ConsignmentReceipt::class);
    }

    public function merchant(): BelongsTo
    {
        return $this->belongsTo(Merchant::class);
    }

    public function movements(): HasMany
    {
        return $this->hasMany(InventoryMovement::class);
    }

    public function invoiceItem(): HasOne
    {
        return $this->hasOne(InvoiceItem::class);
    }

    public function isShopOwned(): bool
    {
        return $this->ownership_type === OwnershipType::SHOP_OWNED;
    }

    public function isConsignment(): bool
    {
        return $this->ownership_type === OwnershipType::CONSIGNMENT;
    }

    public function assertAvailableForSaleOrTransfer(?OperatingContext $context = null): void
    {
        if ($this->status === GoldItemStatus::PENDING_APPROVAL) {
            throw InventoryException::itemPendingApproval($this->code);
        }

        if ($this->status === GoldItemStatus::IN_TRANSIT) {
            throw InventoryException::itemInTransit($this->code);
        }

        if ($this->status !== GoldItemStatus::AVAILABLE) {
            throw InventoryException::itemNotAvailable($this->code, $this->status->value);
        }

        if ($context !== null) {
            if ((int) $this->shop_id !== $context->shopId) {
                throw InventoryException::itemNotAvailable($this->code, $this->status->value);
            }

            if ($context->hasBranches) {
                if ($this->location_type !== InventoryLocationType::BRANCH || (int) $this->branch_id !== (int) $context->branchId) {
                    throw InventoryException::itemNotAvailable($this->code, 'wrong_location');
                }
            } elseif ($this->location_type !== InventoryLocationType::SHOP || $this->branch_id !== null) {
                throw InventoryException::itemNotAvailable($this->code, 'wrong_location');
            }
        }
    }
}
