<?php

namespace App\Notifications\Mission;

use App\Enums\PRFNotificationType;
use App\Notifications\BaseNotification;
use Illuminate\Notifications\Messages\MailMessage;

class MissionExecutiveSummariesReportNotification extends BaseNotification
{
    public function __construct(
        public string $filePath,
        public int $missionCount,
        public ?string $dateRange = null,
    ) {}

    /**
     * Get the mail representation of the notification.
     */
    public function toMail(object $notifiable): MailMessage
    {
        $message = new MailMessage()
            ->replyTo(config('prf.app.missions_desk.emails')[0] ?? config('mail.from.address'))
            ->subject('📊 Mission Executive Summaries Report - ' . now()->format('M d, Y'))
            ->greeting('Mission Executive Summaries Report')
            ->line(
                "📋 Attached is a comprehensive report containing executive summaries for **{$this->missionCount} missions**.",
            );

        if ($this->dateRange) {
            $message->line("📅 **Report Period:** {$this->dateRange}");
        }

        $message
            ->line('')
            ->line('**Document Contents:**')
            ->line('• AI-generated executive summaries for each mission')
            ->line('• Mission details (school, date, theme, team size)')
            ->line('• Impact metrics (souls reached)')
            ->line('• Professional formatting for stakeholder review')
            ->line('')
            ->line('Please review the attached PDF document for detailed information.')
            ->line('')
            ->line('---')
            ->attachData(file_get_contents($this->filePath), basename($this->filePath), ['mime' => 'application/pdf']);

        return $message;
    }

    public function type(): PRFNotificationType
    {
        return PRFNotificationType::MISSION_EXECUTIVE_SUMMARIES;
    }

    public function title(object $notifiable): string
    {
        return 'Mission Executive Summaries Report';
    }

    public function body(object $notifiable): string
    {
        return "Executive summaries for {$this->missionCount} missions have been sent by email.";
    }

    /**
     * @return array{kind: string, ulids: array<string, string>}
     */
    public function target(): array
    {
        return ['kind' => 'report', 'ulids' => []];
    }
}
