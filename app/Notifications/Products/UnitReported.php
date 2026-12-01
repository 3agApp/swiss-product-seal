<?php

namespace App\Notifications\Products;

use App\Models\ProductUnit;
use App\Models\ProductUnitReport;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells a distributor's people that a buyer says a packet's serial was
 * checked before, and not by them.
 *
 * Names the serial and the run it came off, so whoever reads it can see at
 * once where those boxes went, and passes on what the buyer wrote and how
 * to reach them, if they said.
 */
class UnitReported extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * Create a new notification instance.
     */
    public function __construct(
        public ProductUnitReport $report,
        public ProductUnit $unit,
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
        $product = $this->unit->product;
        $batch = $this->unit->batch;

        $replacements = [
            'productName' => $product->displayName(),
            'serial' => $this->unit->formattedSerial(),
            'issuedFor' => $batch->issued_for,
        ];

        $mail = (new MailMessage)
            ->subject(__('A buyer reported serial :serial of :productName', $replacements))
            ->line(__('A buyer checked serial :serial of :productName and says the earlier checks it was shown were not theirs. The packet may have been sold used, or its label copied onto another box.', $replacements))
            ->line(__('The label came off the run issued for :issuedFor.', $replacements));

        if ($this->report->message !== null && $this->report->message !== '') {
            $mail->line(__('What the buyer wrote:'))->line('“'.self::plain($this->report->message).'”');
        }

        if ($this->report->contact_email !== null && $this->report->contact_email !== '') {
            $mail->line(__('They can be reached at :email.', ['email' => $this->report->contact_email]));
        }

        return $mail->action(__('See the run'), route('products.label-batches.show', [
            'current_organization' => $product->organization->slug,
            'product' => $product->id,
            'label_batch' => $batch->id,
        ]));
    }

    /**
     * Take what a stranger wrote as plain words: a mail line is read as
     * Markdown, and a buyer's message must not turn into a link or a
     * heading in the distributor's inbox.
     */
    protected static function plain(string $text): string
    {
        return (string) preg_replace('/([\\\\`*_{}\[\]()<>#+\-.!|~])/', '\\\\$1', $text);
    }

    /**
     * Get the array representation of the notification.
     *
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'product_unit_report_id' => $this->report->id,
            'product_unit_id' => $this->unit->id,
        ];
    }
}
