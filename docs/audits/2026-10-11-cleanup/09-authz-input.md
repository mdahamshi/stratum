# Audit 09 — Authorization & input handling

## Method and searches

Scope: **authorization-then-data-access and client-input validation across every
Livewire action method and every controller** in the app. The hunt covers (a) `authorize`
before read/mutate on every action and computed, (b) the 16c class of bug — ownership
scoping missing on an id-bearing public property that the client can rewrite and that a
computed/blade-inline query then resolves, (c) client-updatable public properties whose
values reach `fill`/`update`/mass assignment, (d) over-broad `#[Fillable]` reachable from
validated input, (e) unvalidated request input, and (f) Form Request usage versus the
`.ai/rules/laravel.md` convention (Form Requests / ownership-scoped rules).

Read-only: no production or test file was edited. `git status --porcelain` is clean apart
from this file.

Dedupe: `.scratch/phase-14a|14b|14c-findings.md`, `.scratch/test-audit-2026-10-08.md`,
`docs/build-order/phase-16-post-audit-improvements.md`, `phase-17-engineering-review-remediation.md`,
`phase-18-backup-pipeline-review.md`, and `docs/audits/2026-10-11-cleanup/08-execution-seams.md`
(**AUD-08-07** — `ssh_user` free-text root acceptance is recorded there and is referenced,
not re-litigated). The shipped **16c** fix (restore-page read-side IDOR) is covered by
`tests/Feature/RestoresCreatePageTest.php:410` and is treated as the *baseline pattern this
audit sweeps for siblings* — it is not itself a finding. The known-open **`Restore::$fillable`
wide `target_path`** (`app/Models/Restore.php:29-40`) is referenced below, not re-reported
(narrowing it is already tracked).

Searches run:

1. **Component inventory** — globbed every `resources/views/pages/**/⚡*.blade.php`
   (single-file Livewire 4 components) plus `app/Livewire/**`; mapped each to its route
   (`routes/web.php`, `routes/settings.php`, middleware `auth,verified`).
2. **Action-method sweep** — every public/protected method of every component checked:
   is there an `authorize` before the first touch of a model, and does resolution of
   every id-bearing argument/property stay inside the owning tenant.
3. **16c sweep** — every public scalar id property (`serverId`, `backupId`,
   `targetServerId`, `bulkResolveServerId`, `bulkResolveClassificationIds`,
   `testServerId`, `viewingKeyId`, `revokingKeyId`, `deletingPasskeyId`,
   `selectedDestinationId`, `selectedPool`, `expandedServerIds`, …) traced from the
   blade binding through to the query, checking owner scoping.
4. **Fillable / mass-assignment sweep** — every `->create(`/`->update(`/`->fill(` in the
   components cross-checked against the model `#[Fillable]` lists and the validated field
   set actually reaching them (Server, Restore, BackupDestination, UserSshKey).
5. **Rule/resolution sweep** — every call site of `authorize(` in components cross-read
   against `app/Policies/*` (verified below: all ownership-based, several transitive via
   `server.user_id`, `RestorePolicy` also checks `target_server_id`'s owner).
6. **Tamper-surface ruling** — verified against the Livewire 4 runtime that
   `public Server $server` **model** props (servers/show, migrate, edit, verification)
   are **not** client-rewritable: snapshots are HMAC-SHA256'd with `app('encrypter')->getKey()`
   (`vendor/livewire/livewire/src/Mechanisms/HandleComponents/Checksum.php` — `generate()`/
   `verify()`, the latter rate-limited to 10 failures/600s), `ModelSynth::hydrate` resolves
   model identity only from checksummed snapshot meta, and `ModelSynth::set` throws. So a
   mount-time `authorize` covers a model prop's whole lifetime; **the 16c surface is scalar
   props**, which `->set(...)`/`wire:model` can rewrite. `#[Locked]` is used on the settings
   stack (`security.blade.php:29-41`, `two-factor-setup-modal`, `recovery-codes`) and is the
   codebase's own pattern for server-owned scalar state.
7. **Dedupe probe** — greps for `bulkResolve`, `selectedPool`, `ScriptGenerator` across
   `.scratch/` and `docs/`; neither finding below is reported anywhere in the dedupe set
   (`backup-model.md` §5 documents verbatim pool embedding as a design fact, not an audit).

Marked **checked-clean**: `servers/⚡index`, `⚡create`, `⚡edit`, `⚡show`, `⚡migrate`,
`⚡verification`; `classifications/⚡index` (except AUD-09-01); `plans/⚡index`;
`backups/⚡destinations`; `restores/⚡create`; `metrics/⚡index`; `alerts/⚡index`;
`dashboard/⚡index`; `settings/⚡profile`, `⚡security`, `⚡two-factor-setup-modal`,
`⚡ssh-keys`, `⚡audit-log`, `⚡appearance`, `⚡delete-user-form`, `⚡delete-user-modal`,
`two-factor/⚡recovery-codes`; `app/Livewire/Actions/Logout`;
`app/Livewire/Concerns/InteractsWithPublicKeyModal` (resolves via active keys then
`authorize('view', $key)`).

---

## Findings

**AUD-09-01 · MUST-FIX · 16c-class authorization (ownership scoping on id-bearing props) ·
`resources/views/pages/classifications/⚡index.blade.php:432-453, 1315-1325` · evidence ·
impact · proposed fix · S · none · VERIFIED**

- **Evidence.** `bulkResolveClassificationIds` (public array, line 38) and
  `bulkResolveServerId` (public `?int`, line 39) are client-settable scalars. The four
  single-resolve actions (`resolveUnknown`, `confirmLikely`, `overrideConfident`,
  `overrideLikely`) each `findOrFail($id)` then `authorize('update', $classification)`
  (e.g. `:363`), so foreign ids 403. The bulk action authorizes only the **server**
  (`:439`) and then fetches classifications by `whereIn('id', $this->bulkResolveClassificationIds)`
  with **no** ownership predicate (`:449-453`, only `tier`/`data_nature` filters), feeding
  `writeCorrection()` which persists an attacker-owned correction row keyed on the foreign
  item's `path_signature` with `source_classification_resolution_id` set to the foreign
  classification id (`:509-529`). Separately, the bulk-resolve modal is rendered by a
  blade-inline `Server::with('storageItems.classifications')->find($this->bulkResolveServerId)`
  (`:1317`) with no owner check, gated only by client-settable `showBulkResolveModal`.
  This is the exact sibling of the shipped 16c restore-page read-side IDOR, on a page that
  already authorizes every single-resolve path against the same `ClassificationPolicy`.
- **Impact.** Cross-user read of another tenant's UNRESOLVED classification metadata
  (mount path, application, size; `:1341-1347`) rendered into the attacker's modal, and the
  same rows' `path_signature`/`id` copied into the attacker's persistent Resolution Log
  (`:1253-1275`). No cross-user mutation (corrections are always written under
  `Auth::id()`), but a tenant-gap data exposure on the 16c class that already shipped a fix
  elsewhere.
- **Proposed fix.** Derive the batch from the authorized server instead of trusting the
  client list: in `bulkResolveUnresolved`, resolve ids via
  `$server->storageItems()->…`/`whereHas('storageItem.server', fn($q) => $q->whereKey($server->id))`,
  and replace the blade-inline `Server::find` with a `#[Computed]` that scopes
  `storage_item_id` to the authorized server (per-row `authorize('view', $classification)`,
  mirroring the single-resolve paths). If the client list must stay for UX, intersect it
  with the authorized server's own classification ids.

**AUD-09-02 · SHOULD-FIX · input validation (unvalidated client input into a generated,
persisted shell script) · `resources/views/pages/servers/⚡show.blade.php:333,385,915,929`
→ `app/Services/DiskLayout/ScriptGenerator.php:88-103,179,215-219` · evidence · impact ·
proposed fix · S · none · VERIFIED (mechanism) / LIKELY (impact)**

- **Evidence.** `selectedPool` is a public array (`:35`) written by a disabled-until-non-empty
  free-text `wire:model.live="selectedPool.{{ $advisory->id }}"` (`:929`) and a dropdown;
  the only validation anywhere is *non-empty* (`:937`). `$storagePool = $this->selectedPool[$advisoryId]`
  (`:333`, `:385`) flows unvalidated into `ScriptGenerator::generate()` and is `str_replace`'d
  **verbatim** into the hypervisor script — inside the `VOLID="__POOL__:…"` assignment
  (`ScriptGenerator.php:179`), inside `echo "…"` strings (`:167,175,184,186-187`), and into
  the `__INPUT_DOC__` comment block (`:88-103`, `:215-217`). No `escapeshellarg`, no charset
  rule; the result is persisted to `advisory.host_script_content`/`guest_script_content`
  (`⚡show.blade.php:343,395`), which the owner later reviews and executes on the Proxmox
  host. `backup-model.md` §5 documents the verbatim embedding as a design fact.
- **Impact.** A crafted pool string (e.g. `local-lvm"\ncurl …|sh`) breaks out of the string
  context and injects arbitrary shell into a script the user runs interactively and likely
  as root on the PVE host — the account owner attacking their own host ("self-inflicted"),
  but the payload is *persisted and re-displayable*, so a stored latent payload can survive
  into a later run/paste. Not a cross-user channel, hence SHOULD-FIX; it is still unvalidated
  untrusted input entering a persisted, root-run artifact.
- **Proposed fix.** Validate the pool against Proxmox's own pool-name charset
  (`regex:/^[a-zA-Z0-9_][a-zA-Z0-9._\/-]*$/`) at the input boundary and/or single-quote the
  `__POOL__` interpolations with `'` escaping in the template.

---

## Referenced, not re-reported

- **AUD-08-07** (`ssh_user` accepts `root`) — recorded in audit-08; the same
  `StoreServerRequest` rules live at `app/Http/Requests/StoreServerRequest.php:…serverRules()`.
- **16c** (restore-page read-side IDOR) — shipped; regression test `RestoresCreatePageTest.php:410`.
  This audit swept the other pages for the same shape and found it only at **AUD-09-01**.
- **`Restore::$fillable` `target_path` narrowing** — restores `confirmRestore` builds the
  path server-side (`RestoreRunner::buildTargetPath`) and writes it with an explicit
  `->update(['target_path' => …])` (`⚡create.blade.php:302`), never `fill(`, so the wide
  fillable is unreachable from the client today; the narrow remains hygiene, not a live hole.
- **Form Request `authorize() => true`** — all four requests return `true`
  (`Store/UpdateServerRequest`, `Store/UpdateBackupDestinationRequest`), but none is invoked
  as a route-level HTTP validator: components use them only for `rules()`/`attributes()`
  (e.g. `⚡destinations.blade.php:93-96,130-153`) after an explicit `authorize('create'|'update')`.
  No controller route exists. If a Form Request is ever wired to a real controller endpoint,
  its `authorize()` becomes a foot-gun — worth a future convention note, not a current finding.

Clean-path inventory (checked, no findings): all action methods on the eight pages above
re-authorize before use and resolve id-bearing state inside the owning tenant
(`connectedServers`/`destinations` `auth`+status-scoped computeds, `targetServers` owned-set,
restores `selectedBackup` scoped to the selected server's own backups, plans
`selectedDestinationId` owner-gated at `⚡plans/index.blade.php:292`, ssh-keys
`keyOrFail` owner-scoped `$user->sshKeys()->find()` with 404 on miss, passkeys ids resolved
via `auth()->user()->passkeys()` under `#[Locked]`, profile/security writes own user only);
policies are uniformly ownership-based (`ServerPolicy`, `ClassificationPolicy` transitive via
`storageItem.server.user_id`, `RestorePolicy` also validates the target server's owner).

## Summary

Two findings: one **MUST-FIX** (AUD-09-01, a 16c-class cross-user metadata read on the
classifications bulk-resolve path — the only sibling of the shipped restore-page IDOR found
on any page) and one **SHOULD-FIX** (AUD-09-02, unvalidated pool input persisted verbatim
into a generated, root-run shell script). Twenty-one livewire pages/components, four Form
Requests, and all sixteen policies were checked; the rest of the surface is clean, with the
three referenced items above noted rather than re-reported.