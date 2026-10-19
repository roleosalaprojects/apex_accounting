<?php

declare(strict_types=1);

namespace App\Filament\Resources\Bills\Pages;

use App\Actions\Payables\UpdateDraftBill;
use App\Data\Payables\BillData;
use App\Filament\Resources\Bills\BillResource;
use App\Filament\Support\DimensionSelects;
use App\Models\Bill;
use App\Models\BillLine;
use App\Models\User;
use App\Support\Currencies;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use RuntimeException;

/**
 * Changes a draft bill awaiting approval (§4.2) through UpdateDraftBill.
 * Only drafts reach this page — the policy refuses everything else.
 */
class EditBill extends EditRecord
{
    protected static string $resource = BillResource::class;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        /** @var Bill $bill */
        $bill = $this->record;
        // Only what the form shows: the money-cast totals on the record are not form state.
        $fields = ['vendor_id', 'bill_date', 'due_date', 'pricing_mode', 'external_reference_no', 'memo'];
        $data = array_map(fn (mixed $value): mixed => $value instanceof \DateTimeInterface ? $value->format('Y-m-d') : $value, array_intersect_key($data, array_flip($fields)))
            + DimensionSelects::ids($bill->getAttributes());
        $data['currency_code'] = Currencies::FUNCTIONAL;
        $data['exchange_rate'] = 1;
        $data['lines'] = $bill->lines()->orderBy('line_no')->get()
            ->map(fn (BillLine $line): array => [
                'item_id' => $line->item_id,
                'description' => $line->description,
                'qty' => (float) $line->qty,
                'unit_price' => $line->unit_price->minor / 100,
                'tax_code_id' => $line->tax_code_id,
                'vat_bucket' => $line->vat_bucket?->value,
                'expense_or_asset_account_id' => $line->expense_or_asset_account_id,
            ] + DimensionSelects::ids($line->getAttributes()))
            ->all();

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var Bill $record */
        /** @var User $actor */
        $actor = Auth::user();

        $lines = array_map(fn (array $line): array => [
            'item_id' => $line['item_id'] ?? null,
            'description' => $line['description'],
            'qty' => (string) $line['qty'],
            'unit_price' => (int) round(((float) $line['unit_price']) * 100),
            'tax_code_id' => (int) $line['tax_code_id'],
            'vat_bucket' => $line['vat_bucket'] ?? null,
            'expense_or_asset_account_id' => (int) $line['expense_or_asset_account_id'],
        ] + DimensionSelects::ids($line), $data['lines']);

        try {
            return app(UpdateDraftBill::class)->handle($record, BillData::from([
                'company_id' => $record->company_id,
                'vendor_id' => (int) $data['vendor_id'],
                'bill_date' => $data['bill_date'],
                'due_date' => $data['due_date'] ?? null,
                'pricing_mode' => $data['pricing_mode'],
                'external_reference_no' => $data['external_reference_no'] ?? null,
                'memo' => $data['memo'] ?? null,
                'purchase_order_id' => $record->purchase_order_id,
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
        return BillResource::getUrl('view', ['record' => $this->record]);
    }
}
