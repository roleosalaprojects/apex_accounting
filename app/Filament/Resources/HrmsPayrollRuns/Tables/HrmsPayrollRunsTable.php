<?php

declare(strict_types=1);

namespace App\Filament\Resources\HrmsPayrollRuns\Tables;

use App\Actions\Integration\ImportHrmsPayrollPayment;
use App\Actions\Integration\ImportHrmsPayrollRun;
use App\Enums\AccountSubtype;
use App\Enums\HrmsPayrollRunStatus;
use App\Filament\Support\InboxBulk;
use App\Models\Account;
use App\Models\Department;
use App\Models\HrmsDepartmentMap;
use App\Models\HrmsPayrollRun;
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

class HrmsPayrollRunsTable
{
    public static function configure(Table $table): Table
    {
        $money = fn (string $key): \Closure => fn (HrmsPayrollRun $r): string => number_format(((int) ($r->amounts[$key] ?? 0)) / 100, 2);

        return $table
            ->columns([
                TextColumn::make('pay_date')->label('Pay date')->date()->sortable(),
                TextColumn::make('reference')->label('Pay period')->placeholder('—')->searchable()
                    ->description(fn (HrmsPayrollRun $r): ?string => $r->version > 1 ? "Version {$r->version}" : null),
                TextColumn::make('employee_count')->label('Employees')->alignEnd(),
                TextColumn::make('gross_pay')->label('Gross pay')->alignEnd()->state($money('gross_pay')),
                TextColumn::make('employer_contributions')->label('Employer share')->alignEnd()->state($money('employer_contributions'))->toggleable(),
                TextColumn::make('net_pay')->label('Net pay')->alignEnd()->state($money('net_pay')),
                TextColumn::make('status')->badge()
                    ->formatStateUsing(fn (HrmsPayrollRunStatus $state): string => ucfirst($state->value))
                    ->color(fn (HrmsPayrollRunStatus $state): string => match ($state) {
                        HrmsPayrollRunStatus::Imported => 'success',
                        HrmsPayrollRunStatus::Pending => 'warning',
                        HrmsPayrollRunStatus::Dismissed, HrmsPayrollRunStatus::Superseded => 'gray',
                    }),
                TextColumn::make('journalEntry.id')->label('Entry')->prefix('#')->placeholder('—')->toggleable(),
                TextColumn::make('payment_status')->label('Payment')->badge()->placeholder('Not paid yet')
                    ->formatStateUsing(fn (string $state): string => $state === 'pending' ? 'Paid — to import' : 'Imported')
                    ->color(fn (string $state): string => $state === 'pending' ? 'warning' : 'success'),
            ])
            ->defaultSort('pay_date', 'desc')
            ->filters([
                SelectFilter::make('status')->options([
                    HrmsPayrollRunStatus::Pending->value => 'Pending',
                    HrmsPayrollRunStatus::Imported->value => 'Imported',
                    HrmsPayrollRunStatus::Dismissed->value => 'Dismissed',
                    HrmsPayrollRunStatus::Superseded->value => 'Superseded',
                ]),
            ])
            ->recordActions([
                Action::make('import')
                    ->label('Import as draft')->icon('heroicon-o-arrow-right-circle')->color('success')
                    ->authorize('import')
                    ->modalHeading('Import payroll run')
                    ->modalDescription('Creates a draft journal entry: salaries and employer share by department, each agency and the net pay as payables. Review and post it from Journal Entries.')
                    ->schema(fn (HrmsPayrollRun $record): array => self::departmentSelects($record))
                    ->visible(fn (HrmsPayrollRun $r): bool => $r->isPending())
                    ->action(function (HrmsPayrollRun $record, array $data): void {
                        try {
                            $draft = app(ImportHrmsPayrollRun::class)->handle($record, (array) ($data['departments'] ?? []), Auth::user());
                            Notification::make()->success()
                                ->title('Imported as draft journal entry')
                                ->body("Draft entry #{$draft->id} is ready for review in Journal Entries.")
                                ->send();
                        } catch (Throwable $e) {
                            Notification::make()->danger()->title('Could not import')->body($e->getMessage())->send();
                        }
                    }),
                Action::make('importPayment')
                    ->label('Import payment')->icon('heroicon-o-banknotes')->color('success')
                    ->authorize('import')
                    ->modalDescription(fn (HrmsPayrollRun $r): string => 'Creates a draft entry clearing salaries payable: ₱'.number_format(((int) ($r->payment['amount'] ?? 0)) / 100, 2).' paid on '.($r->payment['paid_on'] ?? '—').'.')
                    ->schema([
                        self::paidFromSelect(),
                    ])
                    ->visible(fn (HrmsPayrollRun $r): bool => $r->payment_status === 'pending' && $r->status !== HrmsPayrollRunStatus::Superseded)
                    ->action(function (HrmsPayrollRun $record, array $data): void {
                        try {
                            $draft = app(ImportHrmsPayrollPayment::class)->handle($record, (int) $data['account_id'], Auth::user());
                            Notification::make()->success()
                                ->title('Payment imported as draft journal entry')
                                ->body("Draft entry #{$draft->id} is ready for review in Journal Entries.")
                                ->send();
                        } catch (Throwable $e) {
                            Notification::make()->danger()->title('Could not import')->body($e->getMessage())->send();
                        }
                    }),
                Action::make('dismiss')
                    ->label('Dismiss')->icon('heroicon-o-eye-slash')->color('gray')
                    ->authorize('import')
                    ->visible(fn (HrmsPayrollRun $r): bool => $r->isPending())
                    ->action(fn (HrmsPayrollRun $record) => $record->update(['status' => HrmsPayrollRunStatus::Dismissed])),
                Action::make('restore')
                    ->label('Restore')->icon('heroicon-o-arrow-uturn-left')->color('warning')
                    ->authorize('import')
                    ->visible(fn (HrmsPayrollRun $r): bool => $r->status === HrmsPayrollRunStatus::Dismissed)
                    ->action(fn (HrmsPayrollRun $record) => $record->update(['status' => HrmsPayrollRunStatus::Pending])),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    BulkAction::make('importSelected')
                        ->label('Import selected as drafts')->icon('heroicon-o-arrow-right-circle')->color('success')
                        ->authorize('import')
                        ->requiresConfirmation()
                        ->modalDescription('Each run becomes its own draft entry, using the department mapping remembered so far. Departments not mapped yet post without a department.')
                        ->action(fn (Collection $records) => InboxBulk::run($records, 'run(s) imported as drafts',
                            fn (Model $r): bool => $r instanceof HrmsPayrollRun && $r->isPending(),
                            fn (Model $r) => app(ImportHrmsPayrollRun::class)->handle($r, [], Auth::user())))
                        ->deselectRecordsAfterCompletion(),
                    BulkAction::make('importPaymentsSelected')
                        ->label('Import selected payments')->icon('heroicon-o-banknotes')->color('success')
                        ->authorize('import')
                        ->schema([self::paidFromSelect()])
                        ->action(fn (Collection $records, array $data) => InboxBulk::run($records, 'payment(s) imported as drafts',
                            fn (Model $r): bool => $r instanceof HrmsPayrollRun && $r->payment_status === 'pending' && $r->status !== HrmsPayrollRunStatus::Superseded,
                            fn (Model $r) => app(ImportHrmsPayrollPayment::class)->handle($r, (int) $data['account_id'], Auth::user())))
                        ->deselectRecordsAfterCompletion(),
                    InboxBulk::dismiss(HrmsPayrollRunStatus::Pending, HrmsPayrollRunStatus::Dismissed),
                    InboxBulk::restore(HrmsPayrollRunStatus::Dismissed, HrmsPayrollRunStatus::Pending),
                ]),
            ]);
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
     * One searchable department picker per Charlie department on the run,
     * preset from the mapping remembered so far.
     *
     * @return list<Select>
     */
    private static function departmentSelects(HrmsPayrollRun $run): array
    {
        $options = Department::query()->where('is_active', true)->orderBy('code')->get()
            ->mapWithKeys(fn (Department $d): array => [$d->id => "{$d->code} — {$d->name}"])->all();
        $known = HrmsDepartmentMap::query()->pluck('department_id', 'code');

        $selects = [];
        foreach ($run->departmentCodes() as $code => $name) {
            $selects[] = Select::make("departments.{$code}")
                ->label("{$code} — {$name}")
                ->options($options)
                ->default($known[$code] ?? null)
                ->searchable()
                ->placeholder('No department');
        }

        return $selects;
    }
}
