<?php

namespace App\Support;

use App\Enums\Locale;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The declaration a distributor signs when it applies.
 *
 * The wording is kept in versioned files rather than in the translation
 * dictionary, because it is a legal text: once someone has signed a version
 * it must read the same for good, and the PDF and the record both say which
 * version that was.
 */
class DistributorDeclaration
{
    /**
     * Get the version an applicant signs today.
     */
    public static function currentVersion(): string
    {
        return (string) config('contracts.distributor_declaration.version');
    }

    /**
     * Get the declaration as Markdown, in the language asked for, or in
     * English when that version has no translation.
     */
    public static function markdown(?string $version = null, ?string $locale = null): string
    {
        $version ??= self::currentVersion();
        $locale = Locale::tryFrom((string) ($locale ?? app()->getLocale())) ?? Locale::default();

        $directory = resource_path("contracts/distributor-declaration/{$version}");

        foreach ([$locale->value, Locale::default()->value] as $candidate) {
            $path = "{$directory}/{$candidate}.md";

            if (File::exists($path)) {
                return File::get($path);
            }
        }

        throw new RuntimeException("The distributor declaration version [{$version}] has no wording.");
    }

    /**
     * Get the declaration as HTML, ready to show or print.
     */
    public static function html(?string $version = null, ?string $locale = null): string
    {
        return Str::markdown(self::markdown($version, $locale), [
            'html_input' => 'strip',
            'allow_unsafe_links' => false,
        ]);
    }
}
