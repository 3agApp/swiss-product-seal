<?php

namespace App\Http\Requests\Products;

use App\Models\Product;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Validator;

/**
 * A new version of a product: what it is called beside the product's name.
 *
 * The first time a product gets a second version, the one it already is
 * needs a name as well. Nothing can guess it -- the article on the shelf
 * may be the 2024 edition, or the third revision -- so it is asked for
 * rather than assumed to be the first.
 */
class StoreProductVersionRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     *
     * A new version is a new product, so whoever may create products in the
     * organization -- the distributor -- and may also edit the one it is
     * copied from.
     */
    public function authorize(): Response|bool
    {
        /** @var Product $product */
        $product = $this->route('product');

        /**
         * Inspected rather than asked, so a refusal from the plan arrives
         * with its reason.
         */
        $create = Gate::inspect('create', [Product::class, $this->route('current_organization')]);

        if ($create->denied()) {
            return $create;
        }

        return Gate::allows('update', $product);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'version_label' => ['required', 'string', 'max:100'],
            'current_version_label' => [$this->product()->version_label === null ? 'required' : 'exclude', 'string', 'max:100'],
        ];
    }

    /**
     * Get the "after" validation callables for the request.
     *
     * Two versions under one name could not be told apart anywhere they are
     * listed -- the switcher, the "shared with" note, the public page -- so
     * the new name must differ from every version's, the one being named in
     * this same request included. Compared without regard to case or the
     * spaces around it, the way a reader would compare them.
     *
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->hasAny(['version_label', 'current_version_label'])) {
                    return;
                }

                $label = (string) $this->input('version_label');
                $current = $this->product()->version_label ?? $this->input('current_version_label');

                $takenByCurrent = is_string($current) && Str::lower(trim($current)) === Str::lower(trim($label));

                if ($takenByCurrent || $this->product()->hasOtherVersionNamed($label)) {
                    $validator->errors()->add('version_label', __('Another version of this product already has this name.'));
                }
            },
        ];
    }

    /**
     * Get the name given to the version the product already is, when the
     * request had to ask for one.
     */
    public function currentVersionLabel(): ?string
    {
        $label = $this->validated('current_version_label');

        return filled($label) ? trim((string) $label) : null;
    }

    /**
     * Get the product the new version is copied from.
     */
    protected function product(): Product
    {
        /** @var Product $product */
        $product = $this->route('product');

        return $product;
    }

    /**
     * Get the custom validation messages.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'version_label.required' => __('Give the new version a name, such as "v2" or "2025".'),
            'current_version_label.required' => __('Name the version this product is now, such as "v1" or "2024".'),
        ];
    }
}
