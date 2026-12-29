<?php

declare(strict_types=1);

use App\Actions\Admin\CreateApiToken;
use App\Enums\CompanyRole;
use App\Enums\TaxpayerType;
use App\Models\JournalEntry;
use App\Models\PosZReading;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use Laravel\Passport\Token;

/*
 * GET /api/v1/pos/connection: the backend's "Test connection" on its
 * /superadmin page. Asked for on 2026-12-30 so a wrong company number shows
 * before the first reading does: the answer names the books the key writes to.
 */
beforeEach(function () {
    $this->company = makeCompany(['name' => 'Apex POS Store', 'taxpayer_type' => TaxpayerType::NonVat]);
});

it('names the company the key writes to, and stores nothing', function () {
    $this->company->forceFill(['pos_variance_limit' => 7500])->save();
    Passport::actingAs(makeUserWithRole($this->company, CompanyRole::Accountant), ['pos:post']);

    $this->getJson('/api/v1/pos/connection?company_id='.$this->company->id)
        ->assertOk()
        ->assertJson([
            'company_id' => $this->company->id,
            'company' => 'Apex POS Store',
            'vat_registered' => false,
            'max_adjustment' => 7500,
        ]);

    expect(PosZReading::query()->withoutGlobalScopes()->count())->toBe(0)
        ->and(JournalEntry::query()->withoutGlobalScopes()->count())->toBe(0);
});

it('says when the company is VAT-registered', function () {
    $vat = makeCompany(['taxpayer_type' => TaxpayerType::Vat]);
    Passport::actingAs(makeUserWithRole($vat, CompanyRole::Accountant), ['pos:post']);

    $this->getJson('/api/v1/pos/connection?company_id='.$vat->id)->assertOk()->assertJsonPath('vat_registered', true);
});

it('needs the company number', function () {
    Passport::actingAs(makeUserWithRole($this->company, CompanyRole::Accountant), ['pos:post']);

    $this->getJson('/api/v1/pos/connection')->assertUnprocessable()->assertJsonValidationErrors('company_id');
});

it('refuses another company and a key without the readings permission', function () {
    $other = makeCompany();
    $client = makeUserWithRole($this->company, CompanyRole::Accountant);

    Passport::actingAs($client, ['pos:post']);
    $this->getJson('/api/v1/pos/connection?company_id='.$other->id)->assertForbidden();

    Passport::actingAs($client, ['hrms:post']);
    $this->getJson('/api/v1/pos/connection?company_id='.$this->company->id)->assertForbidden();
});

it('answers a real key with its expiry, then refuses it once revoked or wrong', function () {
    $plain = app(CreateApiToken::class)->handle($this->company, 'Apex POS', ['pos:post'], 1);
    $token = Token::query()->sole();

    $this->withToken($plain)->getJson('/api/v1/pos/connection?company_id='.$this->company->id)
        ->assertOk()
        ->assertJsonPath('company', 'Apex POS Store')
        ->assertJsonPath('token_expires_at', $token->expires_at->toIso8601String());
    expect(DB::table('oauth_access_tokens')->value('last_used_at'))->not->toBeNull();

    $token->forceFill(['revoked' => true])->save();
    $this->app['auth']->forgetGuards();
    $this->withToken($plain)->getJson('/api/v1/pos/connection?company_id='.$this->company->id)->assertUnauthorized();

    $this->app['auth']->forgetGuards();
    $this->withToken('not-a-key')->getJson('/api/v1/pos/connection?company_id='.$this->company->id)->assertUnauthorized();
});
