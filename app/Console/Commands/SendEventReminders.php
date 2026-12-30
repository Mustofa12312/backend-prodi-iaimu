<?php

namespace App\Console\Commands;

use App\Models\Event;
use App\Services\Notifier;
use Illuminate\Console\Command;

class SendEventReminders extends Command
{
    protected $signature = 'iums:event-reminders';

    protected $description = 'Kirim pengingat agenda dan perbarui status kegiatan';

    public function handle(Notifier $notifier): int
    {
        Event::with('participants:id')->where('status', 'scheduled')->whereNull('reminded_at')->where('reminder_minutes', '>', 0)
            ->where('starts_at', '>', now())->where('starts_at', '<=', now()->addDays(14))->get()
            ->filter(fn ($e) => $e->starts_at->copy()->subMinutes($e->reminder_minutes)->lte(now()))
            ->each(function ($e) use ($notifier) {
                $e->forceFill(['reminded_at' => now()])->saveQuietly();
                $notifier->send([$e->responsible_id, ...$e->participants->pluck('id')], 'schedule', 'Pengingat agenda', "{$e->title} — {$e->starts_at->format('d/m/Y H:i')}".($e->location ? " di {$e->location}" : ''), '/agenda');
            });
        Event::where('status', 'scheduled')->where('starts_at', '<=', now())->where('ends_at', '>', now())->get()->each->update(['status' => 'ongoing']);
        Event::whereIn('status', ['scheduled', 'ongoing'])->where('ends_at', '<=', now())->get()->each->update(['status' => 'completed']);

        return self::SUCCESS;
    }
}
