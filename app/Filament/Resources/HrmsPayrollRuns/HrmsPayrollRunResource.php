<?php

declare(strict_types=1);

namespace App\Filament\Resources\HrmsPayrollRuns;

use App\Enums\HrmsInboxStatus;
use App\Filament\Resources\HrmsPayrollRuns\Pages\ListHrmsPayrollRuns;
use App\Filament\Resources\HrmsPayrollRuns\Tables\HrmsPayrollRunsTable;
use App\Models\HrmsPayrollRun;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use UnitEnum;

/**
 * Integration inbox (§14): payroll runs pushed by Charlie HRMS wait here
 * until an accountant imports them as draft journal entries.
 */
class HrmsPayrollRunResource extends Resource
{
    protected static ?string $model = HrmsPayrollRun::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBanknotes;

    protected static string|UnitEnum|null $navigationGroup = 'Integrations';

    protected static ?string $navigationLabel = 'Payroll Runs';

    protected static ?string $modelLabel = 'payroll run';

    public static function table(Table $table): Table
    {
        return HrmsPayrollRunsTable::configure($table);
    }

    public static function getNavigationBadge(): ?string
    {
        $pending = HrmsPayrollRun::query()
            ->where(fn ($query) => $query->where('status', HrmsInboxStatus::Pending->value)
                ->orWhere(fn ($query) => $query->where('status', HrmsInboxStatus::Imported->value)->where('payment_status', 'pending')))
            ->count();

        return $pending > 0 ? (string) $pending : null;
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'Payroll runs or payments awaiting import';
    }

    public static function getPages(): array
    {
        return [
            'index' => ListHrmsPayrollRuns::route('/'),
        ];
    }
}
