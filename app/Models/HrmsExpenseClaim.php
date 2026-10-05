<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\HrmsPayrollRunStatus;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One Charlie HRMS expense claim staged in the integration inbox (§14).
 * Amounts are centavos, as pushed. It becomes a draft journal entry only
 * when an accountant imports it — see App\Actions\Integration\ImportHrmsExpenseClaim.
 *
 * @property int $id
 * @property int $company_id
 * @property string $claim_id
 * @property int $version
 * @property string|null $reference
 * @property Carbon|null $claim_date
 * @property Carbon $approved_on
 * @property string $employee_code
 * @property string|null $employee_name
 * @property string|null $department_code
 * @property string|null $department_name
 * @property int $total
 * @property list<array<string, mixed>> $lines
 * @property HrmsPayrollRunStatus $status
 * @property int|null $journal_entry_id
 * @property array<string, mixed>|null $payment
 * @property string|null $payment_status
 * @property int|null $payment_journal_entry_id
 */
final class HrmsExpenseClaim extends Model
{
    use BelongsToCompany;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'claim_date' => 'date',
            'approved_on' => 'date',
            'version' => 'integer',
            'total' => 'integer',
            'lines' => 'array',
            'payment' => 'array',
            'status' => HrmsPayrollRunStatus::class,
            'imported_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<JournalEntry, $this>
     */
    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    public function isPending(): bool
    {
        return $this->status === HrmsPayrollRunStatus::Pending;
    }

    /** Who claimed it, as shown to the accountant. */
    public function employeeLabel(): string
    {
        return $this->employee_name ?? $this->employee_code;
    }

    /**
     * Charlie's categories on this claim, code => name.
     *
     * @return array<string, string>
     */
    public function categoryCodes(): array
    {
        $codes = [];
        foreach ($this->lines as $line) {
            $codes[(string) $line['category_code']] = (string) ($line['category_name'] ?? $line['category_code']);
        }

        return $codes;
    }
}
