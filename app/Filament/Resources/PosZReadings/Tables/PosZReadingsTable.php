<?php

declare(strict_types=1);

namespace App\Filament\Resources\PosZReadings\Tables;

use App\Actions\Integration\ImportPosZReading;
use App\Enums\PosZReadingStatus;
use App\Filament\Support\InboxBulk;
use App\Filament\Support\InboxTable;
use App\Models\PosZReading;
use App\Services\Integration\IntegrationAccountMap;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use Filament\Support\Enums\FontWeight;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class PosZReadingsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('business_date')->label('Date')->date()->sortable(),
                TextColumn::make('reference')->label('Z-reading')->placeholder('—')->searchable(),
                // Hidden until asked for, so "Import as draft" stays on a laptop screen; Details shows both.
                TextColumn::make('terminal')->label('Terminal')->placeholder('—')
                    ->state(fn (PosZReading $r): ?string => self::meta($r, 'pos_name'))
                    ->description(fn (PosZReading $r): ?string => self::meta($r, 'cashier'))
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('total_sales')->label('Sales')->alignEnd()
                    ->state(fn (PosZReading $r): string => self::pesos($r->totalSales())),
                TextColumn::make('vat_amount')->label('Output VAT')->alignEnd()
                    ->state(fn (PosZReading $r): string => self::pesos($r->vat_amount))
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('discounts')->alignEnd()
                    ->state(fn (PosZReading $r): string => self::pesos($r->discounts))
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('adjustment')->alignEnd()
                    ->tooltip('Rounding and other small differences the POS could not explain')
                    ->state(fn (PosZReading $r): string => self::pesos($r->adjustment))
                    ->color(fn (PosZReading $r): ?string => $r->adjustment !== 0 ? 'danger' : null)
                    ->weight(fn (PosZReading $r): ?FontWeight => $r->adjustment !== 0 ? FontWeight::Bold : null),
                TextColumn::make('cash_variance')->label('Short / over')->alignEnd()->placeholder('—')
                    ->state(fn (PosZReading $r): ?string => $r->cash_variance === null ? null : self::pesos($r->cash_variance))
                    ->color(fn (PosZReading $r): ?string => match (true) {
                        ($r->cash_variance ?? 0) < 0 => 'danger',
                        ($r->cash_variance ?? 0) > 0 => 'warning',
                        default => null,
                    }),
                TextColumn::make('status')->badge()
                    ->color(fn (PosZReadingStatus $state): string => match ($state) {
                        PosZReadingStatus::Imported => 'success',
                        PosZReadingStatus::Dismissed => 'gray',
                        PosZReadingStatus::Pending => 'warning',
                    }),
                TextColumn::make('journalEntry.id')->label('Draft entry')
                    ->prefix('#')->placeholder('—')->toggleable(),
                TextColumn::make('imported_at')->dateTime()->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('business_date', 'desc')
            ->filters([
                SelectFilter::make('status')->options([
                    PosZReadingStatus::Pending->value => 'Pending',
                    PosZReadingStatus::Imported->value => 'Imported',
                    PosZReadingStatus::Dismissed->value => 'Dismissed',
                ]),
            ])
            // A click on the row opens its details too.
            ->recordAction('details')
            ->recordActions([
                Action::make('details')
                    ->label('Details')->icon('heroicon-o-eye')->color('gray')
                    ->iconButton()->tooltip('Details')
                    ->modalHeading(fn (PosZReading $r): string => 'Z-reading '.($r->reference ?? "#{$r->id}"))
                    ->modalSubmitAction(false)->modalCancelActionLabel('Close')
                    // Focusing "Close" scrolled a long reading to its end; open at the top.
                    ->modalAutofocus(false)
                    ->schema(fn (PosZReading $r): array => self::details($r)),
                Action::make('import')
                    ->label('Import as draft')->icon('heroicon-o-arrow-right-circle')->color('success')
                    ->authorize('import')
                    ->requiresConfirmation()
                    ->modalDescription('Create a draft journal entry from this Z-reading. Review and post it from Journal Entries.')
                    ->visible(fn (PosZReading $r): bool => $r->isPending())
                    ->action(function (PosZReading $record): void {
                        try {
                            $draft = app(ImportPosZReading::class)->handle($record, Auth::user());
                            Notification::make()->success()
                                ->title('Imported as draft journal entry')
                                ->body("Draft entry #{$draft->id} is ready for review in Journal Entries.")
                                ->send();
                        } catch (Throwable $e) {
                            Notification::make()->danger()->title('Could not import')->body($e->getMessage())->send();
                        }
                    }),
                InboxTable::dismissAction(PosZReadingStatus::Pending, PosZReadingStatus::Dismissed),
                // Not InboxTable's: a reference may already be back in the inbox, and that is said, not thrown.
                Action::make('restore')
                    ->label('Restore')->icon('heroicon-o-arrow-uturn-left')->color('warning')
                    ->authorize('import')
                    ->visible(fn (PosZReading $r): bool => $r->status === PosZReadingStatus::Dismissed)
                    ->action(function (PosZReading $record): void {
                        try {
                            $record->update(['status' => PosZReadingStatus::Pending]);
                        } catch (RuntimeException $e) {
                            Notification::make()->danger()->title('Could not restore')->body($e->getMessage())->send();
                        }
                    }),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    BulkAction::make('importSelected')
                        ->label('Import selected as drafts')->icon('heroicon-o-arrow-right-circle')->color('success')
                        ->authorize('import')
                        ->requiresConfirmation()
                        ->action(function (Collection $records): void {
                            $importer = app(ImportPosZReading::class);
                            $imported = 0;
                            $failed = 0;
                            foreach ($records as $record) {
                                if (! $record instanceof PosZReading || ! $record->isPending()) {
                                    continue;
                                }
                                try {
                                    $importer->handle($record, Auth::user());
                                    $imported++;
                                } catch (Throwable) {
                                    $failed++;
                                }
                            }
                            Notification::make()
                                ->title("Imported {$imported} Z-reading(s) as drafts")
                                ->body($failed > 0 ? "{$failed} could not be imported (e.g. a closed period)." : null)
                                ->status($failed > 0 ? 'warning' : 'success')
                                ->send();
                        })
                        ->deselectRecordsAfterCompletion(),
                    InboxBulk::dismiss(PosZReadingStatus::Pending, PosZReadingStatus::Dismissed),
                    InboxBulk::restore(PosZReadingStatus::Dismissed, PosZReadingStatus::Pending),
                    DeleteBulkAction::make(),
                ]),
            ]);
    }

    /** The meta keys the details shown at the top already cover. */
    private const META_SHOWN = ['pos_name', 'cashier', 'first_or', 'last_or', 'transactions'];

    private static function pesos(int $centavos): string
    {
        return number_format($centavos / 100, 2);
    }

    private static function meta(PosZReading $reading, string $key): ?string
    {
        $value = ($reading->meta ?? [])[$key] ?? null;

        return is_scalar($value) && $value !== '' ? (string) $value : null;
    }

    /**
     * Everything the POS sent, for the Details modal.
     *
     * @return list<Section>
     */
    private static function details(PosZReading $r): array
    {
        $entry = fn (string $name, string $label, ?string $value): TextEntry => TextEntry::make($name)->label($label)->state($value)->placeholder('—');
        $amount = fn (string $name, string $label, int $value): TextEntry => $entry($name, $label, self::pesos($value));
        $range = array_filter([self::meta($r, 'first_or'), self::meta($r, 'last_or')]);

        $sections = [
            Section::make('The day')->columns(3)->schema([
                $entry('d_date', 'Date', $r->business_date->format('M j, Y')),
                $entry('d_terminal', 'Terminal', self::meta($r, 'pos_name')),
                $entry('d_cashier', 'Cashier', self::meta($r, 'cashier')),
                $entry('d_or', 'Receipts (OR)', $range === [] ? null : implode(' – ', $range)),
                $entry('d_transactions', 'Transactions', self::meta($r, 'transactions')),
                $entry('d_confirmed', 'Count confirmed by', $r->confirmed_by),
            ]),
            Section::make('Sales')->columns(3)->schema([
                $amount('s_vatable', 'VATable (non-exempt)', $r->vatable_sales),
                $amount('s_exempt', 'VAT-exempt', $r->exempt_sales),
                $amount('s_zero', 'Zero-rated', $r->zero_rated_sales),
                $amount('s_vat', 'Output VAT', $r->vat_amount),
                $amount('s_discounts', 'Discounts', $r->discounts),
                $amount('s_adjustment', 'Adjustment', $r->adjustment),
            ]),
            Section::make('Paid by')->columns(3)->schema(array_values(array_map(
                fn (string $tender, int $value): TextEntry => $amount("t_{$tender}", IntegrationAccountMap::POS_LABELS[$tender] ?? Str::headline($tender), $value),
                array_keys($r->tenders ?? []), array_values($r->tenders ?? []),
            ))),
        ];

        $received = [];
        foreach (['collections' => 'Credit collected', 'advance_repayments' => 'Advance repaid'] as $block => $label) {
            foreach ((array) $r->{$block} as $tender => $value) {
                $received[] = $amount("r_{$block}_{$tender}", "{$label} — ".str_replace('_', ' ', (string) $tender), (int) $value);
            }
        }
        if ($received !== []) {
            $sections[] = Section::make('Money in against earlier sales')->columns(3)->schema($received);
        }

        if ($r->cash_counted !== null) {
            $sections[] = Section::make('Drawer')->columns(3)->schema([
                $amount('c_counted', 'Counted', $r->cash_counted),
                $amount('c_expected', 'Expected', (int) $r->cash_expected),
                $amount('c_variance', 'Short / over', (int) $r->cash_variance),
            ]);
        }

        $rest = array_diff_key($r->meta ?? [], array_flip(self::META_SHOWN));
        if ($rest !== []) {
            $sections[] = Section::make('Also from the POS')->columns(3)->collapsed()->schema(array_values(array_map(
                fn (string $key, mixed $value): TextEntry => $entry('m_'.$key, Str::headline($key), is_scalar($value) ? (string) $value : (string) json_encode($value)),
                array_map('strval', array_keys($rest)), array_values($rest),
            )));
        }

        return $sections;
    }
}
