<?php

declare(strict_types=1);

namespace App\Support\Integration;

use App\Models\HrmsExpenseClaim;
use App\Models\HrmsLoanEvent;
use App\Models\HrmsPayrollRun;
use App\Models\PosZReading;
use Illuminate\Database\Eloquent\Model;

/**
 * Every integration inbox whose rows are imported as draft journal entries
 * (§14), keyed by the entry's source_type: which model holds the row, which
 * column points at the entry, and whether the entry is the row's payment
 * rather than the row itself. The relink and release listeners read this,
 * so a new inbox only registers here.
 */
final class InboxSources
{
    /** @var array<string, array{0: class-string<Model>, 1: string, 2: bool}> */
    private const SOURCES = [
        'pos.zreading' => [PosZReading::class, 'journal_entry_id', false],
        'hrms.payroll' => [HrmsPayrollRun::class, 'journal_entry_id', false],
        'hrms.payroll.payment' => [HrmsPayrollRun::class, 'payment_journal_entry_id', true],
        'hrms.claim' => [HrmsExpenseClaim::class, 'journal_entry_id', false],
        'hrms.claim.payment' => [HrmsExpenseClaim::class, 'payment_journal_entry_id', true],
        'hrms.loan' => [HrmsLoanEvent::class, 'journal_entry_id', false],
    ];

    /**
     * @return array{0: class-string<Model>, 1: string, 2: bool}|null
     */
    public static function for(?string $sourceType): ?array
    {
        return $sourceType === null ? null : (self::SOURCES[$sourceType] ?? null);
    }
}
