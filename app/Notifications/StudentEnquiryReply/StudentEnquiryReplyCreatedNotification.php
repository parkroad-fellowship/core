<?php

namespace App\Notifications\StudentEnquiryReply;

use App\Contracts\HasTargetApp;
use App\Enums\PRFAppTopics;
use App\Enums\PRFNotificationType;
use App\Helpers\AppLink;
use App\Models\StudentEnquiryReply;
use App\Notifications\BaseNotification;
use Illuminate\Notifications\Messages\MailMessage;
use NotificationChannels\Fcm\FcmMessage;

class StudentEnquiryReplyCreatedNotification extends BaseNotification implements HasTargetApp
{
    public function __construct(
        public StudentEnquiryReply $studentEnquiryReply,
    ) {}

    public function targetApp(object $notifiable): PRFAppTopics
    {
        return $notifiable instanceof \App\Models\Member ? PRFAppTopics::MISSIONS_APP : PRFAppTopics::STUDENTS_APP;
    }

    /**
     * Get the mail representation of the notification.
     */
    public function toMail(object $notifiable): MailMessage
    {
        $reply = $this->studentEnquiryReply;

        $mail = new MailMessage()
            ->replyTo(config('prf.app.missions_desk.emails')[0] ?? config('mail.from.address'))
            ->subject('📝 Your Student Enquiry Has a New Reply')
            ->greeting("Hello {$notifiable->full_name},")
            ->line('📬 **Student Enquiry Reply Alert**')
            ->line('')
            ->line(
                'Your student enquiry has received a new reply. Please review the response and continue the conversation if needed.',
            )
            ->line('')
            ->line('**💬 Reply:**')
            ->line("_{$reply->content}_")
            ->line('')
            ->line('🎯 **How to View the Reply:**')
            ->line('1. Open the PRF missions app on your device')
            ->line('2. Navigate to your student enquiries')
            ->line('3. View the full reply and respond if necessary')
            ->line('')
            ->line('**📱 Access the App:**');

        if ($notifiable instanceof \App\Models\Member) {
            $mail->action('Open in the app', AppLink::for('missions', $this->target()));
        } else {
            $stores = AppLink::httpsOnly(array_map(
                static fn(array $store): mixed => $store['url'] ?? null,
                (array) config('prf.app.app_stores'),
            ));

            if (isset($stores['android'])) {
                $mail->action('📱 Open Android App', $stores['android']);
            }

            if (isset($stores['ios'])) {
                $mail->line("🍎 [iOS App Store]({$stores['ios']})");
            }

            if (isset($stores['huawei'])) {
                $mail->line("📲 [Huawei AppGallery]({$stores['huawei']})");
            }
        }

        return $mail->line('')->line('Thank you for staying engaged! 🙏');
    }

    public function type(): PRFNotificationType
    {
        return PRFNotificationType::STUDENT_ENQUIRY_REPLY_CREATED;
    }

    public function title(object $notifiable): string
    {
        return (string) ($notifiable->full_name ?? $notifiable->name);
    }

    public function body(object $notifiable): string
    {
        return (string) $this->studentEnquiryReply->content;
    }

    /**
     * @return array{kind: string, ulids: array<string, string>}
     */
    public function target(): array
    {
        $enquiry = $this->studentEnquiryReply->studentEnquiry;

        return [
            'kind' => 'student_enquiry',
            'ulids' => $enquiry ? ['student_enquiry' => $enquiry->ulid] : [],
        ];
    }

    /**
     * @return list<string>
     */
    protected function channels(object $notifiable): array
    {
        return [];
    }

    public function toFcm(object $notifiable): ?FcmMessage
    {
        $enquiry = $this->studentEnquiryReply->studentEnquiry;

        if (!$enquiry) {
            return null;
        }

        return $this->push($notifiable, ['student_enquiry_ulid' => $enquiry->ulid]);
    }
}
