<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Validates the fields of an existing Server being updated.
 *
 * Field validation only. The connectivity check is skipped on edit when the SSH
 * key is unchanged (re-verifying would require a live connection the user may
 * not want to trigger just to rename a host); it is re-run only when the
 * key/host/port/user actually change, so a credential typo does not silently
 * break the next probe.
 */
class UpdateServerRequest extends FormRequest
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
        return StoreServerRequest::serverRules();
    }

    /**
     * Get the validation error messages.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return (new StoreServerRequest)->messages();
    }
}
