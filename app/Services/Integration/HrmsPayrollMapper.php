<?php

declare(strict_types=1);

namespace App\Services\Integration;

use App\Data\Ledger\JournalLineData;
use App\Models\HrmsPayrollRun;

/**
 * Turns a staged Charlie HRMS payroll run into balanced journal lines (§14):
 *   Dr Salaries & wages (each earning, by department; attendance deductions
 *      come off as pay never earned)
 *   Dr Salaries & wages (deductions the company waived, by department)
 *   Dr Employer contributions (by department)
 *      Cr Withholding tax payable — compensation
 *      Cr SSS payable (employee + employer + EC + SSS loan repayments)
 *      Cr PhilHealth payable (employee + employer)
 *      Cr Pag-IBIG payable (employee + employer + Pag-IBIG loan repayments)
 *      Cr Advances to employees (company loan repayments)
 *      Cr Other payroll deductions payable
 *   Dr Advances to employees (deductions deferred: owed back by the employee)
 *      Cr Advances to employees (arrears collected from an earlier deferral)
 *      Cr Salaries payable (net pay) — cleared when the run is paid
 */
final class HrmsPayrollMapper
{
    private const EARNINGS = [
        'basic' => 'Basic pay', 'overtime' => 'Overtime', 'holiday_and_premiums' => 'Holiday & rest-day premiums',
        'night_differential' => 'Night differential', 'taxable_allowances' => 'Taxable allowances',
        'non_taxable_allowances' => 'Non-taxable allowances', 'output_pay' => 'Output pay', 'other_earnings' => 'Other earnings',
    ];

    private const EMPLOYER = ['sss' => 'SSS employer share', 'ec' => 'Employees\' compensation (EC)', 'philhealth' => 'PhilHealth employer share', 'pagibig' => 'Pag-IBIG employer share'];

    public function __construct(private readonly IntegrationAccountMap $accounts) {}

    /**
     * @param  array<string, int|null>  $departments  Charlie department code => Apex department id
     * @return list<JournalLineData>
     */
    public function lines(HrmsPayrollRun $run, array $departments): array
    {
        $acc = $this->accounts->hrms($run->company_id);
        $lines = [];

        $rows = $run->by_department ?: [['code' => null, 'breakdown' => $run->breakdown]];
        foreach ($rows as $row) {
            $code = $row['code'] ?? null;
            $departmentId = $code === null ? null : ($departments[$code] ?? null);
            $suffix = $code === null ? '' : " — {$code}";
            $breakdown = (array) ($row['breakdown'] ?? []);

            foreach (self::EARNINGS as $key => $label) {
                $amount = (int) ($breakdown['earnings'][$key] ?? 0);
                if ($amount > 0) {
                    $lines[] = new JournalLineData(account_id: $acc['salaries'], debit: $amount, memo: $label.$suffix, department_id: $departmentId);
                }
            }
            $attendance = (int) ($breakdown['employee_deductions']['attendance_deductions'] ?? 0);
            if ($attendance > 0) {
                $lines[] = new JournalLineData(account_id: $acc['salaries'], credit: $attendance, memo: 'Tardiness & undertime'.$suffix, department_id: $departmentId);
            }
            $waived = (int) ($breakdown['employee_deductions']['waived_deductions'] ?? 0);
            if ($waived > 0) {
                $lines[] = new JournalLineData(account_id: $acc['salaries'], debit: $waived, memo: 'Deductions shouldered by the company'.$suffix, department_id: $departmentId);
            }
            foreach (self::EMPLOYER as $key => $label) {
                $amount = (int) ($breakdown['employer_contributions'][$key] ?? 0);
                if ($amount > 0) {
                    $lines[] = new JournalLineData(account_id: $acc['employer_contributions'], debit: $amount, memo: $label.$suffix, department_id: $departmentId);
                }
            }
        }

        $deductions = (array) ($run->breakdown['employee_deductions'] ?? []);
        $employer = (array) ($run->breakdown['employer_contributions'] ?? []);
        $loans = (array) ($deductions['loan_repayments'] ?? []);
        $n = fn (array $from, string $key): int => (int) ($from[$key] ?? 0);

        $deferred = $n($deductions, 'deferred_deductions');
        if ($deferred > 0) {
            $lines[] = new JournalLineData(account_id: $acc['employee_advances'], debit: $deferred, memo: 'Deductions deferred to a later payslip');
        }

        $credits = [
            ['withholding_tax', $n($deductions, 'withholding_tax'), 'Withholding tax on compensation'],
            ['sss', $n($deductions, 'sss') + $n($employer, 'sss') + $n($employer, 'ec') + $n($loans, 'sss_loans'), 'SSS contributions, EC and loan repayments'],
            ['philhealth', $n($deductions, 'philhealth') + $n($employer, 'philhealth'), 'PhilHealth contributions'],
            ['pagibig', $n($deductions, 'pagibig') + $n($employer, 'pagibig') + $n($loans, 'pagibig_loans'), 'Pag-IBIG contributions and loan repayments'],
            ['employee_advances', $n($loans, 'company_loans'), 'Company loan repayments'],
            ['employee_advances', $n($deductions, 'arrears_collected'), 'Arrears collected from earlier payslips'],
            ['other_deductions', $n($deductions, 'other'), 'Other payroll deductions'],
            ['net_pay_payable', (int) ($run->amounts['net_pay'] ?? 0), 'Net pay'],
        ];
        foreach ($credits as [$key, $amount, $memo]) {
            if ($amount > 0) {
                $lines[] = new JournalLineData(account_id: $acc[$key], credit: $amount, memo: $memo);
            }
        }

        return $lines;
    }

    /**
     * The disbursement: net pay payable cleared against the bank account.
     *
     * @return list<JournalLineData>
     */
    public function paymentLines(HrmsPayrollRun $run, int $bankAccountId): array
    {
        $acc = $this->accounts->hrms($run->company_id);
        $amount = (int) ($run->payment['amount'] ?? 0);

        return [
            new JournalLineData(account_id: $acc['net_pay_payable'], debit: $amount, memo: 'Net pay released'),
            new JournalLineData(account_id: $bankAccountId, credit: $amount, memo: (string) ($run->payment['bank_reference'] ?? 'Payroll disbursement')),
        ];
    }
}
