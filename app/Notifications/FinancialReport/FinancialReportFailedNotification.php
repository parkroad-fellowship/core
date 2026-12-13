<?php

namespace App\Notifications\FinancialReport;

use App\Enums\PRFNotificationType;
use App\Filament\Resources\FinancialReports\FinancialReportResource;
use App\Models\FinancialReport;
use App\Models\User;
use App\Notifications\BaseNotification;
use Filament\Actions\Action;
use Filament\Notifications\Notification as PanelNotification;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * Tells whoever asked for a report that it will not arrive. The reason stays on the report and in
 * the logs.
 */
class FinancialReportFailedNotification extends BaseNotification
{
    public function __construct(
        public FinancialReport $report,
    ) {}

    public function type(): PRFNotificationType
    {
        return PRFNotificationType::FINANCIAL_REPORT_FAILED;
    }

    public function title(object $notifiable): string
    {
        return "{$this->report->type->getLabel()} could not be generated";
    }

    public function body(object $notifiable): string
    {
        return $this->advice();
    }

    /**
     * @return array{kind: string, ulids: array<string, string>}
     */
    public function target(): array
    {
        return ['kind' => 'financial_report', 'ulids' => ['financial_report' => $this->report->ulid]];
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
            ->danger()
            ->title($this->title($notifiable))
            ->body($this->body($notifiable))
            ->actions([
                Action::make('open_reports')
                    ->label('All reports')
                    ->button()
                    ->url(FinancialReportResource::getUrl('index', isAbsolute: false, panel: 'admin'))
                    ->markAsRead(),
            ])
            ->getDatabaseMessage();

        return [...$this->toArray($notifiable), ...$panel];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return new MailMessage()
            ->subject($this->title($notifiable))
            ->line($this->advice());
    }

    private function advice(): string
    {
        return sprintf(
            'The report for %s to %s failed. Open Treasurer → Financial Reports and choose Regenerate.',
            $this->report->period_start->format('j M Y'),
            $this->report->period_end->format('j M Y'),
        );
    }
}
