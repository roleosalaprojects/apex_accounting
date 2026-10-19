<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Events\Ledger\JournalEntryReversed;
use App\Support\Integration\InboxSources;

/**
 * Reversing the entry of an imported inbox row (or of its payment) undoes
 * that import: the row goes back to the inbox to be imported again or
 * dismissed.
 */
final class ReleaseInboxRowOnReversal
{
    public function handle(JournalEntryReversed $event): void
    {
        $source = InboxSources::for($event->entry->source_type);
        if ($source === null) {
            return;
        }
        [$model, , $isPayment] = $source;

        $rows = $model::query()->withoutGlobalScopes()
            ->where('company_id', $event->entry->company_id)
            ->whereKey($event->entry->source_id);

        if ($isPayment) {
            $rows->where('payment_status', 'imported')->update(['payment_status' => 'pending', 'payment_journal_entry_id' => null]);

            return;
        }

        $rows->where('status', 'imported')->update([
            'status' => 'pending',
            'journal_entry_id' => null,
            'imported_by' => null,
            'imported_at' => null,
        ]);
    }
}
