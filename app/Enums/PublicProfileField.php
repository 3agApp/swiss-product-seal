<?php

namespace App\Enums;

/**
 * A detail of an organization's company profile it may hide from a
 * product's public page.
 *
 * The name is not one of them: a product page always says who places the
 * product on the market.
 */
enum PublicProfileField: string
{
    case Logo = 'logo';
    case Address = 'address';
    case MapUrl = 'map_url';
    case RepresentedBy = 'represented_by';
    case Phone = 'phone';
    case Email = 'email';
    case Website = 'website';
    case VatNumber = 'vat_number';
}
