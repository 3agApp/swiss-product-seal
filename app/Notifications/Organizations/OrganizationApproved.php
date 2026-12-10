<?php

namespace App\Notifications\Organizations;

use App\Models\Organization;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells a distributor's managers that it has been let in.
 */
class OrganizationApproved extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * Create a new notification instance.
     */
    public function __construct(public Organization $organization)
    {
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
        return (new MailMessage)
            ->subject(__(':organizationName has been approved', ['organizationName' => $this->organization->name]))
            ->line(__('Good news: we reviewed the application for :organizationName and approved it. You can start using Swiss Product Seal now.', [
                'organizationName' => $this->organization->name,
            ]))
            ->action(__('Open Swiss Product Seal'), route('dashboard', ['current_organization' => $this->organization->slug]));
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
