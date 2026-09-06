<?php

use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Servers')] class extends Component {
    //
};
?>

<section class="w-full">
    <flux:heading level="1" class="mb-2">{{ __('Servers') }}</flux:heading>
    <flux:subheading>{{ __('Guard the hosts you back up and recover') }}</flux:subheading>

    <div class="mt-8 flex flex-col items-center justify-center rounded-xl border border-dashed border-zinc-300 px-6 py-16 text-center dark:border-zinc-700">
        <flux:icon.server-stack variant="solid" class="size-10 text-zinc-400 dark:text-zinc-500" />

        <flux:heading level="2" class="mt-4">{{ __('No servers yet') }}</flux:heading>

        <flux:text class="mt-2 max-w-sm">
            {{ __('Add your first server to start classifying its storage, planning backups, and verifying recovery.') }}
        </flux:text>

        <flux:button as="div" variant="primary" class="mt-6 cursor-pointer" data-test="add-first-server">
            <flux:icon.plus variant="mini" />
            {{ __('Add your first server') }}
        </flux:button>
    </div>
</section>
