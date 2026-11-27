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
 * Notification sent when scheduled backups are paused because the latest plan
 * is still review-pending (not yet finalized).
 */
class BackupsPausedNotification extends Notification implements ShouldQueue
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
            ->subject('Scheduled Backups Paused - Plan Pending Review')
            ->greeting('Hello '.$notifiable->name.'!')
            ->line('Your scheduled backups for server "'.$this->server->name.'" are paused.')
            ->line('The latest backup plan generated at '.$this->plan->generated_at.' is still review-pending and has not been finalized.')
            ->line('Scheduled backups are paused until the plan is reviewed and finalized.')
            ->action('View Plan', url('/servers/'.$this->server->id.'/plan'))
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
