<?php

declare(strict_types=1);

namespace App\Actions\Payables;

use App\Data\Payables\BillData;
use App\Enums\InvoiceStatus;
use App\Models\Bill;
use App\Models\Company;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Payables\BillLineCalculator;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Changes a draft bill before it is approved (maker-checker, §4.2): the
 * header and lines are replaced with the new figures, computed the same
 * way posting will.
 */
final class UpdateDraftBill
{
    public function __construct(
        private readonly BillLineCalculator $calculator,
        private readonly AuditLogger $audit,
    ) {}

    public function handle(Bill $draft, BillData $data, ?User $actor = null): Bill
    {
        return DB::transaction(function () use ($draft, $data, $actor): Bill {
            if ($draft->status !== InvoiceStatus::Draft) {
                throw new RuntimeException('Only a draft bill can be changed; a posted one is corrected with a debit memo or a void.');
            }
            if ($data->lines->count() === 0) {
                throw new RuntimeException('A bill needs at least one line.');
            }
            /** @var Company $company */
            $company = Company::query()->withoutGlobalScopes()->findOrFail($draft->company_id);
            $before = ['total' => $draft->total->minor, 'vendor_id' => $draft->vendor_id];

            $computed = $this->calculator->compute($company, $data);
            $draft->forceFill([
                'vendor_id' => $data->vendor_id,
                'bill_date' => $data->bill_date,
                'due_date' => $data->due_date,
                'pricing_mode' => $data->pricing_mode,
                'vatable_purchases' => $computed['totals']['vatable'],
                'input_vat' => $computed['totals']['input_vat'],
                'exempt_purchases' => $computed['totals']['exempt'],
                'total' => $computed['totals']['total'],
                'memo' => $data->memo,
                'external_reference_no' => $data->external_reference_no,
                'department_id' => $data->department_id,
                'project_id' => $data->project_id,
                'fund_id' => $data->fund_id,
                'branch_id' => $data->branch_id,
            ])->save();

            $draft->lines()->delete();
            foreach ($computed['lines'] as $line) {
                $draft->lines()->create($line['model']);
            }

            $this->audit->record($company->id, 'bill.draft_changed', $draft, $before, ['total' => $draft->total->minor, 'vendor_id' => $draft->vendor_id, 'by' => $actor?->id]);

            return $draft->load('lines');
        });
    }
}
