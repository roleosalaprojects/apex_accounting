<?php

declare(strict_types=1);

namespace App\Filament\Pages\Reports;

use App\Actions\Ledger\PostFxRevaluation;
use App\Models\User;
use App\Services\Fx\FxRevaluationReport;
use App\Support\Rbac\RbacRegistry;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Auth;
use Throwable;

class FxRevaluation extends ReportPage
{
    protected static ?string $navigationLabel = 'FX Revaluation';

    protected static ?int $navigationSort = 18;

    public function getTitle(): string
    {
        return 'Unrealized FX Revaluation';
    }

    protected function usesRange(): bool
    {
        return false;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('post')->label('Post revaluation')->icon('heroicon-o-check-circle')->color('success')
                ->visible(function (): bool {
                    /** @var User|null $user */
                    $user = Auth::user();

                    return $user?->hasCompanyPermission($this->company()->id, RbacRegistry::JOURNAL_POST) === true;
                })
                ->disabled(fn (): bool => PostFxRevaluation::existing($this->company()->id, (string) $this->asOf) !== null)
                ->requiresConfirmation()
                ->modalHeading(fn (): string => "Post the revaluation as of {$this->asOf}?")
                ->modalDescription(fn (): string => 'Restates open foreign receivables and payables to the closing rate against Foreign Exchange Gain (Loss) — '
                    .$this->peso(app(FxRevaluationReport::class)->build($this->company()->id, (string) $this->asOf)['total_unrealized'])
                    .' unrealized — and reverses the whole entry the next day, so the sub-ledgers stay at booked rates.')
                ->action(function (): void {
                    /** @var User $user */
                    $user = Auth::user();
                    try {
                        $result = app(PostFxRevaluation::class)->handle($this->company(), (string) $this->asOf, $user);
                        Notification::make()->success()
                            ->title("Posted {$result['entry']->number}, reversed by {$result['reversal']->number}")
                            ->body('Unrealized '.($result['total_unrealized'] >= 0 ? 'gain' : 'loss').' of '.$this->peso(abs($result['total_unrealized'])).' as of '.$this->asOf.'.')
                            ->send();
                    } catch (Throwable $e) {
                        Notification::make()->danger()->title('Could not post the revaluation')->body($e->getMessage())->send();
                    }
                }),
            ...parent::getHeaderActions(),
        ];
    }

    protected function payload(): array
    {
        $r = app(FxRevaluationReport::class)->build($this->company()->id, (string) $this->asOf);

        $rows = [];
        foreach ($r['rows'] as $x) {
            $rows[] = [
                (string) $x['type'],
                (string) $x['number'],
                $x['party'] !== null ? (string) $x['party'] : '—',
                (string) $x['currency'],
                number_format((int) $x['foreign_outstanding'] / 100, 2),
                $this->peso((int) $x['booked']),
                $this->peso((int) $x['revalued']),
                $this->peso((int) $x['unrealized']),
            ];
        }

        return [
            'columns' => ['Type', 'Document', 'Party', 'Ccy', 'Foreign o/s', 'Booked ₱', 'Revalued ₱', 'Unrealized gain/(loss)'],
            'rows' => $rows,
            'totals' => ['', '', '', '', '', '', 'TOTAL', $this->peso($r['total_unrealized'])],
        ];
    }
}
