<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Validates the fields of a new Server before it is saved.
 *
 * Field validation only — the SSH connectivity check (which must pass before a
 * Server row is persisted) is a separate step performed by the caller after
 * this request authorizes, because a failed connection is a distinct
 * user-facing outcome from a validation error, not a 422 field error.
 */
class StoreServerRequest extends FormRequest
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
        return self::serverRules();
    }

    /**
     * Shared field rules for creating and updating a Server.
     *
     * @return array<string, mixed>
     */
    public static function serverRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'hostname' => ['required', 'string', 'max:255'],
            'ssh_port' => ['required', 'integer', 'between:1,65535'],
            'ssh_user' => ['required', 'string', 'max:255'],
            'ssh_key' => ['nullable', 'string'],
        ];
    }
}
