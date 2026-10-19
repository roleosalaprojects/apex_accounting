<?php

declare(strict_types=1);

use App\Actions\Integration\ImportHrmsPayrollPayment;
use App\Actions\Integration\ImportHrmsPayrollRun;
use App\Actions\Ledger\PostDraftJournalEntry;
use App\Actions\Ledger\ReverseJournalEntry;
use App\Enums\CompanyRole;
use App\Enums\HrmsInboxStatus;
use App\Enums\JournalStatus;
use App\Filament\Resources\HrmsPayrollRuns\Pages\ListHrmsPayrollRuns;
use App\Filament\Resources\JournalEntries\Pages\ListJournalEntries;
use App\Models\Department;
use App\Models\HrmsDepartmentMap;
use App\Models\HrmsPayrollRun;
use App\Models\JournalEntry;
use Filament\Facades\Filament;
use Laravel\Passport\Passport;
use Livewire\Livewire;

/*
 * Charlie HRMS pushes an approved payroll run; it lands in a review inbox,
 * an accountant maps its departments and imports it as a draft entry, and
 * nothing reaches the ledger by itself. Contract agreed 2026-10-01.
 */
beforeEach(function () {
    $this->company = makeCompany();
    $this->client = makeUserWithRole($this->company, CompanyRole::Accountant);
    $this->ops = Department::factory()->create(['company_id' => $this->company->id, 'code' => 'OPS', 'name' => 'Operations']);
});

function payrollBreakdown(array $earnings, array $deductions, array $employer): array
{
    return [
        'earnings' => $earnings + ['basic' => 0, 'overtime' => 0, 'holiday_and_premiums' => 0, 'night_differential' => 0, 'taxable_allowances' => 0, 'non_taxable_allowances' => 0, 'output_pay' => 0, 'other_earnings' => 0],
        'employee_deductions' => $deductions + ['sss' => 0, 'philhealth' => 0, 'pagibig' => 0, 'withholding_tax' => 0, 'loan_repayments' => ['company_loans' => 0, 'sss_loans' => 0, 'pagibig_loans' => 0], 'attendance_deductions' => 0, 'other' => 0],
        'employer_contributions' => $employer + ['sss' => 0, 'ec' => 0, 'philhealth' => 0, 'pagibig' => 0],
    ];
}

/** ₱53,000 gross across OPS and ADMIN, ₱45,500 net, ₱4,960 employer share. */
function payrollRunPayload(int $companyId, array $overrides = []): array
{
    return array_replace_recursive([
        'type' => 'payroll_run', 'event' => 'approved', 'schema_version' => 1, 'source' => 'charlie_hrms',
        'company_id' => $companyId,
        'run_id' => 'd404feb0-263d-47a8-ad6e-e0c83fb53330', 'version' => 1, 'status' => 'approved',
        'reference' => 'SEMI-10-25: Jun 1 – Jun 15, 2026',
        'pay_period' => ['name' => 'Jun 1 – Jun 15, 2026', 'start' => '2026-06-01', 'end' => '2026-06-15', 'schedule' => 'SEMI-10-25'],
        'pay_date' => '2026-06-25', 'currency' => 'PHP', 'employee_count' => 5, 'approved_at' => '2026-06-23T10:15:00+08:00',
        'amounts' => ['gross_pay' => 53_000_00, 'employer_contributions' => 4_960_00, 'withholding_tax' => 2_500_00, 'statutory_employee' => 3_100_00,
            'loan_repayments' => 1_500_00, 'attendance_deductions' => 300_00, 'other_deductions' => 100_00, 'net_pay' => 45_500_00],
        'breakdown' => payrollBreakdown(
            ['basic' => 50_000_00, 'overtime' => 2_000_00, 'taxable_allowances' => 1_000_00],
            ['sss' => 1_800_00, 'philhealth' => 900_00, 'pagibig' => 400_00, 'withholding_tax' => 2_500_00,
                'loan_repayments' => ['company_loans' => 1_000_00, 'sss_loans' => 500_00, 'pagibig_loans' => 0], 'attendance_deductions' => 300_00, 'other' => 100_00],
            ['sss' => 3_600_00, 'ec' => 60_00, 'philhealth' => 900_00, 'pagibig' => 400_00],
        ),
        'by_department' => [
            ['code' => 'OPS', 'name' => 'Operations', 'employee_count' => 3,
                'amounts' => ['gross_pay' => 32_000_00, 'employer_contributions' => 2_730_00, 'withholding_tax' => 1_500_00, 'statutory_employee' => 1_700_00,
                    'loan_repayments' => 1_500_00, 'attendance_deductions' => 300_00, 'other_deductions' => 0, 'net_pay' => 27_000_00],
                'breakdown' => payrollBreakdown(
                    ['basic' => 30_000_00, 'overtime' => 2_000_00],
                    ['sss' => 1_000_00, 'philhealth' => 500_00, 'pagibig' => 200_00, 'withholding_tax' => 1_500_00,
                        'loan_repayments' => ['company_loans' => 1_000_00, 'sss_loans' => 500_00, 'pagibig_loans' => 0], 'attendance_deductions' => 300_00],
                    ['sss' => 2_000_00, 'ec' => 30_00, 'philhealth' => 500_00, 'pagibig' => 200_00],
                )],
            ['code' => 'ADMIN', 'name' => 'Administration', 'employee_count' => 2,
                'amounts' => ['gross_pay' => 21_000_00, 'employer_contributions' => 2_230_00, 'withholding_tax' => 1_000_00, 'statutory_employee' => 1_400_00,
                    'loan_repayments' => 0, 'attendance_deductions' => 0, 'other_deductions' => 100_00, 'net_pay' => 18_500_00],
                'breakdown' => payrollBreakdown(
                    ['basic' => 20_000_00, 'taxable_allowances' => 1_000_00],
                    ['sss' => 800_00, 'philhealth' => 400_00, 'pagibig' => 200_00, 'withholding_tax' => 1_000_00, 'other' => 100_00],
                    ['sss' => 1_600_00, 'ec' => 30_00, 'philhealth' => 400_00, 'pagibig' => 200_00],
                )],
        ],
    ], $overrides);
}

function pushRun($test, array $payload, ?string $key = null)
{
    Passport::actingAs($test->client, ['hrms:post']);

    return $test->flushHeaders()->withHeaders($key ? ['Idempotency-Key' => $key] : [])->postJson('/api/v1/hrms/payroll', $payload);
}

it('lands an approved run in the inbox without touching the ledger, and learns its departments', function () {
    pushRun($this, payrollRunPayload($this->company->id), 'charlie:d404feb0:v1')
        ->assertCreated()->assertJsonPath('status', 'pending_review')->assertJsonStructure(['inbox_id']);

    $run = HrmsPayrollRun::query()->sole();
    expect($run->status)->toBe(HrmsInboxStatus::Pending)
        ->and($run->pay_date->toDateString())->toBe('2026-06-25')
        ->and($run->amounts['net_pay'])->toBe(45_500_00)
        ->and(JournalEntry::query()->count())->toBe(0)
        ->and(HrmsDepartmentMap::query()->where('code', 'OPS')->sole()->department_id)->toBe($this->ops->id)   // matched by code
        ->and(HrmsDepartmentMap::query()->where('code', 'ADMIN')->sole()->department_id)->toBeNull();

    // The same push again is the same run, not a second one.
    pushRun($this, payrollRunPayload($this->company->id))->assertOk()->assertJsonPath('inbox_id', $run->id);
    expect(HrmsPayrollRun::query()->count())->toBe(1);
});

it('refuses runs that do not reconcile, carry a negative net, or name another company', function () {
    pushRun($this, payrollRunPayload($this->company->id, ['amounts' => ['net_pay' => 45_000_00]]))
        ->assertStatus(422)->assertJsonPath('message', fn (string $m): bool => str_contains($m, 'net pay'));

    $negative = payrollRunPayload($this->company->id);
    $negative['by_department'][1]['amounts']['net_pay'] = -2_960;
    pushRun($this, $negative)->assertStatus(422)->assertJsonPath('message', fn (string $m): bool => str_contains($m, 'ADMIN') && str_contains($m, 'negative'));

    $skewed = payrollRunPayload($this->company->id);
    $skewed['by_department'][0]['breakdown']['earnings']['basic'] = 29_000_00;
    pushRun($this, $skewed)->assertStatus(422);

    pushRun($this, payrollRunPayload(999))->assertForbidden();
    expect(HrmsPayrollRun::query()->count())->toBe(0);
});

it('imports a run as a draft entry: expense by department, each agency and the net pay as payables', function () {
    pushRun($this, payrollRunPayload($this->company->id))->assertCreated();
    $run = HrmsPayrollRun::query()->sole();
    $admin = Department::factory()->create(['company_id' => $this->company->id, 'code' => 'ADM', 'name' => 'Admin']);

    $draft = app(ImportHrmsPayrollRun::class)->handle($run, ['ADMIN' => $admin->id], $this->client);

    expect($draft->status)->toBe(JournalStatus::Draft)
        ->and($draft->entry_date->toDateString())->toBe('2026-06-25')
        ->and($draft->total_debits->minor)->toBe(57_960_00)
        ->and($run->fresh()->status)->toBe(HrmsInboxStatus::Imported)
        ->and(HrmsDepartmentMap::query()->where('code', 'ADMIN')->sole()->department_id)->toBe($admin->id);

    $net = fn (string $code, ?int $departmentId = null): int => (int) $draft->lines
        ->where('account_id', account($this->company, $code)->id)
        ->when($departmentId !== null, fn ($lines) => $lines->where('department_id', $departmentId))
        ->sum(fn ($line): int => $line->debit->minor - $line->credit->minor);

    expect($net('6300'))->toBe(52_700_00)                    // gross less attendance deductions
        ->and($net('6300', $this->ops->id))->toBe(31_700_00)
        ->and($net('6300', $admin->id))->toBe(21_000_00)
        ->and($net('6310'))->toBe(4_960_00)
        ->and($net('6310', $this->ops->id))->toBe(2_730_00)
        ->and($net('2220'))->toBe(-2_500_00)                // withholding tax on compensation
        ->and($net('2231'))->toBe(-5_960_00)                // SSS: EE 1,800 + ER 3,600 + EC 60 + SSS loans 500
        ->and($net('2232'))->toBe(-1_800_00)                // PhilHealth EE + ER
        ->and($net('2233'))->toBe(-800_00)                  // Pag-IBIG EE + ER
        ->and($net('1250'))->toBe(-1_000_00)                // company loan repayments
        ->and($net('2250'))->toBe(-100_00)                  // other deductions
        ->and($net('2240'))->toBe(-45_500_00);              // net pay payable

    // Posting the draft keeps the run pointing at the posted entry; reversing it returns the run to the inbox.
    $posted = app(PostDraftJournalEntry::class)->handle($draft, makeUserWithRole($this->company, CompanyRole::Owner));
    expect($run->fresh()->journal_entry_id)->toBe($posted->id);
    app(ReverseJournalEntry::class)->handle($posted, 'Wrong period');
    expect($run->fresh()->status)->toBe(HrmsInboxStatus::Pending)->and($run->fresh()->journal_entry_id)->toBeNull();
});

it('carries a deferred deduction as owed by the employee, and clears it when arrears are collected', function () {
    // One ADMIN payslip could not cover ₱29.60 of its deductions; ₱10.00 deferred earlier is collected now.
    $payload = payrollRunPayload($this->company->id);
    foreach ([&$payload, &$payload['by_department'][1]] as &$part) {
        $part['amounts']['deferred_deductions'] = 29_60;
        $part['amounts']['arrears_collected'] = 10_00;
        $part['amounts']['net_pay'] += 19_60;
        $part['breakdown']['employee_deductions']['deferred_deductions'] = 29_60;
        $part['breakdown']['employee_deductions']['arrears_collected'] = 10_00;
    }
    unset($part);
    $payload['by_department'][0]['amounts'] += ['deferred_deductions' => 0, 'arrears_collected' => 0];

    pushRun($this, $payload)->assertCreated();
    $draft = app(ImportHrmsPayrollRun::class)->handle(HrmsPayrollRun::query()->sole(), [], $this->client);

    $advances = $draft->lines->where('account_id', account($this->company, '1250')->id);
    expect((int) $advances->sum(fn ($line): int => $line->debit->minor))->toBe(29_60)
        ->and((int) $advances->sum(fn ($line): int => $line->credit->minor))->toBe(1_000_00 + 10_00)
        ->and($draft->lines->firstWhere('account_id', account($this->company, '2240')->id)->credit->minor)->toBe(45_519_60);

    // A deferral that is not in the breakdown does not reconcile.
    $payload['run_id'] = 'another-run';
    $payload['breakdown']['employee_deductions']['deferred_deductions'] = 0;
    pushRun($this, $payload)->assertStatus(422);
});

it('books a shortfall the company waives as salaries expense of that department', function () {
    $payload = payrollRunPayload($this->company->id);
    foreach ([&$payload, &$payload['by_department'][0]] as &$part) {
        $part['amounts']['waived_deductions'] = 50_00;
        $part['amounts']['net_pay'] += 50_00;
        $part['breakdown']['employee_deductions']['waived_deductions'] = 50_00;
    }
    unset($part);
    $payload['by_department'][1]['amounts']['waived_deductions'] = 0;

    pushRun($this, $payload)->assertCreated();
    $draft = app(ImportHrmsPayrollRun::class)->handle(HrmsPayrollRun::query()->sole(), [], $this->client);

    $salaries = $draft->lines->where('account_id', account($this->company, '6300')->id)->where('department_id', $this->ops->id);
    expect((int) $salaries->sum(fn ($line): int => $line->debit->minor - $line->credit->minor))->toBe(31_750_00)
        ->and($draft->lines->where('account_id', account($this->company, '1250')->id)->sum(fn ($line): int => $line->debit->minor))->toBe(0)
        ->and($draft->lines->firstWhere('account_id', account($this->company, '2240')->id)->credit->minor)->toBe(45_550_00);
});

it('replaces an earlier version: a pending one in place, a posted one by reversal', function () {
    pushRun($this, payrollRunPayload($this->company->id))->assertCreated();
    $v1 = HrmsPayrollRun::query()->sole();
    $draft = app(ImportHrmsPayrollRun::class)->handle($v1, [], $this->client);
    $posted = app(PostDraftJournalEntry::class)->handle($draft, makeUserWithRole($this->company, CompanyRole::Owner));

    pushRun($this, payrollRunPayload($this->company->id, ['version' => 2]))->assertCreated();

    $v2 = HrmsPayrollRun::query()->where('version', 2)->sole();
    expect($v1->fresh()->status)->toBe(HrmsInboxStatus::Superseded)
        ->and($posted->fresh()->status)->toBe(JournalStatus::Reversed)
        ->and($v2->status)->toBe(HrmsInboxStatus::Pending);

    // The paid event is pushed once per run, so the payment follows the run to its new version.
    pushRun($this, ['type' => 'payroll_run', 'event' => 'paid', 'company_id' => $this->company->id, 'run_id' => 'd404feb0-263d-47a8-ad6e-e0c83fb53330', 'version' => 2,
        'payment' => ['paid_on' => '2026-06-25', 'amount' => 45_500_00]])->assertCreated();
    pushRun($this, payrollRunPayload($this->company->id, ['version' => 3]))->assertCreated();
    expect(HrmsPayrollRun::query()->where('version', 3)->sole()->payment_status)->toBe('pending');
    pushRun($this, payrollRunPayload($this->company->id, ['version' => 4, 'amounts' => ['other_deductions' => 200_00, 'net_pay' => 45_400_00],
        'breakdown' => ['employee_deductions' => ['other' => 200_00]],
        'by_department' => [1 => ['amounts' => ['other_deductions' => 200_00, 'net_pay' => 18_400_00], 'breakdown' => ['employee_deductions' => ['other' => 200_00]]]]]))->assertCreated();
    expect(HrmsPayrollRun::query()->where('version', 4)->sole()->payment)->toBeNull();   // a different net pay needs a fresh paid event
    expect($v2->fresh()->status)->toBe(HrmsInboxStatus::Superseded);

    pushRun($this, payrollRunPayload($this->company->id, ['version' => 2]))->assertStatus(409);
});

it('refuses breakdown figures it cannot post, and imports a department row that has no breakdown', function () {
    $unknown = payrollRunPayload($this->company->id);
    $unknown['breakdown']['earnings']['thirteenth_month'] = 1_000_00;
    $unknown['breakdown']['earnings']['basic'] -= 1_000_00;
    pushRun($this, $unknown)->assertStatus(422)->assertJsonPath('message', fn (string $m): bool => str_contains($m, 'thirteenth_month'));

    $negative = payrollRunPayload($this->company->id);
    $negative['breakdown']['earnings']['other_earnings'] = -500_00;
    $negative['breakdown']['earnings']['basic'] += 500_00;
    pushRun($this, $negative)->assertStatus(422);

    // A zero department row may come without a breakdown and must still import.
    $sparse = payrollRunPayload($this->company->id);
    $sparse['by_department'][] = ['code' => 'IDLE', 'name' => 'Idle', 'employee_count' => 0, 'amounts' => []];
    pushRun($this, $sparse)->assertCreated();
    $draft = app(ImportHrmsPayrollRun::class)->handle(HrmsPayrollRun::query()->sole(), [], $this->client);
    expect($draft->total_debits->minor)->toBe(57_960_00);
});

it('takes the paid event and clears net pay payable against the bank the accountant picks', function () {
    $paid = ['type' => 'payroll_run', 'event' => 'paid', 'schema_version' => 1, 'source' => 'charlie_hrms', 'company_id' => $this->company->id,
        'run_id' => 'd404feb0-263d-47a8-ad6e-e0c83fb53330', 'version' => 1,
        'payment' => ['paid_on' => '2026-06-25', 'amount' => 45_500_00, 'bank_reference' => 'PAYROLL Jun 1-15', 'method' => 'bank_transfer']];

    pushRun($this, $paid)->assertStatus(422);   // nothing to pay yet

    pushRun($this, payrollRunPayload($this->company->id))->assertCreated();
    pushRun($this, $paid, 'charlie:d404feb0:paid')->assertCreated()->assertJsonPath('status', 'pending_review');

    $run = HrmsPayrollRun::query()->sole();
    expect($run->payment['amount'])->toBe(45_500_00)->and($run->payment_status)->toBe('pending');

    // The payment clears a liability, so the run itself must have been imported first.
    expect(fn () => app(ImportHrmsPayrollPayment::class)->handle($run, account($this->company, '1120')->id, $this->client))
        ->toThrow(RuntimeException::class, 'first');
    app(ImportHrmsPayrollRun::class)->handle($run, [], $this->client);

    $draft = app(ImportHrmsPayrollPayment::class)->handle($run->fresh(), account($this->company, '1120')->id, $this->client);
    expect($draft->status)->toBe(JournalStatus::Draft)
        ->and($draft->lines->firstWhere('account_id', account($this->company, '2240')->id)->debit->minor)->toBe(45_500_00)
        ->and($draft->lines->firstWhere('account_id', account($this->company, '1120')->id)->credit->minor)->toBe(45_500_00)
        ->and($run->fresh()->payment_status)->toBe('imported');
});

it('works the inbox from the screen', function () {
    pushRun($this, payrollRunPayload($this->company->id))->assertCreated();
    $run = HrmsPayrollRun::query()->sole();
    $this->actingAs($this->client, 'web');
    Filament::setTenant($this->company);

    Livewire::test(ListHrmsPayrollRuns::class)
        ->assertCanSeeTableRecords([$run])
        ->assertSee('45,500.00')
        ->callTableAction('import', $run, ['departments' => ['OPS' => $this->ops->id, 'ADMIN' => null]])
        ->assertNotified();

    expect($run->fresh()->status)->toBe(HrmsInboxStatus::Imported)
        ->and(JournalEntry::query()->sole()->status)->toBe(JournalStatus::Draft);
});

it('imports, dismisses and restores runs in bulk, then posts the drafts in bulk', function () {
    pushRun($this, payrollRunPayload($this->company->id))->assertCreated();
    pushRun($this, payrollRunPayload($this->company->id, ['run_id' => 'run-2', 'pay_date' => '2026-06-10']))->assertCreated();
    pushRun($this, payrollRunPayload($this->company->id, ['run_id' => 'run-3']))->assertCreated();
    pushRun($this, ['type' => 'payroll_run', 'event' => 'paid', 'company_id' => $this->company->id, 'run_id' => 'run-2', 'version' => 1,
        'payment' => ['paid_on' => '2026-06-10', 'amount' => 45_500_00]])->assertCreated();
    [$first, $second, $third] = HrmsPayrollRun::query()->orderBy('id')->get()->all();
    $this->actingAs(makeUserWithRole($this->company, CompanyRole::Owner), 'web');
    Filament::setTenant($this->company);

    Livewire::test(ListHrmsPayrollRuns::class)
        ->callTableBulkAction('dismissSelected', [$third])
        ->callTableBulkAction('importSelected', [$first, $second, $third])
        ->assertNotified('2 run(s) imported as drafts')
        ->callTableBulkAction('importPaymentsSelected', [$first, $second], ['account_id' => account($this->company, '1120')->id])
        ->assertNotified('1 payment(s) imported as drafts')
        ->callTableBulkAction('restoreSelected', [$first, $third]);

    expect($first->fresh()->status)->toBe(HrmsInboxStatus::Imported)
        ->and($second->fresh()->status)->toBe(HrmsInboxStatus::Imported)
        ->and($second->fresh()->payment_status)->toBe('imported')
        ->and($third->fresh()->status)->toBe(HrmsInboxStatus::Pending);

    $drafts = JournalEntry::query()->where('status', JournalStatus::Draft->value)->get();
    expect($drafts)->toHaveCount(3);

    Livewire::test(ListJournalEntries::class)
        ->callTableBulkAction('postSelected', $drafts)
        ->assertNotified('3 draft(s) posted');

    expect(JournalEntry::query()->where('status', JournalStatus::Posted->value)->count())->toBe(3)
        ->and(JournalEntry::query()->where('status', JournalStatus::Draft->value)->count())->toBe(0)
        ->and($second->fresh()->journalEntry->status)->toBe(JournalStatus::Posted);

    // A bookkeeper can draft but not post, so the bulk post is not theirs to run.
    pushRun($this, payrollRunPayload($this->company->id, ['run_id' => 'run-4']))->assertCreated();
    $draft = app(ImportHrmsPayrollRun::class)->handle(HrmsPayrollRun::query()->where('run_id', 'run-4')->sole(), [], $this->client);
    $this->actingAs(makeUserWithRole($this->company, CompanyRole::Bookkeeper), 'web');
    Livewire::test(ListJournalEntries::class)->callTableBulkAction('postSelected', [$draft]);
    expect($draft->fresh()->status)->toBe(JournalStatus::Draft);
});
