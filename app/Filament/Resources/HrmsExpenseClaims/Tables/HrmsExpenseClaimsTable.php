<?php

declare(strict_types=1);

namespace App\Filament\Resources\HrmsExpenseClaims\Tables;

use App\Actions\Integration\ImportHrmsExpenseClaim;
use App\Actions\Integration\ImportHrmsExpenseClaimPayment;
use App\Enums\AccountSubtype;
use App\Enums\AccountType;
use App\Enums\HrmsPayrollRunStatus;
use App\Models\Account;
use App\Models\Department;
use App\Models\HrmsCategoryMap;
use App\Models\HrmsDepartmentMap;
use App\Models\HrmsExpenseClaim;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Throwable;

class HrmsExpenseClaimsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('approved_on')->label('Approved')->date()->sortable(),
                TextColumn::make('reference')->label('Claim')->placeholder('—')->searchable(),
                TextColumn::make('employee_name')->label('Employee')->searchable(['employee_name', 'employee_code'])
                    ->state(fn (HrmsExpenseClaim $c): string => $c->employeeLabel())
                    ->description(fn (HrmsExpenseClaim $c): ?string => $c->department_name ?? $c->department_code),
                TextColumn::make('category')->label('Category')
                    ->state(fn (HrmsExpenseClaim $c): string => implode(', ', $c->categoryCodes()))
                    ->description(fn (HrmsExpenseClaim $c): ?string => $c->lines[0]['description'] ?? null),
                TextColumn::make('total')->label('Amount')->alignEnd()
                    ->state(fn (HrmsExpenseClaim $c): string => number_format($c->total / 100, 2)),
                TextColumn::make('status')->badge()
                    ->formatStateUsing(fn (HrmsPayrollRunStatus $state): string => ucfirst($state->value))
                    ->color(fn (HrmsPayrollRunStatus $state): string => match ($state) {
                        HrmsPayrollRunStatus::Imported => 'success',
                        HrmsPayrollRunStatus::Pending => 'warning',
                        HrmsPayrollRunStatus::Dismissed, HrmsPayrollRunStatus::Superseded => 'gray',
                    }),
                TextColumn::make('journalEntry.id')->label('Entry')->prefix('#')->placeholder('—')->toggleable(),
                TextColumn::make('payment_status')->label('Reimbursement')->badge()->placeholder('Not reimbursed yet')
                    ->formatStateUsing(fn (string $state): string => $state === 'pending' ? 'Reimbursed — to import' : 'Imported')
                    ->color(fn (string $state): string => $state === 'pending' ? 'warning' : 'success'),
            ])
            ->defaultSort('approved_on', 'desc')
            ->filters([
                SelectFilter::make('status')->options([
                    HrmsPayrollRunStatus::Pending->value => 'Pending',
                    HrmsPayrollRunStatus::Imported->value => 'Imported',
                    HrmsPayrollRunStatus::Dismissed->value => 'Dismissed',
                ]),
                SelectFilter::make('payment_status')->label('Reimbursement')->options(['pending' => 'To import', 'imported' => 'Imported']),
            ])
            ->recordActions([
                Action::make('import')
                    ->label('Import as draft')->icon('heroicon-o-arrow-right-circle')->color('success')
                    ->authorize('import')
                    ->modalHeading('Import expense claim')
                    ->modalDescription('Creates a draft journal entry: the expense against Employee Reimbursements Payable. The account picked for a category is remembered for later claims.')
                    ->schema(fn (HrmsExpenseClaim $record): array => self::categorySelects($record))
                    ->visible(fn (HrmsExpenseClaim $c): bool => $c->isPending())
                    ->action(function (HrmsExpenseClaim $record, array $data): void {
                        try {
                            $draft = app(ImportHrmsExpenseClaim::class)->handle($record, (array) ($data['accounts'] ?? []), Auth::user(), (array) ($data['departments'] ?? []));
                            Notification::make()->success()
                                ->title('Imported as draft journal entry')
                                ->body("Draft entry #{$draft->id} is ready for review in Journal Entries.")
                                ->send();
                        } catch (Throwable $e) {
                            Notification::make()->danger()->title('Could not import')->body($e->getMessage())->send();
                        }
                    }),
                Action::make('importPayment')
                    ->label('Import reimbursement')->icon('heroicon-o-banknotes')->color('success')
                    ->authorize('import')
                    ->modalDescription(fn (HrmsExpenseClaim $c): string => 'Creates a draft entry clearing the reimbursement payable: ₱'.number_format(((int) ($c->payment['amount'] ?? 0)) / 100, 2).' paid on '.($c->payment['paid_on'] ?? '—').'.')
                    ->schema([self::paidFromSelect()])
                    ->visible(fn (HrmsExpenseClaim $c): bool => $c->payment_status === 'pending')
                    ->action(function (HrmsExpenseClaim $record, array $data): void {
                        try {
                            $draft = app(ImportHrmsExpenseClaimPayment::class)->handle($record, (int) $data['account_id'], Auth::user());
                            Notification::make()->success()
                                ->title('Reimbursement imported as draft journal entry')
                                ->body("Draft entry #{$draft->id} is ready for review in Journal Entries.")
                                ->send();
                        } catch (Throwable $e) {
                            Notification::make()->danger()->title('Could not import')->body($e->getMessage())->send();
                        }
                    }),
                Action::make('dismiss')
                    ->label('Dismiss')->icon('heroicon-o-eye-slash')->color('gray')
                    ->authorize('import')
                    ->visible(fn (HrmsExpenseClaim $c): bool => $c->isPending())
                    ->action(fn (HrmsExpenseClaim $record) => $record->update(['status' => HrmsPayrollRunStatus::Dismissed])),
                Action::make('restore')
                    ->label('Restore')->icon('heroicon-o-arrow-uturn-left')->color('warning')
                    ->authorize('import')
                    ->visible(fn (HrmsExpenseClaim $c): bool => $c->status === HrmsPayrollRunStatus::Dismissed)
                    ->action(fn (HrmsExpenseClaim $record) => $record->update(['status' => HrmsPayrollRunStatus::Pending])),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    BulkAction::make('importSelected')
                        ->label('Import selected as drafts')->icon('heroicon-o-arrow-right-circle')->color('success')
                        ->authorize('import')
                        ->requiresConfirmation()
                        ->modalDescription('Each claim becomes its own draft entry, using the account already picked for its category.')
                        ->action(fn (Collection $records) => self::bulk($records, 'claim(s)',
                            fn (HrmsExpenseClaim $c): bool => $c->isPending(),
                            fn (HrmsExpenseClaim $c) => app(ImportHrmsExpenseClaim::class)->handle($c, [], Auth::user()),
                            'Import a claim of that category once to pick its account.'))
                        ->deselectRecordsAfterCompletion(),
                    BulkAction::make('importPaymentsSelected')
                        ->label('Import selected reimbursements')->icon('heroicon-o-banknotes')->color('success')
                        ->authorize('import')
                        ->schema([self::paidFromSelect()])
                        ->action(fn (Collection $records, array $data) => self::bulk($records, 'reimbursement(s)',
                            fn (HrmsExpenseClaim $c): bool => $c->payment_status === 'pending',
                            fn (HrmsExpenseClaim $c) => app(ImportHrmsExpenseClaimPayment::class)->handle($c, (int) $data['account_id'], Auth::user()),
                            'Check the period is open.'))
                        ->deselectRecordsAfterCompletion(),
                ]),
            ]);
    }

    /**
     * @param  Collection<int, Model>  $records
     * @param  \Closure(HrmsExpenseClaim): bool  $eligible
     * @param  \Closure(HrmsExpenseClaim): mixed  $import
     */
    private static function bulk(Collection $records, string $noun, \Closure $eligible, \Closure $import, string $hint): void
    {
        $imported = 0;
        $failed = 0;
        foreach ($records as $record) {
            if (! $record instanceof HrmsExpenseClaim || ! $eligible($record)) {
                continue;
            }
            try {
                $import($record);
                $imported++;
            } catch (Throwable) {
                $failed++;
            }
        }

        Notification::make()
            ->title("Imported {$imported} {$noun} as drafts")
            ->body($failed > 0 ? "{$failed} could not be imported. {$hint}" : null)
            ->status($failed > 0 ? 'warning' : 'success')
            ->send();
    }

    private static function paidFromSelect(): Select
    {
        return Select::make('account_id')->label('Paid from')
            ->options(fn () => Account::query()
                ->whereIn('subtype', [AccountSubtype::Cash->value, AccountSubtype::Bank->value])
                ->orderBy('code')->get()->mapWithKeys(fn (Account $a) => [$a->id => "{$a->code} — {$a->name}"]))
            ->required()->searchable();
    }

    /**
     * One searchable expense-account picker per category on the claim,
     * preset from the mapping remembered so far.
     *
     * @return list<Select>
     */
    private static function categorySelects(HrmsExpenseClaim $claim): array
    {
        $options = Account::query()->where('type', AccountType::Expense->value)->where('is_active', true)->orderBy('code')->get()
            ->mapWithKeys(fn (Account $a): array => [$a->id => "{$a->code} — {$a->name}"])->all();
        $known = HrmsCategoryMap::query()->pluck('account_id', 'code');

        $selects = [];
        foreach ($claim->categoryCodes() as $code => $name) {
            $selects[] = Select::make("accounts.{$code}")
                ->label("{$code} — {$name}")
                ->options($options)
                ->default($known[$code] ?? null)
                ->required()
                ->searchable();
        }

        if ($claim->department_code !== null) {
            $selects[] = Select::make("departments.{$claim->department_code}")
                ->label('Department: '.$claim->department_code.($claim->department_name !== null ? " — {$claim->department_name}" : ''))
                ->options(fn (): array => Department::query()->where('is_active', true)->orderBy('code')->get()
                    ->mapWithKeys(fn (Department $d): array => [$d->id => "{$d->code} — {$d->name}"])->all())
                ->default(HrmsDepartmentMap::query()->where('code', $claim->department_code)->value('department_id'))
                ->searchable()
                ->placeholder('No department')
                ->helperText('Remembered for payroll and later claims from this department.');
        }

        return $selects;
    }
}
