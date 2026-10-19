<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Enums\AccountSubtype;
use App\Enums\HrmsInboxStatus;
use App\Models\Account;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Database\Eloquent\Model;

/**
 * Columns, pickers and row actions shared by the integration inboxes (§14),
 * so every inbox reads the same way. Bulk variants live in InboxBulk.
 */
final class InboxTable
{
    /** The pending / imported / dismissed (/ superseded) badge. */
    public static function statusColumn(): TextColumn
    {
        return TextColumn::make('status')->badge()
            ->formatStateUsing(fn (BackedEnum $state): string => ucfirst((string) $state->value))
            ->color(fn (BackedEnum $state): string => match ($state->value) {
                HrmsInboxStatus::Imported->value => 'success',
                HrmsInboxStatus::Pending->value => 'warning',
                default => 'gray',
            });
    }

    /**
     * Bank and cash accounts as "code — name"; with $equity also Opening
     * Balance Equity, for money that moved before the books started.
     */
    public static function bankAccountSelect(string $label = 'Paid from', bool $equity = false): Select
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

    /** Set a pending row aside. */
    public static function dismissAction(BackedEnum $pending, BackedEnum $dismissed): Action
    {
        return Action::make('dismiss')
            ->label('Dismiss')->icon('heroicon-o-eye-slash')->color('gray')
            ->authorize('import')
            ->visible(fn (Model $record): bool => $record->getAttribute('status') === $pending)
            ->action(fn (Model $record) => $record->update(['status' => $dismissed]));
    }

    /** Bring a dismissed row back. */
    public static function restoreAction(BackedEnum $dismissed, BackedEnum $pending): Action
    {
        return Action::make('restore')
            ->label('Restore')->icon('heroicon-o-arrow-uturn-left')->color('warning')
            ->authorize('import')
            ->visible(fn (Model $record): bool => $record->getAttribute('status') === $dismissed)
            ->action(fn (Model $record) => $record->update(['status' => $pending]));
    }
}
