<?php

declare(strict_types=1);

namespace App\Filament\Resources\HrmsLoanEvents\Tables;

use App\Actions\Integration\ImportHrmsLoanEvent;
use App\Enums\AccountSubtype;
use App\Enums\HrmsPayrollRunStatus;
use App\Filament\Support\InboxBulk;
use App\Models\Account;
use App\Models\HrmsLoanEvent;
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

class HrmsLoanEventsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('event_date')->label('Date')->date()->sortable(),
                TextColumn::make('kind')->label('Event')->badge()
                    ->formatStateUsing(fn (string $state): string => $state === 'released' ? 'Released' : 'Repayment')
                    ->color(fn (string $state): string => $state === 'released' ? 'info' : 'success'),
                TextColumn::make('reference')->label('Loan')->placeholder('—')->searchable()
                    ->description(fn (HrmsLoanEvent $e): ?string => $e->loan_type_name ?? $e->loan_type_code),
                TextColumn::make('employee_code')->label('Employee')->searchable(['employee_code', 'employee_name'])
                    ->state(fn (HrmsLoanEvent $e): string => $e->employeeLabel())
                    ->description(fn (HrmsLoanEvent $e): ?string => $e->department_name ?? $e->department_code),
                TextColumn::make('amount')->alignEnd()
                    ->state(fn (HrmsLoanEvent $e): string => number_format($e->amount / 100, 2))
                    ->description(fn (HrmsLoanEvent $e): ?string => $e->openingRepaid() > 0
                        ? number_format($e->openingRepaid() / 100, 2).' repaid earlier — '.number_format($e->bookAmount() / 100, 2).' to book'
                        : null),
                TextColumn::make('method')->placeholder('—')
                    ->formatStateUsing(fn (string $state): string => ucfirst(str_replace('_', ' ', $state)))->toggleable(),
                TextColumn::make('status')->badge()
                    ->formatStateUsing(fn (HrmsPayrollRunStatus $state): string => ucfirst($state->value))
                    ->color(fn (HrmsPayrollRunStatus $state): string => match ($state) {
                        HrmsPayrollRunStatus::Imported => 'success',
                        HrmsPayrollRunStatus::Pending => 'warning',
                        HrmsPayrollRunStatus::Dismissed, HrmsPayrollRunStatus::Superseded => 'gray',
                    }),
                TextColumn::make('journalEntry.id')->label('Entry')->prefix('#')->placeholder('—')->toggleable(),
            ])
            ->defaultSort('event_date', 'desc')
            ->filters([
                SelectFilter::make('status')->options([
                    HrmsPayrollRunStatus::Pending->value => 'Pending',
                    HrmsPayrollRunStatus::Imported->value => 'Imported',
                    HrmsPayrollRunStatus::Dismissed->value => 'Dismissed',
                ]),
                SelectFilter::make('kind')->label('Event')->options(['released' => 'Released', 'payment' => 'Repayment']),
            ])
            ->recordActions([
                Action::make('import')
                    ->label('Import as draft')->icon('heroicon-o-arrow-right-circle')->color('success')
                    ->authorize('import')
                    ->modalHeading(fn (HrmsLoanEvent $e): string => $e->isRelease() ? 'Import loan release' : 'Import loan repayment')
                    ->modalDescription(fn (HrmsLoanEvent $e): string => $e->isRelease()
                        ? 'Creates a draft entry: Advances to Employees against the account the money was paid from.'
                        : 'Creates a draft entry: the account the money was received in against Advances to Employees.')
                    ->schema(fn (HrmsLoanEvent $record): array => [self::accountSelect($record->isRelease() ? 'Paid from' : 'Received in', equity: $record->isRelease())])
                    ->visible(fn (HrmsLoanEvent $e): bool => $e->isPending())
                    ->action(function (HrmsLoanEvent $record, array $data): void {
                        try {
                            $draft = app(ImportHrmsLoanEvent::class)->handle($record, (int) $data['account_id'], Auth::user());
                            Notification::make()->success()
                                ->title('Imported as draft journal entry')
                                ->body("Draft entry #{$draft->id} is ready for review in Journal Entries.")
                                ->send();
                        } catch (Throwable $e) {
                            Notification::make()->danger()->title('Could not import')->body($e->getMessage())->send();
                        }
                    }),
                Action::make('dismiss')
                    ->label('Dismiss')->icon('heroicon-o-eye-slash')->color('gray')
                    ->authorize('import')
                    ->visible(fn (HrmsLoanEvent $e): bool => $e->isPending())
                    ->action(fn (HrmsLoanEvent $record) => $record->update(['status' => HrmsPayrollRunStatus::Dismissed])),
                Action::make('restore')
                    ->label('Restore')->icon('heroicon-o-arrow-uturn-left')->color('warning')
                    ->authorize('import')
                    ->visible(fn (HrmsLoanEvent $e): bool => $e->status === HrmsPayrollRunStatus::Dismissed)
                    ->action(fn (HrmsLoanEvent $record) => $record->update(['status' => HrmsPayrollRunStatus::Pending])),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    BulkAction::make('importSelected')
                        ->label('Import selected as drafts')->icon('heroicon-o-arrow-right-circle')->color('success')
                        ->authorize('import')
                        ->modalDescription('Each release and repayment becomes its own draft entry against the account picked here.')
                        ->schema([self::accountSelect('Bank or cash account', equity: true)])
                        ->action(fn (Collection $records, array $data) => InboxBulk::run($records, 'loan event(s) imported as drafts',
                            fn (Model $e): bool => $e instanceof HrmsLoanEvent && $e->isPending(),
                            fn (Model $e) => app(ImportHrmsLoanEvent::class)->handle($e, (int) $data['account_id'], Auth::user())))
                        ->deselectRecordsAfterCompletion(),
                    InboxBulk::dismiss(HrmsPayrollRunStatus::Pending, HrmsPayrollRunStatus::Dismissed),
                    InboxBulk::restore(HrmsPayrollRunStatus::Dismissed, HrmsPayrollRunStatus::Pending),
                ]),
            ]);
    }

    /**
     * Bank and cash accounts; for releases also Opening Balance Equity, for
     * loans paid out before the books started.
     */
    private static function accountSelect(string $label, bool $equity = false): Select
    {
        return Select::make('account_id')->label($label)
            ->helperText($equity ? 'For a loan paid out before these books started, pick Opening Balance Equity.' : null)
            ->options(fn () => Account::query()
                ->where(fn ($query) => $query
                    ->whereIn('subtype', [AccountSubtype::Cash->value, AccountSubtype::Bank->value])
                    ->when($equity, fn ($query) => $query->orWhere('code', '3950')))
                ->orderBy('code')->get()->mapWithKeys(fn (Account $a) => [$a->id => "{$a->code} — {$a->name}"]))
            ->required()->searchable();
    }
}
