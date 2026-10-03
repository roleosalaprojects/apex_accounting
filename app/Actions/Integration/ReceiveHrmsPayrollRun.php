<?php

declare(strict_types=1);

namespace App\Actions\Integration;

use App\Actions\Ledger\ReverseJournalEntry;
use App\Enums\HrmsPayrollRunStatus;
use App\Enums\JournalStatus;
use App\Models\Department;
use App\Models\HrmsDepartmentMap;
use App\Models\HrmsPayrollRun;
use App\Models\JournalEntry;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Stages a validated Charlie HRMS payroll run in the inbox (§14). A newer
 * version of a run replaces the earlier ones: an unposted one is simply
 * superseded (its draft discarded), a posted one is reversed first. Charlie's
 * department codes are remembered, pre-matched to ours by code.
 */
final class ReceiveHrmsPayrollRun
{
    public function __construct(private readonly ReverseJournalEntry $reverse) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public function handle(int $companyId, array $payload, ?User $actor = null): HrmsPayrollRun
    {
        return DB::transaction(function () use ($companyId, $payload, $actor): HrmsPayrollRun {
            $earlier = HrmsPayrollRun::query()->withoutGlobalScopes()
                ->where('company_id', $companyId)->where('run_id', $payload['run_id'])
                ->where('status', '!=', HrmsPayrollRunStatus::Superseded->value)->get();
            foreach ($earlier as $old) {
                $this->supersede($old, (int) $payload['version'], $actor);
            }

            $run = new HrmsPayrollRun;
            $run->forceFill([
                'company_id' => $companyId,
                'run_id' => $payload['run_id'],
                'version' => (int) $payload['version'],
                'reference' => $payload['reference'] ?? ($payload['pay_period']['name'] ?? null),
                'pay_date' => $payload['pay_date'],
                'period_start' => $payload['pay_period']['start'] ?? null,
                'period_end' => $payload['pay_period']['end'] ?? null,
                'schedule' => $payload['pay_period']['schedule'] ?? null,
                'employee_count' => (int) ($payload['employee_count'] ?? 0),
                'amounts' => array_map('intval', (array) $payload['amounts']),
                'breakdown' => $payload['breakdown'],
                'by_department' => $payload['by_department'] ?? [],
                'status' => HrmsPayrollRunStatus::Pending,
                'created_by' => $actor?->id,
            ])->save();

            $this->learnDepartments($run);

            return $run;
        });
    }

    private function supersede(HrmsPayrollRun $old, int $version, ?User $actor): void
    {
        $reason = "Replaced by version {$version} of the payroll run from Charlie HRMS";
        foreach ([$old->journal_entry_id, $old->payment_journal_entry_id] as $entryId) {
            $entry = $entryId === null ? null : JournalEntry::query()->withoutGlobalScopes()->find($entryId);
            if ($entry === null) {
                continue;
            }
            if ($entry->status === JournalStatus::Posted) {
                $this->reverse->handle($entry, $reason, actor: $actor);
            } elseif ($entry->status === JournalStatus::Draft) {
                $entry->lines()->delete();
                $entry->delete();
            }
        }

        $old->refresh()->forceFill(['status' => HrmsPayrollRunStatus::Superseded])->save();
    }

    private function learnDepartments(HrmsPayrollRun $run): void
    {
        foreach ($run->departmentCodes() as $code => $name) {
            $map = HrmsDepartmentMap::query()->withoutGlobalScopes()
                ->firstOrNew(['company_id' => $run->company_id, 'code' => $code]);
            $map->name = $name;
            if (! $map->exists) {
                $map->department_id = Department::query()->withoutGlobalScopes()
                    ->where('company_id', $run->company_id)->where('code', $code)->value('id');
            }
            $map->save();
        }
    }
}
