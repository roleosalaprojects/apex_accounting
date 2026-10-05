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
     * The mapping for one of Charlie's department codes; the first time a
     * code is seen it is matched to our department with the same code.
     */
    public static function learn(int $companyId, string $code, ?string $name): self
    {
        $map = self::query()->withoutGlobalScopes()->firstOrNew(['company_id' => $companyId, 'code' => $code]);
        $map->name = $name ?? $map->name;
        if (! $map->exists) {
            $map->department_id = Department::query()->withoutGlobalScopes()
                ->where('company_id', $companyId)->where('code', $code)->value('id');
        }
        $map->save();

        return $map;
    }

    /**
     * @return BelongsTo<Department, $this>
     */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }
}
