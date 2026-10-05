<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Actions\Admin\CreateApiToken;
use App\Models\Company;
use App\Models\User;
use App\Services\AuditLogger;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;
use Laravel\Passport\Passport;
use Laravel\Passport\Token;
use UnitEnum;

/**
 * Settings → API Tokens (§14): the owner connects another app (Apex POS,
 * Charlie HRMS) by creating a token limited to what that app may do. The
 * token is shown once; it can be revoked here at any time.
 */
class ApiTokens extends Page
{
    protected string $view = 'filament.pages.api-tokens';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedKey;

    protected static string|UnitEnum|null $navigationGroup = 'Settings';

    protected static ?string $navigationLabel = 'API Tokens';

    protected static ?string $title = 'API Tokens';

    /** The token just created, shown once. */
    public ?string $newToken = null;

    public static function canAccess(): bool
    {
        return Team::userCanManageTeam();
    }

    /**
     * Every token that can reach this company, newest first.
     *
     * @return Collection<int, Token>
     */
    public function tokens(): Collection
    {
        /** @var Company $company */
        $company = Filament::getTenant();

        return Token::query()
            ->whereIn('user_id', $company->users()->pluck('users.id'))
            ->orderByDesc('created_at')
            ->get();
    }

    public function revoke(string $tokenId): void
    {
        abort_unless(static::canAccess(), 403);

        $token = $this->tokens()->firstWhere('id', $tokenId);
        if ($token === null || $token->revoked) {
            return;
        }
        $token->revoke();

        /** @var Company $company */
        $company = Filament::getTenant();
        app(AuditLogger::class)->record($company->id, 'api_token.revoked', after: ['name' => $token->name, 'token' => substr($token->id, 0, 8)]);

        $this->newToken = null;
        Notification::make()->success()->title('Token revoked')->body("{$token->name} can no longer reach this company.")->send();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('create')->label('New token')->icon('heroicon-o-plus')
                ->modalDescription('The token is shown once, right after you create it. Paste it into the other app\'s integration settings.')
                ->schema([
                    TextInput::make('name')->label('Connected app')->placeholder('Charlie HRMS')->required()->maxLength(100),
                    CheckboxList::make('scopes')->label('What it may do')
                        ->options(Passport::scopes()->pluck('description', 'id')->all())
                        ->required(),
                    Select::make('years')->label('Valid for')
                        ->options([1 => '1 year', 2 => '2 years', 5 => '5 years'])->default(1)->required()->selectablePlaceholder(false),
                ])
                ->action(function (array $data): void {
                    /** @var Company $company */
                    $company = Filament::getTenant();

                    $this->newToken = app(CreateApiToken::class)->handle($company, $data['name'], (array) $data['scopes'], (int) $data['years']);
                    Notification::make()->success()->title('Token created')->body('Copy it now — it will not be shown again.')->send();
                }),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        return [
            'tokens' => $tokens = $this->tokens(),
            'accounts' => User::query()->whereIn('id', $tokens->pluck('user_id'))->get()->keyBy('id'),
            'scopeLabels' => Passport::scopes()->pluck('description', 'id')->all(),
        ];
    }
}
