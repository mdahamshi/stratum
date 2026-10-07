<?php

use App\Enums\BackupStatus;
use App\Enums\Tier;
use App\Models\Backup;
use App\Models\BackupPlan;
use App\Models\Server;
use App\Models\StorageItem;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;
use Illuminate\Support\Collection;

new #[Title('Dashboard')] class extends Component
{
    /**
     * Total number of servers owned by the authenticated user.
     *
     * @return int
     */
    #[Computed]
    public function serverCount(): int
    {
        return Server::where('user_id', Auth::id())->count();
    }

    /**
     * The most recent backup run for the authenticated user's servers, scoped to the tenant.
     *
     * @return Backup|null
     */
    #[Computed]
    public function lastBackup(): ?Backup
    {
        return Backup::whereHas('server', function ($query): void {
            $query->where('user_id', Auth::id());
        })
            ->latest('started_at')
            ->first();
    }

    /**
     * Status and relative time of the most recent backup run.
     *
     * @return string
     */
    public function lastBackupStatus(): string
    {
        if (! $this->lastBackup) {
            return __('never');
        }

        $status = $this->lastBackup->status?->label() ?? 'unknown';

        if ($this->lastBackup->started_at) {
            return $status.' '.$this->lastBackup->started_at->diffForHumans();
        }

        return $status;
    }

    /**
     * Count of storage items whose tier is UNKNOWN, scoped to the viewing user's tenant.
     *
     * @return int
     */
    #[Computed]
    public function unknownTierCount(): int
    {
        return StorageItem::whereHas('server', function ($query): void {
            $query->where('user_id', Auth::id());
        })
            ->whereHas('classifications', function ($query): void {
                $query->where('tier', Tier::UNKNOWN->value);
            })
            ->distinct()
            ->count();
    }

    /**
     * Count of backup plans currently blocked from finalization, scoped to the viewing user's tenant.
     *
     * @return int
     */
    #[Computed]
    public function blockedPlanCount(): int
    {
        return BackupPlan::whereHas('server', function ($query): void {
            $query->where('user_id', Auth::id());
        })
            ->whereNotNull('blocked_reason')
            ->count();
    }
};
?>

<section class="w-full">
    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
        <a href="{{ route('servers.index') }}" class="block">
            <x-stat-card
                title="Servers"
                description="Total server count"
                value="{{ $this->serverCount }}"
            />
        </a>

        <a href="{{ route('plans.index') }}" class="block">
            <x-stat-card
                title="Last backup run"
                description="Status"
                value="{{ $this->lastBackupStatus() }}"
            />
        </a>

        <a href="{{ route('classifications.index') }}" class="block">
            <x-stat-card
                title="UNKNOWN-tier storage items"
                description="Items blocking plan finalization"
                value="{{ $this->unknownTierCount }}"
            />
        </a>

        <a href="{{ route('plans.index') }}" class="block">
            <x-stat-card
                title="Blocked plans"
                description="Plans blocked from finalization"
                value="{{ $this->blockedPlanCount }}"
            />
        </a>
    </div>
</section>