<?php

namespace App\Livewire\Concerns;

/**
 * @phpstan-ignore trait.unused
 */
trait InteractsWithPublicKeyModal
{
    public ?int $viewingKeyId = null;

    public bool $showViewModal = false;

    /**
     * Open the public-key viewer for a key from the caller's activeKeys.
     * The settings page passes a keyId per row; the server forms read $this->ssh_key_id.
     * Both are absorbed by this single signature: if $keyId is provided, use it;
     * otherwise fall back to $this->ssh_key_id.
     */
    public function viewPublic(?int $keyId = null): void
    {
        $id = $keyId ?? (isset($this->ssh_key_id) ? (int) $this->ssh_key_id : null);

        if ($id === null) {
            return;
        }

        $key = $this->activeKeys->firstWhere('id', $id);

        if ($key === null) {
            return;
        }

        $this->authorize('view', $key);

        $this->viewingKeyId = $key->id;
        $this->showViewModal = true;
    }

    public function closeViewModal(): void
    {
        $this->showViewModal = false;
        $this->viewingKeyId = null;
    }
}
