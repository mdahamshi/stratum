<?php

namespace App\Http\Requests;

use App\Enums\BackupDriver;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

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
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'driver' => ['required', 'string', Rule::in(array_column(BackupDriver::cases(), 'value'))],
            'endpoint' => ['nullable', 'string', 'max:255'],
            'bucket' => ['nullable', 'string', 'max:255'],
            'region' => ['nullable', 'string', 'max:255'],
            'access_key' => ['nullable', 'string'],
            'secret_key' => ['nullable', 'string'],
            'repository' => ['nullable', 'string', 'max:255'],
            'repository_password' => ['nullable', 'string'],
            'keep_daily' => ['nullable', 'integer', 'min:0', 'max:366'],
            'keep_weekly' => ['nullable', 'integer', 'min:0', 'max:52'],
            'keep_monthly' => ['nullable', 'integer', 'min:0', 'max:12'],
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
            'name' => 'name',
            'driver' => 'driver',
            'endpoint' => 'endpoint',
            'bucket' => 'bucket',
            'region' => 'region',
            'access_key' => 'access key',
            'secret_key' => 'secret key',
            'repository' => 'repository',
            'repository_password' => 'repository password',
            'keep_daily' => 'keep daily',
            'keep_weekly' => 'keep weekly',
            'keep_monthly' => 'keep monthly',
        ];
    }
}
