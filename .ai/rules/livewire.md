---
paths:
  - 'resources/views/pages/**, resources/views/components/**, app/Livewire/**'
---

# Livewire

## One shared in-flight ops indicator — never hand-rolled spinners
Any UI surface that starts or displays a long-running server operation (scan/discovery, backup, restore, verification, integrity) renders the shared component resources/views/components/ops/in-flight.blade.php: wire:poll self-refresh wrapper owned by the page + the component's spinning flux:icon.arrow-path and status badge. Do not hand-roll inline wire:loading spinners for these surfaces; extend the component's props instead. Introduced task-154 (user directive 2026-10-15, after restore/backup runs showed no start feedback).
