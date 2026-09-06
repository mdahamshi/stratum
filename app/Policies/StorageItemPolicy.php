<?php

namespace App\Policies;

use App\Models\StorageItem;
use App\Models\User;

class StorageItemPolicy
{
    public function view(User $user, StorageItem $storageItem): bool
    {
        return $this->ownsServer($user, $storageItem);
    }

    public function update(User $user, StorageItem $storageItem): bool
    {
        return $this->ownsServer($user, $storageItem);
    }

    public function delete(User $user, StorageItem $storageItem): bool
    {
        return $this->ownsServer($user, $storageItem);
    }

    private function ownsServer(User $user, StorageItem $storageItem): bool
    {
        return $user->id === $storageItem->server?->user_id;
    }
}
