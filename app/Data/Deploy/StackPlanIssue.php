<?php

namespace App\Data\Deploy;

use App\Enums\StackPlanIssueKind;

readonly class StackPlanIssue
{
    public function __construct(
        public StackPlanIssueKind $kind,
        public string $message,
        public string $project,
        public ?string $volumeName = null,
        public ?string $service = null,
    ) {}
}
