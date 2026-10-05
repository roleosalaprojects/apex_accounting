<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Events\Ledger\DraftJournalEntryPosted;
use App\Models\HrmsExpenseClaim;
use App\Models\HrmsLoanEvent;
use App\Models\HrmsPayrollRun;

/**
 * An imported payroll run or expense claim points at the drafts its import
 * created. Posting a draft replaces it, so point the inbox row at the posted
 * entry instead.
 */
final class RelinkHrmsRunToPostedEntry
{
    public function handle(DraftJournalEntryPosted $event): void
    {
        [$model, $column] = match ($event->draft->source_type) {
            'hrms.payroll' => [HrmsPayrollRun::class, 'journal_entry_id'],
            'hrms.payroll.payment' => [HrmsPayrollRun::class, 'payment_journal_entry_id'],
            'hrms.claim' => [HrmsExpenseClaim::class, 'journal_entry_id'],
            'hrms.claim.payment' => [HrmsExpenseClaim::class, 'payment_journal_entry_id'],
            'hrms.loan' => [HrmsLoanEvent::class, 'journal_entry_id'],
            default => [null, null],
        };
        if ($model === null) {
            return;
        }

        $model::query()->withoutGlobalScopes()
            ->where('company_id', $event->draft->company_id)
            ->where($column, $event->draft->id)
            ->update([$column => $event->posted->id]);
    }
}
