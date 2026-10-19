<?php

declare(strict_types=1);

namespace App\Filament\Resources\PurchaseOrders\RelationManagers;

use App\Filament\Support\PrintAction;
use App\Filament\Support\ShownOnViewPage;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptLine;
use App\Services\Printing\PrintReceivingReport;
use App\Support\Quantity;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** The receiving reports filed against the order, each printable. */
class ReceiptsRelationManager extends RelationManager
{
    use ShownOnViewPage;

    protected static string $relationship = 'receipts';

    protected static ?string $title = 'Receiving reports';

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('lines'))
            ->defaultSort('receipt_date', 'desc')
            ->columns([
                TextColumn::make('number')->label('RR #'),
                TextColumn::make('receipt_date')->label('Date')->date('M j, Y')->sortable(),
                TextColumn::make('lines')->label('Received')->wrap()
                    ->state(fn (GoodsReceipt $record): string => $record->lines
                        ->map(fn (GoodsReceiptLine $line): string => Quantity::compact(Quantity::toUnits($line->qty)).' × '.$line->description)
                        ->join(', ')),
                TextColumn::make('vendor_reference')->label("Vendor's ref.")->placeholder('—'),
                TextColumn::make('received_by')->label('Received by')->placeholder('—'),
            ])
            ->recordActions([
                PrintAction::make('pdf', 'Print RR',
                    fn (GoodsReceipt $receipt): string => app(PrintReceivingReport::class)->render($receipt),
                    fn (GoodsReceipt $receipt): string => ($receipt->number ?? "RR-{$receipt->id}").'.pdf'),
            ])
            ->emptyStateHeading('Nothing received yet')
            ->emptyStateDescription('Use Receive above to file a receiving report for what arrived.');
    }
}
