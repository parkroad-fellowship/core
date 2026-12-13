<?php

namespace App\Notifications\Concerns;

use App\Enums\PRFAppTopics;

/**
 * Whoever raised a requisition or is paid by it need not be a leader. Tokens are filtered by
 * app, so someone with only the Missions app is reached there.
 */
trait ChoosesAppByToken
{
    public function targetApp(object $notifiable): PRFAppTopics
    {
        $apps = collect($notifiable->fcm_tokens ?? [])->pluck('app');

        return !$apps->contains(PRFAppTopics::LEADERSHIP_APP->value)
        && $apps->contains(PRFAppTopics::MISSIONS_APP->value)
            ? PRFAppTopics::MISSIONS_APP
            : PRFAppTopics::LEADERSHIP_APP;
    }

    protected function appLinkName(object $notifiable): string
    {
        return $this->targetApp($notifiable) === PRFAppTopics::MISSIONS_APP ? 'missions' : 'leadership';
    }
}
