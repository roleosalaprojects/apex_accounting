<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Enums\PosZReadingStatus;
use App\Models\PosZReading;
use App\Models\User;
use App\Services\Integration\PosSalesMapper;
use App\Services\Integration\PosZReadingPayload;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use RuntimeException;

/**
 * POST /api/v1/pos/z-readings — Apex POS end-of-day sales summary. The reading is
 * staged in the integration inbox (§14), NOT posted: apex_accounting is a separate
 * system, so an admin decides which readings to import (each becoming a draft
 * journal entry) rather than POS writing to the ledger automatically. Requires the
 * pos:post scope and an Idempotency-Key. The payload is the one agreed with the
 * Apex POS backend on 2026-12-29 (PosZReadingPayload has the rules).
 *
 * A reference is in the inbox once: the same figures again → 200 with the row
 * already held; different figures → 409 until that row is dismissed here.
 */
final class PosZReadingController extends ApiController
{
    public function store(Request $request, PosSalesMapper $mapper, PosZReadingPayload $rules): JsonResponse
    {
        $validated = $request->validate([
            'company_id' => ['required', 'integer'],
            'business_date' => ['required', 'date'],
            'reference' => ['nullable', 'string', 'max:64'],
            'vatable_sales' => ['nullable', 'integer'],
            'exempt_sales' => ['nullable', 'integer'],
            'zero_rated_sales' => ['nullable', 'integer'],
            'vat_amount' => ['nullable', 'integer'],
            'discounts' => ['nullable', 'integer'],
            'adjustment' => ['nullable', 'integer'],
            'tenders' => ['nullable', 'array'],
            'tenders.*' => ['integer'],
            'collections' => ['nullable', 'array'],
            'collections.*' => ['integer', 'min:0'],
            'advance_repayments' => ['nullable', 'array'],
            'advance_repayments.*' => ['integer', 'min:0'],
            'cash_counted' => ['nullable', 'integer', 'min:0', 'required_with:cash_expected,cash_variance'],
            'cash_expected' => ['nullable', 'integer', 'min:0', 'required_with:cash_counted,cash_variance'],
            'cash_variance' => ['nullable', 'integer', 'required_with:cash_counted,cash_expected'],
            'confirmed_by' => ['nullable', 'string', 'max:120'],
            'meta' => ['nullable', 'array'],
        ]);

        $company = $this->authorizedCompany((int) $validated['company_id']);

        /** @var User $user */
        $user = Auth::user();

        $problem = $rules->problem($company, $validated);
        if ($problem !== null) {
            return new JsonResponse(['message' => $problem], 422);
        }

        $reading = new PosZReading;
        $reading->forceFill([
            'company_id' => $company->id,
            'business_date' => $validated['business_date'],
            'reference' => $validated['reference'] ?? null,
            'vatable_sales' => (int) ($validated['vatable_sales'] ?? 0),
            'exempt_sales' => (int) ($validated['exempt_sales'] ?? 0),
            'zero_rated_sales' => (int) ($validated['zero_rated_sales'] ?? 0),
            'vat_amount' => (int) ($validated['vat_amount'] ?? 0),
            'discounts' => (int) ($validated['discounts'] ?? 0),
            'adjustment' => (int) ($validated['adjustment'] ?? 0),
            'tenders' => $validated['tenders'] ?? [],
            'collections' => $validated['collections'] ?? null,
            'advance_repayments' => $validated['advance_repayments'] ?? null,
            'cash_counted' => $validated['cash_counted'] ?? null,
            'cash_expected' => $validated['cash_expected'] ?? null,
            'cash_variance' => $validated['cash_variance'] ?? null,
            'confirmed_by' => $validated['confirmed_by'] ?? null,
            'meta' => $validated['meta'] ?? null,
            'status' => PosZReadingStatus::Pending,
            'created_by' => $user->id,
        ]);

        $held = $reading->reference === null ? null : PosZReading::query()->withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('active_reference', $reading->reference)
            ->first();
        if ($held !== null) {
            return $held->figuresFingerprint() === $reading->figuresFingerprint()
                ? $this->answer($held, $mapper, 200, 'Z-reading already received.')
                : $this->differentFigures($held);
        }

        try {
            $reading->save();
        } catch (UniqueConstraintViolationException|RuntimeException) {
            // Another request staged the same reference a moment ago.
            return $this->differentFigures($reading);
        }

        return $this->answer($reading, $mapper, 201, 'Z-reading received and awaiting import.');
    }

    private function answer(PosZReading $reading, PosSalesMapper $mapper, int $status, string $message): JsonResponse
    {
        return new JsonResponse([
            'id' => $reading->id,
            'status' => $reading->status->value,
            'business_date' => $reading->business_date->toDateString(),
            'reference' => $reading->reference,
            'total_debits' => $mapper->totals($reading->toMapperPayload())[0],
            'message' => $message,
        ], $status);
    }

    private function differentFigures(PosZReading $reading): JsonResponse
    {
        return new JsonResponse(['message' => "Z-reading {$reading->reference} is already in the inbox with different figures. "
            .'To send the corrected one, dismiss it in Integrations → POS Z-Readings first.'], 409);
    }
}
