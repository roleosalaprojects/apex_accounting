<?php

declare(strict_types=1);

use App\Enums\CompanyRole;
use App\Enums\PosZReadingStatus;
use App\Models\JournalEntry;
use App\Models\PosZReading;
use Laravel\Passport\Passport;

beforeEach(function () {
    $this->company = makeCompany();
    $this->client = makeUserWithRole($this->company, CompanyRole::Accountant);
});

/**
 * A balanced day: tenders 160k + discount 2k (debits) = sales 150k + VAT 12k (credits).
 *
 * @return array<string, mixed>
 */
function posZreadingPayload(int $companyId): array
{
    return [
        'company_id' => $companyId,
        'business_date' => '2026-06-15',
        'reference' => 'Z-0001',
        'vatable_sales' => 100_000_00,
        'exempt_sales' => 50_000_00,
        'zero_rated_sales' => 0,
        'vat_amount' => 12_000_00,
        'discounts' => 2_000_00,
        'tenders' => ['cash' => 100_000_00, 'card' => 60_000_00],
    ];
}

it('stages a POS Z-reading without posting it to the ledger (pos:post)', function () {
    Passport::actingAs($this->client, ['pos:post']);

    $response = $this->withHeaders(['Idempotency-Key' => 'pos-z-1'])->postJson('/api/v1/pos/z-readings', posZreadingPayload($this->company->id));

    // The reading lands in the integration inbox as pending — nothing posts.
    $response->assertCreated()
        ->assertJsonPath('status', PosZReadingStatus::Pending->value)
        ->assertJsonPath('reference', 'Z-0001')
        ->assertJsonPath('total_debits', 162_000_00);

    expect(JournalEntry::query()->count())->toBe(0)
        ->and(PosZReading::query()->count())->toBe(1);

    $reading = PosZReading::query()->first();
    expect($reading->status)->toBe(PosZReadingStatus::Pending)
        ->and($reading->vatable_sales)->toBe(100_000_00)
        ->and($reading->vat_amount)->toBe(12_000_00)
        ->and($reading->tenders)->toBe(['cash' => 100_000_00, 'card' => 60_000_00])
        ->and($reading->journal_entry_id)->toBeNull();
});

it('rejects an inconsistent (unbalanced) Z-reading without staging it', function () {
    Passport::actingAs($this->client, ['pos:post']);

    $payload = posZreadingPayload($this->company->id);
    $payload['tenders'] = ['cash' => 1_000_00]; // does not match the sales total

    $this->withHeaders(['Idempotency-Key' => 'pos-z-2'])->postJson('/api/v1/pos/z-readings', $payload)->assertStatus(422);
    expect(PosZReading::query()->count())->toBe(0)
        ->and(JournalEntry::query()->count())->toBe(0);
});

it('rejects a POS Z-reading without the pos:post scope', function () {
    Passport::actingAs($this->client, ['reports:read']);

    $this->postJson('/api/v1/pos/z-readings', posZreadingPayload($this->company->id))->assertForbidden();
});

it('replays a POS Z-reading idempotently', function () {
    Passport::actingAs($this->client, ['pos:post']);
    $headers = ['Idempotency-Key' => 'pos-z-2026-06-15'];

    $first = $this->withHeaders($headers)->postJson('/api/v1/pos/z-readings', posZreadingPayload($this->company->id));
    $second = $this->withHeaders($headers)->postJson('/api/v1/pos/z-readings', posZreadingPayload($this->company->id));

    $first->assertCreated();
    $second->assertCreated()->assertHeader('Idempotent-Replay', 'true');

    expect($first->json('id'))->toBe($second->json('id'))
        ->and(PosZReading::query()->count())->toBe(1);
});

it('rejects HRMS payroll without the hrms:post scope', function () {
    Passport::actingAs($this->client, ['pos:post']);

    $this->postJson('/api/v1/hrms/payroll', [
        'company_id' => $this->company->id,
        'pay_date' => '2026-06-15',
        'gross_pay' => 100_000_00,
        'net_pay' => 100_000_00,
    ])->assertForbidden();
});
