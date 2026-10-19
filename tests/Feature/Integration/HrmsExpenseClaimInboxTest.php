<?php

declare(strict_types=1);

use App\Actions\Integration\ImportHrmsExpenseClaim;
use App\Actions\Integration\ImportHrmsExpenseClaimPayment;
use App\Actions\Ledger\PostDraftJournalEntry;
use App\Actions\Ledger\ReverseJournalEntry;
use App\Enums\CompanyRole;
use App\Enums\HrmsInboxStatus;
use App\Enums\JournalStatus;
use App\Filament\Resources\HrmsExpenseClaims\Pages\ListHrmsExpenseClaims;
use App\Models\Department;
use App\Models\HrmsCategoryMap;
use App\Models\HrmsExpenseClaim;
use App\Models\JournalEntry;
use Filament\Facades\Filament;
use Laravel\Passport\Passport;
use Livewire\Livewire;

/*
 * Charlie HRMS pushes an expense claim when it is approved and again when it
 * is reimbursed. Both wait in a review inbox; an accountant maps the claim's
 * category to an expense account and imports a draft entry.
 */
beforeEach(function () {
    $this->company = makeCompany();
    $this->client = makeUserWithRole($this->company, CompanyRole::Accountant);
    $this->ops = Department::factory()->create(['company_id' => $this->company->id, 'code' => 'OPS', 'name' => 'Operations']);
});

function claimPayload(int $companyId, array $overrides = []): array
{
    return array_replace_recursive([
        'type' => 'expense_claim', 'event' => 'approved', 'schema_version' => 1, 'source' => 'charlie_hrms',
        'company_id' => $companyId, 'claim_id' => '7b1f0c1e-claim-0001', 'version' => 1, 'reference' => 'EXP-2026-0042',
        'claim_date' => '2026-06-10', 'approved_at' => '2026-06-12T09:30:00+08:00',
        'employee' => ['code' => 'EMP-0007', 'name' => 'Maria Santos'],
        'department' => ['code' => 'OPS', 'name' => 'Operations'],
        'currency' => 'PHP', 'total' => 1_850_00,
        'lines' => [['category_code' => 'TRAVEL', 'category_name' => 'Travel', 'description' => 'Bus fare to Cabanatuan', 'expense_date' => '2026-06-08', 'amount' => 1_850_00]],
    ], $overrides);
}

function claimPaidPayload(int $companyId): array
{
    return ['type' => 'expense_claim', 'event' => 'paid', 'schema_version' => 1, 'source' => 'charlie_hrms', 'company_id' => $companyId,
        'claim_id' => '7b1f0c1e-claim-0001', 'version' => 1,
        'payment' => ['paid_on' => '2026-06-15', 'amount' => 1_850_00, 'bank_reference' => 'EXP-2026-0042']];
}

function pushClaim($test, array $payload)
{
    Passport::actingAs($test->client, ['hrms:post']);

    return $test->flushHeaders()->postJson('/api/v1/hrms/expense-claims', $payload);
}

it('lands an approved claim in the inbox without touching the ledger, and learns its category', function () {
    pushClaim($this, claimPayload($this->company->id))->assertCreated()->assertJsonPath('status', 'pending_review');

    $claim = HrmsExpenseClaim::query()->sole();
    expect($claim->status)->toBe(HrmsInboxStatus::Pending)
        ->and($claim->total)->toBe(1_850_00)
        ->and($claim->approved_on->toDateString())->toBe('2026-06-12')
        ->and($claim->employee_name)->toBe('Maria Santos')
        ->and(JournalEntry::query()->count())->toBe(0)
        ->and(HrmsCategoryMap::query()->where('code', 'TRAVEL')->sole()->account_id)->toBeNull();

    pushClaim($this, claimPayload($this->company->id))->assertOk()->assertJsonPath('inbox_id', $claim->id);
    pushClaim($this, claimPayload($this->company->id, ['version' => 2, 'total' => 2_000_00, 'lines' => [['amount' => 2_000_00]]]))->assertStatus(409);
    expect(HrmsExpenseClaim::query()->count())->toBe(1)->and($claim->fresh()->total)->toBe(1_850_00);
});

it('refuses claims that do not add up, and payments for claims it has not seen', function () {
    pushClaim($this, claimPayload($this->company->id, ['total' => 1_900_00]))->assertStatus(422);
    pushClaim($this, claimPayload($this->company->id, ['total' => 0, 'lines' => [['amount' => 0]]]))->assertStatus(422);
    pushClaim($this, claimPayload(999))->assertForbidden();
    pushClaim($this, claimPaidPayload($this->company->id))->assertStatus(422);

    pushClaim($this, claimPayload($this->company->id, ['employee' => ['name' => null]]))->assertCreated();   // a name is optional
    $short = claimPaidPayload($this->company->id);
    $short['payment']['amount'] = 1_000_00;
    pushClaim($this, $short)->assertStatus(422);
});

it('imports a claim as a draft: expense for the department against reimbursements payable, then the payment', function () {
    pushClaim($this, claimPayload($this->company->id))->assertCreated();
    $claim = HrmsExpenseClaim::query()->sole();
    $travel = account($this->company, '6600')->id;

    // Nothing to post to until the category has an account.
    expect(fn () => app(ImportHrmsExpenseClaim::class)->handle($claim, [], $this->client))->toThrow(RuntimeException::class, 'TRAVEL');

    $draft = app(ImportHrmsExpenseClaim::class)->handle($claim, ['TRAVEL' => $travel], $this->client);
    $expense = $draft->lines->firstWhere('account_id', $travel);

    expect($draft->status)->toBe(JournalStatus::Draft)
        ->and($draft->entry_date->toDateString())->toBe('2026-06-12')
        ->and($draft->memo)->toContain('EXP-2026-0042')->toContain('Maria Santos')
        ->and($expense->debit->minor)->toBe(1_850_00)
        ->and($expense->department_id)->toBe($this->ops->id)
        ->and($draft->lines->firstWhere('account_id', account($this->company, '2260')->id)->credit->minor)->toBe(1_850_00)
        ->and(HrmsCategoryMap::query()->where('code', 'TRAVEL')->sole()->account_id)->toBe($travel)
        ->and($claim->fresh()->status)->toBe(HrmsInboxStatus::Imported);

    $posted = app(PostDraftJournalEntry::class)->handle($draft, makeUserWithRole($this->company, CompanyRole::Owner));
    expect($claim->fresh()->journal_entry_id)->toBe($posted->id);

    pushClaim($this, claimPaidPayload($this->company->id))->assertCreated();
    $other = HrmsExpenseClaim::query()->sole();
    $other->forceFill(['status' => HrmsInboxStatus::Dismissed])->save();
    expect(fn () => app(ImportHrmsExpenseClaimPayment::class)->handle($other, account($this->company, '1110')->id, $this->client))
        ->toThrow(RuntimeException::class, 'first');     // a dismissed claim was never owed
    $other->forceFill(['status' => HrmsInboxStatus::Imported])->save();
    $payment = app(ImportHrmsExpenseClaimPayment::class)->handle($claim->fresh(), account($this->company, '1110')->id, $this->client);
    expect($payment->lines->firstWhere('account_id', account($this->company, '2260')->id)->debit->minor)->toBe(1_850_00)
        ->and($payment->lines->firstWhere('account_id', account($this->company, '1110')->id)->credit->minor)->toBe(1_850_00)
        ->and($payment->entry_date->toDateString())->toBe('2026-06-15')
        ->and($claim->fresh()->payment_status)->toBe('imported');

    app(ReverseJournalEntry::class)->handle($posted, 'Wrong account');
    expect($claim->fresh()->status)->toBe(HrmsInboxStatus::Pending);
});

it('works the claims inbox from the screen, one by one and in bulk', function () {
    pushClaim($this, claimPayload($this->company->id))->assertCreated();
    pushClaim($this, claimPayload($this->company->id, ['claim_id' => 'claim-0002', 'reference' => 'EXP-2026-0043']))->assertCreated();
    pushClaim($this, claimPayload($this->company->id, ['claim_id' => 'claim-0003', 'reference' => 'EXP-2026-0044',
        'lines' => [['category_code' => 'MEAL', 'category_name' => 'Meals']]]))->assertCreated();
    [$first, $second, $third] = HrmsExpenseClaim::query()->orderBy('id')->get()->all();
    $field = Department::factory()->create(['company_id' => $this->company->id, 'code' => 'FLD', 'name' => 'Field']);
    $this->actingAs($this->client, 'web');
    Filament::setTenant($this->company);

    Livewire::test(ListHrmsExpenseClaims::class)
        ->assertCanSeeTableRecords([$first, $second, $third])
        ->assertSee('Maria Santos')->assertSee('1,850.00')
        ->callTableAction('import', $first, ['accounts' => ['TRAVEL' => account($this->company, '6600')->id], 'departments' => ['OPS' => $field->id]])
        ->assertNotified()
        ->callTableBulkAction('importSelected', [$second, $third])   // MEAL has no account yet
        ->assertNotified();

    expect($first->fresh()->status)->toBe(HrmsInboxStatus::Imported)
        ->and($second->fresh()->status)->toBe(HrmsInboxStatus::Imported)
        ->and($third->fresh()->status)->toBe(HrmsInboxStatus::Pending)
        ->and(JournalEntry::query()->count())->toBe(2)
        // The department picked on the first claim is remembered for the second.
        ->and(JournalEntry::query()->with('lines')->get()->flatMap->lines->where('debit.minor', '>', 0)->pluck('department_id')->all())->toBe([$field->id, $field->id]);
});
