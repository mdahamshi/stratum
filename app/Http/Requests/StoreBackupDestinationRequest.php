<?php

namespace App\Http\Requests;

use App\Enums\BackupDriver;
use App\Rules\RelativePath;
use App\Rules\RetentionSetNotAllZero;
use App\Services\Backup\Drivers\DriverRegistry;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Fluent;
use Illuminate\Validation\Rule;

/**
 * Validates the fields of a new BackupDestination before it is saved.
 *
 * Which fields are required is a property of the driver, not of the form:
 * App\Services\Backup\ResticRepository::build() can only produce a working
 * repository URL and environment for a destination whose bucket, credentials and
 * repository password are present, and it silently falls back to the AWS
 * endpoint when the endpoint is blank. So the required set is expressed per
 * driver rather than as a blanket `required` on every column.
 */
class StoreBackupDestinationRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('path_prefix') && is_string($this->input('path_prefix'))) {
            $this->merge(['path_prefix' => trim($this->input('path_prefix'), '/')]);
        }
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return self::destinationRules();
    }

    /**
     * Shared field rules for creating and updating a BackupDestination.
     *
     * Every required field here is one ResticRepository::build() reads without a
     * usable default: the bucket (both URL builders), the access key and secret
     * key (the AWS or B2 credentials are only emitted when non-blank) and the
     * repository password (RESTIC_PASSWORD is only emitted when non-blank, and
     * restic refuses to run without it). `repository` and `region` stay optional
     * because build() never requires them.
     *
     * @return array<string, mixed>
     */
    public static function destinationRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'driver' => ['required', 'string', Rule::in(array_column(BackupDriver::cases(), 'value'))],
            'endpoint' => Rule::when(
                fn (Fluent $input): bool => self::requiresEndpoint($input->driver ?? null),
                ['required', 'string', 'max:255'],
                ['nullable', 'string', 'max:255'],
            ),
            'bucket' => ['required', 'string', 'max:255'],
            'region' => ['nullable', 'string', 'max:255'],
            'access_key' => ['required', 'string'],
            'secret_key' => ['required', 'string'],
            'path_prefix' => ['nullable', 'string', 'max:255', new RelativePath],
            'keep_daily' => ['nullable', 'integer', 'min:0', 'max:366', new RetentionSetNotAllZero('keep_daily', 'keep_weekly', 'keep_monthly')],
            'keep_weekly' => ['nullable', 'integer', 'min:0', 'max:52'],
            'keep_monthly' => ['nullable', 'integer', 'min:0', 'max:12'],
        ];
    }

    /**
     * CamelCase rule set shared by the destinations page and the server
     * create/edit inline destination modals.
     *
     * Mirrors destinationRules() but keyed by the Livewire component's
     * camelCase property names, and toggles the credential fields between
     * required (create) and nullable (edit, blank = keep current).
     *
     * @return array<string, mixed>
     */
    public static function livewireRules(?string $driver, bool $isCreating = true): array
    {
        $credentials = $isCreating ? ['required', 'string'] : ['nullable', 'string'];

        return [
            'name' => ['required', 'string', 'max:255'],
            'driver' => ['required', 'string', Rule::in(BackupDriver::cases())],
            'endpoint' => self::requiresEndpoint($driver)
                ? ['required', 'string', 'max:255']
                : ['nullable', 'string', 'max:255'],
            'bucket' => ['required', 'string', 'max:255'],
            'region' => ['nullable', 'string', 'max:255'],
            'accessKey' => $credentials,
            'secretKey' => $credentials,
            'path_prefix' => ['nullable', 'string', 'max:255', new RelativePath],
            'keep_daily' => ['nullable', 'integer', 'min:0', 'max:366', new RetentionSetNotAllZero('keep_daily', 'keep_weekly', 'keep_monthly')],
            'keep_weekly' => ['nullable', 'integer', 'min:0', 'max:52'],
            'keep_monthly' => ['nullable', 'integer', 'min:0', 'max:12'],
        ];
    }

    /**
     * Whether a driver needs an explicit endpoint to build a working repository.
     *
     * buildS3RepositoryUrl() falls back to the AWS endpoint when the field is
     * blank, so AWS S3 may omit it — but that same fallback would silently point
     * R2, Wasabi, MinIO and Hetzner at AWS. buildB2RepositoryUrl() never reads the
     * field at all, because a b2 repository is `b2:<bucket>:<path>`.
     */
    public static function requiresEndpoint(?string $driver): bool
    {
        $case = BackupDriver::tryFrom($driver ?? '');

        if ($case === null) {
            return false;
        }

        return DriverRegistry::for($case)->requiresEndpoint();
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
            'path_prefix' => 'path prefix',
            'keep_daily' => 'keep daily',
            'keep_weekly' => 'keep weekly',
            'keep_monthly' => 'keep monthly',
        ];
    }
}
