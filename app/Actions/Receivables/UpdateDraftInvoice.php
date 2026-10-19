<?php

declare(strict_types=1);

namespace App\Actions\Receivables;

use App\Data\Receivables\InvoiceData;
use App\Enums\InvoiceStatus;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Receivables\InvoiceLineCalculator;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Changes a draft invoice before it is approved (maker-checker, §4.2): the
 * header and lines are replaced with the new figures, computed the same
 * way posting will. Nothing else exists yet — no number, no entry — so
 * there is nothing to reverse.
 */
final class UpdateDraftInvoice
{
    public function __construct(
        private readonly InvoiceLineCalculator $calculator,
        private readonly AuditLogger $audit,
    ) {}

    public function handle(Invoice $draft, InvoiceData $data, ?User $actor = null): Invoice
    {
        return DB::transaction(function () use ($draft, $data, $actor): Invoice {
            if ($draft->status !== InvoiceStatus::Draft) {
                throw new RuntimeException('Only a draft invoice can be changed; a posted one is corrected with a credit memo or a void.');
            }
            if ($data->lines->count() === 0) {
                throw new RuntimeException('An invoice needs at least one line.');
            }
            /** @var Company $company */
            $company = Company::query()->withoutGlobalScopes()->findOrFail($draft->company_id);
            $before = ['total' => $draft->total->minor, 'customer_id' => $draft->customer_id];

            $computed = $this->calculator->compute($company, $data);
            $draft->forceFill([
                'customer_id' => $data->customer_id,
                'invoice_date' => $data->invoice_date,
                'due_date' => $data->due_date,
                'pricing_mode' => $data->pricing_mode,
                'vatable_sales' => $computed['totals']['vatable'],
                'vat_amount' => $computed['totals']['vat'],
                'exempt_sales' => $computed['totals']['exempt'],
                'zero_rated_sales' => $computed['totals']['zero'],
                'total' => $computed['totals']['total'],
                'memo' => $data->memo,
                'department_id' => $data->department_id,
                'project_id' => $data->project_id,
                'fund_id' => $data->fund_id,
                'branch_id' => $data->branch_id,
            ])->save();

            $draft->lines()->delete();
            foreach ($computed['lines'] as $line) {
                $draft->lines()->create($line['model']);
            }

            $this->audit->record($company->id, 'invoice.draft_changed', $draft, $before, ['total' => $draft->total->minor, 'customer_id' => $draft->customer_id, 'by' => $actor?->id]);

            return $draft->load('lines');
        });
    }
}
