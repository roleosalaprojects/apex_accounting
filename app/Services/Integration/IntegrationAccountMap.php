<?php

declare(strict_types=1);

namespace App\Services\Integration;

use App\Models\Account;
use App\Models\PosAccountMap;
use RuntimeException;

/**
 * Resolves the GL accounts an ecosystem integration posts to, keyed by semantic
 * name, so client apps (POS, HRMS) never embed chart-of-account codes. Defaults
 * map to the standard chart seeded by SetupNewCompany. (§14)
 */
final class IntegrationAccountMap
{
    /**
     * Default account code per POS figure; Settings → POS Accounts overrides
     * any of them per company (pos_account_maps).
     *
     * @var array<string, string>
     */
    public const POS = [
        // Tenders: the debit side of a day's sales
        'cash' => '1110',
        'card' => '1120',
        'ewallet' => '1120',
        'cheque' => '1120',
        'bank_transfer' => '1120',
        'gift_cert' => '2270',
        'credit' => '1210',
        'employee_advance' => '1250',
        'withholding_tax' => '1450',
        // The sales side
        'sales_vatable' => '4200',
        'sales_exempt' => '4100',
        'sales_zero_rated' => '4100',
        'output_vat' => '2200',
        'discount' => '4400',
        // Differences
        'adjustment' => '6960',
        'cash_short_over' => '6970',
    ];

    /**
     * What each POS figure is, for the settings page.
     *
     * @var array<string, string>
     */
    public const POS_LABELS = [
        'cash' => 'Cash',
        'card' => 'Card',
        'ewallet' => 'E-wallet (GCash, Maya)',
        'cheque' => 'Cheque',
        'bank_transfer' => 'Bank transfer',
        'gift_cert' => 'Gift certificates redeemed',
        'credit' => 'Sold on credit, and collected later',
        'employee_advance' => "Taken on an employee's advance, and repaid",
        'withholding_tax' => 'Tax withheld by the customer (EWT)',
        'sales_vatable' => 'VATable (non-exempt) sales',
        'sales_exempt' => 'VAT-exempt sales',
        'sales_zero_rated' => 'Zero-rated sales',
        'output_vat' => 'Output VAT',
        'discount' => 'Discounts given',
        'adjustment' => 'Rounding and other small differences',
        'cash_short_over' => 'Drawer short or over',
    ];

    /** @var array<string, string> */
    private const HRMS = [
        'salaries' => '6300',
        'employer_contributions' => '6310',
        'withholding_tax' => '2220',
        'sss' => '2231',
        'philhealth' => '2232',
        'pagibig' => '2233',
        'employee_advances' => '1250',
        'other_deductions' => '2250',
        'net_pay_payable' => '2240',
    ];

    /** @var array<string, string> */
    private const HRMS_CLAIMS = [
        'reimbursements_payable' => '2260',
    ];

    /**
     * @return array<string, int>
     */
    public function pos(int $companyId): array
    {
        /** @var array<string, int> $chosen */
        $chosen = PosAccountMap::query()->withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->whereIn('key', array_keys(self::POS))
            ->pluck('account_id', 'key')->map(fn (mixed $id): int => (int) $id)->all();

        $defaults = array_diff_key(self::POS, $chosen);

        try {
            $resolved = $this->resolve($companyId, $defaults);
        } catch (RuntimeException $e) {
            throw new RuntimeException($e->getMessage().' Pick one in Settings → POS Accounts.', 0, $e);
        }

        return [...$resolved, ...$chosen];
    }

    /**
     * @return array<string, int>
     */
    public function hrms(int $companyId): array
    {
        return $this->resolve($companyId, self::HRMS);
    }

    /**
     * @return array<string, int>
     */
    public function hrmsClaims(int $companyId): array
    {
        return $this->resolve($companyId, self::HRMS_CLAIMS);
    }

    /**
     * @param  array<string, string>  $map
     * @return array<string, int>
     */
    private function resolve(int $companyId, array $map): array
    {
        $ids = Account::query()->withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->whereIn('code', array_values(array_unique($map)))
            ->pluck('id', 'code');

        $resolved = [];
        foreach ($map as $key => $code) {
            $id = $ids[$code] ?? null;
            if ($id === null) {
                throw new RuntimeException("Chart of accounts is missing integration account {$code}.");
            }
            $resolved[$key] = (int) $id;
        }

        return $resolved;
    }
}
