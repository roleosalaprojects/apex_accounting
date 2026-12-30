<?php

declare(strict_types=1);

use App\Actions\Integration\ImportPosZReading;
use App\Actions\Ledger\PostDraftJournalEntry;
use App\Actions\Receivables\PostCreditMemo;
use App\Actions\Receivables\PostInvoice;
use App\Data\Receivables\CreditMemoData;
use App\Data\Receivables\InvoiceData;
use App\Enums\CompanyRole;
use App\Enums\ItemType;
use App\Enums\TaxpayerType;
use App\Enums\TaxReturnType;
use App\Models\Customer;
use App\Models\Item;
use App\Models\PosZReading;
use App\Models\TaxCode;
use App\Services\Tax\TaxReturnService;

/*
 * The 2551Q taxes a non-VAT store's sales at 3% (NIRC §116), but not its sales
 * of VAT-exempt goods such as rice (§109(1)(A)): §116 reaches only sales that
 * are exempt because the seller is under the ₱3M threshold. Rice is known by
 * its item's VAT-exempt flag on invoices and credit memos, and by the reading's
 * exempt sales from the POS, which takes its share of the day's discounts.
 */
beforeEach(function () {
    $this->company = makeCompany(['taxpayer_type' => TaxpayerType::NonVat]);
    $this->owner = makeUserWithRole($this->company, CompanyRole::Owner);
    $this->customer = Customer::factory()->create(['company_id' => $this->company->id]);
    $this->exempt = TaxCode::query()->where('company_id', $this->company->id)->where('code', 'EXEMPT')->value('id');
    $this->rice = Item::factory()->create([
        'company_id' => $this->company->id, 'sku' => 'RICE-25', 'name' => 'Rice 25kg',
        'type' => ItemType::NonInventory, 'is_vat_exempt_item' => true,
    ]);
    $this->sardines = Item::factory()->create([
        'company_id' => $this->company->id, 'sku' => 'SARD-155', 'name' => 'Sardines 155g',
        'type' => ItemType::NonInventory, 'is_vat_exempt_item' => false,
    ]);
});

/** A line of a non-VAT store's invoice or memo: every line is coded EXEMPT, rice or not. */
function storeLine(?Item $item, string $description, int $amount): array
{
    return ['item_id' => $item?->id, 'description' => $description, 'qty' => '1', 'unit_price' => $amount,
        'tax_code_id' => test()->exempt, 'income_account_id' => account(test()->company, '4100')->id];
}

function storeInvoice(string $date, array $lines): void
{
    app(PostInvoice::class)->handle(InvoiceData::from([
        'company_id' => test()->company->id, 'customer_id' => test()->customer->id, 'invoice_date' => $date, 'lines' => $lines,
    ]));
}

function storeReading(string $date, string $reference, int $nonRice, int $rice, int $discounts, bool $post): void
{
    $reading = PosZReading::factory()->create([
        'company_id' => test()->company->id, 'business_date' => $date, 'reference' => $reference,
        'vatable_sales' => $nonRice, 'vat_amount' => 0, 'exempt_sales' => $rice, 'zero_rated_sales' => 0,
        'discounts' => $discounts, 'tenders' => ['cash' => $nonRice + $rice - $discounts],
    ]);
    if ($post) {
        $draft = app(ImportPosZReading::class)->handle($reading, test()->owner);
        app(PostDraftJournalEntry::class)->handle($draft, test()->owner);
    }
}

function q2PercentageTax(): array
{
    return app(TaxReturnService::class)->compute(test()->company, TaxReturnType::Pct2551Q, 2026, 2);
}

it('leaves rice out of the 3% and keeps every other sale in it', function () {
    // Invoiced: rice, sardines, and a line with no item; only the rice is VAT-exempt goods.
    storeInvoice('2026-05-10', [
        storeLine($this->rice, 'Rice 25kg', 10_000_00),
        storeLine($this->sardines, 'Sardines 155g', 5_000_00),
        storeLine(null, 'Delivery', 1_000_00),
    ]);
    // A posted Z-reading: ₱60,000 non-rice, ₱20,000 rice, ₱1,000 discounts (a quarter of them on rice).
    storeReading('2026-06-20', 'Z-0620', 60_000_00, 20_000_00, 1_000_00, post: true);
    // Returns: one sack of rice and some sardines.
    app(PostCreditMemo::class)->handle(CreditMemoData::from([
        'company_id' => $this->company->id, 'customer_id' => $this->customer->id, 'memo_date' => '2026-06-25',
        'lines' => [storeLine($this->rice, 'Rice 25kg returned', 2_000_00), storeLine($this->sardines, 'Sardines returned', 500_00)],
    ]));

    // Not in this quarter's 3%: a reading still in the inbox, and rice sold in July.
    storeReading('2026-06-21', 'Z-0621', 0, 99_000_00, 0, post: false);
    storeInvoice('2026-07-01', [storeLine($this->rice, 'Rice 25kg', 7_000_00)]);

    $sales = 10_000_00 + 5_000_00 + 1_000_00 + (60_000_00 + 20_000_00 - 1_000_00) - 2_000_00 - 500_00;
    $rice = 10_000_00 + (20_000_00 - 250_00) - 2_000_00;

    expect(q2PercentageTax())->toBe([
        'total_sales' => $sales,
        'exempt_goods' => $rice,
        'gross_receipts' => $sales - $rice,
        'rate' => 0.03,
        'tax_due' => (int) round(($sales - $rice) * 0.03),
    ]);
});

it('taxes a store that sells no rice on all its sales', function () {
    storeInvoice('2026-05-10', [storeLine($this->sardines, 'Sardines 155g', 5_000_00)]);
    storeReading('2026-06-20', 'Z-0620', 50_000_00, 0, 0, post: true);
    // A day with no sales, only a credit customer paying: nothing to share discounts over.
    $collection = PosZReading::factory()->create([
        'company_id' => $this->company->id, 'business_date' => '2026-06-21', 'reference' => 'Z-0621',
        'vatable_sales' => 0, 'vat_amount' => 0, 'exempt_sales' => 0, 'zero_rated_sales' => 0, 'discounts' => 0,
        'tenders' => [], 'collections' => ['cash' => 3_000_00],
    ]);
    app(PostDraftJournalEntry::class)->handle(app(ImportPosZReading::class)->handle($collection, $this->owner), $this->owner);

    expect(q2PercentageTax())->toMatchArray([
        'total_sales' => 55_000_00, 'exempt_goods' => 0, 'gross_receipts' => 55_000_00, 'tax_due' => 1_650_00,
    ]);
});

it('taxes nothing on a day of rice alone, discounts and all', function () {
    storeReading('2026-06-20', 'Z-0620', 0, 10_000_00, 500_00, post: true);

    expect(q2PercentageTax())->toMatchArray([
        'total_sales' => 9_500_00, 'exempt_goods' => 9_500_00, 'gross_receipts' => 0, 'tax_due' => 0,
    ]);
});
