<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Validates the fields of an existing BackupDestination being updated.
 *
 * The field rules are the same as the create path: what a driver needs is a
 * property of the driver, not of whether the row is new. A caller that leaves
 * the stored credentials in place (the edit form's `keepSecrets`) is
 * responsible for not presenting them as required — the destination page does
 * that in its own validation array.
 */
class UpdateBackupDestinationRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return StoreBackupDestinationRequest::destinationRules();
    }

    /**
     * Get custom attributes for validator errors.
     *
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return (new StoreBackupDestinationRequest)->attributes();
    }
}
