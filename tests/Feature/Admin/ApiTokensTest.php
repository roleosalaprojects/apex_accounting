<?php

declare(strict_types=1);

use App\Enums\CompanyRole;
use App\Filament\Pages\ApiTokens;
use App\Filament\Pages\Team;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use Laravel\Passport\Token;
use Livewire\Livewire;

/*
 * Settings → API Tokens: the owner connects another app (POS, HRMS) by
 * creating a token that is shown once. Each token gets its own integration
 * account, which can call the API but never sign in.
 */
beforeEach(function () {
    if (! file_exists(storage_path('oauth-private.key'))) {
        Artisan::call('passport:keys');
    }
    $this->company = makeCompany();
    $this->owner = makeUserWithRole($this->company, CompanyRole::Owner);
    $this->actingAs($this->owner);
    Filament::setTenant($this->company);
});

it('creates a token that is shown once and works against the API with only its permissions', function () {
    $page = Livewire::test(ApiTokens::class)
        ->callAction('create', ['name' => 'Charlie HRMS', 'scopes' => ['hrms:post'], 'years' => 2])
        ->assertHasNoActionErrors()
        ->assertSee('Charlie HRMS')->assertSee('Copy it now');

    $plain = $page->get('newToken');
    $token = Token::query()->sole();
    $integration = User::query()->where('is_integration', true)->sole();

    expect($plain)->toBeString()->not->toBeEmpty()
        ->and($token->name)->toBe('Charlie HRMS')
        ->and($token->scopes)->toBe(['hrms:post'])
        ->and($token->user_id)->toBe($integration->id)
        ->and((int) round(now()->diffInDays($token->expires_at)))->toBeGreaterThan(700)
        ->and(Passport::$personalAccessTokensExpireIn)->toBeNull()   // the chosen life did not leak into process state
        ->and($integration->roleIn($this->company->id))->toBe(CompanyRole::Accountant)
        ->and($integration->canAccessPanel(Filament::getPanel('admin')))->toBeFalse();

    // The integration account is not a team member anyone manages.
    Livewire::test(Team::class)->assertDontSee($integration->email);

    $this->app['auth']->forgetGuards();
    $claim = ['type' => 'expense_claim', 'event' => 'approved', 'company_id' => $this->company->id, 'claim_id' => 'c-1',
        'approved_at' => '2026-06-12T09:30:00+08:00', 'employee' => ['code' => 'EMP-1'], 'total' => 500_00,
        'lines' => [['category_code' => 'MEAL', 'amount' => 500_00]]];
    $this->withToken($plain)->postJson('/api/v1/hrms/expense-claims', $claim)->assertCreated();
    $this->withToken($plain)->postJson('/api/v1/pos/z-readings', ['company_id' => $this->company->id])->assertForbidden();

    expect(DB::table('oauth_access_tokens')->value('last_used_at'))->not->toBeNull();
});

it('revokes a token, after which the API refuses it', function () {
    $page = Livewire::test(ApiTokens::class)
        ->callAction('create', ['name' => 'Apex POS', 'scopes' => ['pos:post'], 'years' => 1]);
    $plain = $page->get('newToken');
    $token = Token::query()->sole();

    Livewire::test(ApiTokens::class)->call('revoke', $token->id)->assertNotified('Token revoked');

    expect($token->fresh()->revoked)->toBeTrue();
    $this->app['auth']->forgetGuards();
    $this->withToken($plain)->postJson('/api/v1/pos/z-readings', ['company_id' => $this->company->id])->assertUnauthorized();
});

it('keeps tokens to the owner and to their own company', function () {
    Livewire::test(ApiTokens::class)->callAction('create', ['name' => 'Payroll link', 'scopes' => ['hrms:post'], 'years' => 1]);
    $token = Token::query()->sole();

    $other = makeCompany();
    $otherOwner = makeUserWithRole($other, CompanyRole::Owner);
    $this->actingAs($otherOwner);
    Filament::setTenant($other);
    Livewire::test(ApiTokens::class)->assertDontSee('Payroll link')->call('revoke', $token->id);
    expect($token->fresh()->revoked)->toBeFalse();

    $this->actingAs(makeUserWithRole($this->company, CompanyRole::Accountant));
    Filament::setTenant($this->company);
    expect(ApiTokens::canAccess())->toBeFalse();
});
