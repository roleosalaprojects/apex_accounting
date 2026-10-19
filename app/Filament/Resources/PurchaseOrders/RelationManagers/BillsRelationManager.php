<?php

declare(strict_types=1);

namespace App\Filament\Resources\PurchaseOrders\RelationManagers;

use App\Enums\InvoiceStatus;
use App\Filament\Resources\Bills\BillResource;
use App\Filament\Support\DocumentStatus;
use App\Filament\Support\Peso;
use App\Filament\Support\ShownOnViewPage;
use App\Models\Bill;
use App\Support\Money;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/** The bills raised from the order, each opening its own page. */
class BillsRelationManager extends RelationManager
{
    use ShownOnViewPage;

    protected static string $relationship = 'bills';

    public function table(Table $table): Table
    {
        return $table
            ->defaultSort('bill_date', 'desc')
            ->columns([
                TextColumn::make('number'),
                TextColumn::make('bill_date')->label('Date')->date('M j, Y')->sortable(),
                TextColumn::make('total')->alignEnd()
                    ->formatStateUsing(fn (Money $state): string => Peso::format($state)),
                TextColumn::make('status')->badge()
                    ->formatStateUsing(fn (InvoiceStatus $state): string => DocumentStatus::label($state))
                    ->color(fn (InvoiceStatus $state): string => DocumentStatus::color($state)),
            ])
            ->recordUrl(fn (Bill $record): string => BillResource::getUrl('view', ['record' => $record]))
            ->emptyStateHeading('Not billed yet')
            ->emptyStateDescription('Use Bill above; the quantities start at what has been received.');
    }
}
