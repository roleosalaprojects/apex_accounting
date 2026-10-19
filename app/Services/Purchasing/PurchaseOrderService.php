<?php

declare(strict_types=1);

namespace App\Services\Purchasing;

use App\Actions\Payables\PostBill;
use App\Data\Payables\BillData;
use App\Enums\InvoiceStatus;
use App\Models\Bill;
use App\Models\GoodsReceipt;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\User;
use App\Services\Numbering\NumberGenerator;
use App\Support\Quantity;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Receives a purchase order as the goods arrive, on numbered receiving
 * reports, and bills it in one or more bills through PostBill so the ledger
 * impact (and stock receipt) still flows through the one posting chokepoint.
 * Lines remember how much has arrived and how much has been billed.
 */
final class PurchaseOrderService
{
    public function __construct(
        private readonly PostBill $postBill,
        private readonly NumberGenerator $numbers,
    ) {}

    /**
     * Record what arrived on a numbered receiving report: quantities keyed by
     * purchase order line id. Nothing posts; the bill does that.
     *
     * @param  array<int, string|int|float>  $quantities
     */
    public function receive(PurchaseOrder $order, array $quantities, string $date, ?string $vendorReference = null, ?string $receivedBy = null, ?string $notes = null, ?User $actor = null): GoodsReceipt
    {
        return DB::transaction(function () use ($order, $quantities, $date, $vendorReference, $receivedBy, $notes, $actor): GoodsReceipt {
            if ($order->status === 'cancelled') {
                throw new RuntimeException('A cancelled purchase order cannot receive goods.');
            }
            $lines = $this->pick($order, $quantities, fn (PurchaseOrderLine $line): int => $line->unitsToReceive(), 'to receive');

            $receipt = new GoodsReceipt;
            $receipt->forceFill([
                'company_id' => $order->company_id,
                'purchase_order_id' => $order->id,
                'receipt_date' => $date,
                'vendor_reference' => $vendorReference,
                'received_by' => $receivedBy,
                'notes' => $notes,
                'created_by' => $actor?->id,
            ]);
            $receipt->number = $this->numbers->next($order->company_id, 'receipt', Carbon::parse($date)->year);
            $receipt->save();

            foreach ($lines as [$line, $units]) {
                $receipt->lines()->create([
                    'purchase_order_line_id' => $line->id,
                    'item_id' => $line->item_id,
                    'description' => $line->description,
                    'qty' => Quantity::fromUnits($units),
                ]);
                $line->forceFill(['received_qty' => Quantity::fromUnits(Quantity::toUnits($line->received_qty) + $units)])->save();
            }

            // Billing already says more than receiving does; otherwise the status follows what arrived.
            if (! in_array($order->status, ['partially_billed', 'billed'], true)) {
                $order->update(['status' => $this->receivingStatus($order->fresh('lines'))]);
            }

            return $receipt->load('lines');
        });
    }

    /**
     * What the next bill should cover: received but unbilled, or everything
     * open when nothing has been received yet.
     *
     * @return array<int, string>
     */
    public function suggestedBillQuantities(PurchaseOrder $order): array
    {
        $order->loadMissing('lines');
        $anyReceived = $order->lines->contains(fn (PurchaseOrderLine $line): bool => Quantity::toUnits($line->received_qty) > 0);

        $suggested = [];
        foreach ($order->lines as $line) {
            $units = $anyReceived ? $line->unitsReceivedUnbilled() : $line->unitsToBill();
            if ($units > 0) {
                $suggested[$line->id] = Quantity::compact($units);
            }
        }

        return $suggested;
    }

    /**
     * Bill part of the order: quantities keyed by purchase order line id.
     *
     * @param  array<int, string|int|float>  $quantities
     */
    public function bill(PurchaseOrder $order, array $quantities, ?User $actor = null, ?string $date = null): Bill
    {
        return DB::transaction(function () use ($order, $quantities, $actor, $date): Bill {
            if ($order->status === 'cancelled') {
                throw new RuntimeException('A cancelled purchase order cannot be billed.');
            }
            $picked = $this->pick($order, $quantities, fn (PurchaseOrderLine $line): int => $line->unitsToBill(), 'to bill');

            $bill = $this->postBill->handle(BillData::from([
                'company_id' => $order->company_id,
                'vendor_id' => $order->vendor_id,
                'bill_date' => $date ?? now()->toDateString(),
                'pricing_mode' => $order->pricing_mode,
                'external_reference_no' => $order->reference,
                'purchase_order_id' => $order->id,
                'lines' => array_map(fn (array $p): array => [
                    'item_id' => $p[0]->item_id,
                    'description' => $p[0]->description,
                    'qty' => Quantity::fromUnits($p[1]),
                    'unit_price' => (int) $p[0]->unit_price,
                    'tax_code_id' => $p[0]->tax_code_id,
                    'vat_bucket' => $p[0]->vat_bucket,
                    'expense_or_asset_account_id' => $p[0]->expense_account_id,
                    'purchase_order_line_id' => $p[0]->id,
                ], $picked),
            ]), $actor);

            foreach ($picked as [$line, $units]) {
                $line->forceFill(['billed_qty' => Quantity::fromUnits(Quantity::toUnits($line->billed_qty) + $units)])->save();
            }

            $order->refresh();
            $fullyBilled = $order->lines->every(fn (PurchaseOrderLine $line): bool => $line->unitsToBill() <= 0);
            $order->update(['bill_id' => $bill->id, 'status' => $fullyBilled ? 'billed' : 'partially_billed']);

            return $bill;
        });
    }

    /** Sent, partially received or received, from what the receiving reports say arrived. */
    private function receivingStatus(PurchaseOrder $order): string
    {
        $order->loadMissing('lines');
        $received = $order->lines->filter(fn (PurchaseOrderLine $line): bool => Quantity::toUnits($line->received_qty) > 0)->count();
        if ($received === 0) {
            return 'sent';
        }

        return $order->lines->every(fn (PurchaseOrderLine $line): bool => $line->unitsToReceive() <= 0) ? 'received' : 'partially_received';
    }

    /**
     * The order lines the quantities name, each capped at what is still open.
     *
     * @param  array<int, string|int|float>  $quantities
     * @param  callable(PurchaseOrderLine): int  $available
     * @return list<array{0: PurchaseOrderLine, 1: int}>
     */
    private function pick(PurchaseOrder $order, array $quantities, callable $available, string $what): array
    {
        $order->loadMissing('lines');
        $picked = [];
        foreach ($quantities as $lineId => $qty) {
            $units = Quantity::toUnits($qty);
            if ($units <= 0) {
                continue;
            }
            /** @var PurchaseOrderLine|null $line */
            $line = $order->lines->firstWhere('id', (int) $lineId);
            if ($line === null) {
                throw new RuntimeException("Line {$lineId} is not on this order.");
            }
            if ($units > $available($line)) {
                throw new RuntimeException(sprintf('%s: only %s left %s.', $line->description, Quantity::compact(max(0, $available($line))), $what));
            }
            $picked[] = [$line, $units];
        }
        if ($picked === []) {
            throw new RuntimeException('Enter a quantity on at least one line.');
        }

        return $picked;
    }

    /** A voided bill hands its quantities back to the order it came from. */
    public function release(Bill $bill): void
    {
        if ($bill->purchase_order_id === null) {
            return;
        }
        /** @var PurchaseOrder|null $order */
        $order = PurchaseOrder::query()->withoutGlobalScopes()->with('lines')->find($bill->purchase_order_id);
        if ($order === null) {
            return;
        }

        foreach ($bill->lines()->whereNotNull('purchase_order_line_id')->get() as $line) {
            /** @var PurchaseOrderLine|null $orderLine */
            $orderLine = $order->lines->firstWhere('id', $line->purchase_order_line_id);
            if ($orderLine === null) {
                continue;
            }
            $orderLine->forceFill(['billed_qty' => Quantity::fromUnits(max(0, Quantity::toUnits($orderLine->billed_qty) - Quantity::toUnits($line->qty)))])->save();
        }

        $order->refresh();
        $anyBilled = $order->lines->contains(fn (PurchaseOrderLine $line): bool => Quantity::toUnits($line->billed_qty) > 0);
        $latest = $order->bills()->where('status', '!=', InvoiceStatus::Voided)->orderByDesc('id')->value('id');
        $order->update(['bill_id' => $latest, 'status' => $anyBilled ? 'partially_billed' : $this->receivingStatus($order)]);
    }

    /** Bill everything still open on the order. */
    public function convertToBill(PurchaseOrder $order, ?User $actor = null): Bill
    {
        $order->loadMissing('lines');
        if ($order->lines->isEmpty()) {
            throw new RuntimeException('Add at least one line before billing.');
        }

        $remaining = [];
        foreach ($order->lines as $line) {
            if ($line->unitsToBill() > 0) {
                $remaining[$line->id] = Quantity::fromUnits($line->unitsToBill());
            }
        }
        if ($remaining === []) {
            throw new RuntimeException('This purchase order has already been billed.');
        }

        return $this->bill($order, $remaining, $actor, $order->order_date->toDateString());
    }
}
