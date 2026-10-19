<?php

declare(strict_types=1);

namespace App\Services\Printing;

use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptLine;
use App\Support\Quantity;
use Barryvdh\DomPDF\Facade\Pdf;

/** The receiving report filed with the vendor's delivery: what arrived, against which order, and who checked it. */
final class PrintReceivingReport
{
    public function render(GoodsReceipt $receipt): string
    {
        return Pdf::loadView('print.receiving', $this->data($receipt))->output();
    }

    /**
     * @return array<string, mixed>
     */
    public function data(GoodsReceipt $receipt): array
    {
        $receipt->loadMissing(['company', 'purchaseOrder.vendor', 'purchaseOrder.lines', 'createdBy', 'lines']);
        $orderLines = $receipt->purchaseOrder->lines->keyBy('id');

        $lines = [];
        foreach ($receipt->lines as $line) {
            /** @var GoodsReceiptLine $line */
            $ordered = $orderLines->get($line->purchase_order_line_id);
            $lines[] = [
                'description' => $line->description,
                'qty' => Quantity::compact(Quantity::toUnits($line->qty)),
                'ordered' => $ordered !== null ? Quantity::compact(Quantity::toUnits($ordered->qty)) : '',
                'received_to_date' => $ordered !== null ? Quantity::compact(Quantity::toUnits($ordered->received_qty)) : '',
            ];
        }

        return [
            'receipt' => $receipt,
            'order' => $receipt->purchaseOrder,
            'company' => $receipt->company,
            'vendor' => $receipt->purchaseOrder->vendor,
            'lines' => $lines,
        ];
    }
}
