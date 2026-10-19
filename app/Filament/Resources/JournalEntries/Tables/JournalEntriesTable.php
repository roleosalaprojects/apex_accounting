<?php

declare(strict_types=1);

namespace App\Filament\Resources\JournalEntries\Tables;

use App\Actions\Ledger\PostDraftJournalEntry;
use App\Enums\JournalStatus;
use App\Filament\Support\InboxBulk;
use App\Filament\Support\Peso;
use App\Models\JournalEntry;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

class JournalEntriesTable
{
    /** Where an entry came from, for the Source column and filter. */
    private const SOURCES = [
        'pos.zreading' => 'POS Z-reading',
        'hrms.payroll' => 'Payroll run',
        'hrms.payroll.payment' => 'Payroll payment',
        'hrms.claim' => 'Expense claim',
        'hrms.claim.payment' => 'Claim reimbursement',
        'hrms.loan' => 'Employee loan',
        'fx.revaluation' => 'FX revaluation',
    ];

    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('number')->searchable()->sortable()->placeholder('Draft'),
                TextColumn::make('entry_date')->date()->sortable(),
                TextColumn::make('memo')->limit(40)->searchable(),
                TextColumn::make('source_type')->label('Source')
                    ->formatStateUsing(fn (?string $state) => $state ? (self::SOURCES[$state] ?? Str::headline(class_basename($state))) : 'Manual')->badge(),
                TextColumn::make('status')->badge()->formatStateUsing(fn (JournalStatus $state): string => ucfirst($state->value)),
                TextColumn::make('total_debits')->label('Amount')->formatStateUsing(fn (mixed $state): ?string => Peso::state($state))->alignEnd()->sortable(),
            ])
            ->defaultSort('entry_date', 'desc')
            ->filters([
                SelectFilter::make('status')->options(collect(JournalStatus::cases())
                    ->mapWithKeys(fn (JournalStatus $s): array => [$s->value => ucfirst($s->value)])->all()),
                SelectFilter::make('source_type')->label('Source')->options(self::SOURCES),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    BulkAction::make('postSelected')
                        ->label('Approve & post selected')->icon('heroicon-o-check-circle')->color('success')
                        ->authorizeIndividualRecords('approveAndPost')
                        ->requiresConfirmation()
                        ->modalDescription('Every ticked draft is posted to the ledger, oldest first. Entries that are already posted are skipped.')
                        ->action(fn (Collection $records) => InboxBulk::run($records->sortBy('entry_date')->values(), 'draft(s) posted',
                            fn (Model $entry): bool => $entry instanceof JournalEntry && $entry->status === JournalStatus::Draft,
                            fn (Model $entry) => app(PostDraftJournalEntry::class)->handle($entry, Auth::user())))
                        ->deselectRecordsAfterCompletion(),
                ]),
            ]);
    }
}
