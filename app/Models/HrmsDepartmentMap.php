<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Which of this company's departments a Charlie HRMS department code posts to.
 *
 * @property int $id
 * @property int $company_id
 * @property string $code
 * @property string|null $name
 * @property int|null $department_id
 */
final class HrmsDepartmentMap extends Model
{
    use BelongsToCompany;

    protected $guarded = [];

    /**
     * @return BelongsTo<Department, $this>
     */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }
}
