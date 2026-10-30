<?php

namespace App\Data\Activity;

use App\Enums\RunState;
use App\Enums\RunType;
use Illuminate\Support\Carbon;

readonly class RunFeedItem
{
    public function __construct(
        public RunType $type,
        public int $id,
        public string $title,
        public string $context,
        public int $serverId,
        public string $serverName,
        public string $statusLabel,
        public string $badgeColor,
        public RunState $state,
        public ?float $progressPercent,
        public ?int $progressBytesDone,
        public ?int $progressTotalBytes,
        public ?Carbon $startedAt,
        public ?Carbon $completedAt,
        public string $url,
    ) {}

    public function isInFlight(): bool
    {
        return $this->state === RunState::IN_FLIGHT;
    }
}
