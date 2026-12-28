<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Enums\AccountSubtype;
use App\Models\Account;
use App\Models\Company;
use App\Models\PosAccountMap;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Integration\IntegrationAccountMap;
use App\Support\Rbac\RbacRegistry;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use UnitEnum;

/**
 * Settings → POS Accounts (§14): which account each figure of an Apex POS
 * Z-reading posts to when the accountant imports it. Blank = the default
 * code in IntegrationAccountMap::POS. Control accounts (receivables,
 * payables) are not offered: a POS line has no customer or vendor.
 */
class PosAccounts extends Page
{
    protected string $view = 'filament.pages.pos-accounts';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingStorefront;

    protected static string|UnitEnum|null $navigationGroup = 'Settings';

    protected static ?string $navigationLabel = 'POS Accounts';

    protected static ?string $title = 'POS Accounts';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    /** @var array<string, list<string>> */
    private const SECTIONS = [
        'How the day was paid' => ['cash', 'card', 'ewallet', 'cheque', 'bank_transfer', 'gift_cert', 'credit', 'employee_advance', 'withholding_tax'],
        'What was sold' => ['sales_vatable', 'sales_exempt', 'sales_zero_rated', 'output_vat', 'discount'],
        'Differences' => ['adjustment', 'cash_short_over'],
    ];

    public static function canAccess(): bool
    {
        /** @var Company|null $company */
        $company = Filament::getTenant();
        /** @var User|null $user */
        $user = Auth::user();

        return $company !== null && $user?->hasCompanyPermission($company->id, RbacRegistry::ACCOUNT_MANAGE) === true;
    }

    public function mount(): void
    {
        $this->form->fill(PosAccountMap::query()->pluck('account_id', 'key')->all());
    }

    public function form(Schema $schema): Schema
    {
        $options = $this->accountOptions();
        $byCode = Account::query()->pluck('name', 'code');

        $sections = [];
        foreach (self::SECTIONS as $heading => $keys) {
            $sections[] = Section::make($heading)->columns(2)->schema(array_map(
                function (string $key) use ($options, $byCode): Select {
                    $code = IntegrationAccountMap::POS[$key];
                    $default = isset($byCode[$code]) ? "{$code} — {$byCode[$code]}" : "{$code} (not in this chart)";

                    return Select::make($key)
                        ->label(IntegrationAccountMap::POS_LABELS[$key])
                        ->options($options)
                        ->in(array_keys($options))
                        ->searchable()
                        ->placeholder('Use the default')
                        ->helperText("Default: {$default}");
                },
                $keys,
            ));
        }

        return $schema->statePath('data')->components($sections);
    }

    public function save(): void
    {
        abort_unless(static::canAccess(), 403);

        /** @var Company $company */
        $company = Filament::getTenant();
        /** @var array<string, int|string|null> $state */
        $state = $this->form->getState();

        $chosen = [];
        foreach (array_keys(IntegrationAccountMap::POS) as $key) {
            $accountId = $state[$key] ?? null;
            if (blank($accountId)) {
                PosAccountMap::query()->where('key', $key)->delete();

                continue;
            }
            PosAccountMap::query()->updateOrCreate(
                ['company_id' => $company->id, 'key' => $key],
                ['account_id' => (int) $accountId],
            );
            $chosen[$key] = (int) $accountId;
        }

        app(AuditLogger::class)->record($company->id, 'pos_accounts.updated', after: $chosen);

        Notification::make()->success()->title('POS accounts saved')->send();
    }

    /**
     * Active accounts a POS line may post to, as "code — name".
     *
     * @return array<int, string>
     */
    private function accountOptions(): array
    {
        return Account::query()
            ->where('is_active', true)
            ->whereNotIn('subtype', [AccountSubtype::AccountsReceivable->value, AccountSubtype::AccountsPayable->value])
            ->orderBy('code')->get()
            ->mapWithKeys(fn (Account $a): array => [$a->id => "{$a->code} — {$a->name}"])
            ->all();
    }
}
