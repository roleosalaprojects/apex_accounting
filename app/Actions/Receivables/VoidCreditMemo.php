<?php

declare(strict_types=1);

namespace App\Actions\Receivables;

use App\Actions\Ledger\ReverseJournalEntry;
use App\Enums\JournalStatus;
use App\Models\CreditMemo;
use App\Models\JournalEntry;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Voids a posted credit memo by reversing its entry (reason required) and
 * marking it voided. Blocked once the memo has been applied to an invoice —
 * the application would have to be undone first, and there is no undo, so
 * an applied memo is corrected with an invoice instead (§6.2).
 */
final class VoidCreditMemo
{
    public function __construct(private readonly ReverseJournalEntry $reverse) {}

    public function handle(CreditMemo $memo, string $reason, ?User $actor = null): CreditMemo
    {
        return DB::transaction(function () use ($memo, $reason, $actor): CreditMemo {
            if ($memo->status !== 'posted') {
                throw new RuntimeException('Only a posted, unapplied credit memo can be voided.');
            }
            if ($memo->applications()->exists()) {
                throw new RuntimeException('This credit memo has been applied to an invoice and cannot be voided.');
            }

            JournalEntry::query()->withoutGlobalScopes()
                ->where('company_id', $memo->company_id)
                ->where('source_type', $memo->getMorphClass())
                ->where('source_id', $memo->id)
                ->where('status', JournalStatus::Posted->value)
                ->whereNull('reversal_of_id')
                ->get()
                ->each(fn (JournalEntry $entry) => $this->reverse->handle($entry, $reason, actor: $actor));

            $memo->forceFill(['status' => 'voided'])->save();

            return $memo;
        });
    }
}
