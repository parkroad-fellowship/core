<?php

namespace App\Observers;

use App\Enums\PRFAppTopics;
use App\Jobs\Auth\RemovePushTokenJob;
use App\Models\User;

class UserObserver
{
    /**
     * A push token names one phone, and the phone is with whoever registered it last. Someone
     * signed out without the server hearing of it (an expired session, no connection) would
     * otherwise have their pushes shown to the next person.
     */
    public function saved(User $user): void
    {
        if (!$user->wasChanged('fcm_tokens')) {
            return;
        }

        $held = collect((array) $user->getOriginal('fcm_tokens'));

        collect((array) $user->fcm_tokens)
            ->reject(fn($entry) => $held->contains($entry))
            ->each(function (mixed $entry) use ($user): void {
                $token = is_array($entry) ? $entry['token'] ?? null : $entry;

                if (!is_string($token) || $token === '') {
                    return;
                }

                $app = is_array($entry) ? PRFAppTopics::tryFrom((string) ($entry['app'] ?? '')) : null;

                // Cast to text: the column is JSON, and the job below matches entries exactly.
                User::query()
                    ->whereKeyNot($user->id)
                    ->whereRaw('CAST(fcm_tokens AS TEXT) LIKE ?', ['%' . $token . '%'])
                    ->get()
                    ->each(fn(User $other) => RemovePushTokenJob::dispatchSync($other, $token, $app));
            });
    }
}
