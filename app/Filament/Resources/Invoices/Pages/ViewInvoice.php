<?php

declare(strict_types=1);

namespace App\Filament\Resources\Invoices\Pages;

use App\Actions\Receivables\PostDraftInvoice;
use App\Actions\Receivables\RejectDraftInvoice;
use App\Actions\Receivables\VoidInvoice;
use App\Enums\InvoiceStatus;
use App\Filament\Resources\Invoices\InvoiceResource;
use App\Filament\Support\ApprovalActions;
use App\Filament\Support\AttachFilesAction;
use App\Filament\Support\EmailAction;
use App\Filament\Support\LoadsRecordRelations;
use App\Mail\InvoiceMail;
use App\Models\Invoice;
use App\Models\SentEmail;
use App\Models\User;
use App\Services\Mail\DocumentMailer;
use App\Services\Printing\PrintInvoice;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class ViewInvoice extends ViewRecord
{
    use LoadsRecordRelations;

    protected static string $resource = InvoiceResource::class;

    protected function recordRelations(): array
    {
        return ['customer', 'lines.taxCode', 'lines.department', 'lines.project', 'lines.fund', 'lines.branch', 'attachments.uploader', 'department', 'project', 'fund', 'branch'];
    }

    protected function getHeaderActions(): array
    {
        return [
            EditAction::make()->label('Change draft')->icon('heroicon-o-pencil-square')
                ->visible(fn (): bool => $this->record->status === InvoiceStatus::Draft),
            ApprovalActions::post('invoice', fn (Invoice $draft, User $user): Invoice => app(PostDraftInvoice::class)->handle($draft, $user)),
            ApprovalActions::reject('invoice', fn (Invoice $draft, string $reason, User $user) => app(RejectDraftInvoice::class)->handle($draft, $reason, $user), InvoiceResource::getUrl('index')),
            EmailAction::make('email', 'Email',
                fn (Invoice $invoice): array => [
                    'to' => array_filter([$invoice->customer->email]),
                    'subject' => InvoiceMail::defaultSubject($invoice),
                    'message' => InvoiceMail::defaultMessage($invoice),
                ],
                fn (Invoice $invoice, array $data, User $user): SentEmail => app(DocumentMailer::class)->invoice($invoice, $data['to'], $data['message'], $user),
            )->visible(fn (): bool => in_array($this->record->status, [InvoiceStatus::Posted, InvoiceStatus::PartiallyPaid, InvoiceStatus::Paid], true)),
            AttachFilesAction::make(),
            Action::make('pdf')->label('Download PDF')->icon('heroicon-o-document-arrow-down')
                ->visible(fn (): bool => $this->record->status !== InvoiceStatus::Draft)
                ->action(function (): StreamedResponse {
                    /** @var Invoice $invoice */
                    $invoice = $this->record;

                    return response()->streamDownload(
                        function () use ($invoice): void {
                            echo app(PrintInvoice::class)->render($invoice);
                        },
                        ($invoice->number ?? 'invoice').'.pdf',
                    );
                }),
            Action::make('void')->label('Void')->icon('heroicon-o-no-symbol')->color('danger')
                ->authorize('void')
                ->visible(fn (): bool => in_array($this->record->status, [InvoiceStatus::Posted, InvoiceStatus::PartiallyPaid], true))
                ->requiresConfirmation()
                ->schema([Textarea::make('reason')->required()->minLength(5)])
                ->action(function (array $data): void {
                    /** @var Invoice $invoice */
                    $invoice = $this->record;
                    /** @var User $user */
                    $user = Auth::user();

                    try {
                        app(VoidInvoice::class)->handle($invoice, $data['reason'], $user);
                        Notification::make()->success()->title('Invoice voided')->send();
                    } catch (Throwable $e) {
                        Notification::make()->danger()->title('Could not void')->body($e->getMessage())->send();
                    }
                }),
        ];
    }
}
