<?php

declare(strict_types=1);

namespace App\Filament\Resources\PurchaseOrders\Pages;

use App\Filament\Resources\PurchaseOrders\Actions\BillOrderAction;
use App\Filament\Resources\PurchaseOrders\Actions\ReceiveAction;
use App\Filament\Resources\PurchaseOrders\PurchaseOrderResource;
use App\Filament\Support\EmailAction;
use App\Filament\Support\LoadsRecordRelations;
use App\Filament\Support\PrintAction;
use App\Mail\PurchaseOrderMail;
use App\Models\PurchaseOrder;
use App\Models\SentEmail;
use App\Models\User;
use App\Services\Mail\DocumentMailer;
use App\Services\Printing\PrintOrder;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

class ViewPurchaseOrder extends ViewRecord
{
    use LoadsRecordRelations;

    protected static string $resource = PurchaseOrderResource::class;

    protected function recordRelations(): array
    {
        return ['vendor', 'lines', 'createdBy'];
    }

    protected function getHeaderActions(): array
    {
        return [
            ReceiveAction::make(),
            BillOrderAction::make(),
            PrintAction::make('pdf', 'PDF',
                fn (PurchaseOrder $order): string => app(PrintOrder::class)->purchaseOrder($order),
                fn (PurchaseOrder $order): string => ($order->number ?? "PO-{$order->id}").'.pdf'),
            EmailAction::make('email', 'Email',
                fn (PurchaseOrder $order): array => [
                    'to' => array_filter([$order->vendor->email]),
                    'subject' => PurchaseOrderMail::defaultSubject($order),
                    'message' => PurchaseOrderMail::defaultMessage($order),
                ],
                fn (PurchaseOrder $order, array $data, User $user): SentEmail => app(DocumentMailer::class)->purchaseOrder($order, $data['to'], $data['message'], $user),
            )->visible(fn (PurchaseOrder $order): bool => $order->status !== 'cancelled'),
            EditAction::make(),
        ];
    }
}
