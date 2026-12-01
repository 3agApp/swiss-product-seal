<?php

namespace App\Http\Requests\Products;

use App\Models\Product;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Other versions of the product to file one of its papers against too.
 */
class LinkProductDocumentRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     *
     * Each version picked is checked again by the controller: may the user
     * edit that one as well.
     */
    public function authorize(): bool
    {
        return Gate::allows('update', $this->route('product'));
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * Only the product's own versions: a paper is never shared with a
     * product that is not one of them, which is also what keeps it inside
     * the organization.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        /** @var Product $product */
        $product = $this->route('product');

        return [
            'product_ids' => ['required', 'array', 'min:1'],
            'product_ids.*' => ['integer', 'distinct', Rule::in($product->otherVersions()->modelKeys())],
        ];
    }

    /**
     * Get the custom validation messages.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'product_ids.required' => __('Choose at least one version.'),
            'product_ids.*.in' => __('Documents can only be shared between versions of the same product.'),
        ];
    }

    /**
     * Get the versions that were picked.
     *
     * @return list<int>
     */
    public function productIds(): array
    {
        return array_values(array_map('intval', (array) $this->validated('product_ids')));
    }
}
