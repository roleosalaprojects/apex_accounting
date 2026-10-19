<?php

declare(strict_types=1);

namespace App\Filament\Resources\HrmsExpenseClaims;

use App\Enums\HrmsInboxStatus;
use App\Filament\Resources\HrmsExpenseClaims\Pages\ListHrmsExpenseClaims;
use App\Filament\Resources\HrmsExpenseClaims\Tables\HrmsExpenseClaimsTable;
use App\Models\HrmsExpenseClaim;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use UnitEnum;

/**
 * Integration inbox (§14): expense claims approved in Charlie HRMS wait here
 * until an accountant imports them as draft journal entries.
 */
class HrmsExpenseClaimResource extends Resource
{
    protected static ?string $model = HrmsExpenseClaim::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedReceiptRefund;

    protected static string|UnitEnum|null $navigationGroup = 'Integrations';

    protected static ?string $navigationLabel = 'Expense Claims';

    protected static ?string $modelLabel = 'expense claim';

    public static function table(Table $table): Table
    {
        return HrmsExpenseClaimsTable::configure($table);
    }

    public static function getNavigationBadge(): ?string
    {
        $pending = HrmsExpenseClaim::query()
            ->where(fn ($query) => $query->where('status', HrmsInboxStatus::Pending->value)
                ->orWhere(fn ($query) => $query->where('status', HrmsInboxStatus::Imported->value)->where('payment_status', 'pending')))
            ->count();

        return $pending > 0 ? (string) $pending : null;
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'Expense claims or reimbursements awaiting import';
    }

    public static function getPages(): array
    {
        return [
            'index' => ListHrmsExpenseClaims::route('/'),
        ];
    }
}
