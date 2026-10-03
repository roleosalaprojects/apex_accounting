<?php

declare(strict_types=1);

namespace App\Actions\Integration;

use App\Actions\Ledger\CreateDraftJournalEntry;
use App\Data\Ledger\JournalEntryData;
use App\Data\Ledger\JournalLineData;
use App\Enums\HrmsPayrollRunStatus;
use App\Models\HrmsDepartmentMap;
use App\Models\HrmsPayrollRun;
use App\Models\JournalEntry;
use App\Models\User;
use App\Services\Integration\HrmsPayrollMapper;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Spatie\LaravelData\DataCollection;

/**
 * Imports a staged payroll run (§14): the accountant's deliberate choice to
 * bring a payroll into the books. The run becomes a balanced DRAFT journal
 * entry (no GL effect yet) for review and posting through the normal flow.
 * The department mapping chosen here is remembered for the next run.
 */
final class ImportHrmsPayrollRun
{
    public function __construct(
        private readonly HrmsPayrollMapper $mapper,
        private readonly CreateDraftJournalEntry $createDraft,
    ) {}

    /**
     * @param  array<string, int|string|null>  $departments  Charlie department code => department id
     */
    public function handle(HrmsPayrollRun $run, array $departments = [], ?User $actor = null): JournalEntry
    {
        return DB::transaction(function () use ($run, $departments, $actor): JournalEntry {
            if (! $run->isPending()) {
                throw new RuntimeException('Only a pending payroll run can be imported.');
            }

            $draft = $this->createDraft->handle(new JournalEntryData(
                company_id: $run->company_id,
                entry_date: $run->pay_date->toDateString(),
                memo: 'Payroll'.($run->reference !== null ? ' — '.$run->reference : ''),
                lines: new DataCollection(JournalLineData::class, $this->mapper->lines($run, $this->remember($run, $departments))),
                source_type: 'hrms.payroll',
                source_id: $run->id,
                external_reference_no: $run->reference,
                created_by: $actor?->id,
            ));

            $run->forceFill([
                'status' => HrmsPayrollRunStatus::Imported,
                'journal_entry_id' => $draft->id,
                'imported_by' => $actor?->id,
                'imported_at' => now(),
            ])->save();

            return $draft->load('lines');
        });
    }

    /**
     * Saves the choices made and returns the full code => department id map.
     *
     * @param  array<string, int|string|null>  $departments
     * @return array<string, int|null>
     */
    private function remember(HrmsPayrollRun $run, array $departments): array
    {
        $resolved = [];
        foreach ($run->departmentCodes() as $code => $name) {
            $map = HrmsDepartmentMap::query()->withoutGlobalScopes()
                ->firstOrNew(['company_id' => $run->company_id, 'code' => $code], ['name' => $name]);
            if (array_key_exists($code, $departments)) {
                $map->department_id = $departments[$code] === null || $departments[$code] === '' ? null : (int) $departments[$code];
            }
            $map->save();
            $resolved[$code] = $map->department_id;
        }

        return $resolved;
    }
}
