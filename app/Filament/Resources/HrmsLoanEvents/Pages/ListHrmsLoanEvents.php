<?php

declare(strict_types=1);

namespace App\Filament\Resources\HrmsLoanEvents\Pages;

use App\Filament\Resources\HrmsLoanEvents\HrmsLoanEventResource;
use Filament\Resources\Pages\ListRecords;

class ListHrmsLoanEvents extends ListRecords
{
    protected static string $resource = HrmsLoanEventResource::class;
}
