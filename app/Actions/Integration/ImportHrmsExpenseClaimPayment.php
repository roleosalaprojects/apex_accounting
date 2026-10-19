<?php

declare(strict_types=1);

namespace App\Actions\Integration;

use App\Actions\Ledger\CreateDraftJournalEntry;
use App\Data\Ledger\JournalEntryData;
use App\Data\Ledger\JournalLineData;
use App\Enums\HrmsInboxStatus;
use App\Models\HrmsExpenseClaim;
use App\Models\JournalEntry;
use App\Models\User;
use App\Services\Integration\IntegrationAccountMap;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Spatie\LaravelData\DataCollection;

/**
 * Imports the reimbursement of an expense claim (§14) as a DRAFT entry that
 * clears Employee Reimbursements Payable against the bank or cash account
 * the accountant picks.
 */
final class ImportHrmsExpenseClaimPayment
{
    public function __construct(
        private readonly IntegrationAccountMap $accounts,
        private readonly CreateDraftJournalEntry $createDraft,
    ) {}

    public function handle(HrmsExpenseClaim $claim, int $bankAccountId, ?User $actor = null): JournalEntry
    {
        return DB::transaction(function () use ($claim, $bankAccountId, $actor): JournalEntry {
            if ($claim->payment === null || $claim->payment_status !== 'pending') {
                throw new RuntimeException('This claim has no reimbursement waiting to be imported.');
            }
            if ($claim->status !== HrmsInboxStatus::Imported) {
                throw new RuntimeException('Import the claim itself first, so the reimbursement is owed before it is paid.');
            }

            $amount = (int) $claim->payment['amount'];
            $label = ($claim->reference ?? $claim->claim_id).' — '.$claim->employeeLabel();

            $draft = $this->createDraft->handle(new JournalEntryData(
                company_id: $claim->company_id,
                entry_date: (string) $claim->payment['paid_on'],
                memo: 'Expense claim reimbursed '.$label,
                lines: new DataCollection(JournalLineData::class, [
                    new JournalLineData(account_id: $this->accounts->hrmsClaims($claim->company_id)['reimbursements_payable'], debit: $amount, memo: 'Reimbursed '.$label),
                    new JournalLineData(account_id: $bankAccountId, credit: $amount, memo: (string) ($claim->payment['bank_reference'] ?? $label)),
                ]),
                source_type: 'hrms.claim.payment',
                source_id: $claim->id,
                external_reference_no: $claim->payment['bank_reference'] ?? $claim->reference,
                created_by: $actor?->id,
            ));

            $claim->forceFill(['payment_status' => 'imported', 'payment_journal_entry_id' => $draft->id])->save();

            return $draft->load('lines');
        });
    }
}
