<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\Integration\ReceiveHrmsPayrollRun;
use App\Exceptions\Ledger\LedgerException;
use App\Models\HrmsPayrollRun;
use App\Models\User;
use App\Services\Integration\HrmsPayrollPayload;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

/**
 * POST /api/v1/hrms/payroll — Charlie HRMS pushes a payroll run when it is
 * approved, and again when it is paid (§14). The run is staged in the
 * integration inbox for an accountant to import; nothing is posted here.
 * Requires the hrms:post scope.
 */
final class HrmsPayrollController extends ApiController
{
    public function store(Request $request, HrmsPayrollPayload $payload, ReceiveHrmsPayrollRun $receive): JsonResponse
    {
        $paid = $request->input('event') === 'paid';

        $validated = $request->validate([
            'company_id' => ['required', 'integer'],
            'event' => ['required', Rule::in(['approved', 'paid'])],
            'run_id' => ['required', 'string', 'max:64'],
            'version' => ['required', 'integer', 'min:1'],
            'reference' => ['nullable', 'string', 'max:255'],
            'pay_date' => [$paid ? 'nullable' : 'required', 'date'],
            'pay_period' => ['nullable', 'array'],
            'pay_period.start' => ['nullable', 'date'],
            'pay_period.end' => ['nullable', 'date'],
            'employee_count' => ['nullable', 'integer', 'min:0'],
            'amounts' => [$paid ? 'nullable' : 'required', 'array'],
            'amounts.*' => ['integer'],
            'breakdown' => [$paid ? 'nullable' : 'required', 'array'],
            'by_department' => ['nullable', 'array'],
            'by_department.*.code' => ['required', 'string', 'max:60'],
            'payment' => [$paid ? 'required' : 'nullable', 'array'],
            'payment.paid_on' => [$paid ? 'required' : 'nullable', 'date'],
            'payment.amount' => [$paid ? 'required' : 'nullable', 'integer', 'min:0'],
            'payment.bank_reference' => ['nullable', 'string', 'max:255'],
            'payment.method' => ['nullable', 'string', 'max:40'],
        ]);

        $company = $this->authorizedCompany((int) $validated['company_id']);

        /** @var User $user */
        $user = Auth::user();

        if ($paid) {
            return $this->paid($company->id, $validated);
        }

        $problem = $payload->problem($request->all());
        if ($problem !== null) {
            return new JsonResponse(['message' => $problem], 422);
        }

        $latest = $this->runs($company->id, $validated['run_id'])->orderByDesc('version')->first();
        if ($latest !== null && $latest->version > (int) $validated['version']) {
            return new JsonResponse(['message' => "Version {$latest->version} of this run has already been received."], 409);
        }
        if ($latest !== null && $latest->version === (int) $validated['version']) {
            return $this->staged($latest, 200);
        }

        try {
            $run = $receive->handle($company->id, $request->all(), $user);
        } catch (LedgerException $e) {
            return new JsonResponse(['message' => 'The earlier version could not be replaced: '.$e->getMessage()], 422);
        }

        return $this->staged($run, 201);
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function paid(int $companyId, array $validated): JsonResponse
    {
        $run = $this->runs($companyId, $validated['run_id'])->where('status', '!=', 'superseded')->orderByDesc('version')->first();
        if ($run === null) {
            return new JsonResponse(['message' => 'This run has not been received yet; send the approved run first.'], 422);
        }
        if ($run->payment !== null) {
            return $this->staged($run, 200);
        }
        $amount = (int) $validated['payment']['amount'];
        if ($amount !== (int) $run->amounts['net_pay']) {
            return new JsonResponse(['message' => "The payment ({$amount}) does not match the run's net pay ({$run->amounts['net_pay']})."], 422);
        }

        $run->forceFill(['payment' => $validated['payment'], 'payment_status' => 'pending'])->save();

        return $this->staged($run, 201);
    }

    /**
     * @return Builder<HrmsPayrollRun>
     */
    private function runs(int $companyId, string $runId)
    {
        return HrmsPayrollRun::query()->withoutGlobalScopes()->where('company_id', $companyId)->where('run_id', $runId);
    }

    private function staged(HrmsPayrollRun $run, int $status): JsonResponse
    {
        return new JsonResponse([
            'inbox_id' => $run->id,
            'status' => 'pending_review',
            'run_id' => $run->run_id,
            'version' => $run->version,
            'message' => 'Payroll run received and awaiting review.',
        ], $status);
    }
}
