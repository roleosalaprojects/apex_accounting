<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Enums\HrmsPayrollRunStatus;
use App\Events\Ledger\JournalEntryReversed;
use App\Models\HrmsExpenseClaim;
use App\Models\HrmsLoanEvent;
use App\Models\HrmsPayrollRun;

/**
 * Reversing the entry of an imported payroll run or expense claim (or of its
 * payment) undoes that import: it goes back to the inbox to be imported
 * again or dismissed.
 */
final class ReleaseHrmsRunOnReversal
{
    public function handle(JournalEntryReversed $event): void
    {
        [$model, $payment] = match ($event->entry->source_type) {
            'hrms.payroll' => [HrmsPayrollRun::class, false],
            'hrms.payroll.payment' => [HrmsPayrollRun::class, true],
            'hrms.claim' => [HrmsExpenseClaim::class, false],
            'hrms.claim.payment' => [HrmsExpenseClaim::class, true],
            'hrms.loan' => [HrmsLoanEvent::class, false],
            default => [null, false],
        };
        if ($model === null) {
            return;
        }

        $rows = $model::query()->withoutGlobalScopes()
            ->where('company_id', $event->entry->company_id)
            ->whereKey($event->entry->source_id);

        if ($payment) {
            $rows->where('payment_status', 'imported')->update(['payment_status' => 'pending', 'payment_journal_entry_id' => null]);

            return;
        }

        $rows->where('status', HrmsPayrollRunStatus::Imported->value)->update([
            'status' => HrmsPayrollRunStatus::Pending->value,
            'journal_entry_id' => null,
            'imported_by' => null,
            'imported_at' => null,
        ]);
    }
}
