<?php

namespace App\Services;

use App\Models\User;
use App\Notifications\SystemNotification;
use Illuminate\Support\Facades\Notification;

class Notifier
{
    /** @param iterable<User|int|null>|User|int|null $users */
    public function send(iterable|User|int|null $users, string $category, string $title, string $message, string $url = '/', bool $includeActor = false): void
    {
        $ids = collect(is_iterable($users) ? $users : [$users])
            ->map(fn ($u) => $u instanceof User ? $u->id : $u)->filter()->unique()
            ->reject(fn ($id) => ! $includeActor && $id === auth()->id());

        $recipients = User::query()->whereIn('id', $ids)->where('is_active', true)->get();
        if ($recipients->isNotEmpty()) {
            Notification::send($recipients, new SystemNotification($category, $title, $message, $url));
        }
    }
}
