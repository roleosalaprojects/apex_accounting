<?php

declare(strict_types=1);

use App\Enums\CompanyRole;
use App\Enums\PosZReadingStatus;
use App\Enums\TaxpayerType;
use App\Models\JournalEntry;
use App\Models\PosZReading;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;

/*
 * POST /api/v1/pos/z-readings as agreed with the Apex POS backend on
 * 2026-12-29: credit, employee-advance and withholding tenders, a bounded
 * adjustment, credit collections and advance repayments outside the sales
 * balance, the drawer count, and a duplicate guard on the reference. The
 * fixtures are the backend's own made-up examples (centavos).
 */
beforeEach(function () {
    $this->company = makeCompany(['taxpayer_type' => TaxpayerType::NonVat]);
    $this->client = makeUserWithRole($this->company, CompanyRole::Accountant);
    Passport::actingAs($this->client, ['pos:post']);
});

/**
 * One of the backend's fixtures, ready to send.
 *
 * @return array<string, mixed>
 */
function zFixture(string $name, int $companyId): array
{
    $fixtures = [
        // Rounding: three centavos too much cash; a twenty-centavo short.
        'A' => ['reference' => 'Z-91-0-1', 'vatable_sales' => 0, 'exempt_sales' => 4120517, 'zero_rated_sales' => 0, 'vat_amount' => 0,
            'discounts' => 0, 'tenders' => ['cash' => 4120520], 'adjustment' => -3,
            'cash_expected' => 4320520, 'cash_counted' => 4320500, 'cash_variance' => -20],
        // Everything at once.
        'B' => ['reference' => 'Z-91-0-2', 'vatable_sales' => 0, 'exempt_sales' => 10000000, 'zero_rated_sales' => 0, 'vat_amount' => 0,
            'discounts' => 50000,
            'tenders' => ['cash' => 6400000, 'ewallet' => 2000000, 'credit' => 1500000, 'employee_advance' => 30000, 'withholding_tax' => 20000],
            'adjustment' => 0, 'collections' => ['cash' => 500000], 'advance_repayments' => ['cash' => 10000],
            'cash_expected' => 6960000, 'cash_counted' => 6958000, 'cash_variance' => -2000, 'confirmed_by' => 'Store manager'],
        // A credit refund larger than the day's credit sales, no drawer count.
        'C' => ['reference' => 'Z-91-0-3', 'vatable_sales' => 0, 'exempt_sales' => 700000, 'zero_rated_sales' => 0, 'vat_amount' => 0,
            'discounts' => 0, 'tenders' => ['cash' => 1000000, 'credit' => -300000], 'adjustment' => 0,
            'cash_expected' => null, 'cash_counted' => null, 'cash_variance' => null],
        // A with ₱70 unexplained: over the default ₱50 limit.
        'D' => ['reference' => 'Z-91-0-4', 'vatable_sales' => 0, 'exempt_sales' => 4120517, 'zero_rated_sales' => 0, 'vat_amount' => 0,
            'discounts' => 0, 'tenders' => ['cash' => 4127517], 'adjustment' => -7000,
            'cash_expected' => 4320520, 'cash_counted' => 4320500, 'cash_variance' => -20],
    ];

    return ['company_id' => $companyId, 'business_date' => '2026-06-15', ...$fixtures[$name]];
}

/**
 * Send a reading the way the backend does: a key derived from the body.
 *
 * @param  array<string, mixed>  $payload
 */
function sendZ(mixed $test, array $payload, ?string $key = null): TestResponse
{
    $key ??= 'apex-z-test-'.substr(hash('sha256', (string) json_encode($payload)), 0, 12);

    return $test->withHeaders(['Idempotency-Key' => $key])->postJson('/api/v1/pos/z-readings', $payload);
}

it('stages each of the backend fixtures without posting', function (string $name) {
    $payload = zFixture($name, $this->company->id);

    sendZ($this, $payload)->assertCreated()
        ->assertJsonPath('status', PosZReadingStatus::Pending->value)
        ->assertJsonPath('reference', $payload['reference']);

    $reading = PosZReading::query()->sole();
    expect($reading->tenders)->toBe($payload['tenders'])
        ->and($reading->adjustment)->toBe($payload['adjustment'])
        ->and($reading->cash_variance)->toBe($payload['cash_variance'])
        ->and(JournalEntry::query()->count())->toBe(0);
})->with(['A', 'B', 'C']);

it('keeps collections, advance repayments, the drawer count and meta', function () {
    $payload = zFixture('B', $this->company->id);
    $payload['meta'] = ['pos_name' => 'Counter 1', 'cashier' => 'Ana', 'first_or' => '000101', 'last_or' => '000188'];

    sendZ($this, $payload)->assertCreated();

    $reading = PosZReading::query()->sole();
    expect($reading->collections)->toBe(['cash' => 500000])
        ->and($reading->advance_repayments)->toBe(['cash' => 10000])
        ->and($reading->cash_counted)->toBe(6958000)
        ->and($reading->cash_expected)->toBe(6960000)
        ->and($reading->confirmed_by)->toBe('Store manager')
        ->and($reading->meta)->toBe($payload['meta']);
});

it('refuses an adjustment above the company limit (fixture D)', function () {
    sendZ($this, zFixture('D', $this->company->id))
        ->assertStatus(422)
        ->assertJsonPath('message', fn (string $m): bool => str_contains($m, '₱70.00') && str_contains($m, '₱50.00'));

    expect(PosZReading::query()->count())->toBe(0);
});

it('takes the limit from the company', function () {
    $this->company->forceFill(['pos_variance_limit' => 10_000])->save();

    sendZ($this, zFixture('D', $this->company->id))->assertCreated();
});

it('refuses a tender it does not know, and names it', function () {
    $payload = zFixture('A', $this->company->id);
    $payload['tenders'] = ['cash' => 4000000, 'gcash' => 120520];

    sendZ($this, $payload)->assertStatus(422)
        ->assertJsonPath('message', fn (string $m): bool => str_contains($m, 'gcash'));
});

it('refuses a collection or repayment kind it does not know', function (string $block) {
    $payload = zFixture('B', $this->company->id);
    $payload[$block] = ['card' => 100];

    sendZ($this, $payload)->assertStatus(422)
        ->assertJsonPath('message', fn (string $m): bool => str_contains($m, 'card'));
})->with(['collections', 'advance_repayments']);

it('refuses negative collections and repayments', function () {
    $payload = zFixture('B', $this->company->id);
    $payload['collections'] = ['cash' => -1];

    sendZ($this, $payload)->assertStatus(422);
});

it('refuses a drawer count that does not add up', function () {
    $payload = zFixture('A', $this->company->id);
    $payload['cash_variance'] = -21;

    sendZ($this, $payload)->assertStatus(422)
        ->assertJsonPath('message', fn (string $m): bool => str_contains($m, 'counted'));
});

it('needs all three drawer figures or none', function () {
    $payload = zFixture('C', $this->company->id);
    $payload['cash_counted'] = 1000000;

    sendZ($this, $payload)->assertStatus(422);
});

it('refuses output VAT for a non-VAT company', function () {
    $payload = zFixture('A', $this->company->id);
    $payload['exempt_sales'] = 4120417;
    $payload['vat_amount'] = 100;

    sendZ($this, $payload)->assertStatus(422)
        ->assertJsonPath('message', fn (string $m): bool => str_contains($m, 'non-VAT'));
});

it('accepts output VAT for a VAT company', function () {
    $vatCompany = makeCompany();
    $vatCompany->users()->attach($this->client->id, ['role' => CompanyRole::Accountant->value]);
    $payload = zFixture('A', $vatCompany->id);
    $payload['exempt_sales'] = 4120417;
    $payload['vat_amount'] = 100;

    sendZ($this, $payload)->assertCreated();
});

it('refuses a reading that does not balance once the adjustment counts', function () {
    $payload = zFixture('A', $this->company->id);
    $payload['adjustment'] = 0;

    sendZ($this, $payload)->assertStatus(422)
        ->assertJsonPath('message', fn (string $m): bool => str_contains($m, 'does not balance'));
});

it('accepts negative sales, discounts and tenders when refunds outweigh the day', function () {
    $payload = zFixture('C', $this->company->id);
    $payload['exempt_sales'] = -50000;
    $payload['discounts'] = -1000;
    $payload['tenders'] = ['cash' => -49000];

    sendZ($this, $payload)->assertCreated();
});

it('refuses a reading with nothing in it', function () {
    $payload = zFixture('C', $this->company->id);
    $payload['exempt_sales'] = 0;
    $payload['tenders'] = [];

    sendZ($this, $payload)->assertStatus(422);
});

it('requires an Idempotency-Key', function () {
    $this->postJson('/api/v1/pos/z-readings', zFixture('A', $this->company->id))->assertStatus(428);

    expect(PosZReading::query()->count())->toBe(0);
});

it('answers a second send of the same reading with the row it already has', function () {
    $payload = zFixture('A', $this->company->id);
    $first = sendZ($this, $payload, 'key-1')->assertCreated();

    // A different key, the same figures (e.g. the backend lost the first answer).
    $payload['meta'] = ['cashier' => 'Ana'];
    sendZ($this, $payload, 'key-2')->assertOk()->assertJsonPath('id', $first->json('id'));

    expect(PosZReading::query()->count())->toBe(1);
});

it('refuses the same reference with other figures until the first is dismissed', function () {
    $payload = zFixture('A', $this->company->id);
    $first = sendZ($this, $payload)->assertCreated();

    $corrected = $payload;
    $corrected['tenders'] = ['cash' => 4120517];
    $corrected['adjustment'] = 0;
    sendZ($this, $corrected)->assertStatus(409)
        ->assertJsonPath('message', fn (string $m): bool => str_contains($m, 'Z-91-0-1') && str_contains($m, 'dismiss'));

    PosZReading::query()->findOrFail($first->json('id'))->update(['status' => PosZReadingStatus::Dismissed]);

    $again = sendZ($this, $corrected)->assertCreated();
    expect($again->json('id'))->not->toBe($first->json('id'))
        ->and(PosZReading::query()->count())->toBe(2);
});

it('will not bring back a dismissed reading while another with its reference is in the inbox', function () {
    $payload = zFixture('A', $this->company->id);
    $old = PosZReading::query()->findOrFail(sendZ($this, $payload)->json('id'));
    $old->update(['status' => PosZReadingStatus::Dismissed]);
    $payload['tenders'] = ['cash' => 4120517];
    $payload['adjustment'] = 0;
    sendZ($this, $payload)->assertCreated();

    expect(fn () => $old->refresh()->update(['status' => PosZReadingStatus::Pending]))
        ->toThrow(RuntimeException::class, 'Z-reading Z-91-0-1 is already in the inbox. Dismiss that one first.');
    expect($old->refresh()->status)->toBe(PosZReadingStatus::Dismissed);
});

it('keeps references apart between companies', function () {
    $other = makeCompany(['taxpayer_type' => TaxpayerType::NonVat]);
    $other->users()->attach($this->client->id, ['role' => CompanyRole::Accountant->value]);

    sendZ($this, zFixture('A', $this->company->id))->assertCreated();
    sendZ($this, zFixture('A', $other->id))->assertCreated();

    expect(PosZReading::query()->withoutGlobalScopes()->count())->toBe(2);
});
