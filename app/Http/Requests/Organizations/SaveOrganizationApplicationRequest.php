<?php

namespace App\Http\Requests\Organizations;

use App\Enums\Country;
use App\Enums\LegalForm;
use App\Rules\SwissUid;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

/**
 * The company details a distributor applies with.
 *
 * The address and contact fields are the company profile's own, so they are
 * validated the same way and stay one set of columns: filling the
 * application in fills the profile in. Every field may be left empty while
 * the draft is saved; sending the application is what requires them.
 */
class SaveOrganizationApplicationRequest extends SaveOrganizationProfileRequest
{
    /**
     * The longest description of the business that is kept.
     */
    public const int MAX_DESCRIPTION_LENGTH = 2000;

    /**
     * Prepare the data for validation.
     *
     * A Swiss company number is written the way the register writes it,
     * however it was typed.
     */
    protected function prepareForValidation(): void
    {
        parent::prepareForValidation();

        if ($this->isSwiss() && filled($this->input('registration_number'))) {
            $this->merge(['registration_number' => SwissUid::format((string) $this->input('registration_number'))]);
        }
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            ...collect(parent::rules())->except(['production_countries', 'production_countries.*', 'public_visibility', 'public_visibility.*'])->all(),
            'legal_name' => ['nullable', 'string', 'max:255'],
            'legal_form' => ['nullable', Rule::enum(LegalForm::class)],
            'registration_number' => ['nullable', 'string', 'max:50', ...($this->isSwiss() ? [new SwissUid] : [])],
            'business_description' => ['nullable', 'string', 'max:'.self::MAX_DESCRIPTION_LENGTH],
        ];
    }

    /**
     * The attributes to save on the organization.
     *
     * @return array<string, mixed>
     */
    public function applicationAttributes(): array
    {
        return $this->validated();
    }

    /**
     * Determine if the company is registered in Switzerland.
     */
    protected function isSwiss(): bool
    {
        return $this->input('country') === Country::Switzerland->value;
    }

    /**
     * Get custom attributes for validator errors.
     *
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            ...parent::attributes(),
            'legal_name' => __('legal name'),
            'legal_form' => __('legal form'),
            'registration_number' => __('company number (UID)'),
            'represented_by' => __('authorised signatory'),
            'business_description' => __('what your company sells'),
        ];
    }
}
