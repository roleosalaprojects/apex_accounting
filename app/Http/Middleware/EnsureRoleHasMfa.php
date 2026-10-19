<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\Security\MfaRequirement;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Http\Request;

/**
 * Filament's "2FA required" check, applied per role instead of to everyone:
 * a signed-in user whose role requires an authenticator app, and who has
 * none set up yet, is sent to the set-up page before anything else (§13).
 */
final class EnsureRoleHasMfa
{
    public function handle(Request $request, Closure $next): mixed
    {
        $user = Filament::auth()->user();
        if (! $user instanceof User || ! MfaRequirement::appliesTo($user)) {
            return $next($request);
        }

        foreach (Filament::getMultiFactorAuthenticationProviders() as $provider) {
            if ($provider->isEnabled($user)) {
                return $next($request);
            }
        }

        return redirect()->guest((string) Filament::getSetUpRequiredMultiFactorAuthenticationUrl());
    }
}
