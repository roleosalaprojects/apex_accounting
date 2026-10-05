<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Which expense account a Charlie HRMS claim category posts to.
 *
 * @property int $id
 * @property int $company_id
 * @property string $code
 * @property string|null $name
 * @property int|null $account_id
 */
final class HrmsCategoryMap extends Model
{
    use BelongsToCompany;

    protected $guarded = [];

    /**
     * @return BelongsTo<Account, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }
}
