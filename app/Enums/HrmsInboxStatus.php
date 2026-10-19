<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Lifecycle of anything Charlie HRMS pushes into an integration inbox (§14)
 * — payroll runs, expense claims, loan events: it arrives Pending; an
 * accountant imports it (a draft journal entry) or dismisses it. Only
 * payroll runs are ever Superseded (by a newer version of the same run).
 */
enum HrmsInboxStatus: string
{
    case Pending = 'pending';
    case Imported = 'imported';
    case Dismissed = 'dismissed';
    case Superseded = 'superseded';
}
