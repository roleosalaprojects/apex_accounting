<?php

declare(strict_types=1);

namespace App\Actions\Ledger;

use App\Data\Ledger\JournalEntryData;
use App\Data\Ledger\JournalLineData;
use App\Models\Account;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\User;
use App\Services\Fx\FxRevaluationReport;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Spatie\LaravelData\DataCollection;

/**
 * Posts the period-end unrealized FX revaluation (§17) as an auto-reversing
 * entry: receivables and payables are restated to the closing rate against
 * Foreign Exchange Gain (Loss) on the as-of date, and the whole entry is
 * reversed on the next day, so the sub-ledgers keep working at booked rates
 * and the next revaluation starts clean.
 */
final class PostFxRevaluation
{
    public const SOURCE = 'fx.revaluation';

    public function __construct(
        private readonly FxRevaluationReport $report,
        private readonly PostJournalEntry $post,
        private readonly ReverseJournalEntry $reverse,
    ) {}

    /**
     * @return array{entry: JournalEntry, reversal: JournalEntry, total_unrealized: int}
     */
    public function handle(Company $company, string $asOf, ?User $actor = null): array
    {
        return DB::transaction(function () use ($company, $asOf, $actor): array {
            if (self::existing($company->id, $asOf) !== null) {
                throw new RuntimeException("The revaluation as of {$asOf} has already been posted.");
            }

            $paper = $this->report->build($company->id, $asOf);
            if ($paper['total_unrealized'] === 0 && $paper['rows'] === []) {
                throw new RuntimeException('There is nothing to revalue: no open foreign-currency documents, or no closing rate for the date.');
            }

            $fx = $this->account($company, '4950')->id;
            $ar = $this->account($company, '1200')->id;
            $ap = $this->account($company, '2100')->id;

            $lines = [];
            $net = 0;
            foreach ($paper['rows'] as $row) {
                $unrealized = (int) $row['unrealized'];
                if ($unrealized === 0) {
                    continue;
                }
                $net += $unrealized;
                $control = $row['type'] === 'AR' ? $ar : $ap;
                // AR gains raise the receivable; AP gains lower the payable (both debits).
                $debit = $unrealized > 0 ? $unrealized : 0;
                $credit = $unrealized < 0 ? -$unrealized : 0;
                $lines[] = new JournalLineData(
                    account_id: $control,
                    debit: $debit,
                    credit: $credit,
                    memo: "Revalued {$row['number']} ({$row['currency']})",
                    partner_type: $row['partner_type'],
                    partner_id: $row['partner_id'],
                );
            }
            if ($lines === []) {
                throw new RuntimeException('There is nothing to revalue: every open foreign document is already at the closing rate.');
            }
            $lines[] = new JournalLineData(
                account_id: $fx,
                debit: $net < 0 ? -$net : 0,
                credit: $net > 0 ? $net : 0,
                memo: 'Unrealized FX '.($net >= 0 ? 'gain' : 'loss').' as of '.$asOf,
            );

            $entry = $this->post->handle(new JournalEntryData(
                company_id: $company->id,
                entry_date: $asOf,
                memo: "Unrealized FX revaluation as of {$asOf}",
                lines: new DataCollection(JournalLineData::class, $lines),
                source_type: self::SOURCE,
                external_reference_no: $asOf,
                created_by: $actor?->id,
                approved_by: $actor?->id,
            ), $actor);

            $reversal = $this->reverse->handle(
                $entry,
                'Auto-reversal of the period-end FX revaluation',
                Carbon::parse($asOf)->addDay()->toDateString(),
                $actor,
            );

            return ['entry' => $entry, 'reversal' => $reversal, 'total_unrealized' => $net];
        });
    }

    /** The revaluation entry already posted for this date, if any. */
    public static function existing(int $companyId, string $asOf): ?JournalEntry
    {
        return JournalEntry::query()->withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('source_type', self::SOURCE)
            ->where('external_reference_no', $asOf)
            ->whereNull('reversal_of_id')   // the auto-reversal carries the same source
            ->first();
    }

    private function account(Company $company, string $code): Account
    {
        return Account::query()->withoutGlobalScopes()
            ->where('company_id', $company->id)->where('code', $code)->firstOrFail();
    }
}
