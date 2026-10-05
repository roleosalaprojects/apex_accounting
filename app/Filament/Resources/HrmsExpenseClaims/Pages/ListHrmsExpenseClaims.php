<?php

declare(strict_types=1);

namespace App\Filament\Resources\HrmsExpenseClaims\Pages;

use App\Filament\Resources\HrmsExpenseClaims\HrmsExpenseClaimResource;
use Filament\Resources\Pages\ListRecords;

class ListHrmsExpenseClaims extends ListRecords
{
    protected static string $resource = HrmsExpenseClaimResource::class;
}
