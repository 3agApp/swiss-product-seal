<?php

namespace App\Mcp\Tools;

use App\Actions\Products\SaveProductChanges;
use App\Enums\Locale;
use App\Enums\TranslationSource;
use App\Mcp\Concerns\ResolvesOrganization;
use App\Models\Product;
use App\Models\User;
use App\Support\EditableProduct;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Description(<<<'TEXT'
    Change the details of up to 100 products at once, for example the warning text of every product of a brand. Give only the fields to change; the rest are kept. The same rules as the product page apply, and every product is checked before any is changed: if one is refused, none are.

    Translations of the safety texts are changed per language and field, e.g. {"fr": {"warning_text": "…"}}; fields left out keep their text, and an empty string clears one. They are marked as written by AI. The product's own language (text_locale) has no translation.

    Each changed product gets a line in its history under your name and, like an edit on the product page, is withdrawn from review if it was waiting on one.
    TEXT)]
#[IsIdempotent]
class UpdateProducts extends Tool
{
    use ResolvesOrganization;

    /**
     * The most products one call changes.
     */
    public const int MAX_PRODUCTS = 100;

    public function __construct(protected SaveProductChanges $saveChanges) {}

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): ResponseFactory
    {
        $organization = $this->organizationFor($request);

        $request->validate([
            'products' => ['required', 'array', 'min:1', 'max:'.self::MAX_PRODUCTS],
            'products.*.product_id' => ['required', 'integer', 'distinct'],
            'products.*.changes' => ['nullable', 'array:'.implode(',', EditableProduct::FIELDS)],
            'products.*.translations' => ['nullable', 'array:'.implode(',', Locale::values())],
            'products.*.translations.*' => ['array:'.implode(',', Product::TRANSLATABLE_FIELDS)],
            'products.*.translations.*.*' => ['nullable', 'string'],
        ], [
            'products.*.changes.array' => 'Only these fields can be changed: '.implode(', ', EditableProduct::FIELDS).'.',
        ]);

        /** @var list<array{product_id: int, changes?: array<string, mixed>|null, translations?: array<string, array<string, string|null>>|null}> $entries */
        $entries = array_values((array) $request->get('products'));

        $products = $this->updatableProducts(
            $request,
            $organization,
            array_map(fn (array $entry): int => (int) $entry['product_id'], $entries),
            'products',
        )->keyBy('id');

        /** @var User $user */
        $user = $request->user();

        $validated = [];
        $errors = [];

        foreach ($entries as $index => $entry) {
            $product = $products[(int) $entry['product_id']];
            $changes = (array) ($entry['changes'] ?? []);
            $translations = (array) ($entry['translations'] ?? []);

            if ($changes === [] && $translations === []) {
                $errors["products.{$index}"][] = "Product {$product->id}: give changes or translations.";

                continue;
            }

            try {
                $validated[$product->id] = EditableProduct::validate($product, $organization, $user, $changes, $translations, TranslationSource::Ai->value);
            } catch (ValidationException $exception) {
                foreach ($exception->errors() as $field => $messages) {
                    $key = str_starts_with($field, 'translations.') ? "products.{$index}.{$field}" : "products.{$index}.changes.{$field}";

                    foreach ($messages as $message) {
                        $errors[$key][] = "Product {$product->id}: {$message}";
                    }
                }
            }
        }

        if ($errors === []) {
            $errors = $this->clashingVersionNames($entries, $products, $validated);
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $updated = [];
        $unchanged = [];

        foreach ($validated as $productId => $attributes) {
            $changed = $this->saveChanges->handle($products[$productId], $attributes, $user, $organization);

            if ($changed === []) {
                $unchanged[] = $productId;
            } else {
                $updated[] = ['product_id' => $productId, 'changed' => array_keys($changed)];
            }
        }

        return Response::structured([
            'updated' => $updated,
            'unchanged' => $unchanged,
        ]);
    }

    /**
     * Refuse two versions of one product named the same by this call.
     *
     * Each product was checked against its versions as they stand, which
     * cannot see the name another entry of the same call gives a version.
     *
     * @param  list<array{product_id: int, changes?: array<string, mixed>|null, translations?: array<string, array<string, string|null>>|null}>  $entries
     * @param  Collection<int, Product>  $products
     * @param  array<int, array<string, mixed>>  $validated
     * @return array<string, list<string>>
     */
    protected function clashingVersionNames(array $entries, Collection $products, array $validated): array
    {
        $errors = [];
        $taken = [];

        foreach ($entries as $index => $entry) {
            $product = $products[(int) $entry['product_id']];
            $label = $validated[$product->id]['version_label'] ?? $product->version_label;

            if ($product->product_family_id === null || ! filled($label)) {
                continue;
            }

            $key = $product->product_family_id.'|'.Str::lower(trim((string) $label));

            if (isset($taken[$key])) {
                $errors["products.{$index}.changes.version_label"][] = "Product {$product->id}: product {$taken[$key]} is a version of the same product and would have this name too.";

                continue;
            }

            $taken[$key] = $product->id;
        }

        return $errors;
    }

    /**
     * Get the tool's input schema.
     *
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        $text = fn (string $description) => $schema->string()->description($description);

        return [
            'organization' => $schema->string()->description('The organization\'s slug, from list-organizations.')->required(),
            'products' => $schema->array()
                ->description('One entry per product to change.')
                ->items($schema->object([
                    'product_id' => $schema->integer()->description('The product, an id from list-products.')->required(),
                    'changes' => $schema->object([
                        'name' => $text('The product name.'),
                        'version_label' => $text('The name of this version, when the product has several.'),
                        'brand_id' => $schema->integer()->description('A brand from the product\'s brand_options in get-product-details, or null.'),
                        'product_category_id' => $schema->integer()->description('A category from category_options in get-product-details.'),
                        'product_template_id' => $schema->integer()->description('A template under the chosen category.'),
                        'ean' => $text('EAN/GTIN barcode: 8, 12, 13 or 14 digits.'),
                        'internal_article_number' => $text('Your article number.'),
                        'supplier_article_number' => $text('The supplier\'s article number.'),
                        'order_number' => $text('Order number.'),
                        'customs_tariff_number' => $text('Customs tariff number, 6 to 12 digits.'),
                        'country_of_origin' => $text('ISO 3166-1 alpha-2 country code, e.g. CN or DE.'),
                        'age_grading' => $text('Age grading, e.g. "3+".'),
                        'text_locale' => $schema->string()->enum(Locale::values())->description('The language the safety texts are written in.'),
                        'safety_notice' => $text('Safety notice.'),
                        'warning_text' => $text('Warning text.'),
                        'material_information' => $text('Material information.'),
                        'usage_restrictions' => $text('Usage restrictions.'),
                        'safety_instructions' => $text('Safety instructions.'),
                        'additional_notes' => $text('Additional notes.'),
                        'short_description' => $text('Short description.'),
                        'long_description' => $text('Long description.'),
                        'is_active' => $schema->boolean()->description('Whether the product is active.'),
                    ])->description('The fields to change. Fields left out are kept; null clears an optional field.'),
                    'translations' => $schema->object()->description('Translated safety texts by language code (de, fr, it, en), each an object of field => text.'),
                ]))
                ->max(self::MAX_PRODUCTS)
                ->required(),
        ];
    }
}
