<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\HrmsPayrollRunStatus;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One Charlie HRMS payroll run staged in the integration inbox (§14).
 * Amounts are centavos, as pushed. It becomes a draft journal entry only
 * when an accountant imports it — see App\Actions\Integration\ImportHrmsPayrollRun.
 *
 * @property int $id
 * @property int $company_id
 * @property string $run_id
 * @property int $version
 * @property string|null $reference
 * @property Carbon $pay_date
 * @property Carbon|null $period_start
 * @property Carbon|null $period_end
 * @property string|null $schedule
 * @property int $employee_count
 * @property array<string, int> $amounts
 * @property array<string, mixed> $breakdown
 * @property list<array<string, mixed>>|null $by_department
 * @property HrmsPayrollRunStatus $status
 * @property int|null $journal_entry_id
 * @property array<string, mixed>|null $payment
 * @property string|null $payment_status
 * @property int|null $payment_journal_entry_id
 */
final class HrmsPayrollRun extends Model
{
    use BelongsToCompany;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'pay_date' => 'date',
            'period_start' => 'date',
            'period_end' => 'date',
            'version' => 'integer',
            'employee_count' => 'integer',
            'amounts' => 'array',
            'breakdown' => 'array',
            'by_department' => 'array',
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

    /**
     * @return BelongsTo<JournalEntry, $this>
     */
    public function paymentJournalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'payment_journal_entry_id');
    }

    public function isPending(): bool
    {
        return $this->status === HrmsPayrollRunStatus::Pending;
    }

    /**
     * Charlie's department codes on this run, code => name.
     *
     * @return array<string, string>
     */
    public function departmentCodes(): array
    {
        $codes = [];
        foreach ($this->by_department ?? [] as $row) {
            $codes[(string) $row['code']] = (string) ($row['name'] ?? $row['code']);
        }

        return $codes;
    }
}
