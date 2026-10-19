<?php

declare(strict_types=1);

use App\Actions\Payables\VoidBill;
use App\Enums\CompanyRole;
use App\Enums\InvoiceStatus;
use App\Filament\Resources\PurchaseOrders\Pages\ListPurchaseOrders;
use App\Filament\Resources\PurchaseOrders\Pages\ViewPurchaseOrder;
use App\Filament\Resources\PurchaseOrders\RelationManagers\ReceiptsRelationManager;
use App\Models\GoodsReceipt;
use App\Models\PurchaseOrder;
use App\Models\TaxCode;
use App\Models\Vendor;
use App\Services\Printing\PrintReceivingReport;
use App\Services\Purchasing\PurchaseOrderService;
use App\Support\Rbac\RbacRegistry;
use Filament\Facades\Filament;
use Livewire\Livewire;

beforeEach(function () {
    $this->company = makeCompany();
    $this->vendor = Vendor::factory()->create(['company_id' => $this->company->id]);
    $this->actor = makeUserWithRole($this->company, CompanyRole::Accountant);
    $this->taxCode = TaxCode::query()->withoutGlobalScopes()
        ->where('company_id', $this->company->id)->where('code', 'EXEMPT')->firstOrFail();
    $this->expense = account($this->company, '6300');
});

function makePurchaseOrderWithLine($test): PurchaseOrder
{
    $po = PurchaseOrder::factory()->create([
        'company_id' => $test->company->id,
        'vendor_id' => $test->vendor->id,
        'order_date' => '2026-03-01',
        'pricing_mode' => 'vat_exclusive',
    ]);
    $po->lines()->create([
        'description' => 'Office supplies',
        'qty' => '1',
        'unit_price' => 1000_00,
        'tax_code_id' => $test->taxCode->id,
        'expense_account_id' => $test->expense->id,
    ]);

    return $po->fresh();
}

it('converts a purchase order into a posted bill', function () {
    $po = makePurchaseOrderWithLine($this);

    $bill = app(PurchaseOrderService::class)->convertToBill($po, $this->actor);

    expect($bill->status)->toBe(InvoiceStatus::Posted)
        ->and($bill->total->minor)->toBe(1000_00)   // EXEMPT → no VAT added
        ->and($po->fresh()->bill_id)->toBe($bill->id)
        ->and($po->fresh()->status)->toBe('billed');
});

it('refuses to bill the same order twice', function () {
    $po = makePurchaseOrderWithLine($this);
    app(PurchaseOrderService::class)->convertToBill($po, $this->actor);

    expect(fn () => app(PurchaseOrderService::class)->convertToBill($po->fresh(), $this->actor))
        ->toThrow(RuntimeException::class);
});

it('gates purchase orders to bill.manage roles', function () {
    $viewer = makeUserWithRole($this->company, CompanyRole::Viewer);

    expect($this->actor->hasCompanyPermission($this->company->id, RbacRegistry::BILL_MANAGE))->toBeTrue()
        ->and($viewer->hasCompanyPermission($this->company->id, RbacRegistry::BILL_MANAGE))->toBeFalse();
});

it('renders the purchase orders list page', function () {
    $this->actingAs(makeUserWithRole($this->company, CompanyRole::Owner));
    Filament::setTenant($this->company);

    Livewire::test(ListPurchaseOrders::class)->assertOk();
});

it('bills a purchase order in parts, tracking what each bill covered', function () {
    $po = makePurchaseOrderWithLine($this);
    $po->lines()->first()->update(['qty' => '10']);
    $po->update(['status' => 'sent']);
    $line = $po->fresh()->lines->first();
    $service = app(PurchaseOrderService::class);

    $first = $service->bill($po->fresh(), [$line->id => '4'], $this->actor, '2026-03-05');
    expect($first->total->minor)->toBe(4 * 1000_00)
        ->and($first->purchase_order_id)->toBe($po->id)
        ->and($line->fresh()->billed_qty)->toBe('4.0000')
        ->and($po->fresh()->status)->toBe('partially_billed');

    expect(fn () => $service->bill($po->fresh(), [$line->id => '7'], $this->actor))->toThrow(RuntimeException::class, 'only 6');

    $rest = $service->convertToBill($po->fresh(), $this->actor);
    expect($rest->total->minor)->toBe(6 * 1000_00)
        ->and($po->fresh()->status)->toBe('billed')
        ->and($po->fresh()->bills()->count())->toBe(2)
        ->and(fn () => $service->convertToBill($po->fresh(), $this->actor))->toThrow(RuntimeException::class);
});

it('gives the quantities back to the order when a bill raised from it is voided', function () {
    $po = makePurchaseOrderWithLine($this);
    $po->lines()->first()->update(['qty' => '10']);
    $line = $po->fresh()->lines->first();
    $service = app(PurchaseOrderService::class);

    $bill = $service->bill($po->fresh(), [$line->id => '10'], $this->actor, '2026-03-05');
    expect($po->fresh()->status)->toBe('billed');

    app(VoidBill::class)->handle($bill, 'Duplicate', $this->actor);

    expect($line->fresh()->billed_qty)->toBe('0.0000')
        ->and($po->fresh()->status)->toBe('sent');
});

it('receives an order in parts on numbered receiving reports, and bills what arrived', function () {
    $po = makePurchaseOrderWithLine($this);
    $po->lines()->create(['description' => 'Toner', 'qty' => '10', 'unit_price' => 500_00, 'tax_code_id' => $this->taxCode->id, 'expense_account_id' => $this->expense->id]);
    $po = $po->fresh();
    [$supplies, $toner] = $po->lines->all();
    $service = app(PurchaseOrderService::class);

    $first = $service->receive($po, [$toner->id => '6'], '2026-03-03', 'SI-4471', 'M. Reyes', null, $this->actor);
    expect($first->number)->toBe('RR-2026-000001')
        ->and($first->lines)->toHaveCount(1)
        ->and($first->vendor_reference)->toBe('SI-4471')
        ->and($toner->fresh()->received_qty)->toBe('6.0000')
        ->and($po->fresh()->status)->toBe('partially_received')
        ->and($service->suggestedBillQuantities($po->fresh()))->toBe([$toner->id => '6']);

    // Nothing arrives twice: 4 remain.
    expect(fn () => $service->receive($po->fresh(), [$toner->id => '5'], '2026-03-04'))->toThrow(RuntimeException::class, 'only 4');

    $bill = $service->bill($po->fresh(), [$toner->id => '6'], $this->actor, '2026-03-03');
    expect($bill->total->minor)->toBe(6 * 500_00)->and($po->fresh()->status)->toBe('partially_billed');

    $service->receive($po->fresh(), [$toner->id => '4', $supplies->id => '1'], '2026-03-10');
    expect($service->suggestedBillQuantities($po->fresh()))->toBe([$supplies->id => '1', $toner->id => '4'])
        ->and($po->fresh()->receipts()->count())->toBe(2)
        ->and(app(PrintReceivingReport::class)->render($first))->toStartWith('%PDF');

    // Before anything is received the bill starts from the whole open order; receiving all of it says so.
    $fresh = makePurchaseOrderWithLine($this);
    expect($service->suggestedBillQuantities($fresh))->toBe([$fresh->lines->first()->id => '1']);
    $service->receive($fresh, [$fresh->lines->first()->id => '1'], '2026-03-12');
    expect($fresh->fresh()->status)->toBe('received');
});

it('shows a purchase order page with its receiving reports and bills, and receives from it', function () {
    $po = makePurchaseOrderWithLine($this);
    $this->actingAs($this->actor);
    Filament::setTenant($this->company);

    Livewire::test(ViewPurchaseOrder::class, ['record' => $po->getRouteKey()])
        ->assertSee('Office supplies')
        ->assertActionVisible('receive')
        ->callAction('receive', ['receipt_date' => '2026-03-05', 'received_by' => 'M. Reyes', 'qty' => [$po->lines->first()->id => '1']])
        ->assertNotified();

    expect(GoodsReceipt::query()->count())->toBe(1)
        ->and($po->fresh()->lines->first()->received_qty)->toBe('1.0000');

    Livewire::test(ViewPurchaseOrder::class, ['record' => $po->getRouteKey()])->assertActionHidden('receive');
    Livewire::test(ReceiptsRelationManager::class, ['ownerRecord' => $po->fresh(), 'pageClass' => ViewPurchaseOrder::class])
        ->assertCanSeeTableRecords(GoodsReceipt::query()->get())
        ->assertSee('RR-2026-000001');
});
