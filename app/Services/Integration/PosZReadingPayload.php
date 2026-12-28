<?php

declare(strict_types=1);

namespace App\Services\Integration;

use App\Enums\TaxpayerType;
use App\Models\Company;

/**
 * The rules a Z-reading from Apex POS must meet beyond its field types, as
 * agreed with the backend on 2026-12-29. Each failure is a sentence the
 * backend shows its manager as it stands.
 */
final class PosZReadingPayload
{
    public function __construct(private readonly PosSalesMapper $mapper) {}

    /**
     * Why this (type-checked) payload cannot be staged, or null when it can.
     *
     * @param  array<string, mixed>  $data
     */
    public function problem(Company $company, array $data): ?string
    {
        $tenders = array_keys(PosSalesMapper::TENDERS);
        $receipts = PosSalesMapper::RECEIPT_TENDERS;

        foreach (['tenders' => $tenders, 'collections' => $receipts, 'advance_repayments' => $receipts] as $block => $known) {
            $unknown = array_diff(array_keys((array) ($data[$block] ?? [])), $known);
            if ($unknown !== []) {
                return sprintf('Unknown %s: %s. Known: %s.', $block === 'tenders' ? 'tender' : "{$block} kind",
                    implode(', ', $unknown), implode(', ', $known));
            }
        }

        if ($company->taxpayer_type === TaxpayerType::NonVat && (int) ($data['vat_amount'] ?? 0) !== 0) {
            return "{$company->name} is non-VAT: send vat_amount 0 and include the VAT in vatable_sales.";
        }

        $adjustment = (int) ($data['adjustment'] ?? 0);
        if (abs($adjustment) > $company->pos_variance_limit) {
            return sprintf('The adjustment of %s is over this company\'s limit of %s for unexplained POS differences.',
                self::pesos(abs($adjustment)), self::pesos($company->pos_variance_limit));
        }

        if (($data['cash_counted'] ?? null) !== null) {
            $counted = (int) $data['cash_counted'];
            $expected = (int) $data['cash_expected'];
            $variance = (int) $data['cash_variance'];
            if ($counted - $expected !== $variance) {
                return sprintf('The drawer count does not add up: counted %s less expected %s is %s, not the cash_variance of %s.',
                    self::pesos($counted), self::pesos($expected), self::pesos($counted - $expected), self::pesos($variance));
            }
        }

        [$debits, $credits] = $this->mapper->totals($data);
        if ($debits !== $credits) {
            return "Z-reading does not balance: tenders + discounts + adjustment {$debits} != sales + VAT {$credits}.";
        }

        $moved = array_sum(array_map('abs', array_map('intval', (array) ($data['tenders'] ?? []))))
            + abs($credits)
            + array_sum(array_map('intval', (array) ($data['collections'] ?? [])))
            + array_sum(array_map('intval', (array) ($data['advance_repayments'] ?? [])))
            + abs((int) ($data['cash_variance'] ?? 0));
        if ($moved === 0) {
            return 'The Z-reading has nothing to record: no sales, tenders, collections, repayments or drawer difference.';
        }

        return null;
    }

    private static function pesos(int $centavos): string
    {
        return ($centavos < 0 ? '-' : '').'₱'.number_format(abs($centavos) / 100, 2);
    }
}
