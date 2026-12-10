<?php

namespace App\Enums;

/**
 * The kinds of paper a distributor files to prove who it is.
 */
enum OrganizationDocumentType: string
{
    case CommercialRegisterExtract = 'commercial_register_extract';
    case SignatoryId = 'signatory_id';
    case VatCertificate = 'vat_certificate';
    case Other = 'other';

    /**
     * Get the display label for the kind of document.
     */
    public function label(): string
    {
        return match ($this) {
            self::CommercialRegisterExtract => __('Commercial register extract'),
            self::SignatoryId => __('ID of the authorised signatory'),
            self::VatCertificate => __('VAT registration certificate'),
            self::Other => __('Other document'),
        };
    }

    /**
     * Get the line that says what to upload.
     */
    public function description(): string
    {
        return match ($this) {
            self::CommercialRegisterExtract => __('A current extract, not older than three months.'),
            self::SignatoryId => __('Passport or identity card of the person signing the declaration.'),
            self::VatCertificate => __('If your company is registered for VAT.'),
            self::Other => __('Anything else that helps us review your application.'),
        };
    }

    /**
     * Determine if an application cannot be sent without a document of
     * this kind.
     */
    public function isRequiredForApplication(): bool
    {
        return $this === self::CommercialRegisterExtract || $this === self::SignatoryId;
    }

    /**
     * Get every kind of document, for a select.
     *
     * @return array<array{value: string, label: string, description: string, required: bool}>
     */
    public static function options(): array
    {
        return collect(self::cases())
            ->map(fn (self $type) => [
                'value' => $type->value,
                'label' => $type->label(),
                'description' => $type->description(),
                'required' => $type->isRequiredForApplication(),
            ])
            ->values()
            ->all();
    }

    /**
     * Get every kind of document, keyed by value, for a Filament field.
     *
     * @return array<string, string>
     */
    public static function labels(): array
    {
        return collect(self::cases())
            ->mapWithKeys(fn (self $type) => [$type->value => $type->label()])
            ->all();
    }
}
