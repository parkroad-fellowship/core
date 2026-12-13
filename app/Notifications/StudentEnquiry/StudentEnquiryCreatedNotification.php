<?php

namespace App\Notifications\StudentEnquiry;

use App\Contracts\HasTargetApp;
use App\Enums\PRFAppTopics;
use App\Enums\PRFNotificationType;
use App\Models\StudentEnquiry;
use App\Notifications\BaseNotification;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\Messages\MailMessage;
use NotificationChannels\Fcm\FcmMessage;

/**
 * Not sent yet. To enable, remove the via() override below and add a listener on
 * StudentEnquiryCreated that sends it to the members who answer enquiries.
 */
class StudentEnquiryCreatedNotification extends BaseNotification implements HasTargetApp
{
    public function __construct(
        public StudentEnquiry $studentEnquiry,
    ) {}

    public function targetApp(object $notifiable): PRFAppTopics
    {
        return PRFAppTopics::MISSIONS_APP;
    }

    /**
     * Get the mail representation of the notification.
     */
    public function toMail(object $notifiable): MailMessage
    {
        $studentEnquiry = $this->studentEnquiry;
        $appStores = config('prf.app.app_stores');

        return new MailMessage()
            ->replyTo(config('prf.app.missions_desk.emails')[0] ?? config('mail.from.address'))
            ->subject('📩 New Student Enquiry Requires Your Response')
            ->greeting("Hello {$notifiable->full_name},")
            ->line('📱 **Student Enquiry Alert**')
            ->line('')
            ->line('A student has submitted an enquiry and needs your assistance. Please respond as soon as possible.')
            ->line('')
            ->line('**📝 Student Enquiry:**')
            ->line("_{$studentEnquiry->content}_")
            ->line('')
            ->line('🎯 **How to Respond:**')
            ->line('1. Open the PRF missions app on your device')
            ->line('2. Navigate to the "Minister to a student" section')
            ->line('3. View the full enquiry details and respond appropriately')
            ->line('')
            ->line('📚 **Need Help Answering?**')
            ->line('If you\'re unsure how to respond to this enquiry, please review these helpful resources:')
            ->line('• [Resource Preparation Guide](http://bit.ly/4iceBUU)')
            ->line('• [Mission Guidelines & Expectations](http://bit.ly/43yfEtP)')
            ->line('')
            ->line('❓ **Still Need Assistance?**')
            ->line('Contact the mission desk if you need guidance on how to respond to this enquiry.')
            ->line('')
            ->line('**📱 Access the App:**')
            ->line('')
            ->action('📱 Open Android App', $appStores['android']['url'])
            ->line('**Alternative Downloads:**')
            ->line("🍎 [iOS App Store]({$appStores['ios']['url']})")
            ->line("📲 [Huawei AppGallery]({$appStores['huawei']['url']})")
            ->line('')
            ->line('Thank you for your commitment to supporting our students! 🙏');
    }

    public function type(): PRFNotificationType
    {
        return PRFNotificationType::STUDENT_ENQUIRY_CREATED;
    }

    public function title(object $notifiable): string
    {
        return 'New Student Enquiry';
    }

    public function body(object $notifiable): string
    {
        return 'A student has submitted an enquiry and needs your response.';
    }

    /**
     * @return array{kind: string, ulids: array<string, string>}
     */
    public function target(): array
    {
        return ['kind' => 'student_enquiry', 'ulids' => ['student_enquiry' => $this->studentEnquiry->ulid]];
    }

    /**
     * Stored only, until enquiry push notifications are switched on.
     *
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return $notifiable instanceof Model ? ['database'] : [];
    }

    public function toFcm(object $notifiable): FcmMessage
    {
        return $this->push($notifiable, ['student_enquiry_ulid' => $this->studentEnquiry->ulid]);
    }
}
