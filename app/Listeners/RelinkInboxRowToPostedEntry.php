<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Events\Ledger\DraftJournalEntryPosted;
use App\Support\Integration\InboxSources;

/**
 * An imported inbox row (POS Z-reading, payroll run, expense claim, loan
 * event) points at the draft its import created. Posting the draft replaces
 * it, so point the row at the posted entry instead.
 */
final class RelinkInboxRowToPostedEntry
{
    public function handle(DraftJournalEntryPosted $event): void
    {
        $source = InboxSources::for($event->draft->source_type);
        if ($source === null) {
            return;
        }
        [$model, $column] = $source;

        $model::query()->withoutGlobalScopes()
            ->where('company_id', $event->draft->company_id)
            ->where($column, $event->draft->id)
            ->update([$column => $event->posted->id]);
    }
}
