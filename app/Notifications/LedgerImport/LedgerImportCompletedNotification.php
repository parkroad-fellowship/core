<?php

namespace App\Notifications\LedgerImport;

use App\Enums\PRFNotificationType;
use App\Enums\PRFProcessingStatus;
use App\Filament\Pages\ImportWorkbook;
use App\Filament\Resources\LedgerEntries\LedgerEntryResource;
use App\Models\LedgerImport;
use App\Notifications\BaseNotification;
use Filament\Actions\Action;
use Filament\Notifications\Notification as PanelNotification;
use Illuminate\Notifications\Messages\MailMessage;

class LedgerImportCompletedNotification extends BaseNotification
{
    public function __construct(
        public LedgerImport $ledgerImport,
    ) {}

    public function toMail(object $notifiable): MailMessage
    {
        $import = $this->ledgerImport;
        $summary = $import->summary ?? [];
        $mail = new MailMessage()->subject("Workbook import {$import->status->getLabel()}: {$import->original_name}");

        if ($import->status === PRFProcessingStatus::COMPLETED) {
            $posted = $summary['posted'] ?? 0;
            $skipped = $summary['skipped'] ?? 0;
            $unmapped = $summary['unmapped'] ?? 0;
            $paired = $summary['transfers_paired'] ?? 0;
            $replaced = $summary['replaced'] ?? 0;
            $unaccounted = count($summary['unaccounted'] ?? []);
            $voided = $summary['voided'] ?? 0;

            $markedPaid = $summary['marked_paid'] ?? [];

            if ($markedPaid !== []) {
                $mail->line(
                    'Requisitions marked as paid before the cashbook: '
                    . count($markedPaid)
                    . ' ('
                    . implode(', ', $markedPaid)
                    . ').',
                );
            }

            foreach ($summary['opening_notes'] ?? [] as $note) {
                $mail->line($note);
            }

            $mail
                ->line(
                    "Your {$import->year} workbook import finished: {$posted} lines posted, {$skipped} skipped as duplicates, {$unmapped} left unmapped.",
                )
                ->line("Corrected rows that replaced earlier lines: {$replaced}.")
                ->line("Earlier lines no row accounts for: {$unaccounted}, of which {$voided} were voided.")
                ->line("Transfers paired: {$paired}. Unpaired transfers were booked as single transfer lines.")
                ->line('Open Treasurer → Cashbook to review the imported lines.');
        } else {
            $mail
                ->line("Your {$import->year} workbook import failed.")
                ->line($import->error ?? 'No further details recorded.')
                ->line('Please try uploading the workbook again, or ask for help.');
        }

        return $mail;
    }

    public function type(): PRFNotificationType
    {
        return PRFNotificationType::LEDGER_IMPORT_COMPLETED;
    }

    public function title(object $notifiable): string
    {
        return "Workbook import {$this->ledgerImport->status->getLabel()}: {$this->ledgerImport->original_name}";
    }

    public function body(object $notifiable): string
    {
        $import = $this->ledgerImport;

        if ($import->status !== PRFProcessingStatus::COMPLETED) {
            return $import->error ?? 'No further details recorded.';
        }

        $summary = $import->summary ?? [];
        $count = fn(string $key): int => is_numeric($summary[$key] ?? null) ? (int) $summary[$key] : 0;

        $text = sprintf(
            '%d lines posted, %d skipped as duplicates, %d left unmapped, %d requisitions marked as paid before the cashbook.',
            $count('posted'),
            $count('skipped'),
            $count('unmapped'),
            count($summary['marked_paid'] ?? []),
        );

        return implode(' ', [$text, ...($summary['opening_notes'] ?? [])]);
    }

    /**
     * @return array{kind: string, ulids: array<string, string>}
     */
    public function target(): array
    {
        return ['kind' => 'ledger_import', 'ulids' => ['ledger_import' => $this->ledgerImport->ulid]];
    }

    /**
     * The keys Filament's notification bell reads, on top of the app's own.
     *
     * @return array<string, mixed>
     */
    public function toDatabase(object $notifiable): array
    {
        $completed = $this->ledgerImport->status === PRFProcessingStatus::COMPLETED;

        $panel = PanelNotification::make()
            ->status($completed ? 'success' : 'danger')
            ->title($this->title($notifiable))
            ->body($this->body($notifiable))
            ->actions([
                Action::make('open')
                    ->label($completed ? 'Open the cashbook' : 'Try again')
                    ->button()
                    ->url(
                        $completed
                            ? LedgerEntryResource::getUrl('index', isAbsolute: false, panel: 'admin')
                            : ImportWorkbook::getUrl(isAbsolute: false, panel: 'admin'),
                    )
                    ->markAsRead(),
            ])
            ->getDatabaseMessage();

        return [...$this->toArray($notifiable), ...$panel];
    }
}
