<?php

namespace App\Support;

use App\Http\Requests\Products\SaveProductRequest;
use App\Models\Organization;
use App\Models\Product;
use App\Models\ProductTranslation;
use App\Models\User;
use Illuminate\Routing\Redirector;
use Illuminate\Routing\Route;

/**
 * A product's details as the edit page shows and saves them, for changes
 * that do not come from the edit page.
 *
 * A change is laid over what the product holds now and then validated by
 * SaveProductRequest, the same rules the edit page answers to, so there is
 * one set of rules however a product is changed.
 */
class EditableProduct
{
    /**
     * The details that may be changed without the edit page.
     *
     * The supplier is left out on purpose: reassigning a product to
     * another trade is a decision made on the product page.
     *
     * @var list<string>
     */
    public const array FIELDS = [
        'name',
        'version_label',
        'brand_id',
        'product_category_id',
        'product_template_id',
        'ean',
        'internal_article_number',
        'supplier_article_number',
        'order_number',
        'customs_tariff_number',
        'country_of_origin',
        'age_grading',
        'text_locale',
        'safety_notice',
        'warning_text',
        'material_information',
        'usage_restrictions',
        'safety_instructions',
        'additional_notes',
        'short_description',
        'long_description',
        'is_active',
    ];

    /**
     * Get the product's details as they stand.
     *
     * @return array<string, mixed>
     */
    public static function values(Product $product): array
    {
        return [
            ...$product->only(self::FIELDS),
            'country_of_origin' => $product->country_of_origin?->value,
            'text_locale' => $product->text_locale->value,
            'is_active' => (bool) $product->is_active,
        ];
    }

    /**
     * Get the product's translations of its safety texts, by language.
     *
     * @return array<string, array<string, string|null>>
     */
    public static function translations(Product $product): array
    {
        return $product->translations
            ->mapWithKeys(fn (ProductTranslation $translation): array => [$translation->locale->value => $translation->texts()])
            ->all();
    }

    /**
     * Trim the text values and read a blank one as empty, as the web
     * forms' middleware does for every submission.
     *
     * Without it, a blank sent for a field that was empty would be written
     * as a change -- into the history, and withdrawing a product from review.
     *
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    public static function normalize(array $changes): array
    {
        return array_map(function (mixed $value): mixed {
            if (! is_string($value)) {
                return $value;
            }

            $value = trim($value);

            return $value === '' ? null : $value;
        }, $changes);
    }

    /**
     * Lay the changes over the product's details and validate the result
     * the way the edit page is validated.
     *
     * A translation is changed field by field: the fields of a language not
     * mentioned are kept, not cleared.
     *
     * @param  array<string, mixed>  $changes
     * @param  array<string, array<string, string|null>>  $translations
     * @return array<string, mixed>
     */
    public static function validate(Product $product, Organization $organization, User $user, array $changes, array $translations, string $translationSource): array
    {
        $payload = [...self::values($product), ...self::normalize($changes)];

        if ($organization->isDistributor()) {
            $payload['supplier_connection_id'] = $product->supplier_connection_id;
        }

        if ($translations !== []) {
            $existing = self::translations($product);

            $payload['translations'] = collect($translations)
                ->map(fn (array $fields, string $locale): array => [
                    ...array_fill_keys(Product::TRANSLATABLE_FIELDS, null),
                    ...($existing[$locale] ?? []),
                    ...$fields,
                    'source' => $translationSource,
                ])
                ->all();
        }

        $request = SaveProductRequest::create('/', 'PATCH', $payload);
        $request->setContainer(app())->setRedirector(app(Redirector::class));
        $request->setUserResolver(fn (): User => $user);

        $route = (new Route('PATCH', '/', []))->bind($request);
        $route->setParameter('current_organization', $organization);
        $route->setParameter('product', $product);
        $request->setRouteResolver(fn (): Route => $route);

        $request->validateResolved();

        return $request->validated();
    }
}
