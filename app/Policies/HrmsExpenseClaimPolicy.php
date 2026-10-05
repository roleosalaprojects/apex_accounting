<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\HrmsExpenseClaim;
use App\Models\User;
use App\Support\Rbac\RbacRegistry;

/**
 * The expense-claim staging inbox. Claims arrive from Charlie HRMS; importing one
 * only creates a draft entry, so journal.create is enough to work the inbox.
 */
final class HrmsExpenseClaimPolicy extends PermissionPolicy
{
    protected array $viewPermissions = [RbacRegistry::JOURNAL_CREATE];

    protected array $managePermissions = [RbacRegistry::JOURNAL_CREATE];

    /** Import, dismiss or restore claims and their reimbursements. */
    public function import(User $user, ?HrmsExpenseClaim $claim = null): bool
    {
        return $this->allowsAll($user, [RbacRegistry::JOURNAL_CREATE], $claim);
    }
}
