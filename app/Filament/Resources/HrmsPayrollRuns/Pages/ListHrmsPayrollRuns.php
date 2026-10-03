<?php

declare(strict_types=1);

namespace App\Filament\Resources\HrmsPayrollRuns\Pages;

use App\Filament\Resources\HrmsPayrollRuns\HrmsPayrollRunResource;
use Filament\Resources\Pages\ListRecords;

class ListHrmsPayrollRuns extends ListRecords
{
    protected static string $resource = HrmsPayrollRunResource::class;
}
