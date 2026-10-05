<?php

declare(strict_types=1);

namespace App\Actions\Integration;

use App\Actions\Ledger\CreateDraftJournalEntry;
use App\Data\Ledger\JournalEntryData;
use App\Data\Ledger\JournalLineData;
use App\Enums\HrmsPayrollRunStatus;
use App\Models\HrmsLoanEvent;
use App\Models\JournalEntry;
use App\Models\User;
use App\Services\Integration\IntegrationAccountMap;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Spatie\LaravelData\DataCollection;

/**
 * Imports a staged company-loan event (§14) as a balanced DRAFT entry
 * against the bank or cash account the accountant picks: a release pays the
 * advance out (Dr Advances to Employees / Cr bank), a repayment outside
 * payroll brings it back (Dr bank / Cr Advances to Employees). A loan that
 * was already part-repaid before Charlie knew it comes in at what was still
 * owed then.
 */
final class ImportHrmsLoanEvent
{
    public function __construct(
        private readonly IntegrationAccountMap $accounts,
        private readonly CreateDraftJournalEntry $createDraft,
    ) {}

    public function handle(HrmsLoanEvent $event, int $bankAccountId, ?User $actor = null): JournalEntry
    {
        return DB::transaction(function () use ($event, $bankAccountId, $actor): JournalEntry {
            if (! $event->isPending()) {
                throw new RuntimeException('Only a pending loan event can be imported.');
            }

            $advances = $this->accounts->hrms($event->company_id)['employee_advances'];
            $label = trim(($event->loan_type_name ?? 'Loan').' '.($event->reference ?? $event->loan_id)).' — '.$event->employeeLabel();
            $bankMemo = $event->bank_reference ?? $label;
            $amount = $event->bookAmount();

            $lines = $event->isRelease()
                ? [
                    new JournalLineData(account_id: $advances, debit: $amount, memo: 'Released: '.$label),
                    new JournalLineData(account_id: $bankAccountId, credit: $amount, memo: $bankMemo),
                ]
                : [
                    new JournalLineData(account_id: $bankAccountId, debit: $amount, memo: $bankMemo),
                    new JournalLineData(account_id: $advances, credit: $amount, memo: 'Repayment: '.$label),
                ];

            $draft = $this->createDraft->handle(new JournalEntryData(
                company_id: $event->company_id,
                entry_date: $event->event_date->toDateString(),
                memo: ($event->isRelease() ? 'Loan released — ' : 'Loan repayment — ').$label,
                lines: new DataCollection(JournalLineData::class, $lines),
                source_type: 'hrms.loan',
                source_id: $event->id,
                external_reference_no: $event->reference,
                created_by: $actor?->id,
            ));

            $event->forceFill([
                'status' => HrmsPayrollRunStatus::Imported,
                'journal_entry_id' => $draft->id,
                'imported_by' => $actor?->id,
                'imported_at' => now(),
            ])->save();

            return $draft->load('lines');
        });
    }
}
