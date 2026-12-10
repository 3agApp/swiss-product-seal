<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;

/**
 * A Swiss company number (UID), such as CHE-123.456.789.
 *
 * The last digit is a check digit over the other eight, so a number with a
 * digit typed wrong is caught here rather than by the reviewer.
 */
class SwissUid implements ValidationRule
{
    /**
     * The weights of the eight digits the check digit is worked out from.
     */
    private const array WEIGHTS = [5, 4, 3, 2, 7, 6, 5, 4];

    /**
     * Run the validation rule.
     *
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $digits = self::digits((string) $value);

        if ($digits === null || ! self::hasValidCheckDigit($digits)) {
            $fail(__('Enter a valid Swiss company number, such as CHE-123.456.789.'));
        }
    }

    /**
     * Write a company number the way the register does: CHE-123.456.789.
     *
     * Anything that is not a company number is handed back as it was, for
     * the rule to refuse.
     */
    public static function format(string $value): string
    {
        $digits = self::digits($value);

        if ($digits === null) {
            return trim($value);
        }

        return 'CHE-'.substr($digits, 0, 3).'.'.substr($digits, 3, 3).'.'.substr($digits, 6, 3);
    }

    /**
     * Get the nine digits of a company number, however it was punctuated.
     */
    private static function digits(string $value): ?string
    {
        $compact = strtoupper((string) preg_replace('/[\s.\-]/', '', $value));

        if (preg_match('/^CHE(\d{9})(MWST|TVA|IVA)?$/', $compact, $matches) !== 1) {
            return null;
        }

        return $matches[1];
    }

    /**
     * Determine if the ninth digit matches the eight before it.
     */
    private static function hasValidCheckDigit(string $digits): bool
    {
        $sum = 0;

        foreach (self::WEIGHTS as $position => $weight) {
            $sum += (int) $digits[$position] * $weight;
        }

        $check = 11 - ($sum % 11);

        if ($check === 10) {
            return false;
        }

        return ($check === 11 ? 0 : $check) === (int) $digits[8];
    }
}
