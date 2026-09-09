---
paths:
  - 'resources/views/pages/**'
---

# Pages

## Open Flux modals from Livewire actions via wire:model binding
A plain `<flux:modal name="...">` does NOT open on its own — it only renders markup. To open it from a Livewire action, bind visibility to a bool property: `<flux:modal name="..." wire:model="showXModal" @close="closeXModal">`, set `$this->showXModal = true` in the action, and reset state in a `closeXModal()` handler. Do NOT rely on setting only an id/state property from `wire:click` to open a modal. This bug shipped once in the SSH Keys page (⚡ssh-keys.blade.php): view-public/revoke set state but the modal never appeared. Alternative triggers are `flux:modal.trigger name="..."` (Alpine, same page) or `Flux::modal('name')->show()` from the component.

## No trailing ?> after the HTML section of a Volt SFC
Volt full-page components (pages/*/⚡*.blade.php) must end at their closing `</section>` (or last Blade tag) with a newline — never a stray `?>`. A `?>` after the Blade HTML is emitted verbatim into the rendered page since no `<?php` encloses it. Only the file's single top `<?php ... ?>` PHP block is allowed. Other pages (classifications, servers, settings) don't have one; adding it caused a visible `?>` at the bottom of the backup-plans list.
