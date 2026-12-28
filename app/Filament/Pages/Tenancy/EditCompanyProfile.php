<?php

declare(strict_types=1);

namespace App\Filament\Pages\Tenancy;

use App\Actions\Admin\ExportCompanyData;
use App\Enums\CompanyRole;
use App\Enums\TaxpayerType;
use App\Filament\Support\PesoInput;
use App\Models\Company;
use App\Models\User;
use App\Support\Rbac\RbacRegistry;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Tenancy\EditTenantProfile;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Auth;
use Throwable;

/**
 * Company settings (§3): registration details, posting controls, and the
 * owner-gated full data export (ExportCompanyData).
 */
class EditCompanyProfile extends EditTenantProfile
{
    public static function getLabel(): string
    {
        return 'Company settings';
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')->required()->maxLength(160),
                TextInput::make('tin')->label('TIN')->maxLength(20),
                TextInput::make('branch_code')->maxLength(5),
                TextInput::make('email')->email()->maxLength(160)
                    ->helperText('Invoices, statements and orders are emailed from this address; replies come back to it.'),
                Textarea::make('address')->rows(2)->columnSpanFull(),
                Select::make('taxpayer_type')->options(TaxpayerType::class)->required(),
                TextInput::make('fiscal_year_start_month')
                    ->label('Fiscal year starts in month')
                    ->numeric()->integer()->minValue(1)->maxValue(12)->required(),
                Toggle::make('require_approval')
                    ->label('Require approval before posting')
                    ->helperText('Drafts must be approved by an Owner or Accountant before they post.'),
                Toggle::make('block_negative_inventory')
                    ->label('Block negative inventory'),
                PesoInput::make('pos_variance_limit')
                    ->label('Largest unexplained difference on a POS day')
                    ->required()->minValue(0)
                    ->helperText('A Z-reading from Apex POS whose rounding and other unexplained differences come to more than this is refused.'),
                CheckboxList::make('mfa_required_roles')
                    ->label('Roles that must sign in with an authenticator app')
                    ->options(collect(CompanyRole::cases())->mapWithKeys(fn (CompanyRole $r): array => [$r->value => ucfirst($r->value)])->all())
                    ->columns(5)
                    ->helperText('Members with these roles are taken to the 2FA set-up page until they have an app enrolled.')
                    ->columnSpanFull(),
            ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('exportData')
                ->label('Export All Data')
                ->icon('heroicon-o-archive-box-arrow-down')
                ->visible(function (): bool {
                    /** @var Company|null $company */
                    $company = Filament::getTenant();
                    /** @var User|null $user */
                    $user = Auth::user();

                    return $company !== null && $user?->hasCompanyPermission($company->id, RbacRegistry::COMPANY_MANAGE) === true;
                })
                ->requiresConfirmation()
                ->modalDescription('Downloads a ZIP of every table for this company as CSV, plus a manifest. The export is recorded in the audit log.')
                ->action(function () {
                    /** @var Company $company */
                    $company = Filament::getTenant();
                    /** @var User $user */
                    $user = Auth::user();

                    try {
                        $path = app(ExportCompanyData::class)->handle($company, $user);

                        return response()
                            ->download($path, str($company->name)->slug().'-export-'.now()->toDateString().'.zip')
                            ->deleteFileAfterSend();
                    } catch (Throwable $e) {
                        Notification::make()->danger()->title('Export failed')->body($e->getMessage())->send();

                        return null;
                    }
                }),
        ];
    }
}
