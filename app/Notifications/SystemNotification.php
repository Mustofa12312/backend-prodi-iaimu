<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class SystemNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public const CATEGORIES = [
        'approval' => 'Pengajuan & persetujuan', 'task' => 'Tugas baru', 'deadline' => 'Pengingat deadline',
        'instruction' => 'Instruksi & disposisi', 'comment' => 'Komentar & mention', 'document' => 'Dokumen',
        'schedule' => 'Agenda & jadwal', 'follow_up' => 'Tindak lanjut', 'report' => 'Laporan',
    ];

    public function __construct(
        public readonly string $category,
        public readonly string $title,
        public readonly string $message,
        public readonly string $url = '/',
    ) {
        $this->afterCommit();
    }

    public function via(object $notifiable): array
    {
        $preference = $notifiable->notificationPreferences()->where('category', $this->category)->first();

        return array_keys(array_filter([
            'database' => $preference->in_app ?? true,
            'mail' => $preference->email ?? false,
        ]));
    }

    /** In-app langsung tersimpan; email lewat antrean agar request tidak melambat. */
    public function viaConnections(): array
    {
        return ['database' => 'sync'];
    }

    public function toArray(object $notifiable): array
    {
        return ['category' => $this->category, 'title' => $this->title, 'message' => $this->message, 'url' => $this->url];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)->subject($this->title)->greeting("Yth. {$notifiable->name},")
            ->line($this->message)->action('Buka IUMS', rtrim(config('app.frontend_url'), '/').$this->url);
    }
}
