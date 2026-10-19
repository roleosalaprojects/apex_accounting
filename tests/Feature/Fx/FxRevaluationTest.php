<?php

declare(strict_types=1);

use App\Actions\Ledger\PostFxRevaluation;
use App\Actions\Payables\PostBill;
use App\Actions\Receivables\PostInvoice;
use App\Data\Payables\BillData;
use App\Data\Receivables\InvoiceData;
use App\Enums\CompanyRole;
use App\Filament\Pages\Reports\FxRevaluation;
use App\Models\Customer;
use App\Models\ExchangeRate;
use App\Models\JournalEntry;
use App\Models\TaxCode;
use App\Models\Vendor;
use App\Services\Fx\FxRevaluationReport;
use Filament\Facades\Filament;
use Livewire\Livewire;

it('reports unrealized FX gain on an open foreign receivable', function () {
    $company = makeCompany();
    $customer = Customer::factory()->create(['company_id' => $company->id]);
    $actor = makeUserWithRole($company, CompanyRole::Accountant);
    $exempt = TaxCode::query()->where('company_id', $company->id)->where('code', 'EXEMPT')->value('id');
    ExchangeRate::factory()->create(['company_id' => $company->id, 'currency_code' => 'USD', 'rate_date' => '2026-06-30', 'rate' => 58]);

    $invoice = app(PostInvoice::class)->handle(InvoiceData::from([
        'company_id' => $company->id,
        'customer_id' => $customer->id,
        'invoice_date' => '2026-06-15',
        'pricing_mode' => 'vat_exclusive',
        'lines' => [[
            'description' => 'Export sale',
            'qty' => '1',
            'unit_price' => 56_000_00,
            'tax_code_id' => $exempt,
            'income_account_id' => account($company, '4100')->id,
        ]],
    ]), $actor);
    $invoice->update(['currency_code' => 'USD', 'exchange_rate' => 56, 'foreign_total' => 1_000_00]);

    $r = app(FxRevaluationReport::class)->build($company->id, '2026-06-30');

    // $1,000 o/s × 58 = ₱58,000 revalued vs ₱56,000 booked → +₱2,000 unrealized gain
    expect($r['total_unrealized'])->toBe(2_000_00)
        ->and($r['rows'][0]['type'])->toBe('AR')
        ->and($r['rows'][0]['foreign_outstanding'])->toBe(1_000_00)
        ->and($r['rows'][0]['revalued'])->toBe(58_000_00);
});

it('renders the FX revaluation page', function () {
    $company = makeCompany();
    $this->actingAs(makeUserWithRole($company, CompanyRole::Owner));
    Filament::setTenant($company);

    Livewire::test(FxRevaluation::class)->set('asOf', '2026-06-30')->assertOk();
});

it('posts the revaluation as an auto-reversing entry against FX gain/loss, once per date', function () {
    $company = makeCompany();
    $customer = Customer::factory()->create(['company_id' => $company->id]);
    $vendor = Vendor::factory()->create(['company_id' => $company->id]);
    $actor = makeUserWithRole($company, CompanyRole::Accountant);
    $exempt = TaxCode::query()->where('company_id', $company->id)->where('code', 'EXEMPT')->value('id');
    ExchangeRate::factory()->create(['company_id' => $company->id, 'currency_code' => 'USD', 'rate_date' => '2026-06-30', 'rate' => 58]);

    $invoice = app(PostInvoice::class)->handle(InvoiceData::from([
        'company_id' => $company->id, 'customer_id' => $customer->id, 'invoice_date' => '2026-06-15', 'pricing_mode' => 'vat_exclusive',
        'lines' => [['description' => 'Export sale', 'qty' => '1', 'unit_price' => 56_000_00, 'tax_code_id' => $exempt, 'income_account_id' => account($company, '4100')->id]],
    ]), $actor);
    $invoice->update(['currency_code' => 'USD', 'exchange_rate' => 56, 'foreign_total' => 1_000_00]);
    $bill = app(PostBill::class)->handle(BillData::from([
        'company_id' => $company->id, 'vendor_id' => $vendor->id, 'bill_date' => '2026-06-20',
        'lines' => [['description' => 'Imported parts', 'qty' => '1', 'unit_price' => 28_500_00, 'tax_code_id' => $exempt, 'expense_or_asset_account_id' => account($company, '6400')->id]],
    ]), $actor);
    $bill->update(['currency_code' => 'USD', 'exchange_rate' => 57, 'foreign_total' => 500_00]);

    // AR: $1,000 × (58 − 56) = +₱2,000 gain. AP: $500 × (58 − 57) = ₱500 more owed → loss. Net +₱1,500.
    $result = app(PostFxRevaluation::class)->handle($company, '2026-06-30', $actor);
    $entry = $result['entry']->fresh()->load('lines');

    expect($result['total_unrealized'])->toBe(1_500_00)
        ->and($entry->entry_date->toDateString())->toBe('2026-06-30')
        ->and($entry->source_type)->toBe('fx.revaluation')
        ->and($entry->lines->firstWhere('account_id', account($company, '1200')->id)->debit->minor)->toBe(2_000_00)
        ->and($entry->lines->firstWhere('account_id', account($company, '1200')->id)->partner_id)->toBe($customer->id)
        ->and($entry->lines->firstWhere('account_id', account($company, '2100')->id)->credit->minor)->toBe(500_00)
        ->and($entry->lines->firstWhere('account_id', account($company, '4950')->id)->credit->minor)->toBe(1_500_00)
        ->and($result['reversal']->entry_date->toDateString())->toBe('2026-07-01')
        ->and($result['reversal']->reversal_of_id)->toBe($entry->id);

    // The invoice and bill still carry their booked amounts: the sub-ledger is untouched.
    expect($invoice->fresh()->outstanding())->toBe(56_000_00)->and($bill->fresh()->outstanding())->toBe(28_500_00);

    expect(fn () => app(PostFxRevaluation::class)->handle($company, '2026-06-30', $actor))->toThrow(RuntimeException::class, 'already');
    expect(fn () => app(PostFxRevaluation::class)->handle($company, '2026-05-31', $actor))->toThrow(RuntimeException::class, 'nothing to revalue');
    expect(JournalEntry::query()->where('source_type', 'fx.revaluation')->whereNull('reversal_of_id')->count())->toBe(1);
});

it('posts the revaluation from the report page, and only for someone who may post', function () {
    $company = makeCompany();
    $customer = Customer::factory()->create(['company_id' => $company->id]);
    $owner = makeUserWithRole($company, CompanyRole::Owner);
    $exempt = TaxCode::query()->where('company_id', $company->id)->where('code', 'EXEMPT')->value('id');
    ExchangeRate::factory()->create(['company_id' => $company->id, 'currency_code' => 'USD', 'rate_date' => '2026-06-30', 'rate' => 58]);
    $invoice = app(PostInvoice::class)->handle(InvoiceData::from([
        'company_id' => $company->id, 'customer_id' => $customer->id, 'invoice_date' => '2026-06-15', 'pricing_mode' => 'vat_exclusive',
        'lines' => [['description' => 'Export sale', 'qty' => '1', 'unit_price' => 56_000_00, 'tax_code_id' => $exempt, 'income_account_id' => account($company, '4100')->id]],
    ]), $owner);
    $invoice->update(['currency_code' => 'USD', 'exchange_rate' => 56, 'foreign_total' => 1_000_00]);

    $this->actingAs(makeUserWithRole($company, CompanyRole::Viewer));
    Filament::setTenant($company);
    Livewire::test(FxRevaluation::class)->set('asOf', '2026-06-30')->assertActionHidden('post');

    $this->actingAs($owner);
    Livewire::test(FxRevaluation::class)->set('asOf', '2026-06-30')
        ->assertActionVisible('post')->assertActionEnabled('post')
        ->callAction('post')
        ->assertNotified()
        ->assertActionDisabled('post');

    expect(JournalEntry::query()->where('source_type', 'fx.revaluation')->whereNull('reversal_of_id')->sole()->total_debits->minor)->toBe(2_000_00);
});
