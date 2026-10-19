<?php

declare(strict_types=1);

namespace App\Filament\Resources\CreditMemos\Actions;

use App\Actions\Receivables\VoidCreditMemo;
use App\Models\CreditMemo;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Auth;
use Throwable;

/** Void a posted, unapplied credit memo with a reason. */
final class VoidCreditMemoAction
{
    public static function make(): Action
    {
        return Action::make('void')->label('Void')->icon('heroicon-o-no-symbol')->color('danger')
            ->authorize('void')
            ->visible(fn (CreditMemo $record): bool => $record->status === 'posted' && ! $record->applications()->exists())
            ->requiresConfirmation()
            ->modalDescription('Reverses the memo\'s entry. An applied memo cannot be voided.')
            ->schema([Textarea::make('reason')->required()->minLength(5)])
            ->action(function (CreditMemo $record, array $data): void {
                /** @var User $user */
                $user = Auth::user();
                try {
                    app(VoidCreditMemo::class)->handle($record, $data['reason'], $user);
                    Notification::make()->success()->title("{$record->number} voided")->send();
                } catch (Throwable $e) {
                    Notification::make()->danger()->title('Could not void')->body($e->getMessage())->send();
                }
            });
    }
}
