<?php

declare(strict_types=1);

namespace App\Services\Integration;

use App\Data\Ledger\JournalLineData;

/**
 * Maps a POS Z-reading payload into balanced journal lines, so Apex POS never
 * needs the chart of accounts (§14). Up to four groups, each balanced on its
 * own (payload agreed with the Apex POS backend, 2026-12-29):
 *
 *   The day's sales   Dr tenders + discounts + adjustment
 *                     Cr sales (VATable / exempt / zero-rated) + output VAT
 *   Credit collections   Dr how it was paid / Cr POS credit customers
 *   Advance repayments   Dr how it was paid / Cr advances to employees
 *   Drawer count      short: Dr cash short & over / Cr cash; over: the reverse
 *
 * Every figure is signed: a positive one posts on its own side, a negative
 * one (a day of net refunds) on the other. This is a pure mapper — it builds
 * lines and reports totals but never posts; ImportPosZReading puts the lines
 * in a DRAFT entry for review.
 */
final class PosSalesMapper
{
    /**
     * Tenders a reading may carry, with the memo of their line. Each has its
     * account under the same key in IntegrationAccountMap::POS.
     *
     * @var array<string, string>
     */
    public const TENDERS = [
        'cash' => 'POS sales — cash',
        'card' => 'POS sales — card',
        'ewallet' => 'POS sales — e-wallet',
        'cheque' => 'POS sales — cheque',
        'bank_transfer' => 'POS sales — bank transfer',
        'gift_cert' => 'POS sales — gift certificates',
        'credit' => 'POS sales — on credit',
        'employee_advance' => "POS sales — on employees' advances",
        'withholding_tax' => 'POS sales — tax withheld by customers',
    ];

    /**
     * How a credit collection or an advance repayment may have been paid.
     *
     * @var list<string>
     */
    public const RECEIPT_TENDERS = ['cash', 'ewallet', 'bank_transfer', 'cheque'];

    /** @var array<string, array{0: string, 1: string}> payload field => [account map key, memo] */
    private const SALES = [
        'vatable_sales' => ['sales_vatable', 'VATable sales'],
        'exempt_sales' => ['sales_exempt', 'VAT-exempt sales'],
        'zero_rated_sales' => ['sales_zero_rated', 'Zero-rated sales'],
        'vat_amount' => ['output_vat', 'Output VAT'],
    ];

    public function __construct(
        private readonly IntegrationAccountMap $accounts,
    ) {}

    /**
     * Build the balanced journal lines for a Z-reading payload.
     *
     * @param  array<string, mixed>  $data
     * @return list<JournalLineData>
     */
    public function lines(int $companyId, array $data): array
    {
        $acc = $this->accounts->pos($companyId);
        $lines = [];

        // The day's sales.
        $tenders = self::block($data['tenders'] ?? null);
        foreach (self::TENDERS as $tender => $memo) {
            self::debitSide($lines, $acc[$tender], $tenders[$tender] ?? 0, $memo);
        }
        self::debitSide($lines, $acc['discount'], (int) ($data['discounts'] ?? 0), 'Sales discounts');
        self::debitSide($lines, $acc['adjustment'], (int) ($data['adjustment'] ?? 0), 'POS rounding & variance');
        foreach (self::SALES as $field => [$key, $memo]) {
            self::creditSide($lines, $acc[$key], (int) ($data[$field] ?? 0), $memo);
        }

        // Money in against earlier credit sales and employees' advances.
        self::receipts($lines, $acc, self::block($data['collections'] ?? null), $acc['credit'], 'Credit collections');
        self::receipts($lines, $acc, self::block($data['advance_repayments'] ?? null), $acc['employee_advance'], 'Advance repayments');

        // The drawer: counted less expected.
        $variance = (int) ($data['cash_variance'] ?? 0);
        if ($variance < 0) {
            $lines[] = new JournalLineData(account_id: $acc['cash_short_over'], debit: -$variance, memo: 'Drawer short');
            $lines[] = new JournalLineData(account_id: $acc['cash'], credit: -$variance, memo: 'Drawer short');
        } elseif ($variance > 0) {
            $lines[] = new JournalLineData(account_id: $acc['cash'], debit: $variance, memo: 'Drawer over');
            $lines[] = new JournalLineData(account_id: $acc['cash_short_over'], credit: $variance, memo: 'Drawer over');
        }

        return $lines;
    }

    /**
     * The sales balance, without resolving accounts — used to reject an
     * inconsistent Z-reading at the API boundary. Collections, repayments and
     * the drawer count balance by construction and are not part of it.
     *
     * @param  array<string, mixed>  $data
     * @return array{0: int, 1: int} [tenders + discounts + adjustment, sales + VAT] in minor units
     */
    public function totals(array $data): array
    {
        $debits = array_sum(self::block($data['tenders'] ?? null))
            + (int) ($data['discounts'] ?? 0)
            + (int) ($data['adjustment'] ?? 0);

        $credits = 0;
        foreach (array_keys(self::SALES) as $field) {
            $credits += (int) ($data[$field] ?? 0);
        }

        return [$debits, $credits];
    }

    /**
     * @return array<string, int>
     */
    private static function block(mixed $block): array
    {
        return is_array($block) ? array_map('intval', $block) : [];
    }

    /**
     * @param  list<JournalLineData>  $lines
     */
    private static function debitSide(array &$lines, int $accountId, int $amount, string $memo): void
    {
        if ($amount > 0) {
            $lines[] = new JournalLineData(account_id: $accountId, debit: $amount, memo: $memo);
        } elseif ($amount < 0) {
            $lines[] = new JournalLineData(account_id: $accountId, credit: -$amount, memo: $memo);
        }
    }

    /**
     * @param  list<JournalLineData>  $lines
     */
    private static function creditSide(array &$lines, int $accountId, int $amount, string $memo): void
    {
        self::debitSide($lines, $accountId, -$amount, $memo);
    }

    /**
     * Dr each way the money came in, Cr the receivable it settles.
     *
     * @param  list<JournalLineData>  $lines
     * @param  array<string, int>  $acc
     * @param  array<string, int>  $received
     */
    private static function receipts(array &$lines, array $acc, array $received, int $settles, string $memo): void
    {
        $total = 0;
        foreach (self::RECEIPT_TENDERS as $tender) {
            $amount = $received[$tender] ?? 0;
            if ($amount > 0) {
                $lines[] = new JournalLineData(account_id: $acc[$tender], debit: $amount, memo: "{$memo} — ".str_replace('_', ' ', $tender));
                $total += $amount;
            }
        }
        if ($total > 0) {
            $lines[] = new JournalLineData(account_id: $settles, credit: $total, memo: $memo);
        }
    }
}
