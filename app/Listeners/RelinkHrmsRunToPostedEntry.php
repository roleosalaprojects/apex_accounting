<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Events\Ledger\DraftJournalEntryPosted;
use App\Models\HrmsPayrollRun;

/**
 * An imported payroll run points at the drafts its import created. Posting a
 * draft replaces it, so point the run at the posted entry instead.
 */
final class RelinkHrmsRunToPostedEntry
{
    public function handle(DraftJournalEntryPosted $event): void
    {
        $column = match ($event->draft->source_type) {
            'hrms.payroll' => 'journal_entry_id',
            'hrms.payroll.payment' => 'payment_journal_entry_id',
            default => null,
        };
        if ($column === null) {
            return;
        }

        HrmsPayrollRun::query()->withoutGlobalScopes()
            ->where('company_id', $event->draft->company_id)
            ->where($column, $event->draft->id)
            ->update([$column => $event->posted->id]);
    }
}
