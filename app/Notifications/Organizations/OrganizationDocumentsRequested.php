<?php

namespace App\Notifications\Organizations;

use App\Enums\OrganizationDocumentType;
use App\Models\Organization;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells a distributor's managers what the reviewer still needs, word for
 * word, so they can gather it before they sign in.
 */
class OrganizationDocumentsRequested extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * Create a new notification instance.
     *
     * @param  list<OrganizationDocumentType>  $types
     */
    public function __construct(
        public Organization $organization,
        public string $message,
        public array $types = [],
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
            ->subject(__('We need more documents for :organizationName', ['organizationName' => $this->organization->name]))
            ->line(__('We reviewed the application for :organizationName and need more from you before we can decide:', [
                'organizationName' => $this->organization->name,
            ]));

        foreach (preg_split('/\R+/', trim($this->message)) ?: [] as $line) {
            $mail->line($line);
        }

        foreach ($this->types as $type) {
            $mail->line('• '.$type->label());
        }

        return $mail
            ->action(__('Open the application'), route('organizations.application.show', ['organization' => $this->organization->slug]))
            ->line(__('Upload what is asked for, then send the application again.'));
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
