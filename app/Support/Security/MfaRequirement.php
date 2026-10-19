<?php

declare(strict_types=1);

namespace App\Support\Security;

use App\Models\Company;
use App\Models\User;

/**
 * Whether a user must have an authenticator app: yes when any company they
 * belong to lists their role there under "roles that must use 2FA" (§13).
 * The rule follows the person across companies, so a demand from one
 * company is enough.
 */
final class MfaRequirement
{
    public static function appliesTo(User $user): bool
    {
        return $user->companies()->get()->contains(function (Company $company): bool {
            $role = (string) $company->getAttribute('pivot')->role;

            return in_array($role, $company->mfa_required_roles ?? [], true);
        });
    }
}
