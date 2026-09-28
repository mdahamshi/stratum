<?php

namespace App\Notifications;

use App\Models\BackupPlan;
use App\Models\Server;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Notification sent when a backup plan is skipped due to no resolvable backup destination.
 */
class BackupPlanSkippedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * The backup plan instance.
     */
    protected BackupPlan $plan;

    /**
     * The server instance.
     */
    protected Server $server;

    /**
     * Create a new notification instance.
     */
    public function __construct(BackupPlan $plan, Server $server)
    {
        $this->plan = $plan;
        $this->server = $server;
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
        return (new MailMessage)
            ->subject('Backup Plan Skipped - No Backup Destination')
            ->greeting('Hello '.$notifiable->name.'!')
            ->line('Your backup plan "'.$this->plan->name.'" for server "'.$this->server->name.'" was skipped.')
            ->line('Reason: No resolvable backup destination configured.')
            ->line('Fix: Set the preferred backup destination on the server page.')
            ->action('View Server', url('/servers/'.$this->server->id))
            ->line('Thank you for using Stratum!');
    }

    /**
     * Get the array representation of the notification.
     *
     * @return array<string, mixed>
     */
    public function toArray(User $notifiable): array
    {
        return [
            'plan_id' => $this->plan->id,
            'server_id' => $this->server->id,
        ];
    }
}
