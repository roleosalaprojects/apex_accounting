<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Enums\HrmsPayrollRunStatus;
use App\Events\Ledger\JournalEntryReversed;
use App\Models\HrmsPayrollRun;

/**
 * Reversing the entry of an imported payroll run (or of its payment) undoes
 * that import: it goes back to the inbox to be imported again or dismissed.
 */
final class ReleaseHrmsRunOnReversal
{
    public function handle(JournalEntryReversed $event): void
    {
        $runs = HrmsPayrollRun::query()->withoutGlobalScopes()
            ->where('company_id', $event->entry->company_id)
            ->whereKey($event->entry->source_id);

        if ($event->entry->source_type === 'hrms.payroll') {
            $runs->where('status', HrmsPayrollRunStatus::Imported->value)->update([
                'status' => HrmsPayrollRunStatus::Pending->value,
                'journal_entry_id' => null,
                'imported_by' => null,
                'imported_at' => null,
            ]);
        } elseif ($event->entry->source_type === 'hrms.payroll.payment') {
            $runs->where('payment_status', 'imported')->update(['payment_status' => 'pending', 'payment_journal_entry_id' => null]);
        }
    }
}
