<?php

namespace App\Services\Activity;

use App\Data\Activity\RunFeedItem;
use App\Enums\BackupStatus;
use App\Enums\DeploymentStatus;
use App\Enums\RestoreStatus;
use App\Enums\RunState;
use App\Enums\RunType;
use App\Enums\VerificationRunKind;
use App\Enums\VerificationRunStatus;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class RunFeed
{
    /**
     * @return LengthAwarePaginator<int, RunFeedItem>
     */
    public function page(User $user, ?RunType $type, ?RunState $state, int $perPage = 25): LengthAwarePaginator
    {
        $feed = DB::query()->fromSub($this->buildUnion($user), 'run_feed');

        if ($type !== null) {
            $feed->where('type', $type->value);
        }

        if ($state !== null) {
            $feed->where('state', $state->value);
        }

        $feed->orderBy('sort_at', 'desc')
            ->orderBy('type', 'asc')
            ->orderBy('id', 'desc');

        $paginator = $feed->paginate($perPage);

        return $paginator->through(fn (object $row): RunFeedItem => $this->mapRow($row));
    }

    public function inFlightCount(User $user): int
    {
        return (int) DB::query()
            ->fromSub($this->buildUnion($user), 'run_feed')
            ->where('state', RunState::IN_FLIGHT->value)
            ->count();
    }

    private function buildUnion(User $user): Builder
    {
        $backup = DB::table('backups as b')
            ->join('servers as s', 's.id', '=', 'b.server_id')
            ->join('backup_repositories as r', 'r.id', '=', 'b.repository_id')
            ->join('backup_destinations as d', 'd.id', '=', 'r.backup_destination_id')
            ->where('s.user_id', $user->id)
            ->select([
                DB::raw("'backup' as type"),
                'b.id as id',
                'b.server_id as server_id',
                's.name as server_name',
                'b.status as status',
                'b.progress_percent as progress_percent',
                'b.progress_bytes_done as progress_bytes_done',
                'b.progress_total_bytes as progress_total_bytes',
                'b.started_at as started_at',
                'b.completed_at as completed_at',
                'b.created_at as created_at',
                DB::raw('COALESCE(b.started_at, b.created_at) as sort_at'),
                DB::raw("CASE b.status WHEN 'queued' THEN 'in_flight' WHEN 'running' THEN 'in_flight' WHEN 'completed' THEN 'succeeded' WHEN 'failed' THEN 'failed' WHEN 'canceled' THEN 'canceled' END as state"),
                'd.name as destination_name',
                DB::raw('CAST(NULL AS text) as target_path'),
                DB::raw('CAST(NULL AS text) as verification_kind'),
                DB::raw('CAST(NULL AS text) as deployment_project'),
                DB::raw('CAST(NULL AS bigint) as deployment_restore_id'),
            ]);

        $restore = DB::table('restores as r')
            ->join('servers as s', 's.id', '=', 'r.server_id')
            ->where('s.user_id', $user->id)
            ->select([
                DB::raw("'restore' as type"),
                'r.id as id',
                'r.server_id as server_id',
                's.name as server_name',
                'r.status as status',
                'r.progress_percent as progress_percent',
                'r.progress_bytes_done as progress_bytes_done',
                'r.progress_total_bytes as progress_total_bytes',
                'r.started_at as started_at',
                'r.completed_at as completed_at',
                'r.created_at as created_at',
                DB::raw('COALESCE(r.started_at, r.created_at) as sort_at'),
                DB::raw("CASE r.status WHEN 'queued' THEN 'in_flight' WHEN 'running' THEN 'in_flight' WHEN 'completed' THEN 'succeeded' WHEN 'failed' THEN 'failed' END as state"),
                DB::raw('CAST(NULL AS text) as destination_name'),
                'r.target_path as target_path',
                DB::raw('CAST(NULL AS text) as verification_kind'),
                DB::raw('CAST(NULL AS text) as deployment_project'),
                DB::raw('CAST(NULL AS bigint) as deployment_restore_id'),
            ]);

        $verification = DB::table('verification_runs as v')
            ->join('servers as s', 's.id', '=', 'v.server_id')
            ->where('s.user_id', $user->id)
            ->select([
                DB::raw("'verification' as type"),
                'v.id as id',
                'v.server_id as server_id',
                's.name as server_name',
                'v.status as status',
                DB::raw('CAST(NULL AS double precision) as progress_percent'),
                DB::raw('CAST(NULL AS bigint) as progress_bytes_done'),
                DB::raw('CAST(NULL AS bigint) as progress_total_bytes'),
                'v.started_at as started_at',
                'v.completed_at as completed_at',
                'v.created_at as created_at',
                DB::raw('COALESCE(v.started_at, v.created_at) as sort_at'),
                DB::raw("CASE v.status WHEN 'queued' THEN 'in_flight' WHEN 'running' THEN 'in_flight' WHEN 'passed' THEN 'succeeded' WHEN 'failed' THEN 'failed' END as state"),
                DB::raw('CAST(NULL AS text) as destination_name'),
                DB::raw('CAST(NULL AS text) as target_path'),
                'v.kind as verification_kind',
                DB::raw('CAST(NULL AS text) as deployment_project'),
                DB::raw('CAST(NULL AS bigint) as deployment_restore_id'),
            ]);

        $deployment = DB::table('deployments as dep')
            ->join('restores as r', 'r.id', '=', 'dep.restore_id')
            ->join('servers as s', 's.id', '=', 'r.server_id')
            ->where('s.user_id', $user->id)
            ->where('dep.project', '!=', '__deployment__')
            ->whereNotNull('r.target_server_id')
            ->select([
                DB::raw("'deployment' as type"),
                'dep.id as id',
                'r.server_id as server_id',
                's.name as server_name',
                'dep.status as status',
                DB::raw('CAST(NULL AS double precision) as progress_percent'),
                DB::raw('CAST(NULL AS bigint) as progress_bytes_done'),
                DB::raw('CAST(NULL AS bigint) as progress_total_bytes'),
                'dep.started_at as started_at',
                'dep.completed_at as completed_at',
                'dep.created_at as created_at',
                DB::raw('COALESCE(dep.started_at, dep.created_at) as sort_at'),
                DB::raw("CASE dep.status WHEN 'pending' THEN 'in_flight' WHEN 'running' THEN 'in_flight' WHEN 'succeeded' THEN 'succeeded' WHEN 'failed' THEN 'failed' END as state"),
                DB::raw('CAST(NULL AS text) as destination_name'),
                DB::raw('CAST(NULL AS text) as target_path'),
                DB::raw('CAST(NULL AS text) as verification_kind'),
                'dep.project as deployment_project',
                'r.id as deployment_restore_id',
            ]);

        return $backup
            ->unionAll($restore)
            ->unionAll($verification)
            ->unionAll($deployment);
    }

    private function mapRow(object $row): RunFeedItem
    {
        $row = (array) $row;

        $type = RunType::from($row['type']);
        $state = RunState::from($row['state']);
        $serverId = (int) $row['server_id'];

        [$statusLabel, $badgeColor] = $this->statusLabelAndColor($type, (string) $row['status']);

        $title = '';
        $context = '';
        $progressPercent = null;
        $progressBytesDone = null;
        $progressTotalBytes = null;

        switch ($type) {
            case RunType::BACKUP:
                $title = __('Backup #:id', ['id' => $row['id']]);
                $context = (string) $row['destination_name'];
                $progressPercent = $row['progress_percent'] !== null ? (float) $row['progress_percent'] : null;
                $progressBytesDone = $row['progress_bytes_done'] !== null ? (int) $row['progress_bytes_done'] : null;
                $progressTotalBytes = $row['progress_total_bytes'] !== null ? (int) $row['progress_total_bytes'] : null;
                break;
            case RunType::RESTORE:
                $title = __('Restore #:id', ['id' => $row['id']]);
                $context = (string) $row['target_path'];
                $progressPercent = $row['progress_percent'] !== null ? (float) $row['progress_percent'] : null;
                $progressBytesDone = $row['progress_bytes_done'] !== null ? (int) $row['progress_bytes_done'] : null;
                $progressTotalBytes = $row['progress_total_bytes'] !== null ? (int) $row['progress_total_bytes'] : null;
                break;
            case RunType::VERIFICATION:
                $title = VerificationRunKind::from($row['verification_kind'])->label();
                $context = __('Run #:id', ['id' => $row['id']]);
                break;
            case RunType::DEPLOYMENT:
                $title = (string) $row['deployment_project'];
                $context = __('Restore #:id', ['id' => $row['deployment_restore_id']]);
                break;
        }

        $url = match ($type) {
            RunType::BACKUP => route('backups.destinations', ['tab' => 'history', 'backup' => (int) $row['id']]),
            RunType::RESTORE => route('restores.create', ['restore' => (int) $row['id']]),
            RunType::VERIFICATION => route('servers.verification', ['server' => $serverId, 'run' => (int) $row['id']]),
            RunType::DEPLOYMENT => route('servers.migrate', ['server' => $serverId, 'deployment' => (int) $row['id']]),
        };

        return new RunFeedItem(
            type: $type,
            id: (int) $row['id'],
            title: $title,
            context: $context,
            serverId: $serverId,
            serverName: (string) $row['server_name'],
            statusLabel: $statusLabel,
            badgeColor: $badgeColor,
            state: $state,
            progressPercent: $progressPercent,
            progressBytesDone: $progressBytesDone,
            progressTotalBytes: $progressTotalBytes,
            startedAt: $row['started_at'] !== null ? Carbon::parse($row['started_at']) : null,
            completedAt: $row['completed_at'] !== null ? Carbon::parse($row['completed_at']) : null,
            url: $url,
        );
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function statusLabelAndColor(RunType $type, string $status): array
    {
        return match ($type) {
            RunType::BACKUP => (function () use ($status): array {
                $s = BackupStatus::from($status);

                return [$s->label(), $s->badgeColor()];
            })(),
            RunType::RESTORE => (function () use ($status): array {
                $s = RestoreStatus::from($status);

                return [$s->label(), $s->badgeColor()];
            })(),
            RunType::VERIFICATION => (function () use ($status): array {
                $s = VerificationRunStatus::from($status);

                return [$s->label(), $s->badgeColor()];
            })(),
            RunType::DEPLOYMENT => (function () use ($status): array {
                $s = DeploymentStatus::from($status);

                return [$s->label(), $s->badgeColor()];
            })(),
        };
    }
}
