<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Lifecycle of a Charlie HRMS payroll run in the integration inbox (§14):
 * it arrives Pending; an accountant imports it (a draft journal entry) or
 * dismisses it; a newer version of the same run supersedes it.
 */
enum HrmsPayrollRunStatus: string
{
    case Pending = 'pending';
    case Imported = 'imported';
    case Dismissed = 'dismissed';
    case Superseded = 'superseded';
}
