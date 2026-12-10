<?php

namespace App\Enums;

/**
 * Where an organization stands between applying and being let in.
 *
 * A distributor puts products on the Swiss market under its own name, so the
 * platform checks who it is before it may do that. It starts as a draft,
 * submits an application with a signed declaration, and waits while the
 * platform reviews it. The reviewer approves it, turns it down, or asks for
 * more documents, which hands it back until it submits again.
 *
 * Suppliers are invited by a distributor that vouches for them, so they are
 * created approved and never see any of this.
 */
enum OrganizationStatus: string
{
    case Draft = 'draft';
    case Submitted = 'submitted';
    case DocumentsRequested = 'documents_requested';
    case Approved = 'approved';
    case Rejected = 'rejected';

    /**
     * Get the display label for the status.
     */
    public function label(): string
    {
        return match ($this) {
            self::Draft => __('Application not sent'),
            self::Submitted => __('Under review'),
            self::DocumentsRequested => __('More documents needed'),
            self::Approved => __('Approved'),
            self::Rejected => __('Rejected'),
        };
    }

    /**
     * Get the one line that tells the applicant what happens next.
     */
    public function description(): string
    {
        return match ($this) {
            self::Draft => __('Fill in your company details, upload the documents and sign the declaration to send your application.'),
            self::Submitted => __('Thank you. We are reviewing your application and will email you once it has been decided.'),
            self::DocumentsRequested => __('We need more from you before we can decide. Upload what is asked for below and send the application again.'),
            self::Approved => __('Your organization has been approved.'),
            self::Rejected => __('Your application has been turned down.'),
        };
    }

    /**
     * Determine if an organization in this state may use the platform.
     */
    public function isActive(): bool
    {
        return $this === self::Approved;
    }

    /**
     * Determine if the applicant may change and send the application.
     */
    public function isEditableByApplicant(): bool
    {
        return $this === self::Draft || $this === self::DocumentsRequested;
    }

    /**
     * Determine if the application is waiting on the platform.
     */
    public function isReviewable(): bool
    {
        return $this === self::Submitted;
    }

    /**
     * Get the colour Filament shows the status in.
     */
    public function color(): string
    {
        return match ($this) {
            self::Draft => 'gray',
            self::Submitted => 'warning',
            self::DocumentsRequested => 'info',
            self::Approved => 'success',
            self::Rejected => 'danger',
        };
    }

    /**
     * Get every status, keyed by value, for a select or filter.
     *
     * @return array<string, string>
     */
    public static function labels(): array
    {
        return collect(self::cases())
            ->mapWithKeys(fn (self $status) => [$status->value => $status->label()])
            ->all();
    }
}
