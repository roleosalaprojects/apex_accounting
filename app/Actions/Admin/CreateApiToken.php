<?php

declare(strict_types=1);

namespace App\Actions\Admin;

use App\Enums\CompanyRole;
use App\Models\Company;
use App\Models\User;
use App\Services\AuditLogger;
use DateInterval;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Passport\Client;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Passport;

/**
 * Creates an API token for another app to reach this company (§14). Each
 * token gets its own integration account — a member that can post through
 * the API within the token's permissions but can never sign in — so revoking
 * or auditing a connection never touches a person's login.
 */
final class CreateApiToken
{
    public function __construct(
        private readonly ClientRepository $clients,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  list<string>  $scopes
     * @return string the token, shown to the owner once
     */
    public function handle(Company $company, string $name, array $scopes, int $years = 1): string
    {
        $scopes = array_values(array_intersect($scopes, Passport::scopeIds()));

        return DB::transaction(function () use ($company, $name, $scopes, $years): string {
            if (! Client::query()->where('revoked', false)->whereJsonContains('grant_types', 'personal_access')->exists()) {
                $this->clients->createPersonalAccessGrantClient('Apex API tokens');
            }

            $account = new User;
            $account->forceFill([
                'name' => $name,
                'email' => 'api-'.Str::uuid().'@integration.invalid',
                'password' => Hash::make(Str::random(64)),
                'is_integration' => true,
            ])->save();
            $company->users()->attach($account->id, ['role' => CompanyRole::Accountant->value]);
            $account->syncCompanyRole($company->id, CompanyRole::Accountant);

            // Passport keeps the token life in process-wide state; set it for this token only.
            $previous = Passport::$personalAccessTokensExpireIn;
            Passport::personalAccessTokensExpireIn(new DateInterval('P'.max(1, $years).'Y'));
            try {
                $result = $account->createToken($name, $scopes);
            } finally {
                Passport::$personalAccessTokensExpireIn = $previous;
            }

            $this->audit->record($company->id, 'api_token.created', $account, after: ['name' => $name, 'scopes' => $scopes]);

            return $result->accessToken;
        });
    }
}
