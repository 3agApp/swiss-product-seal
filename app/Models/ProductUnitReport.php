<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A buyer saying the serial in their hand was checked before, and not by
 * them: a used packet sold as new, or a label copied onto another box.
 *
 * Tied to the check the buyer made, so each check is reported at most once.
 *
 * @property int $id
 * @property int $product_unit_id
 * @property int $product_unit_check_id
 * @property string|null $message
 * @property string|null $contact_email
 * @property CarbonImmutable|null $created_at
 * @property-read ProductUnit $unit
 * @property-read ProductUnitCheck $check
 */
#[Fillable(['product_unit_check_id', 'message', 'contact_email'])]
class ProductUnitReport extends Model
{
    const UPDATED_AT = null;

    /**
     * Get the packet that was reported.
     *
     * @return BelongsTo<ProductUnit, $this>
     */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(ProductUnit::class, 'product_unit_id');
    }

    /**
     * Get the check the reporting buyer made.
     *
     * @return BelongsTo<ProductUnitCheck, $this>
     */
    public function check(): BelongsTo
    {
        return $this->belongsTo(ProductUnitCheck::class, 'product_unit_check_id');
    }
}
