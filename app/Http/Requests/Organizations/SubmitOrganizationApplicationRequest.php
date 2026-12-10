<?php

namespace App\Http\Requests\Organizations;

use App\Models\Organization;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Sending a distributor's application, signed.
 *
 * The application has to be complete before the declaration means anything,
 * so a missing detail or document refuses the signature along with it.
 */
class SubmitOrganizationApplicationRequest extends FormRequest
{
    /**
     * Determine if the user may send the application.
     *
     * Decided before validating, so somebody who may not send it is not
     * told what it is missing.
     */
    public function authorize(): bool
    {
        /** @var Organization $organization */
        $organization = $this->route('organization');

        return $this->user()?->can('editApplication', $organization) ?? false;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'declaration_accepted' => ['accepted'],
            'signer_name' => ['required', 'string', 'max:255'],
            'signer_role' => ['required', 'string', 'max:255'],
        ];
    }

    /**
     * Get the "after" validation callables for the request.
     *
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                /** @var Organization $organization */
                $organization = $this->route('organization');

                if ($organization->missingApplicationDetails() !== []) {
                    $validator->errors()->add('application', __('Fill in every company detail before you send the application.'));
                }

                if ($organization->missingApplicationDocuments() !== []) {
                    $validator->errors()->add('documents', __('Upload every required document before you send the application.'));
                }
            },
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
            'declaration_accepted.accepted' => __('Confirm the declaration to send the application.'),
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
            'signer_name' => __('full name'),
            'signer_role' => __('role in the company'),
        ];
    }
}
