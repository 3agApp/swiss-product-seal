<?php

namespace App\Notifications\Organizations;

use App\Models\Organization;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells a distributor's managers that the application was turned down, and
 * why.
 */
class OrganizationApplicationRejected extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * Create a new notification instance.
     */
    public function __construct(
        public Organization $organization,
        public string $reason,
    ) {
        $this->afterCommit();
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
    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject(__('Your application for :organizationName', ['organizationName' => $this->organization->name]))
            ->line(__('We reviewed the application for :organizationName and cannot approve it, for this reason:', [
                'organizationName' => $this->organization->name,
            ]));

        foreach (preg_split('/\R+/', trim($this->reason)) ?: [] as $line) {
            $mail->line($line);
        }

        return $mail->line(__('If you think this is a mistake, reply to this email.'));
    }

    /**
     * Get the array representation of the notification.
     *
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return ['organization_id' => $this->organization->id];
    }
}
