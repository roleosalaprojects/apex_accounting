<?php

declare(strict_types=1);

namespace App\Actions\Integration;

use App\Actions\Ledger\CreateDraftJournalEntry;
use App\Data\Ledger\JournalEntryData;
use App\Data\Ledger\JournalLineData;
use App\Enums\HrmsInboxStatus;
use App\Models\HrmsPayrollRun;
use App\Models\JournalEntry;
use App\Models\User;
use App\Services\Integration\HrmsPayrollMapper;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Spatie\LaravelData\DataCollection;

/**
 * Imports the "paid" event of a payroll run (§14) as a DRAFT entry that
 * clears salaries payable against the bank or cash account the accountant
 * picks.
 */
final class ImportHrmsPayrollPayment
{
    public function __construct(
        private readonly HrmsPayrollMapper $mapper,
        private readonly CreateDraftJournalEntry $createDraft,
    ) {}

    public function handle(HrmsPayrollRun $run, int $bankAccountId, ?User $actor = null): JournalEntry
    {
        return DB::transaction(function () use ($run, $bankAccountId, $actor): JournalEntry {
            if ($run->payment === null || $run->payment_status !== 'pending') {
                throw new RuntimeException('This run has no payment waiting to be imported.');
            }
            if ($run->status !== HrmsInboxStatus::Imported) {
                throw new RuntimeException('Import the payroll run itself first, so the net pay is owed before it is paid.');
            }

            $draft = $this->createDraft->handle(new JournalEntryData(
                company_id: $run->company_id,
                entry_date: (string) $run->payment['paid_on'],
                memo: 'Payroll paid'.($run->reference !== null ? ' — '.$run->reference : ''),
                lines: new DataCollection(JournalLineData::class, $this->mapper->paymentLines($run, $bankAccountId)),
                source_type: 'hrms.payroll.payment',
                source_id: $run->id,
                external_reference_no: $run->payment['bank_reference'] ?? $run->reference,
                created_by: $actor?->id,
            ));

            $run->forceFill(['payment_status' => 'imported', 'payment_journal_entry_id' => $draft->id])->save();

            return $draft->load('lines');
        });
    }
}
