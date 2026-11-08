<?php

namespace App\Services\Verification;

use App\Enums\RestoreTestSubjectKind;
use App\Models\Application;
use Illuminate\Support\Collection;

final readonly class RestoreTestSubject
{
    /**
     * @param  Collection<int, Application>  $applications
     */
    public function __construct(
        public RestoreTestSubjectKind $kind,
        public string $key,
        public string $displayName,
        public Collection $applications,
        public int $size,
    ) {}
}
