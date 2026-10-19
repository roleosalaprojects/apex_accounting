<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\HasCreator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A receiving report: the part of a purchase order that arrived on one
 * delivery. Commercial paper only — stock and cost move when the bill posts.
 *
 * @property int $id
 * @property int $company_id
 * @property int $purchase_order_id
 * @property string|null $number
 * @property Carbon $receipt_date
 * @property string|null $vendor_reference
 * @property string|null $received_by
 * @property string|null $notes
 * @property int|null $created_by
 */
final class GoodsReceipt extends Model
{
    use BelongsToCompany;
    use HasCreator;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['receipt_date' => 'date'];
    }

    /**
     * @return BelongsTo<PurchaseOrder, $this>
     */
    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class);
    }

    /**
     * @return HasMany<GoodsReceiptLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(GoodsReceiptLine::class);
    }
}
