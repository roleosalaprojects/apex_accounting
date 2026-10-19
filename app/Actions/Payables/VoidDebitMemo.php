<?php

declare(strict_types=1);

namespace App\Actions\Payables;

use App\Actions\Ledger\ReverseJournalEntry;
use App\Enums\JournalStatus;
use App\Enums\StockMovementKind;
use App\Models\DebitMemo;
use App\Models\Item;
use App\Models\JournalEntry;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\Inventory\InventoryService;
use App\Services\Inventory\Movement;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Voids a posted debit memo by reversing its entry (reason required), taking
 * any returned stock back in at the value it left at, and marking it voided.
 * Blocked once the memo has been applied to a bill (§6.2).
 */
final class VoidDebitMemo
{
    public function __construct(
        private readonly ReverseJournalEntry $reverse,
        private readonly InventoryService $inventory,
    ) {}

    public function handle(DebitMemo $memo, string $reason, ?User $actor = null): DebitMemo
    {
        return DB::transaction(function () use ($memo, $reason, $actor): DebitMemo {
            if ($memo->status !== 'posted') {
                throw new RuntimeException('Only a posted, unapplied debit memo can be voided.');
            }
            if ($memo->applications()->exists()) {
                throw new RuntimeException('This debit memo has been applied to a bill and cannot be voided.');
            }

            $reversals = JournalEntry::query()->withoutGlobalScopes()
                ->where('company_id', $memo->company_id)
                ->where('source_type', $memo->getMorphClass())
                ->where('source_id', $memo->id)
                ->where('status', JournalStatus::Posted->value)
                ->whereNull('reversal_of_id')
                ->get()
                ->map(fn (JournalEntry $entry): JournalEntry => $this->reverse->handle($entry, $reason, actor: $actor));
            $voidedOn = $reversals->first()?->entry_date->toDateString() ?? now()->toDateString();

            // Whatever the return took out of stock comes back at the same value.
            $movements = StockMovement::query()->withoutGlobalScopes()
                ->where('company_id', $memo->company_id)
                ->where('source_type', $memo->getMorphClass())
                ->where('source_id', $memo->id)
                ->where('kind', StockMovementKind::ReturnOut->value)
                ->get();
            foreach ($movements as $movement) {
                $item = Item::query()->withoutGlobalScopes()->where('company_id', $memo->company_id)->find($movement->item_id);
                if ($item instanceof Item) {
                    $this->inventory->receive($item, -$movement->qty_units, -$movement->value,
                        new Movement($voidedOn, StockMovementKind::VoidIn, $memo, $memo->number, $movement->description, $actor?->id));
                }
            }

            $memo->forceFill(['status' => 'voided'])->save();

            return $memo;
        });
    }
}
