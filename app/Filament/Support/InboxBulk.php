<?php

declare(strict_types=1);

namespace App\Filament\Support;

use BackedEnum;
use Closure;
use Filament\Actions\BulkAction;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Throwable;

/**
 * Bulk actions shared by the integration inboxes (§14): work through the
 * ticked rows, skip the ones the action does not apply to, and say how many
 * went through and how many could not.
 */
final class InboxBulk
{
    /**
     * @param  Collection<int, Model>  $records
     * @param  Closure(Model): bool  $eligible
     * @param  Closure(Model): mixed  $handle
     */
    public static function run(Collection $records, string $done, Closure $eligible, Closure $handle, ?string $hint = null): void
    {
        $handled = 0;
        $failed = 0;
        $lastError = null;
        foreach ($records as $record) {
            if (! $eligible($record)) {
                continue;
            }
            try {
                $handle($record);
                $handled++;
            } catch (Throwable $e) {
                $failed++;
                $lastError = $e->getMessage();
            }
        }

        $skipped = $records->count() - $handled - $failed;
        $notes = array_filter([
            $failed > 0 ? "{$failed} could not be processed: {$lastError}".($hint !== null ? " {$hint}" : '') : null,
            $skipped > 0 ? "{$skipped} skipped (not applicable)." : null,
        ]);

        Notification::make()
            ->title("{$handled} {$done}")
            ->body($notes === [] ? null : implode(' ', $notes))
            ->status($failed > 0 ? 'warning' : 'success')
            ->send();
    }

    /** Set aside every ticked row that is still pending. */
    public static function dismiss(BackedEnum $pending, BackedEnum $dismissed): BulkAction
    {
        return self::move('dismissSelected', 'Dismiss selected', 'heroicon-o-eye-slash', 'gray', $pending, $dismissed, 'dismissed');
    }

    /** Bring every ticked dismissed row back to pending. */
    public static function restore(BackedEnum $dismissed, BackedEnum $pending): BulkAction
    {
        return self::move('restoreSelected', 'Restore selected', 'heroicon-o-arrow-uturn-left', 'warning', $dismissed, $pending, 'restored');
    }

    private static function move(string $name, string $label, string $icon, string $color, BackedEnum $from, BackedEnum $to, string $done): BulkAction
    {
        return BulkAction::make($name)
            ->label($label)->icon($icon)->color($color)
            ->authorize('import')
            ->requiresConfirmation()
            ->action(fn (Collection $records) => self::run($records, $done,
                fn (Model $record): bool => $record->getAttribute('status') === $from,
                fn (Model $record) => $record->update(['status' => $to])))
            ->deselectRecordsAfterCompletion();
    }
}
