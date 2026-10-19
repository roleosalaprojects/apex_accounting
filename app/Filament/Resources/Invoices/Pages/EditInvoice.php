<?php

declare(strict_types=1);

namespace App\Filament\Resources\Invoices\Pages;

use App\Actions\Receivables\UpdateDraftInvoice;
use App\Data\Receivables\InvoiceData;
use App\Filament\Resources\Invoices\InvoiceResource;
use App\Filament\Support\DimensionSelects;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\User;
use App\Support\Currencies;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use RuntimeException;

/**
 * Changes a draft invoice awaiting approval (§4.2) through UpdateDraftInvoice.
 * Only drafts reach this page — the policy refuses everything else.
 */
class EditInvoice extends EditRecord
{
    protected static string $resource = InvoiceResource::class;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        /** @var Invoice $invoice */
        $invoice = $this->record;
        // Only what the form shows: the money-cast totals on the record are not form state.
        $fields = ['customer_id', 'invoice_date', 'due_date', 'pricing_mode', 'memo'];
        $data = array_map(fn (mixed $value): mixed => $value instanceof \DateTimeInterface ? $value->format('Y-m-d') : $value, array_intersect_key($data, array_flip($fields)))
            + DimensionSelects::ids($invoice->getAttributes());
        $data['currency_code'] = Currencies::FUNCTIONAL;
        $data['exchange_rate'] = 1;
        $data['lines'] = $invoice->lines()->orderBy('line_no')->get()
            ->map(fn (InvoiceLine $line): array => [
                'item_id' => $line->item_id,
                'description' => $line->description,
                'qty' => (float) $line->qty,
                'unit_price' => $line->unit_price->minor / 100,
                'tax_code_id' => $line->tax_code_id,
                'income_account_id' => $line->income_account_id,
            ] + DimensionSelects::ids($line->getAttributes()))
            ->all();

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var Invoice $record */
        /** @var User $actor */
        $actor = Auth::user();

        $lines = array_map(fn (array $line): array => [
            'item_id' => $line['item_id'] ?? null,
            'description' => $line['description'],
            'qty' => (string) $line['qty'],
            'unit_price' => (int) round(((float) $line['unit_price']) * 100),
            'tax_code_id' => (int) $line['tax_code_id'],
            'income_account_id' => (int) $line['income_account_id'],
        ] + DimensionSelects::ids($line), $data['lines']);

        try {
            return app(UpdateDraftInvoice::class)->handle($record, InvoiceData::from([
                'company_id' => $record->company_id,
                'customer_id' => (int) $data['customer_id'],
                'invoice_date' => $data['invoice_date'],
                'due_date' => $data['due_date'] ?? null,
                'pricing_mode' => $data['pricing_mode'],
                'memo' => $data['memo'] ?? null,
                'sales_order_id' => $record->sales_order_id,
                'lines' => $lines,
            ] + DimensionSelects::ids($data)), $actor);
        } catch (RuntimeException $e) {
            Notification::make()->danger()->title('Could not change the draft')->body($e->getMessage())->send();
            throw new Halt;
        }
    }

    protected function getSavedNotificationTitle(): ?string
    {
        return 'Draft changed — it still needs approval';
    }

    protected function getRedirectUrl(): string
    {
        return InvoiceResource::getUrl('view', ['record' => $this->record]);
    }
}
