<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\HrmsPayrollRunStatus;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One company-loan event from Charlie HRMS staged in the integration inbox
 * (§14): the loan being released, or a repayment recorded outside payroll.
 * Amounts are centavos. It becomes a draft journal entry only when an
 * accountant imports it — see App\Actions\Integration\ImportHrmsLoanEvent.
 *
 * @property int $id
 * @property int $company_id
 * @property string $kind
 * @property string $loan_id
 * @property string $event_key
 * @property string|null $reference
 * @property string|null $loan_type_code
 * @property string|null $loan_type_name
 * @property string|null $employee_code
 * @property string|null $employee_name
 * @property string|null $department_code
 * @property string|null $department_name
 * @property Carbon $event_date
 * @property int $amount
 * @property string|null $method
 * @property string|null $bank_reference
 * @property array<string, mixed>|null $details
 * @property HrmsPayrollRunStatus $status
 * @property int|null $journal_entry_id
 */
final class HrmsLoanEvent extends Model
{
    use BelongsToCompany;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'event_date' => 'date',
            'amount' => 'integer',
            'details' => 'array',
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

    public function isRelease(): bool
    {
        return $this->kind === 'released';
    }

    /** Who the loan belongs to, as shown to the accountant. */
    public function employeeLabel(): string
    {
        return $this->employee_name ?? $this->employee_code ?? '—';
    }
}
