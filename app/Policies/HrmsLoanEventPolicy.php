<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\HrmsLoanEvent;
use App\Models\User;
use App\Support\Rbac\RbacRegistry;

/**
 * The loans staging inbox. Loan events arrive from Charlie HRMS; importing one
 * only creates a draft entry, so journal.create is enough to work the inbox.
 */
final class HrmsLoanEventPolicy extends PermissionPolicy
{
    protected array $viewPermissions = [RbacRegistry::JOURNAL_CREATE];

    protected array $managePermissions = [RbacRegistry::JOURNAL_CREATE];

    /** Import, dismiss or restore loan events. */
    public function import(User $user, ?HrmsLoanEvent $event = null): bool
    {
        return $this->allowsAll($user, [RbacRegistry::JOURNAL_CREATE], $event);
    }
}
