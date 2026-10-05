<?php

declare(strict_types=1);

namespace App\Actions\Integration;

use App\Actions\Ledger\CreateDraftJournalEntry;
use App\Data\Ledger\JournalEntryData;
use App\Data\Ledger\JournalLineData;
use App\Enums\HrmsPayrollRunStatus;
use App\Models\HrmsCategoryMap;
use App\Models\HrmsDepartmentMap;
use App\Models\HrmsExpenseClaim;
use App\Models\JournalEntry;
use App\Models\User;
use App\Services\Integration\IntegrationAccountMap;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Spatie\LaravelData\DataCollection;

/**
 * Imports a staged expense claim (§14) as a balanced DRAFT journal entry:
 * each line to the expense account its category is mapped to, tagged with
 * the claimant's department, against Employee Reimbursements Payable. The
 * category mapping chosen here is remembered for the next claim.
 */
final class ImportHrmsExpenseClaim
{
    public function __construct(
        private readonly IntegrationAccountMap $accounts,
        private readonly CreateDraftJournalEntry $createDraft,
    ) {}

    /**
     * @param  array<string, int|string|null>  $accounts  Charlie category code => expense account id
     * @param  array<string, int|string|null>  $departments  Charlie department code => department id, when chosen
     */
    public function handle(HrmsExpenseClaim $claim, array $accounts = [], ?User $actor = null, array $departments = []): JournalEntry
    {
        return DB::transaction(function () use ($claim, $accounts, $actor, $departments): JournalEntry {
            if (! $claim->isPending()) {
                throw new RuntimeException('Only a pending expense claim can be imported.');
            }

            $expense = $this->remember($claim, $accounts);
            $departmentId = null;
            if ($claim->department_code !== null) {
                $map = HrmsDepartmentMap::learn($claim->company_id, $claim->department_code, $claim->department_name);
                if (array_key_exists($claim->department_code, $departments)) {
                    $chosen = $departments[$claim->department_code];
                    $map->department_id = $chosen === null || $chosen === '' ? null : (int) $chosen;
                    $map->save();
                }
                $departmentId = $map->department_id;
            }

            $lines = [];
            foreach ($claim->lines as $line) {
                $lines[] = new JournalLineData(
                    account_id: $expense[(string) $line['category_code']],
                    debit: (int) $line['amount'],
                    memo: trim(($line['description'] ?? $line['category_name'] ?? $line['category_code']).' — '.$claim->employeeLabel()),
                    department_id: $departmentId,
                );
            }
            $lines[] = new JournalLineData(
                account_id: $this->accounts->hrmsClaims($claim->company_id)['reimbursements_payable'],
                credit: $claim->total,
                memo: 'Reimbursement due to '.$claim->employeeLabel(),
            );

            $draft = $this->createDraft->handle(new JournalEntryData(
                company_id: $claim->company_id,
                entry_date: $claim->approved_on->toDateString(),
                memo: 'Expense claim '.($claim->reference ?? $claim->claim_id).' — '.$claim->employeeLabel(),
                lines: new DataCollection(JournalLineData::class, $lines),
                source_type: 'hrms.claim',
                source_id: $claim->id,
                external_reference_no: $claim->reference,
                created_by: $actor?->id,
            ));

            $claim->forceFill([
                'status' => HrmsPayrollRunStatus::Imported,
                'journal_entry_id' => $draft->id,
                'imported_by' => $actor?->id,
                'imported_at' => now(),
            ])->save();

            return $draft->load('lines');
        });
    }

    /**
     * Saves the accounts chosen and returns category code => account id,
     * refusing a claim whose category still has no account.
     *
     * @param  array<string, int|string|null>  $accounts
     * @return array<string, int>
     */
    private function remember(HrmsExpenseClaim $claim, array $accounts): array
    {
        $resolved = [];
        foreach ($claim->categoryCodes() as $code => $name) {
            $map = HrmsCategoryMap::query()->withoutGlobalScopes()
                ->firstOrNew(['company_id' => $claim->company_id, 'code' => $code], ['name' => $name]);
            if (($accounts[$code] ?? null) !== null && $accounts[$code] !== '') {
                $map->account_id = (int) $accounts[$code];
            }
            if ($map->account_id === null) {
                throw new RuntimeException("Pick an expense account for the category {$code} first.");
            }
            $map->save();
            $resolved[$code] = $map->account_id;
        }

        return $resolved;
    }
}
