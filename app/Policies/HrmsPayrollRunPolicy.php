<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\HrmsPayrollRun;
use App\Models\User;
use App\Support\Rbac\RbacRegistry;

/**
 * The payroll staging inbox. Runs arrive from Charlie HRMS; importing one
 * only creates a draft entry, so journal.create is enough to work the inbox.
 */
final class HrmsPayrollRunPolicy extends PermissionPolicy
{
    protected array $viewPermissions = [RbacRegistry::JOURNAL_CREATE];

    protected array $managePermissions = [RbacRegistry::JOURNAL_CREATE];

    /** Import, dismiss or restore runs and their payments. */
    public function import(User $user, ?HrmsPayrollRun $run = null): bool
    {
        return $this->allowsAll($user, [RbacRegistry::JOURNAL_CREATE], $run);
    }
}
