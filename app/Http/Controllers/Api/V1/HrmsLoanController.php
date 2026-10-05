<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Enums\HrmsPayrollRunStatus;
use App\Models\HrmsLoanEvent;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

/**
 * POST /api/v1/hrms/loans — Charlie HRMS pushes a company loan when it is
 * released, and each repayment HR records outside payroll (§14). The event
 * is staged in the integration inbox; nothing is posted here. Requires the
 * hrms:post scope.
 */
final class HrmsLoanController extends ApiController
{
    public function store(Request $request): JsonResponse
    {
        $payment = $request->input('event') === 'payment';
        $onRelease = $payment ? 'nullable' : 'required';
        $onPayment = $payment ? 'required' : 'nullable';

        $validated = $request->validate([
            'company_id' => ['required', 'integer'],
            'event' => ['required', Rule::in(['released', 'payment'])],
            'loan_id' => ['required', 'string', 'max:64'],
            'reference' => ['nullable', 'string', 'max:255'],
            'loan_type.code' => ['nullable', 'string', 'max:60'],
            'loan_type.name' => ['nullable', 'string', 'max:255'],
            'kind' => ['nullable', 'string', 'max:40'],
            'employee.code' => [$onRelease, 'string', 'max:60'],
            'employee.name' => ['nullable', 'string', 'max:255'],
            'department.code' => ['nullable', 'string', 'max:60'],
            'department.name' => ['nullable', 'string', 'max:255'],
            'released_on' => [$onRelease, 'date'],
            'principal' => [$onRelease, 'integer'],
            'opening_repaid' => ['nullable', 'integer', 'min:0'],
            'term_months' => ['nullable', 'integer', 'min:0'],
            'monthly_amortization' => ['nullable', 'integer', 'min:0'],
            'payment.method' => ['nullable', 'string', 'max:40'],
            'payment.bank_reference' => ['nullable', 'string', 'max:255'],
            'payment_id' => [$onPayment, 'string', 'max:64'],
            'paid_on' => [$onPayment, 'date'],
            'amount' => [$onPayment, 'integer'],
            'method' => ['nullable', 'string', 'max:40'],
            'bank_reference' => ['nullable', 'string', 'max:255'],
            'remarks' => ['nullable', 'string', 'max:1000'],
        ]);

        $company = $this->authorizedCompany((int) $validated['company_id']);

        /** @var User $user */
        $user = Auth::user();

        $events = fn () => HrmsLoanEvent::query()->withoutGlobalScopes()
            ->where('company_id', $company->id)->where('loan_id', $validated['loan_id']);
        $release = $events()->where('event_key', 'released')->first();

        $key = $payment ? 'payment:'.$validated['payment_id'] : 'released';
        $existing = $payment ? $events()->where('event_key', $key)->first() : $release;
        if ($existing !== null) {
            return $this->staged($existing, 200);
        }

        $amount = (int) ($payment ? $validated['amount'] : $validated['principal']);
        if ($amount <= 0) {
            return new JsonResponse(['message' => 'The amount must be above zero.'], 422);
        }
        $openingRepaid = $payment ? 0 : (int) ($validated['opening_repaid'] ?? 0);
        if ($openingRepaid >= $amount) {
            return new JsonResponse(['message' => 'The amount repaid before the loan was recorded must be less than the principal.'], 422);
        }
        if ($payment && $release === null) {
            return new JsonResponse(['message' => 'This loan has not been received yet; send its release first.'], 422);
        }

        $event = new HrmsLoanEvent;
        $event->forceFill([
            'company_id' => $company->id,
            'kind' => $payment ? 'payment' : 'released',
            'loan_id' => $validated['loan_id'],
            'event_key' => $key,
            'reference' => $validated['reference'] ?? $release?->reference,
            'loan_type_code' => $validated['loan_type']['code'] ?? $release?->loan_type_code,
            'loan_type_name' => $validated['loan_type']['name'] ?? $release?->loan_type_name,
            'employee_code' => $validated['employee']['code'] ?? $release?->employee_code,
            'employee_name' => $validated['employee']['name'] ?? $release?->employee_name,
            'department_code' => $validated['department']['code'] ?? $release?->department_code,
            'department_name' => $validated['department']['name'] ?? $release?->department_name,
            'event_date' => $payment ? $validated['paid_on'] : $validated['released_on'],
            'amount' => $amount,
            'method' => $payment ? ($validated['method'] ?? null) : ($validated['payment']['method'] ?? null),
            'bank_reference' => $payment ? ($validated['bank_reference'] ?? null) : ($validated['payment']['bank_reference'] ?? null),
            'details' => array_filter([
                'kind' => $validated['kind'] ?? null,
                'opening_repaid' => $openingRepaid > 0 ? $openingRepaid : null,
                'term_months' => $validated['term_months'] ?? null,
                'monthly_amortization' => $validated['monthly_amortization'] ?? null,
                'remarks' => $validated['remarks'] ?? null,
            ], fn (mixed $value): bool => $value !== null),
            'status' => HrmsPayrollRunStatus::Pending,
            'created_by' => $user->id,
        ])->save();

        return $this->staged($event, 201);
    }

    private function staged(HrmsLoanEvent $event, int $status): JsonResponse
    {
        return new JsonResponse([
            'inbox_id' => $event->id,
            'status' => 'pending_review',
            'loan_id' => $event->loan_id,
            'message' => 'Loan event received and awaiting review.',
        ], $status);
    }
}
