<?php

namespace App\Notifications;

use App\Models\Backup;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class BackupFailedNotification extends Notification implements ShouldQueue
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
        $error = $this->backup->manifest['error'] ?? 'Unknown error';

        $message = (new MailMessage)
            ->subject('Backup Failed')
            ->greeting('Hello '.$notifiable->name.'!')
            ->line('Your backup for plan "'.$this->backup->plan->name.'" on server "'.$this->backup->server->name.'" to destination "'.$this->backup->repository->destination->name.'" failed.')
            ->line('Error: '.$error)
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
        return [
            'backup_id' => $this->backup->id,
            'plan_id' => $this->backup->plan->id,
            'error' => $this->backup->manifest['error'] ?? 'Unknown error',
        ];
    }
}
