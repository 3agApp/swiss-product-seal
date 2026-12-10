<?php

namespace App\Enums;

/**
 * The legal form a company is registered under.
 *
 * Named after the Swiss forms, since that is where nearly every distributor
 * is registered, with a way out for a company registered abroad.
 */
enum LegalForm: string
{
    case Corporation = 'ag';
    case LimitedLiabilityCompany = 'gmbh';
    case SoleProprietorship = 'sole_proprietorship';
    case Partnership = 'partnership';
    case Cooperative = 'cooperative';
    case AssociationOrFoundation = 'association_or_foundation';
    case ForeignCompany = 'foreign_company';
    case Other = 'other';

    /**
     * Get the display label for the legal form.
     */
    public function label(): string
    {
        return match ($this) {
            self::Corporation => __('Corporation (AG / SA)'),
            self::LimitedLiabilityCompany => __('Limited liability company (GmbH / Sàrl)'),
            self::SoleProprietorship => __('Sole proprietorship'),
            self::Partnership => __('General or limited partnership'),
            self::Cooperative => __('Cooperative'),
            self::AssociationOrFoundation => __('Association or foundation'),
            self::ForeignCompany => __('Company registered abroad'),
            self::Other => __('Other'),
        };
    }

    /**
     * Get every legal form, for a select.
     *
     * @return array<array{value: string, label: string}>
     */
    public static function options(): array
    {
        return collect(self::cases())
            ->map(fn (self $form) => ['value' => $form->value, 'label' => $form->label()])
            ->values()
            ->all();
    }
}
