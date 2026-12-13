<?php

namespace App\Notifications\AccountingEvent;

use App\Enums\PRFNotificationType;
use App\Models\AccountingEvent;
use App\Notifications\BaseNotification;
use App\Notifications\Concerns\BuildsFinanceTargets;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\Storage;

class AccountingEventFinancialsReadyNotification extends BaseNotification
{
    use BuildsFinanceTargets;

    public function __construct(
        public AccountingEvent $accountingEvent,
        public string $fileName,
    ) {}

    /**
     * Get the mail representation of the notification.
     */
    public function toMail(object $notifiable): MailMessage
    {
        $accountingEvent = $this->accountingEvent;

        return new MailMessage()
            ->replyTo(config('prf.app.missions_desk.emails')[0] ?? config('mail.from.address'))
            ->subject("📊 Financial Report: {$accountingEvent->name}")
            ->greeting('Dear Treasurer,')
            ->line('📋 **Financial Report Submission**')
            ->line('')
            ->line('Please find attached the comprehensive financial report for the event.')
            ->line('')
            ->line('📄 **Report File:** ' . basename($this->fileName))
            ->line('')
            ->line('**Document Contents:**')
            ->line('• Detailed expense breakdown and receipts')
            ->line('• Disbursement and expenditure summary')
            ->line('')
            ->line(
                '**Important:** This report has been automatically distributed to the desk and chairperson for transparency and record-keeping purposes.',
            )
            ->line('')
            ->line(
                'Should you require any clarification or additional documentation, please contact the desk at your earliest convenience by replying to this email thread.',
            )
            ->line('')
            ->line('---')
            ->attachData(Storage::get($this->fileName), basename($this->fileName), [
                'mime' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ]);
    }

    public function type(): PRFNotificationType
    {
        return PRFNotificationType::ACCOUNTING_EVENT_FINANCIALS_READY;
    }

    public function title(object $notifiable): string
    {
        return "Financial Report: {$this->accountingEvent->name}";
    }

    public function body(object $notifiable): string
    {
        return "The financial report for {$this->accountingEvent->name} has been sent by email.";
    }

    /**
     * @return array{kind: string, ulids: array<string, string>}
     */
    public function target(): array
    {
        return $this->accountingEventTarget($this->accountingEvent);
    }
}
