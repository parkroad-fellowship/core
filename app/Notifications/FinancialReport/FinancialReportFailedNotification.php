<?php

namespace App\Notifications\FinancialReport;

use App\Filament\Resources\FinancialReports\FinancialReportResource;
use App\Models\FinancialReport;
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

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['database', 'mail'];
    }

    /**
     * @return array<string, mixed>
     */
    public function toDatabase(object $notifiable): array
    {
        return PanelNotification::make()
            ->danger()
            ->title("{$this->report->type->getLabel()} could not be generated")
            ->body($this->advice())
            ->actions([
                Action::make('open_reports')
                    ->label('All reports')
                    ->button()
                    ->url(FinancialReportResource::getUrl('index', isAbsolute: false, panel: 'admin'))
                    ->markAsRead(),
            ])
            ->getDatabaseMessage();
    }

    public function toMail(object $notifiable): MailMessage
    {
        return new MailMessage()
            ->subject("{$this->report->type->getLabel()} could not be generated")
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
