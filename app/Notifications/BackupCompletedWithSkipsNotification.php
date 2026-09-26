<?php

namespace App\Notifications;

use App\Models\Backup;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Notification sent when a backup completes with skipped database dumps.
 */
class BackupCompletedWithSkipsNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * The backup instance.
     */
    protected Backup $backup;

    /**
     * Create a new notification instance.
     */
    public function __construct(Backup $backup)
    {
        $this->backup = $backup;
    }

    /**
     * Get the notification's delivery channels.
     *
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /**
     * Get the mail representation of the notification.
     */
    public function toMail(User $notifiable): MailMessage
    {
        /** @var array<int, array{slug: string, engine: string, status: 'failed'|'ok'|'skipped', reason: string, dump_path?: string}> $dbDumps */
        $dbDumps = $this->backup->manifest['db_dumps'] ?? [];
        $skippedDumps = collect($dbDumps)
            ->filter(fn ($dump) => $dump['status'] === 'skipped')
            ->all();

        if (empty($skippedDumps)) {
            // This shouldn't happen if the notification is only sent when there are skips
            return (new MailMessage)
                ->line('No skipped database dumps found.');
        }

        $message = (new MailMessage)
            ->subject('Backup Completed with Skipped Database Dumps')
            ->greeting('Hello '.$notifiable->name.'!')
            ->line('Your backup for plan "'.$this->backup->plan->name.'" has completed, but some database dumps were skipped.')
            ->line('The following database containers were not dumped:');

        foreach ($skippedDumps as $dump) {
            $message->line(
                '- '.$dump['slug'].': '.$dump['reason']
            );
        }

        $message->line('The backup continues without these database dumps.')
            ->action('View Backup Plan', url('/plans/'.$this->backup->plan->id))
            ->line('Thank you for using Stratum!');

        return $message;
    }

    /**
     * Get the array representation of the notification.
     *
     * @return array<string, mixed>
     */
    public function toArray(User $notifiable): array
    {
        /** @var array<int, array{slug: string, engine: string, status: 'failed'|'ok'|'skipped', reason: string, dump_path?: string}> $dbDumps */
        $dbDumps = $this->backup->manifest['db_dumps'] ?? [];

        return [
            'backup_id' => $this->backup->id,
            'plan_id' => $this->backup->plan->id,
            'skipped_dumps' => collect($dbDumps)
                ->filter(fn ($dump) => $dump['status'] === 'skipped')
                ->map(fn ($dump) => [
                    'slug' => $dump['slug'],
                    'reason' => $dump['reason'],
                ])
                ->all(),
        ];
    }
}
