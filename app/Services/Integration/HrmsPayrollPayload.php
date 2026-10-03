<?php

declare(strict_types=1);

namespace App\Services\Integration;

/**
 * Checks a Charlie HRMS payroll run against the agreed contract's invariants
 * before it is allowed into the inbox: the deductions take gross to net, the
 * breakdown adds up to the amounts (a deduction too large for a payslip is
 * deferred and collected from a later one as arrears, or waived by the
 * company), the departments add up to the run, and
 * nobody is paid a negative amount.
 */
final class HrmsPayrollPayload
{
    private const AMOUNTS = ['gross_pay', 'employer_contributions', 'withholding_tax', 'statutory_employee', 'loan_repayments', 'attendance_deductions', 'other_deductions', 'arrears_collected', 'deferred_deductions', 'waived_deductions', 'net_pay'];

    /**
     * @param  array<string, mixed>  $payload
     */
    public function problem(array $payload): ?string
    {
        $problem = $this->check('The run', (array) ($payload['amounts'] ?? []), (array) ($payload['breakdown'] ?? []));
        if ($problem !== null) {
            return $problem;
        }

        $departments = (array) ($payload['by_department'] ?? []);
        if ($departments === []) {
            return null;
        }
        $sums = array_fill_keys(self::AMOUNTS, 0);
        foreach ($departments as $row) {
            $label = (string) ($row['code'] ?? '?');
            $problem = $this->check($label, (array) ($row['amounts'] ?? []), (array) ($row['breakdown'] ?? []));
            if ($problem !== null) {
                return $problem;
            }
            foreach (self::AMOUNTS as $key) {
                $sums[$key] += (int) ($row['amounts'][$key] ?? 0);
            }
        }
        foreach (self::AMOUNTS as $key) {
            if ($sums[$key] !== (int) ($payload['amounts'][$key] ?? 0)) {
                return "The departments' {$key} ({$sums[$key]}) does not add up to the run's (".(int) ($payload['amounts'][$key] ?? 0).').';
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $amounts
     * @param  array<string, mixed>  $breakdown
     */
    private function check(string $label, array $amounts, array $breakdown): ?string
    {
        $a = fn (string $key): int => (int) ($amounts[$key] ?? 0);
        foreach (self::AMOUNTS as $key) {
            if ($a($key) < 0) {
                return "{$label}: {$key} is negative.";
            }
        }
        $net = $a('gross_pay') - $a('statutory_employee') - $a('withholding_tax') - $a('loan_repayments') - $a('attendance_deductions') - $a('other_deductions')
            - $a('arrears_collected') + $a('deferred_deductions') + $a('waived_deductions');
        if ($net !== $a('net_pay')) {
            return "{$label}: gross less deductions is {$net}, but net pay says {$a('net_pay')}.";
        }

        $earnings = (array) ($breakdown['earnings'] ?? []);
        $deductions = (array) ($breakdown['employee_deductions'] ?? []);
        $employer = (array) ($breakdown['employer_contributions'] ?? []);
        $loans = (array) ($deductions['loan_repayments'] ?? []);
        $d = fn (string $key): int => (int) ($deductions[$key] ?? 0);

        $checks = [
            'gross_pay' => (int) array_sum(array_map('intval', $earnings)),
            'statutory_employee' => $d('sss') + $d('philhealth') + $d('pagibig'),
            'withholding_tax' => $d('withholding_tax'),
            'loan_repayments' => (int) array_sum(array_map('intval', $loans)),
            'attendance_deductions' => $d('attendance_deductions'),
            'other_deductions' => $d('other'),
            'arrears_collected' => $d('arrears_collected'),
            'deferred_deductions' => $d('deferred_deductions'),
            'waived_deductions' => $d('waived_deductions'),
            'employer_contributions' => (int) array_sum(array_map('intval', $employer)),
        ];
        foreach ($checks as $key => $sum) {
            if ($sum !== $a($key)) {
                return "{$label}: the breakdown's {$key} ({$sum}) does not match the amount ({$a($key)}).";
            }
        }

        return null;
    }
}
