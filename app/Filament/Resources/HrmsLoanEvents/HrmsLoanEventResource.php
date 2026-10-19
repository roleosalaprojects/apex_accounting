<?php

declare(strict_types=1);

namespace App\Filament\Resources\HrmsLoanEvents;

use App\Enums\HrmsInboxStatus;
use App\Filament\Resources\HrmsLoanEvents\Pages\ListHrmsLoanEvents;
use App\Filament\Resources\HrmsLoanEvents\Tables\HrmsLoanEventsTable;
use App\Models\HrmsLoanEvent;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use UnitEnum;

/**
 * Integration inbox (§14): company loans released in Charlie HRMS, and
 * repayments recorded there outside payroll, wait here until an accountant
 * imports them as draft journal entries.
 */
class HrmsLoanEventResource extends Resource
{
    protected static ?string $model = HrmsLoanEvent::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedHandRaised;

    protected static string|UnitEnum|null $navigationGroup = 'Integrations';

    protected static ?string $navigationLabel = 'Employee Loans';

    protected static ?string $modelLabel = 'loan event';

    protected static ?string $pluralModelLabel = 'employee loans';

    protected static ?string $slug = 'hrms-loans';

    public static function table(Table $table): Table
    {
        return HrmsLoanEventsTable::configure($table);
    }

    public static function getNavigationBadge(): ?string
    {
        $pending = HrmsLoanEvent::query()->where('status', HrmsInboxStatus::Pending->value)->count();

        return $pending > 0 ? (string) $pending : null;
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'Loan releases or repayments awaiting import';
    }

    public static function getPages(): array
    {
        return [
            'index' => ListHrmsLoanEvents::route('/'),
        ];
    }
}
