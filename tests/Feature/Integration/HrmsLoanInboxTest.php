<?php

declare(strict_types=1);

use App\Actions\Integration\ImportHrmsLoanEvent;
use App\Actions\Ledger\PostDraftJournalEntry;
use App\Actions\Ledger\ReverseJournalEntry;
use App\Enums\CompanyRole;
use App\Enums\HrmsPayrollRunStatus;
use App\Enums\JournalStatus;
use App\Filament\Resources\HrmsLoanEvents\Pages\ListHrmsLoanEvents;
use App\Models\HrmsLoanEvent;
use App\Models\JournalEntry;
use Filament\Facades\Filament;
use Laravel\Passport\Passport;
use Livewire\Livewire;

/*
 * Charlie HRMS pushes a company loan when it is released, and any repayment
 * HR records outside payroll. Both wait in a review inbox; the accountant
 * picks the bank or cash account and imports a draft entry against Advances
 * to Employees. Repayments taken through payroll arrive with the payroll run.
 */
beforeEach(function () {
    $this->company = makeCompany();
    $this->client = makeUserWithRole($this->company, CompanyRole::Accountant);
});

function loanReleasedPayload(int $companyId, array $overrides = []): array
{
    return array_replace_recursive([
        'type' => 'loan', 'event' => 'released', 'schema_version' => 1, 'source' => 'charlie_hrms', 'company_id' => $companyId,
        'loan_id' => 'loan-0001', 'reference' => 'LN-2026-0007', 'loan_type' => ['code' => 'COMP', 'name' => 'Company Loan'], 'kind' => 'company',
        'employee' => ['code' => 'EMP-0007'], 'department' => ['code' => 'OPS', 'name' => 'Operations'],
        'released_on' => '2026-06-05', 'principal' => 24_000_00, 'term_months' => 12, 'monthly_amortization' => 2_000_00,
    ], $overrides);
}

function loanPaymentPayload(int $companyId, array $overrides = []): array
{
    return array_replace_recursive([
        'type' => 'loan', 'event' => 'payment', 'company_id' => $companyId, 'loan_id' => 'loan-0001', 'payment_id' => 'pay-0001',
        'paid_on' => '2026-06-20', 'amount' => 5_000_00, 'method' => 'cash', 'remarks' => 'Early partial payment',
    ], $overrides);
}

function pushLoan($test, array $payload)
{
    Passport::actingAs($test->client, ['hrms:post']);

    return $test->flushHeaders()->postJson('/api/v1/hrms/loans', $payload);
}

it('stages a release and an outside payment without touching the ledger', function () {
    pushLoan($this, loanPaymentPayload($this->company->id))->assertStatus(422);   // the loan is not known yet
    pushLoan($this, loanReleasedPayload($this->company->id, ['principal' => 0]))->assertStatus(422);
    pushLoan($this, loanReleasedPayload(999))->assertForbidden();

    pushLoan($this, loanReleasedPayload($this->company->id))->assertCreated()->assertJsonPath('status', 'pending_review');
    pushLoan($this, loanReleasedPayload($this->company->id))->assertOk();
    pushLoan($this, loanPaymentPayload($this->company->id))->assertCreated();
    pushLoan($this, loanPaymentPayload($this->company->id))->assertOk();
    pushLoan($this, loanPaymentPayload($this->company->id, ['payment_id' => 'pay-0002', 'amount' => 1_000_00, 'method' => 'other']))->assertCreated();

    $events = HrmsLoanEvent::query()->orderBy('id')->get();
    expect($events)->toHaveCount(3)
        ->and($events[0]->kind)->toBe('released')
        ->and($events[0]->amount)->toBe(24_000_00)
        ->and($events[0]->event_date->toDateString())->toBe('2026-06-05')
        ->and($events[0]->loan_type_name)->toBe('Company Loan')
        ->and($events[1]->kind)->toBe('payment')
        ->and($events[1]->reference)->toBe('LN-2026-0007')     // carried over from the release
        ->and($events[1]->employee_code)->toBe('EMP-0007')
        ->and($events[1]->status)->toBe(HrmsPayrollRunStatus::Pending)
        ->and(JournalEntry::query()->count())->toBe(0);
});

it('imports a release as an advance paid out, and a payment as money back in', function () {
    pushLoan($this, loanReleasedPayload($this->company->id))->assertCreated();
    pushLoan($this, loanPaymentPayload($this->company->id))->assertCreated();
    [$release, $payment] = HrmsLoanEvent::query()->orderBy('id')->get()->all();
    $advances = account($this->company, '1250')->id;
    $bank = account($this->company, '1120')->id;
    $cash = account($this->company, '1110')->id;

    $out = app(ImportHrmsLoanEvent::class)->handle($release, $bank, $this->client);
    expect($out->status)->toBe(JournalStatus::Draft)
        ->and($out->entry_date->toDateString())->toBe('2026-06-05')
        ->and($out->memo)->toContain('LN-2026-0007')->toContain('EMP-0007')
        ->and($out->lines->firstWhere('account_id', $advances)->debit->minor)->toBe(24_000_00)
        ->and($out->lines->firstWhere('account_id', $bank)->credit->minor)->toBe(24_000_00);

    $in = app(ImportHrmsLoanEvent::class)->handle($payment, $cash, $this->client);
    expect($in->entry_date->toDateString())->toBe('2026-06-20')
        ->and($in->lines->firstWhere('account_id', $cash)->debit->minor)->toBe(5_000_00)
        ->and($in->lines->firstWhere('account_id', $advances)->credit->minor)->toBe(5_000_00)
        ->and($payment->fresh()->status)->toBe(HrmsPayrollRunStatus::Imported);

    expect(fn () => app(ImportHrmsLoanEvent::class)->handle($payment->fresh(), $cash, $this->client))->toThrow(RuntimeException::class);

    $posted = app(PostDraftJournalEntry::class)->handle($out, makeUserWithRole($this->company, CompanyRole::Owner));
    expect($release->fresh()->journal_entry_id)->toBe($posted->id);
    app(ReverseJournalEntry::class)->handle($posted, 'Wrong bank');
    expect($release->fresh()->status)->toBe(HrmsPayrollRunStatus::Pending)->and($release->fresh()->journal_entry_id)->toBeNull();
});

it('works the loans inbox from the screen, one by one and in bulk', function () {
    pushLoan($this, loanReleasedPayload($this->company->id))->assertCreated();
    pushLoan($this, loanReleasedPayload($this->company->id, ['loan_id' => 'loan-0002', 'reference' => 'LN-2026-0008', 'kind' => 'salary_advance',
        'loan_type' => ['code' => 'SA', 'name' => 'Salary Advance'], 'principal' => 3_000_00]))->assertCreated();
    pushLoan($this, loanPaymentPayload($this->company->id))->assertCreated();
    [$first, $second, $payment] = HrmsLoanEvent::query()->orderBy('id')->get()->all();
    $this->actingAs($this->client, 'web');
    Filament::setTenant($this->company);
    $bank = account($this->company, '1120')->id;

    Livewire::test(ListHrmsLoanEvents::class)
        ->assertCanSeeTableRecords([$first, $second, $payment])
        ->assertSee('24,000.00')->assertSee('Salary Advance')->assertSee('Repayment')
        ->callTableAction('import', $first, ['account_id' => $bank])
        ->assertNotified()
        ->callTableBulkAction('importSelected', [$first, $second, $payment], ['account_id' => $bank])
        ->assertNotified('2 loan event(s) imported as drafts')
        ->callTableBulkAction('dismissSelected', [$second]);

    expect(HrmsLoanEvent::query()->where('status', 'imported')->count())->toBe(3)
        ->and(JournalEntry::query()->count())->toBe(3);
});

it('books a loan that was part-repaid before Charlie knew it at what was still owed', function () {
    pushLoan($this, loanReleasedPayload($this->company->id, ['principal' => 12_000_00, 'opening_repaid' => 12_000_00]))->assertStatus(422);
    pushLoan($this, loanReleasedPayload($this->company->id, ['principal' => 12_000_00, 'opening_repaid' => 3_000_00]))->assertCreated();
    $release = HrmsLoanEvent::query()->sole();
    $equity = account($this->company, '3950')->id;

    $draft = app(ImportHrmsLoanEvent::class)->handle($release, $equity, $this->client);

    expect($release->amount)->toBe(12_000_00)
        ->and($draft->lines->firstWhere('account_id', account($this->company, '1250')->id)->debit->minor)->toBe(9_000_00)
        ->and($draft->lines->firstWhere('account_id', $equity)->credit->minor)->toBe(9_000_00);
});
