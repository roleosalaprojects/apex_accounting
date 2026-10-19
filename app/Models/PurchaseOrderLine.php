<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Quantity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A line on a purchase order. Mirrors BillLineData so conversion is a direct map.
 *
 * @property int $id
 * @property int $purchase_order_id
 * @property int|null $item_id
 * @property string $description
 * @property string $qty
 * @property int $unit_price
 * @property int $tax_code_id
 * @property int $expense_account_id
 * @property string|null $vat_bucket
 * @property string $received_qty
 * @property string $billed_qty
 */
final class PurchaseOrderLine extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'qty' => 'decimal:4',
            'received_qty' => 'decimal:4',
            'billed_qty' => 'decimal:4',
            'unit_price' => 'integer',
        ];
    }

    /** Units (×10,000) ordered but not yet received. */
    public function unitsToReceive(): int
    {
        return Quantity::toUnits($this->qty) - Quantity::toUnits($this->received_qty);
    }

    /** Units received that no bill covers yet — what the next bill should start from. */
    public function unitsReceivedUnbilled(): int
    {
        return max(0, Quantity::toUnits($this->received_qty) - Quantity::toUnits($this->billed_qty));
    }

    /** Units (×10,000) ordered but not yet billed. */
    public function unitsToBill(): int
    {
        return Quantity::toUnits($this->qty) - Quantity::toUnits($this->billed_qty);
    }

    /**
     * @return BelongsTo<PurchaseOrder, $this>
     */
    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class);
    }
}
