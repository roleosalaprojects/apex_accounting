<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Enums\HrmsInboxStatus;
use App\Models\HrmsCategoryMap;
use App\Models\HrmsExpenseClaim;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * POST /api/v1/hrms/expense-claims — Charlie HRMS pushes an expense claim
 * when it is approved, and again when it is reimbursed (§14). The claim is
 * staged in the integration inbox; nothing is posted here. Requires the
 * hrms:post scope.
 */
final class HrmsExpenseClaimController extends ApiController
{
    public function store(Request $request): JsonResponse
    {
        $paid = $request->input('event') === 'paid';
        $approved = $paid ? 'nullable' : 'required';

        $validated = $request->validate([
            'company_id' => ['required', 'integer'],
            'event' => ['required', Rule::in(['approved', 'paid'])],
            'claim_id' => ['required', 'string', 'max:64'],
            'version' => ['nullable', 'integer', 'min:1'],
            'reference' => ['nullable', 'string', 'max:255'],
            'claim_date' => ['nullable', 'date'],
            'approved_at' => [$approved, 'date'],
            'employee.code' => [$approved, 'string', 'max:60'],
            'employee.name' => ['nullable', 'string', 'max:255'],
            'department.code' => ['nullable', 'string', 'max:60'],
            'department.name' => ['nullable', 'string', 'max:255'],
            'total' => [$approved, 'integer'],
            'lines' => [$approved, 'array', 'min:1'],
            'lines.*.category_code' => ['required', 'string', 'max:60'],
            'lines.*.category_name' => ['nullable', 'string', 'max:255'],
            'lines.*.description' => ['nullable', 'string', 'max:1000'],
            'lines.*.expense_date' => ['nullable', 'date'],
            'lines.*.amount' => ['required', 'integer'],
            'payment.paid_on' => [$paid ? 'required' : 'nullable', 'date'],
            'payment.amount' => [$paid ? 'required' : 'nullable', 'integer'],
            'payment.bank_reference' => ['nullable', 'string', 'max:255'],
            'payment.method' => ['nullable', 'string', 'max:40'],
        ]);

        $company = $this->authorizedCompany((int) $validated['company_id']);

        /** @var User $user */
        $user = Auth::user();

        $claim = HrmsExpenseClaim::query()->withoutGlobalScopes()
            ->where('company_id', $company->id)->where('claim_id', $validated['claim_id'])->first();

        if ($paid) {
            return $this->paid($claim, $validated['payment']);
        }
        if ($claim !== null) {
            if ((int) ($validated['version'] ?? 1) !== $claim->version) {
                return new JsonResponse(['message' => "Version {$claim->version} of this claim is already here; claims cannot be replaced after approval yet."], 409);
            }

            return $this->staged($claim, 200);
        }

        $sum = 0;
        foreach ($validated['lines'] as $line) {
            if ((int) $line['amount'] <= 0) {
                return new JsonResponse(['message' => 'Every claim line needs an amount above zero.'], 422);
            }
            $sum += (int) $line['amount'];
        }
        if ($sum !== (int) $validated['total']) {
            return new JsonResponse(['message' => "The lines add up to {$sum}, but the total says {$validated['total']}."], 422);
        }

        $claim = DB::transaction(function () use ($company, $validated, $user): HrmsExpenseClaim {
            $claim = new HrmsExpenseClaim;
            $claim->forceFill([
                'company_id' => $company->id,
                'claim_id' => $validated['claim_id'],
                'version' => (int) ($validated['version'] ?? 1),
                'reference' => $validated['reference'] ?? null,
                'claim_date' => $validated['claim_date'] ?? null,
                'approved_on' => Carbon::parse($validated['approved_at'])->toDateString(),
                'employee_code' => $validated['employee']['code'],
                'employee_name' => $validated['employee']['name'] ?? null,
                'department_code' => $validated['department']['code'] ?? null,
                'department_name' => $validated['department']['name'] ?? null,
                'total' => (int) $validated['total'],
                'lines' => array_values($validated['lines']),
                'status' => HrmsInboxStatus::Pending,
                'created_by' => $user->id,
            ])->save();

            foreach ($claim->categoryCodes() as $code => $name) {
                HrmsCategoryMap::query()->withoutGlobalScopes()
                    ->firstOrNew(['company_id' => $company->id, 'code' => $code])
                    ->fill(['name' => $name])->save();
            }

            return $claim;
        });

        return $this->staged($claim, 201);
    }

    /**
     * @param  array<string, mixed>  $payment
     */
    private function paid(?HrmsExpenseClaim $claim, array $payment): JsonResponse
    {
        if ($claim === null) {
            return new JsonResponse(['message' => 'This claim has not been received yet; send the approved claim first.'], 422);
        }
        if ($claim->payment !== null) {
            return $this->staged($claim, 200);
        }
        if ((int) $payment['amount'] !== $claim->total) {
            return new JsonResponse(['message' => "The payment ({$payment['amount']}) does not match the claim's total ({$claim->total})."], 422);
        }

        $claim->forceFill(['payment' => $payment, 'payment_status' => 'pending'])->save();

        return $this->staged($claim, 201);
    }

    private function staged(HrmsExpenseClaim $claim, int $status): JsonResponse
    {
        return new JsonResponse([
            'inbox_id' => $claim->id,
            'status' => 'pending_review',
            'claim_id' => $claim->claim_id,
            'message' => 'Expense claim received and awaiting review.',
        ], $status);
    }
}
