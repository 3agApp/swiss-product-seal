<?php

namespace App\Http\Requests\Organizations;

use App\Enums\OrganizationDocumentType;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * One paper filed with a distributor's application.
 */
class SaveOrganizationDocumentRequest extends FormRequest
{
    /**
     * The largest file accepted, in kilobytes.
     */
    public const int MAX_KILOBYTES = 10240;

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'type' => ['required', Rule::enum(OrganizationDocumentType::class)],
            'file' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:'.self::MAX_KILOBYTES],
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
            'file.mimes' => __('Upload a PDF or a photo (JPG, PNG or WebP).'),
            'file.max' => __('The file may not be larger than 10 MB.'),
        ];
    }

    /**
     * Get custom attributes for validator errors.
     *
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'type' => __('kind of document'),
            'file' => __('file'),
        ];
    }
}
