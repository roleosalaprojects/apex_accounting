<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Enums\TaxpayerType;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Passport\AccessToken;
use Laravel\Passport\Token;

/**
 * GET /api/v1/pos/connection — the Apex POS backend's "Test connection".
 * Names the books a key writes to, so a wrong company number shows before the
 * first reading does. Stores nothing.
 */
final class PosConnectionController extends ApiController
{
    public function show(Request $request): JsonResponse
    {
        $validated = $request->validate(['company_id' => ['required', 'integer']]);
        $company = $this->authorizedCompany((int) $validated['company_id']);

        /** @var User $user */
        $user = Auth::user();
        $token = $user->token();
        $tokenId = $token instanceof AccessToken ? $token->oauth_access_token_id : null;
        $expires = $tokenId !== null ? Token::query()->find($tokenId)?->expires_at : null;

        return new JsonResponse([
            'company_id' => $company->id,
            'company' => $company->name,
            'vat_registered' => $company->taxpayer_type === TaxpayerType::Vat,
            // The largest adjustment a reading may carry here, in centavos (422 above it).
            'max_adjustment' => $company->pos_variance_limit,
            'token_expires_at' => $expires?->toIso8601String(),
        ]);
    }
}
