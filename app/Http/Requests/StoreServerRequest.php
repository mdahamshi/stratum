<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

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
     * Get the validation error messages.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'ssh_key_id.exists' => __('The selected SSH key is invalid or inactive.'),
            'ssh_user.regex' => __('The SSH user must not be root. Stratum connects as a non-root user with docker group membership per the non-root posture (AGENTS.md rule 3).'),
        ];
    }

    /**
     * Shared field rules for creating and updating a Server.
     *
     * The `ssh_key_id` rule is scoped via a query-builder closure so the
     * ownership + active check lives in the rule list itself. Livewire
     * components validate against these rules directly and never invoke the
     * form request's `after()` hook, so on-check-after-validate would silently
     * accept another user's (or a revoked) key.
     *
     * @return array<string, mixed>
     */
    public static function serverRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'hostname' => ['required', 'string', 'max:255'],
            'ssh_port' => ['required', 'integer', 'between:1,65535'],
            'ssh_user' => [
                'required',
                'string',
                'max:255',
                'regex:/^(?!root$)/i',
            ],
            'ssh_key_id' => [
                'required',
                'integer',
                Rule::exists('user_ssh_keys', 'id')->where(function ($query): void {
                    $query->where('user_id', Auth::id())
                        ->where('is_active', true);
                }),
            ],
            'preferred_backup_destination_id' => [
                'nullable',
                'integer',
                Rule::exists('backup_destinations', 'id')->where(function ($query): void {
                    $query->where('user_id', Auth::id());
                }),
            ],
        ];
    }
}
