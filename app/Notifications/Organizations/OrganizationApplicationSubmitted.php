<?php

namespace App\Notifications\Organizations;

use App\Filament\Resources\Organizations\OrganizationResource;
use App\Models\Organization;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells the platform admin that a distributor's application is waiting.
 */
class OrganizationApplicationSubmitted extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * Create a new notification instance.
     */
    public function __construct(
        public Organization $organization,
        public string $applicantName,
        public bool $isResubmission = false,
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
        $subject = $this->isResubmission
            ? __(':organizationName sent its application again', ['organizationName' => $this->organization->name])
            : __(':organizationName applied as a distributor', ['organizationName' => $this->organization->name]);

        return (new MailMessage)
            ->subject($subject)
            ->line(__(':applicantName sent the application for :organizationName and signed the declaration.', [
                'applicantName' => $this->applicantName,
                'organizationName' => $this->organization->legal_name ?? $this->organization->name,
            ]))
            ->action(__('Review the application'), OrganizationResource::getUrl('view', ['record' => $this->organization]));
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
