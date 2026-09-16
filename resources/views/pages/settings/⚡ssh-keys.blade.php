<?php

use App\Enums\AuditAction;
use App\Enums\AuditResult;
use App\Models\Server;
use App\Models\User;
use App\Models\UserSshKey;
use App\Services\AuditLogger;
use App\Services\SshKeyGenerator;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('SSH Keys')] class extends Component {
    public string $label = '';

    /** @var array{private_key: string, public_key: string, key_fingerprint: string}|null */
    public ?array $newlyGenerated = null;

    public ?int $viewingKeyId = null;

    public ?int $revokingKeyId = null;

    public bool $showViewModal = false;

    public bool $showRevokeModal = false;

    /**
     * The current user's keypairs, newest first, including revoked ones.
     *
     * @return Collection<int, UserSshKey>
     */
    #[Computed]
    public function keys(): Collection
    {
        /** @var User $user */
        $user = Auth::user();

        return $user->sshKeys()
            ->withCount('servers')
            ->orderByDesc('id')
            ->get();
    }

    /**
     * Generate a new keypair for the current user.
     */
    public function generate(SshKeyGenerator $generator, AuditLogger $audit): void
    {
        $this->authorize('create', UserSshKey::class);

        $this->validate([
            'label' => ['required', 'string', 'max:255'],
        ]);

        $generated = $generator->generate();

        /** @var User $user */
        $user = Auth::user();

        $key = $user->sshKeys()->create([
            'label' => $this->label,
            'public_key' => $generated['public_key'],
            'private_key' => $generated['private_key'],
            'key_fingerprint' => $generated['key_fingerprint'],
            'is_active' => true,
        ]);

        $audit->record(
            AuditAction::SSH_KEY_GENERATE,
            AuditResult::SUCCESS,
            UserSshKey::class,
            $key->id,
            $key->label
        );

        $this->newlyGenerated = $generated;
        $this->label = '';

        unset($this->keys);
    }

    /**
     * Open the public-key viewer for an existing key.
     */
    public function viewPublic(int $keyId): void
    {
        $key = $this->keyOrFail($keyId);

        $this->authorize('view', $key);

        $this->viewingKeyId = $keyId;
        $this->showViewModal = true;
    }

    /**
     * Reset the public-key viewer state when the modal closes.
     */
    public function closeViewModal(): void
    {
        $this->showViewModal = false;
        $this->viewingKeyId = null;
    }

    /**
     * Open the revoke confirmation modal.
     */
    public function confirmRevoke(int $keyId): void
    {
        $key = $this->keyOrFail($keyId);

        $this->authorize('delete', $key);

        $this->revokingKeyId = $keyId;
        $this->showRevokeModal = true;
    }

    /**
     * Reset the revoke modal state when it closes.
     */
    public function closeRevokeModal(): void
    {
        $this->showRevokeModal = false;
        $this->revokingKeyId = null;
    }

    /**
     * Soft-revoke a key (is_active = false), unless a server still references it.
     */
    public function revoke(AuditLogger $audit): void
    {
        $key = $this->keyOrFail($this->revokingKeyId);

        $this->authorize('delete', $key);

        $dependents = $this->dependentServers($key);

        if ($dependents->isNotEmpty()) {
            $audit->record(
                AuditAction::SSH_KEY_REVOKE,
                AuditResult::FAILURE,
                UserSshKey::class,
                $key->id,
                $key->label
            );

            Flux::toast(
                variant: 'danger',
                text: __('This key is still in use by: '.$dependents->pluck('name')->join(', ').'. Reassign those servers to another key before revoking.'),
            );

            return;
        }

        $key->is_active = false;
        $key->save();

        $audit->record(
            AuditAction::SSH_KEY_REVOKE,
            AuditResult::SUCCESS,
            UserSshKey::class,
            $key->id,
            $key->label
        );

        Flux::toast(variant: 'success', text: __('SSH key revoked.'));

        $this->closeRevokeModal();

        unset($this->keys);
    }

    /**
     * The servers currently referencing a given key (blocked from revoke).
     *
     * @return Collection<int, Server>
     */
    protected function dependentServers(UserSshKey $key): Collection
    {
        return $key->servers()
            ->orderBy('name')
            ->get(['name', 'id']);
    }

    /**
     * Find a key owned by the current user by its id.
     *
     * The policy check still runs for the authz probe; this scoped query is the
     * data-level guarantee that a non-owner can never resolve another user's key.
     */
    protected function keyOrFail(int $keyId): UserSshKey
    {
        /** @var User $user */
        $user = Auth::user();

        $key = $user->sshKeys()->find($keyId);

        if ($key === null) {
            abort(404);
        }

        return $key;
    }
};
?>

<section class="w-full">
    <flux:breadcrumbs class="mb-4">
        <flux:breadcrumbs.item :href="route('profile.edit')" wire:navigate>{{ __('Settings') }}</flux:breadcrumbs.item>
        <flux:breadcrumbs.item>{{ __('SSH Keys') }}</flux:breadcrumbs.item>
    </flux:breadcrumbs>

    <flux:heading level="1" class="mb-2">{{ __('SSH Keys') }}</flux:heading>
    <flux:subheading>{{ __('Keypairs the app uses to connect to your servers') }}</flux:subheading>

    <div class="mt-8 w-full max-w-4xl space-y-8">
        <flux:card class="p-6">
            <flux:heading level="2" class="mb-1">{{ __('Generate a new key') }}</flux:heading>
            <flux:text class="mb-4">{{ __('The app creates the keypair — you only deploy the public key to each server.') }}</flux:text>

            <form wire:submit="generate" class="flex items-end gap-3">
                <flux:input wire:model="label" :label="__('Label')" placeholder="laptop, workstation, nas…" class="max-w-xs" required data-test="new-key-label" />

                <flux:button variant="primary" type="submit" loading="generate" data-test="generate-key">
                    {{ __('Generate') }}
                </flux:button>
            </form>

            @if ($newlyGenerated)
                <div class="mt-6 rounded-xl bg-zinc-50 p-5 dark:bg-zinc-900/60" data-test="generated-key-block">
                    <flux:heading level="3" class="mb-2">{{ __('Your new public key') }}</flux:heading>
                    <flux:text class="mb-4">
                        {{ __('Copy it and add it to ~/.ssh/authorized_keys on each server you want to manage with this key.') }}
                    </flux:text>

                    <div class="flex items-start gap-2">
                        <flux:text class="w-full flex-1 select-all break-all rounded-lg bg-white p-3 font-mono text-sm ring-1 ring-zinc-200 dark:bg-zinc-950 dark:ring-zinc-800" data-test="generated-public-key">
                            {{ $newlyGenerated['public_key'] }}
                        </flux:text>

                        <flux:button
                            variant="outline"
                            size="sm"
                            x-data="{ copied: false }"
                            x-on:click="navigator.clipboard.writeText(@js($newlyGenerated['public_key'])); copied = true"
                            data-test="copy-public-key"
                        >
                            <flux:icon.clipboard-document variant="mini" x-show="!copied" class="size-4" />
                            <flux:icon.clipboard-document-check variant="mini" x-show="copied" class="size-4 text-green-600" />
                            <span x-text="copied ? @js(__('Copied')) : @js(__('Copy'))">{{ __('Copy') }}</span>
                        </flux:button>
                    </div>

                    <flux:text class="mt-3 text-xs">
                        {{ __('Fingerprint:') }} {{ $newlyGenerated['key_fingerprint'] }}
                    </flux:text>
                </div>
            @endif
        </flux:card>

        <div class="overflow-hidden rounded-xl ring-1 ring-zinc-200 dark:ring-zinc-800">
            <flux:table>
                <flux:table.columns>
                    <flux:table.column>{{ __('Label') }}</flux:table.column>
                    <flux:table.column>{{ __('Fingerprint') }}</flux:table.column>
                    <flux:table.column>{{ __('Status') }}</flux:table.column>
                    <flux:table.column>{{ __('Created') }}</flux:table.column>
                    <flux:table.column align="end">{{ __('Actions') }}</flux:table.column>
                </flux:table.columns>

                <flux:table.rows>
                    @forelse ($this->keys as $key)
                        <flux:table.row :key="$key->id">
                            <flux:table.cell>{{ $key->label }}</flux:table.cell>
                            <flux:table.cell class="font-mono text-xs">{{ $key->key_fingerprint }}</flux:table.cell>
                            <flux:table.cell>
                                @if ($key->is_active)
                                    <flux:badge color="green">{{ __('Active') }}</flux:badge>
                                @else
                                    <flux:badge color="zinc">{{ __('Revoked') }}</flux:badge>
                                @endif
                            </flux:table.cell>
                            <flux:table.cell>{{ $key->created_at?->diffForHumans() }}</flux:table.cell>
                            <flux:table.cell align="end">
                                <div class="flex justify-end gap-1">
                                    <flux:button variant="ghost" size="sm" wire:click="viewPublic({{ $key->id }})" data-test="view-public-{{ $key->id }}">
                                        {{ __('View public') }}
                                    </flux:button>

                                    @if ($key->is_active)
                                        <flux:button variant="ghost" size="sm" wire:click="confirmRevoke({{ $key->id }})" data-test="revoke-trigger-{{ $key->id }}">
                                            {{ __('Revoke') }}
                                        </flux:button>
                                    @endif
                                </div>
                            </flux:table.cell>
                        </flux:table.row>
                    @empty
                        <flux:table.row>
                            <flux:table.cell colspan="5">{{ __('No SSH keys yet. Generate one to get started.') }}</flux:table.cell>
                        </flux:table.row>
                    @endforelse
                </flux:table.rows>
            </flux:table>
        </div>
    </div>

    <flux:modal name="view-public-key" class="max-w-2xl" wire:model="showViewModal" @close="closeViewModal">
        @if ($viewingKeyId !== null && ($viewingKey = $this->keys->firstWhere('id', $viewingKeyId)))
            <div class="space-y-4">
                <div>
                    <flux:heading size="lg">{{ __('Public key') }} — {{ $viewingKey->label }}</flux:heading>
                    <flux:subheading>{{ __('Add this to ~/.ssh/authorized_keys on each target server.') }}</flux:subheading>
                </div>

                <div class="flex items-start gap-2">
                    <flux:text class="w-full flex-1 select-all break-all rounded-lg bg-zinc-50 p-3 font-mono text-sm ring-1 ring-zinc-200 dark:bg-zinc-900 dark:ring-zinc-800" data-test="viewed-public-key">
                        {{ $viewingKey->public_key }}
                    </flux:text>

                    <flux:button
                        variant="outline"
                        size="sm"
                        x-data="{ copied: false }"
                        x-on:click="navigator.clipboard.writeText(@js($viewingKey->public_key)); copied = true"
                        data-test="copy-viewed-key"
                    >
                        <flux:icon.clipboard-document variant="mini" x-show="!copied" class="size-4" />
                        <flux:icon.clipboard-document-check variant="mini" x-show="copied" class="size-4 text-green-600" />
                        <span x-text="copied ? @js(__('Copied')) : @js(__('Copy'))">{{ __('Copy') }}</span>
                    </flux:button>
                </div>

                <div class="flex justify-end">
                    <flux:modal.close>
                        <flux:button variant="filled">{{ __('Close') }}</flux:button>
                    </flux:modal.close>
                </div>
            </div>
        @endif
    </flux:modal>

    <flux:modal name="confirm-key-revoke" class="max-w-lg" wire:model="showRevokeModal" @close="closeRevokeModal">
        @if ($revokingKeyId !== null && ($revokingKey = $this->keys->firstWhere('id', $revokingKeyId)))
            <form wire:submit="revoke" class="space-y-6">
                @php $dependents = $revokingKey->servers()->orderBy('name')->pluck('name'); @endphp

                <div>
                    <flux:heading size="lg">
                        @if ($dependents->isNotEmpty())
                            {{ __('Cannot revoke this key') }}
                        @else
                            {{ __('Revoke this key?') }}
                        @endif
                    </flux:heading>

                    @if ($dependents->isNotEmpty())
                        <flux:subheading class="mt-2">
                            {{ __('This key is still used by the following servers. Reassign those servers to a different key before revoking.') }}
                        </flux:subheading>

                        <div class="mt-4 space-y-1">
                            @foreach ($dependents as $name)
                                <flux:text class="flex items-center gap-2" data-test="dependent-server">
                                    <flux:icon.server-stack variant="mini" class="size-4 shrink-0 text-zinc-400" />
                                    {{ $name }}
                                </flux:text>
                            @endforeach
                        </div>
                    @else
                        <flux:subheading class="mt-2">
                            {{ __('The key will be revoked. Servers using it will no longer be able to authenticate until you assign them a new key. This only disables the key — it is not deleted.') }}
                        </flux:subheading>
                    @endif
                </div>

                <div class="flex justify-end space-x-2 rtl:space-x-reverse">
                    <flux:modal.close>
                        <flux:button variant="filled">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>

                    @if ($dependents->isEmpty())
                        <flux:button variant="danger" type="submit" loading="revoke" data-test="confirm-revoke-key">
                            {{ __('Revoke key') }}
                        </flux:button>
                    @endif
                </div>
            </form>
        @endif
    </flux:modal>
</section>