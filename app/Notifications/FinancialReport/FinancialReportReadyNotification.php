<?php

namespace App\Notifications\FinancialReport;

use App\Enums\PRFNotificationType;
use App\Filament\Resources\FinancialReports\FinancialReportResource;
use App\Models\FinancialReport;
use App\Models\User;
use App\Notifications\BaseNotification;
use Filament\Actions\Action;
use Filament\Notifications\Notification as PanelNotification;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

/**
 * Panel users get it in the notification bell with a download button, so the report is reachable
 * even where mail isn't configured; everyone also gets it by email.
 */
class FinancialReportReadyNotification extends BaseNotification
{
    /**
     * @param  bool  $emailOnly  "Email to me" in the panel: the person is already looking at the report.
     */
    public function __construct(
        public FinancialReport $report,
        public bool $emailOnly = false,
        public ?string $narrative = null,
    ) {}

    public function toMail(object $notifiable): MailMessage
    {
        $report = $this->report;

        $mail = new MailMessage()
            ->subject("{$report->type->getLabel()} is ready")
            ->line("Your {$report->type->getLabel()} ({$this->period()}) is attached.");

        if ($this->narrative !== null) {
            $mail->line(new HtmlString(Str::markdown($this->narrative, [
                'html_input' => 'strip',
                'allow_unsafe_links' => false,
            ])));
        }

        return $mail->line('You can also download it any time from Treasurer → Financial Reports.')->attachData(
            (string) FinancialReport::disk()->get((string) $report->file_path),
            $report->downloadName(),
            [
                'mime' => $report->type->mimeType(),
            ],
        );
    }

    private function period(): string
    {
        return "{$this->report->period_start->format('j M Y')} to {$this->report->period_end->format('j M Y')}";
    }

    public function type(): PRFNotificationType
    {
        return PRFNotificationType::FINANCIAL_REPORT_READY;
    }

    public function title(object $notifiable): string
    {
        return "{$this->report->type->getLabel()} is ready";
    }

    public function body(object $notifiable): string
    {
        return $this->period();
    }

    /**
     * @return array{kind: string, ulids: array<string, string>}
     */
    public function target(): array
    {
        return ['kind' => 'financial_report', 'ulids' => ['financial_report' => $this->report->ulid]];
    }

    /**
     * "Email to me" is a resend to someone already looking at the report, so nothing is stored.
     *
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        if ($this->emailOnly) {
            return ['mail'];
        }

        return $notifiable instanceof AnonymousNotifiable ? ['mail'] : ['database', 'mail'];
    }

    /**
     * Panel users also get the keys Filament's notification bell reads.
     *
     * @return array<string, mixed>
     */
    public function toDatabase(object $notifiable): array
    {
        if (!$notifiable instanceof User) {
            return $this->toArray($notifiable);
        }

        $panel = PanelNotification::make()
            ->success()
            ->icon('heroicon-o-document-arrow-down')
            ->title($this->title($notifiable))
            ->body($this->body($notifiable))
            ->actions([
                Action::make('download')
                    ->label('Download')
                    ->button()
                    ->url(route('filament.admin.finance.reports.download', ['ulid' => $this->report->ulid], false))
                    ->markAsRead(),
                Action::make('open_reports')
                    ->label('All reports')
                    ->link()
                    ->url(FinancialReportResource::getUrl('index', isAbsolute: false, panel: 'admin')),
            ])
            ->getDatabaseMessage();

        return [...$this->toArray($notifiable), ...$panel];
    }
}
