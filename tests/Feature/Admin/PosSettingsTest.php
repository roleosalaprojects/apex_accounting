<?php

declare(strict_types=1);

use App\Enums\AccountSubtype;
use App\Enums\CompanyRole;
use App\Enums\TaxpayerType;
use App\Filament\Pages\PosAccounts;
use App\Filament\Pages\Tenancy\EditCompanyProfile;
use App\Filament\Resources\PosZReadings\Pages\ListPosZReadings;
use App\Models\Account;
use App\Models\PosAccountMap;
use App\Models\PosZReading;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Livewire\Livewire;

/*
 * The accountant's side of the Apex POS link: the accounts a store's days
 * post to, the company's own limit on unexplained differences, and an inbox
 * whose details show which terminal and cashier a reading came from.
 */
beforeEach(function () {
    $this->company = makeCompany(['taxpayer_type' => TaxpayerType::NonVat]);
    $this->owner = makeUserWithRole($this->company, CompanyRole::Owner);
    $this->actingAs($this->owner);
    Filament::setTenant($this->company);
});

it('gives every new company the accounts a store day needs', function () {
    $expect = [
        '1210' => AccountSubtype::OtherCurrentAsset,   // POS credit customers
        '2270' => AccountSubtype::OtherCurrentLiability, // gift certificates outstanding
        '4400' => AccountSubtype::Income,              // sales discounts
        '6960' => AccountSubtype::OtherExpense,        // POS rounding & variance
        '6970' => AccountSubtype::OtherExpense,        // cash short & over
    ];

    foreach ($expect as $code => $subtype) {
        $account = account($this->company, (string) $code);
        expect($account->subtype)->toBe($subtype)
            ->and($account->isControl())->toBeFalse();
    }
});

it('names a non-VAT company\'s chart for a store, not for the demo company', function () {
    expect(account($this->company, '4100')->name)->toBe('Sales — Exempt Goods')
        ->and(account($this->company, '4200')->name)->toBe('Sales — Non-exempt Goods')
        ->and(Account::query()->where('name', 'like', '%Rice%')->orWhere('name', 'like', '%POS Hardware%')->count())->toBe(0);

    $vat = makeCompany();
    expect(account($vat, '4100')->name)->toBe('Sales — Rice (VAT-Exempt)');
});

it('lets the owner point a POS figure at another account, and back to the default', function () {
    $gcash = Account::query()->create([
        'company_id' => $this->company->id, 'code' => '1130', 'name' => 'GCash Wallet',
        'type' => AccountSubtype::Bank->type(), 'subtype' => AccountSubtype::Bank,
        'normal_balance' => AccountSubtype::Bank->normalBalance(), 'is_active' => true,
    ]);

    Livewire::test(PosAccounts::class)
        ->assertSee('1120 — Cash in Bank')   // the default it would use
        ->fillForm(['ewallet' => $gcash->id])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(PosAccountMap::query()->where('key', 'ewallet')->value('account_id'))->toBe($gcash->id);

    Livewire::test(PosAccounts::class)
        ->assertFormSet(['ewallet' => $gcash->id])
        ->fillForm(['ewallet' => null])
        ->call('save');

    expect(PosAccountMap::query()->count())->toBe(0);
});

it('does not offer the receivable or payable control accounts', function () {
    $ar = account($this->company, '1200');

    Livewire::test(PosAccounts::class)
        ->fillForm(['credit' => $ar->id])
        ->call('save')
        ->assertHasFormErrors(['credit']);
});

it('keeps POS Accounts from members who cannot manage the chart', function () {
    $viewer = makeUserWithRole($this->company, CompanyRole::Viewer);
    $this->actingAs($viewer);

    expect(PosAccounts::canAccess())->toBeFalse();
});

it('sets the company\'s limit on unexplained POS differences in pesos', function () {
    Livewire::test(EditCompanyProfile::class)
        ->fillForm(['pos_variance_limit' => '75.00'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->company->refresh()->pos_variance_limit)->toBe(7500);
});

it('shows the adjustment and short in the inbox, and the terminal, cashier and the rest in its details', function () {
    $reading = PosZReading::factory()->create([
        'company_id' => $this->company->id, 'reference' => 'Z-91-0-1',
        'vatable_sales' => 0, 'exempt_sales' => 4120517, 'vat_amount' => 0, 'discounts' => 0,
        'tenders' => ['cash' => 4120520], 'adjustment' => -3,
        'cash_expected' => 4320520, 'cash_counted' => 4320500, 'cash_variance' => -20,
        'meta' => ['pos_name' => 'Counter 1', 'cashier' => 'Ana Reyes', 'first_or' => '000101', 'last_or' => '000188'],
    ]);

    Livewire::test(ListPosZReadings::class)
        ->assertCanSeeTableRecords([$reading])
        ->assertSee('Z-91-0-1')->assertSee('-0.03')->assertSee('-0.20')
        // One column fewer keeps "Import as draft" on a laptop screen; the terminal is a toggle away.
        ->assertTableColumnExists('terminal')->assertDontSee('Ana Reyes')
        ->mountAction(TestAction::make('details')->table($reading))
        ->assertMountedActionModalSee(['000101', '000188', '43,205.00', 'Counter 1', 'Ana Reyes']);
});
