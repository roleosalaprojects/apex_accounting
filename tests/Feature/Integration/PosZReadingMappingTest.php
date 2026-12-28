<?php

declare(strict_types=1);

use App\Actions\Integration\ImportPosZReading;
use App\Actions\Ledger\PostDraftJournalEntry;
use App\Enums\AccountSubtype;
use App\Enums\CompanyRole;
use App\Enums\TaxpayerType;
use App\Models\Account;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\PosAccountMap;
use App\Models\PosZReading;

/*
 * What a staged Z-reading becomes when the accountant imports it: one draft
 * entry with up to four balanced groups — the day's sales, credit
 * collections, advance repayments and the drawer's short or over.
 */
beforeEach(function () {
    $this->company = makeCompany(['taxpayer_type' => TaxpayerType::NonVat]);
    $this->user = makeUserWithRole($this->company, CompanyRole::Accountant);
});

/**
 * @param  array<string, mixed>  $figures
 */
function stagedReading(Company $company, array $figures): PosZReading
{
    return PosZReading::factory()->create([
        'company_id' => $company->id,
        'vatable_sales' => 0, 'exempt_sales' => 0, 'zero_rated_sales' => 0, 'vat_amount' => 0, 'discounts' => 0,
        'tenders' => [],
        ...$figures,
    ]);
}

/**
 * Debits and credits of a draft, summed per account code: code => [debit, credit].
 *
 * @return array<string, array{0: int, 1: int}>
 */
function linesByCode(JournalEntry $entry): array
{
    $sums = [];
    foreach ($entry->lines()->with('account')->get() as $line) {
        $code = $line->account->code;
        $sums[$code] ??= [0, 0];
        $sums[$code][0] += $line->debit->minor;
        $sums[$code][1] += $line->credit->minor;
    }
    ksort($sums);

    return $sums;
}

it('books fixture B: every tender, the discount, collections, repayments and the short', function () {
    $reading = stagedReading($this->company, [
        'reference' => 'Z-91-0-2', 'exempt_sales' => 10000000, 'discounts' => 50000,
        'tenders' => ['cash' => 6400000, 'ewallet' => 2000000, 'credit' => 1500000, 'employee_advance' => 30000, 'withholding_tax' => 20000],
        'adjustment' => 0, 'collections' => ['cash' => 500000], 'advance_repayments' => ['cash' => 10000],
        'cash_expected' => 6960000, 'cash_counted' => 6958000, 'cash_variance' => -2000,
    ]);

    $draft = app(ImportPosZReading::class)->handle($reading, $this->user);

    expect(linesByCode($draft))->toBe([
        '1110' => [6400000 + 500000 + 10000, 2000],   // cash sales, collected, repaid; the short leaves it
        '1120' => [2000000, 0],                      // e-wallet
        '1210' => [1500000, 500000],                 // POS credit customers: sold on credit, collected
        '1250' => [30000, 10000],                    // advances to employees: taken, repaid
        '1450' => [20000, 0],                        // creditable withholding tax
        '4100' => [0, 10000000],                     // sales — exempt goods
        '4400' => [50000, 0],                        // sales discounts
        '6970' => [2000, 0],                         // cash short & over
    ])->and($draft->total_debits->minor)->toBe($draft->total_credits->minor);
});

it('books fixture A: three centavos of rounding and a twenty-centavo short', function () {
    $reading = stagedReading($this->company, [
        'exempt_sales' => 4120517, 'tenders' => ['cash' => 4120520], 'adjustment' => -3,
        'cash_expected' => 4320520, 'cash_counted' => 4320500, 'cash_variance' => -20,
    ]);

    expect(linesByCode(app(ImportPosZReading::class)->handle($reading, $this->user)))->toBe([
        '1110' => [4120520, 20],
        '4100' => [0, 4120517],
        '6960' => [0, 3],      // POS rounding & variance
        '6970' => [20, 0],
    ]);
});

it('books fixture C: a credit refund larger than the credit sales comes off the customers', function () {
    $reading = stagedReading($this->company, [
        'exempt_sales' => 700000, 'tenders' => ['cash' => 1000000, 'credit' => -300000],
    ]);

    expect(linesByCode(app(ImportPosZReading::class)->handle($reading, $this->user)))->toBe([
        '1110' => [1000000, 0],
        '1210' => [0, 300000],
        '4100' => [0, 700000],
    ]);
});

it('debits the variance account for a positive adjustment and books an over', function () {
    $reading = stagedReading($this->company, [
        'exempt_sales' => 100000, 'tenders' => ['cash' => 99995], 'adjustment' => 5,
        'cash_expected' => 99995, 'cash_counted' => 100095, 'cash_variance' => 100,
    ]);

    expect(linesByCode(app(ImportPosZReading::class)->handle($reading, $this->user)))->toBe([
        '1110' => [99995 + 100, 0],
        '4100' => [0, 100000],
        '6960' => [5, 0],
        '6970' => [0, 100],
    ]);
});

it('turns a day of net refunds the other way round', function () {
    $reading = stagedReading($this->company, [
        'exempt_sales' => -50000, 'discounts' => -1000, 'tenders' => ['cash' => -49000],
    ]);

    expect(linesByCode(app(ImportPosZReading::class)->handle($reading, $this->user)))->toBe([
        '1110' => [0, 49000],
        '4100' => [50000, 0],
        '4400' => [0, 1000],
    ]);
});

it('keeps vatable sales of a non-VAT company in their own account', function () {
    $reading = stagedReading($this->company, [
        'vatable_sales' => 1000, 'exempt_sales' => 9000, 'tenders' => ['cash' => 10000],
    ]);

    expect(linesByCode(app(ImportPosZReading::class)->handle($reading, $this->user)))->toBe([
        '1110' => [10000, 0],
        '4100' => [0, 9000],
        '4200' => [0, 1000],
    ]);
});

it('sends discounts to Sales Discounts in a VAT company too, not to VATable sales', function () {
    $company = makeCompany();
    $user = makeUserWithRole($company, CompanyRole::Accountant);
    $reading = stagedReading($company, [
        'vatable_sales' => 100000, 'vat_amount' => 12000, 'discounts' => 2000, 'tenders' => ['cash' => 110000],
    ]);

    expect(linesByCode(app(ImportPosZReading::class)->handle($reading, $user)))->toBe([
        '1110' => [110000, 0],
        '2200' => [0, 12000],
        '4200' => [0, 100000],
        '4400' => [2000, 0],
    ]);
});

it('posts to the accounts the company picked in POS Accounts', function () {
    $gcash = Account::query()->create([
        'company_id' => $this->company->id, 'code' => '1130', 'name' => 'GCash Wallet',
        'type' => AccountSubtype::Bank->type(), 'subtype' => AccountSubtype::Bank,
        'normal_balance' => AccountSubtype::Bank->normalBalance(), 'is_active' => true,
    ]);
    PosAccountMap::query()->create(['company_id' => $this->company->id, 'key' => 'ewallet', 'account_id' => $gcash->id]);

    $reading = stagedReading($this->company, ['exempt_sales' => 5000, 'tenders' => ['ewallet' => 5000]]);

    expect(linesByCode(app(ImportPosZReading::class)->handle($reading, $this->user)))->toBe([
        '1130' => [5000, 0],
        '4100' => [0, 5000],
    ]);
});

it('posts the imported draft cleanly through the normal approval step', function () {
    $reading = stagedReading($this->company, [
        'exempt_sales' => 10000000, 'discounts' => 50000,
        'tenders' => ['cash' => 6400000, 'ewallet' => 2000000, 'credit' => 1500000, 'employee_advance' => 30000, 'withholding_tax' => 20000],
        'collections' => ['cash' => 500000], 'advance_repayments' => ['cash' => 10000],
        'cash_expected' => 6960000, 'cash_counted' => 6958000, 'cash_variance' => -2000,
    ]);

    $posted = app(PostDraftJournalEntry::class)->handle(app(ImportPosZReading::class)->handle($reading, $this->user), $this->user);

    expect($posted->number)->not->toBeNull()
        ->and($posted->total_debits->minor)->toBe(10512000);
});
