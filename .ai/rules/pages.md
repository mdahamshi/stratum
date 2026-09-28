---
paths:
  - 'resources/views/pages/**'
---

# Pages

## Open Flux modals from Livewire actions via wire:model binding
A plain `<flux:modal name="...">` does NOT open on its own — it only renders markup. To open it from a Livewire action, bind visibility to a bool property: `<flux:modal name="..." wire:model="showXModal" @close="closeXModal">`, set `$this->showXModal = true` in the action, and reset state in a `closeXModal()` handler. Do NOT rely on setting only an id/state property from `wire:click` to open a modal. This bug shipped once in the SSH Keys page (⚡ssh-keys.blade.php): view-public/revoke set state but the modal never appeared. Alternative triggers are `flux:modal.trigger name="..."` (Alpine, same page) or `Flux::modal('name')->show()` from the component.

## Flux button icons: use the icon= prop on wire:click buttons
Flux button slots wrap content in a `<span>` during loading, and the Tailwind preflight rule `svg{display:block}` causes slot icons to stack above the label. To fix this, use the `icon=` prop instead of slot icons on `wire:click` buttons — the icon becomes a direct child of `<button>`.

**Safe button types (slot icons OK):**
- `:href` buttons (navigate away)
- `flux:modal.trigger` buttons
- `x-on:click` buttons

**8 buttons shipped with slot icons (now fixed via `icon=` prop):**
- `classifications/⚡index: Re-classify` — `icon=arrow-path`, `variant=outline`, `size=xs`
- `servers/⚡show: Re-scan` — `icon=arrow-path`, `variant=primary`
- `servers/⚡show: Accept new host key` — `icon=key`, `variant=outline`
- `servers/⚡show: Retry scan` — `icon=arrow-path`, `variant=danger`, `size=sm`
- `plans/⚡index: Run backup now` — `icon=play`, `variant=primary`
- `backups/⚡destinations: Add Destination` — `icon=plus`, `variant=primary`
- `backups/⚡destinations: Add your first destination` — `icon=plus`, `variant=primary`
- `servers/⚡verification: Run verification now` — `icon=play`, `variant=primary`

**Never use slot icons on `wire:click` buttons** — always use the `icon=` prop instead.

- **Buttons: variant & size hierarchy** — `ui-foundations.md` "Buttons: variant & size hierarchy"

## No trailing ?> after the HTML section of a Volt SFC
Volt full-page components (pages/*/⚡*.blade.php) must end at their closing `</section>` (or last Blade tag) with a newline — never a stray `?>`. A `?>` after the Blade HTML is emitted verbatim into the rendered page since no `<?php` encloses it. Only the file's single top `<?php ... ?>` PHP block is allowed. Other pages (classifications, servers, settings) don't have one; adding it caused a visible `?>` at the bottom of the backup-plans list.
