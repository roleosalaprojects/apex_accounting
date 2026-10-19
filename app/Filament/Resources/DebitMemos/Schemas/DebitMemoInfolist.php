<?php

declare(strict_types=1);

namespace App\Filament\Resources\DebitMemos\Schemas;

use App\Filament\Support\Peso;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class DebitMemoInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Section::make('Debit memo')->columns(4)->schema([
                TextEntry::make('number'),
                TextEntry::make('vendor.name')->label('Vendor'),
                TextEntry::make('memo_date')->date(),
                TextEntry::make('status')->badge()->formatStateUsing(fn (string $state): string => ucfirst($state)),
                TextEntry::make('pricing_mode')->label('Pricing'),
                TextEntry::make('external_reference_no')->label("Vendor's credit note")->placeholder('—'),
                TextEntry::make('journalEntry.number')->label('Journal entry')->placeholder('—'),
                TextEntry::make('memo')->label('Reason')->placeholder('—')->columnSpanFull(),
            ]),
            Section::make('Lines')->schema([
                RepeatableEntry::make('lines')->hiddenLabel()->columns(6)->schema([
                    TextEntry::make('description'),
                    TextEntry::make('qty')->label('Qty'),
                    TextEntry::make('unit_price')->label('Unit price')->formatStateUsing(fn ($state) => Peso::format($state)),
                    TextEntry::make('vat_bucket')->label('VAT bucket')->placeholder('—'),
                    TextEntry::make('line_total')->label('Line total')->formatStateUsing(fn ($state) => Peso::format($state)),
                    TextEntry::make('vat_amount')->label('VAT')->formatStateUsing(fn ($state) => Peso::format($state)),
                ]),
            ]),
            Section::make('Applied to')->schema([
                RepeatableEntry::make('applications')->hiddenLabel()->columns(3)->schema([
                    TextEntry::make('bill.number')->label('Bill'),
                    TextEntry::make('bill.bill_date')->label('Bill date')->date(),
                    TextEntry::make('amount')->formatStateUsing(fn ($state) => Peso::format($state)),
                ])->placeholder('Not applied to a bill yet.'),
            ]),
            Section::make('Totals')->columns(4)->schema([
                TextEntry::make('vatable_purchases')->label('VATable')->formatStateUsing(fn ($state) => Peso::format($state)),
                TextEntry::make('input_vat')->label('Input VAT')->formatStateUsing(fn ($state) => Peso::format($state)),
                TextEntry::make('exempt_purchases')->label('VAT-exempt')->formatStateUsing(fn ($state) => Peso::format($state)),
                TextEntry::make('total')->label('Total')->weight('bold')->formatStateUsing(fn ($state) => Peso::format($state)),
            ]),
        ]);
    }
}
