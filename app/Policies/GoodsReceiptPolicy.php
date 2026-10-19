<?php

declare(strict_types=1);

namespace App\Policies;

use App\Support\Rbac\RbacRegistry;

/** Receiving reports are filed from the purchase order and never edited by hand. */
final class GoodsReceiptPolicy extends PermissionPolicy
{
    protected array $viewPermissions = [RbacRegistry::BILL_MANAGE];

    protected array $createPermissions = [];

    protected array $managePermissions = [];
}
