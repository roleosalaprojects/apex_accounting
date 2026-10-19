<?php

declare(strict_types=1);

namespace App\Filament\Resources\DebitMemos\Actions;

use App\Actions\Payables\VoidDebitMemo;
use App\Models\DebitMemo;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Auth;
use Throwable;

/** Void a posted, unapplied debit memo with a reason. */
final class VoidDebitMemoAction
{
    public static function make(): Action
    {
        return Action::make('void')->label('Void')->icon('heroicon-o-no-symbol')->color('danger')
            ->authorize('void')
            ->visible(fn (DebitMemo $record): bool => $record->status === 'posted' && ! $record->applications()->exists())
            ->requiresConfirmation()
            ->modalDescription('Reverses the memo\'s entry. An applied memo cannot be voided.')
            ->schema([Textarea::make('reason')->required()->minLength(5)])
            ->action(function (DebitMemo $record, array $data): void {
                /** @var User $user */
                $user = Auth::user();
                try {
                    app(VoidDebitMemo::class)->handle($record, $data['reason'], $user);
                    Notification::make()->success()->title("{$record->number} voided")->send();
                } catch (Throwable $e) {
                    Notification::make()->danger()->title('Could not void')->body($e->getMessage())->send();
                }
            });
    }
}
