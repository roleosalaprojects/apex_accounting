<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The account a company chose for one POS figure (Settings → POS Accounts),
 * overriding the default code in IntegrationAccountMap. No row = the default.
 *
 * @property int $id
 * @property int $company_id
 * @property string $key
 * @property int $account_id
 */
final class PosAccountMap extends Model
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
