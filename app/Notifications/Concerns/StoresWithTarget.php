<?php

namespace App\Notifications\Concerns;

use App\Enums\PRFEnvironment;
use App\Enums\PRFNotificationType;
use Illuminate\Database\Eloquent\Model;
use NotificationChannels\Fcm\FcmChannel;
use NotificationChannels\Fcm\FcmMessage;
use NotificationChannels\Fcm\Resources\Notification as FcmNotification;

/**
 * Every notification is stored with a type, title, body and the target the app opens on a tap.
 * The push carries the same target.
 *
 * Stored rows and pushes must never contain secrets, so title() and body() must not either.
 */
trait StoresWithTarget
{
    use RoutesToFcm;

    abstract public function type(): PRFNotificationType;

    abstract public function title(object $notifiable): string;

    abstract public function body(object $notifiable): string;

    /**
     * What a tap opens: a kind and the ulids needed to get there, keyed by what they identify.
     *
     * @return array{kind: string, ulids: array<string, string>}
     */
    abstract public function target(): array;

    /**
     * Stored for anyone with a database record, then channels(), then push when there is one.
     *
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        // Only a model can own a row; on-demand and ad hoc notifiables just get the other channels.
        $channels = $notifiable instanceof Model ? ['database'] : [];

        array_push($channels, ...$this->channels($notifiable));

        if (method_exists($this, 'toFcm') && $this->shouldSendFcm($notifiable)) {
            $channels[] = FcmChannel::class;
        }

        return $channels;
    }

    /**
     * @return array{type: string, title: string, body: string, target: array{kind: string, ulids: array<string, string>}}
     */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => $this->type()->value,
            'title' => $this->title($notifiable),
            'body' => $this->body($notifiable),
            'target' => $this->target(),
        ];
    }

    /**
     * Channels besides the database and push.
     *
     * @return list<string>
     */
    protected function channels(object $notifiable): array
    {
        return ['mail'];
    }

    /**
     * Only for notifications that implement HasTargetApp.
     *
     * @param  array<string, string>  $extra
     */
    protected function push(object $notifiable, array $extra = [], bool $toTopic = true): FcmMessage
    {
        $stored = $this->toArray($notifiable);
        $app = $this->targetApp($notifiable)->value;

        $message = new FcmMessage(notification: new FcmNotification(
            title: $stored['title'],
            body: $stored['body'],
        ))->data([
            ...$extra,
            'type' => $stored['type'],
            'target_kind' => $stored['target']['kind'],
            // ulids stays an object when there are none.
            'target' => json_encode([
                'kind' => $stored['target']['kind'],
                'ulids' => (object) $stored['target']['ulids'],
            ], JSON_THROW_ON_ERROR),
            'target_app' => $app,
        ]);

        return $toTopic ? $message->topic(PRFEnvironment::fromEnv(config('app.env'))->value . '_' . $app) : $message;
    }
}
