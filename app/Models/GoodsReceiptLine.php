<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of a receiving report: how much of an ordered line arrived.
 *
 * @property int $id
 * @property int $goods_receipt_id
 * @property int $purchase_order_line_id
 * @property int|null $item_id
 * @property string $description
 * @property string $qty
 */
final class GoodsReceiptLine extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['qty' => 'decimal:4'];
    }

    /**
     * @return BelongsTo<GoodsReceipt, $this>
     */
    public function receipt(): BelongsTo
    {
        return $this->belongsTo(GoodsReceipt::class, 'goods_receipt_id');
    }
}
