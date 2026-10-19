<?php

declare(strict_types=1);

namespace App\Filament\Resources\PurchaseOrders\Actions;

use App\Filament\Support\LineQuantities;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Services\Purchasing\PurchaseOrderService;
use App\Support\Quantity;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use Illuminate\Support\Facades\Auth;
use Throwable;

/** Record what arrived against the order on a numbered receiving report. */
final class ReceiveAction
{
    public static function make(): Action
    {
        return Action::make('receive')
            ->label('Receive')->icon('heroicon-o-inbox-arrow-down')->color('info')
            ->authorize('receive')
            ->visible(fn (PurchaseOrder $record): bool => $record->status !== 'cancelled'
                && $record->lines->contains(fn (PurchaseOrderLine $line): bool => $line->unitsToReceive() > 0))
            ->modalHeading(fn (PurchaseOrder $record): string => "Receive against {$record->number}")
            ->modalSubmitActionLabel('Issue receiving report')
            ->schema(fn (PurchaseOrder $record): array => [
                DatePicker::make('receipt_date')->label('Date received')->default(now())->required(),
                TextInput::make('vendor_reference')->label("Vendor's DR / invoice no.")->maxLength(120),
                TextInput::make('received_by')->label('Received by')->maxLength(120),
                Section::make('Quantities')->description('What arrived on this delivery; blank lines stay open.')
                    ->schema(LineQuantities::inputs(
                        $record->lines,
                        fn (PurchaseOrderLine $line): int => $line->unitsToReceive(),
                        $record->lines->mapWithKeys(fn (PurchaseOrderLine $line): array => [$line->id => Quantity::compact(max(0, $line->unitsToReceive()))])->all(),
                        'to receive',
                    )),
                Textarea::make('notes')->rows(2),
            ])
            ->action(function (PurchaseOrder $record, array $data): void {
                try {
                    $receipt = app(PurchaseOrderService::class)->receive(
                        $record, LineQuantities::read($data), $data['receipt_date'], $data['vendor_reference'] ?? null, $data['received_by'] ?? null, $data['notes'] ?? null, Auth::user(),
                    );
                    Notification::make()->success()->title("Receiving report {$receipt->number} issued")->send();
                } catch (Throwable $e) {
                    Notification::make()->danger()->title('Could not receive')->body($e->getMessage())->send();
                }
            });
    }
}
