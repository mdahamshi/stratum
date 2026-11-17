# Classification Model

This is the core IP. Deterministic rules only — no ML in v1. Every classification carries a **data nature**, a **tier**, a **confidence score**, and a **reason string**. Never silently guess on data that matters.

## 0. Two separate questions

`data_nature` and `tier` answer different questions and neither one promotes or demotes the other:

```
data_nature  →  WHAT is this data?          (persistent / regeneratable / derived / not_backable / unresolved)
tier         →  HOW did we determine it,
                 and how sure are we?         (explicit / confident / likely / unknown)
```

Implementation: `app/Enums/DataNature.php`, `app/Enums/Tier.php`, `app/Enums/Policy.php`. Engine entry points `app/Services/ClassificationEngine.php` / `app/Services/ClassificationRunner.php`.

A path can be `DERIVED` + `CONFIDENT` (a Jellyfin transcode cache, matched by a curated rule) or `DERIVED` + `LIKELY` (something that merely looks cache-shaped). Same nature, different tier — and the tier alone still governs whether the user gets asked. `data_nature` is what the backup-policy step (see `backup-model.md`) reads to decide *how* to treat a match, not just *whether* to trust it.

### 0.1 Data nature values

| Value | Meaning | Default policy leaning |
|---|---|---|
| **PERSISTENT** | Original user data. Cannot be regenerated. | Always backed up, regardless of tier. |
| **REGENERATABLE** | Derived data that's genuinely costly to rebuild (CPU-hours, re-scan time, re-encoding). | Excludable, but the recommendation step should surface the rebuild cost rather than silently dropping it. |
| **DERIVED** | Derived data that's cheap and fast to rebuild. | Safe to exclude by default once tier allows it. |
| **NOT_BACKABLE** | Data that can never be backed up: device nodes, sockets, pipes, or single-file bind mounts (e.g. `/var/run/docker.sock`, `/etc/localtime`). Nothing copyable; including it would fail or waste the run. | Always EXCLUDE. |
| **UNRESOLVED** | No signal on what the data actually is. | Never defaults to any policy — always ASK. |

`NOT_BACKABLE` comes from a host fact gathered during discovery — a batched `stat -Lc '%F|%n'` probe (GNU coreutils) parsed on the Laravel side, never on the target host (`AGENTS.md` rule 2) — not from a curated app rule or a heuristic. It is a fact about the mount root's filesystem object type, recorded on the `StorageItem`.

This replaces treating everything disposable as a single undifferentiated "CACHE" bucket. A Jellyfin `/cache/transcodes` directory and an Immich thumbnail cache both *look* like cache, but one regenerates in seconds and the other can cost real time on a large library — collapsing them into one category loses that distinction right when it matters for the backup decision. `data_nature` is deliberately not called a fifth tier, and not merged into the tier enum — see §4 for why keeping escalation-style distinctions as separate fields rather than new tiers matters architecturally.

> **Naming note:** `DataNature::UNRESOLVED` is deliberately not named `UNKNOWN`, even though `Tier::UNKNOWN` exists. The two answer different questions — tier-`UNKNOWN` means "we don't know how confident to be," `data_nature`-`UNRESOLVED` means "we don't know what this is" — and giving them different names removes a bug surface (string comparisons, JSON payloads, log greps, enum casts) before any code is written against either one. `NOT_BACKABLE` is not `UNRESOLVED` — `UNRESOLVED` means *"we don't know what this is"* (a knowledge gap → ASK), while `NOT_BACKABLE` means *"we know exactly what this is, and it cannot be copied"* (a certainty → EXCLUDE).

Note that `data_nature`'s value is unaffected by whether a host is a Proxmox guest or anything else host-specific — see §4.

## 1. Tiers

| Tier | Meaning | Behavior |
|---|---|---|
| **EXPLICIT** | The user or app metadata declared the intent, or a hard host fact settles the data's nature (`NOT_BACKABLE`) | Final. Never asked again, never overridden by heuristics. |
| **CONFIDENT** | Known app + known path, matched against the curated rule table | Auto-classified, shown for review, not confirmation. |
| **LIKELY** | Heuristic pattern match, no specific app rule | Ask for confirmation on first backup; remember the answer per exact path afterward. |
| **UNKNOWN** | No rule fires | Always ask. Never auto-exclude. Logged — this is the growth mechanism for the rule table (Phase 13). |

> **LIKELY "remember" mechanism (decided 2026-09-06 — this sentence's *concrete*
> mechanism, not a tier-table change):** "remember the answer per exact path
> afterward" is a `UserClassificationCorrection` written when the user confirms a
> LIKELY row (`original_tier = Tier::LIKELY`, `data_nature` = the heuristic-
> assigned nature, `path_signature` via `PathSignatureBuilder`, keyed on
> `(user_id, path_signature)`). Step 2 of §3.1 then re-matches that path at
> EXPLICIT on every later run — a confirmed LIKELY settles out of LIKELY for
> good, and the plan-flip `DERIVED×LIKELY→ASK` → `EXPLICIT DERIVED→EXCLUDE`
> (`backup-model.md` §1) is the intended meaning of "the user said this is
> fine." No lighter-weight "confirmed" boolean on `Classification` was adopted:
> it has no read path that survives a frozen engine and a fresh classification
> row each run, so it would silently re-ask — a spec violation. Confirmation is
> the same write path (and epistemic weight) as resolving an UNKNOWN (§5); it is
> never merged toward the curated rule table (§6).

A confidence *number* is only ever a display detail within a tier — it never changes what the tier does. An adjustment can move a path within the 50–75% LIKELY band; it can't promote LIKELY to CONFIDENT. Only an actual rule match does that.

Implementation: confidence nudges within a tier live in `app/Services/Classification/WithinTierConfidenceAdjuster.php`.

## 2. Signal sources, in priority order

### 2.1 EXPLICIT — user- or app-declared metadata

Checked first, before any rule table lookup. Both signals are **host facts, gathered
during storage discovery** — never read on demand by the classifier. The docker label
arrives on `Application.metadata.labels` (discovery step 1); the `.backup-policy` file
is read into `StorageItem.backup_policy_declaration` by discovery step 4 (see
`build-order.md` 1.4). Classification reads these like it reads `is_tmpfs`; it never
SSHs to re-derive them.

- Docker Compose volume label convention: `labels: { backup: "none" | "daily" | "hourly" | "weekly" }`
- A `.backup-policy` file at the volume root (`persistent` / `cache`)

If either is present, classification is settled at tier EXPLICIT with 100% confidence.
This also doubles as a self-service escape hatch for users whose stack isn't in the curated app table.

#### Docker `backup` label → `data_nature` (confirmed mapping)

Each value reasoned through — the cadence values are *not* a new axis, and the label
never maps directly to a policy. It feeds `data_nature`; the policy is still the pure
`(data_nature, tier)` function at plan-build time (`backup-model.md` §1):

| Label value | What the user is saying | `data_nature` | Policy (via resolver) | Rationale |
|---|---|---|---|---|
| `none` | "This volume is disposable — don't back it up." | DERIVED | EXCLUDE | An explicit opt-out of backup is the user declaring the data rebuildable. Mapping it to REGENERATABLE would surface a rebuild-cost REVIEW and contradict their stated choice; `none` → DERIVED → EXCLUDE respects declared intent. |
| `hourly` | "This data matters and needs frequent protection." | PERSISTENT | REQUIRED | A cadence value is the user asserting the data is original and must be kept. |
| `daily` | "This data matters." (the common default) | PERSISTENT | REQUIRED | Same assertion as `hourly`. |
| `weekly` | "This data matters; a slower cadence is fine." | PERSISTENT | REQUIRED | Same assertion as `hourly`. |

The specific cadence (`hourly`/`daily`/`weekly`) is a schedule hint, not a nature — the
frozen model has no per-item schedule concept, and v1's plan step only needs in/out.
All three collapse to PERSISTENT. Only `none` maps to DERIVED, and nothing maps to
REGENERATABLE: a user who marks a genuinely expensive-to-rebuild volume `none` is
signalling a contradiction on purpose, and the label's contract is "backup disposition —
keep or don't," so their explicit opt-out wins. This is a *user-made* decision, which is
why it sits at EXPLICIT rather than the heuristic's LIKELY (§2.3) — the distinction is
intent, not just pattern.

Even though `hourly`/`daily`/`weekly` collapse to PERSISTENT for classification, the
specific cadence value is schedule signal that costs nothing to keep and would matter if
per-item scheduling is ever added. Each `BackupPlan` carries its own schedule
configuration (`backup-model.md` §3.1): `schedule_enabled`, `schedule_cron`, and
`schedule_timezone` are per-plan, not global. The EXPLICIT matcher should therefore
preserve the raw label value **non-functionally**, e.g. folded into
`BackupPlanItem.reason` as `EXPLICIT via docker label: hourly` — never quietly
discarded, and never promoted to a functional input.

#### `.backup-policy` file → `data_nature`

| Declaration | What the user is saying | `data_nature` | Policy (via resolver) |
|---|---|---|---|
| `persistent` | "Keep this data." | PERSISTENT | REQUIRED |
| `cache` | "Dispose of this data." | DERIVED | EXCLUDE |

`StorageItem.backup_policy_declaration` is a single nullable string column — presence
is `IS NOT NULL`, no separate boolean. The raw (trimmed) file content is recorded as-is;
only the two recognized values above fire the EXPLICIT signal. Unrecognized content is
stored but treated as no signal, so the path falls through to §3.1's later steps rather
than being guessed at.

#### Host fact: `mount_scope` → `shared_remote` | `local`

Detected during discovery from `findmnt` fstype: `nfs`, `nfs4`, `cifs`, `smb2`/`smb3`, `9p`, `virtiofs`, `fuse.sshfs` → `shared_remote`; the exporting host's own ZFS dataset stays `local`. Like `is_tmpfs`, `mount_scope` never sets `data_nature` or `tier` by itself; its policy consumption is defined in `backup-model.md` §1. A failed or empty `findmnt` table fails the scan (ConnectionProbe throws `ConnectionProbeFailedException`) instead of being treated as "no mounts"; mounts are never silently classified `local` on an unreadable mount table. An `autofs` automounter trigger is ignored when a real mount shares its target; the real fstype decides.

### 2.2 CONFIDENT — curated app table

Hand-written rules for 18 distinct apps (19 keys — `immich` and `immich-server`
share one rule set), matched via detected image name + known path:

```
Databases:   PostgreSQL, MySQL/MariaDB, MongoDB, Redis
Media:       Jellyfin, Plex, Immich
Self-host:   Nextcloud, Vaultwarden, Ghost, WordPress, n8n, Gitea
*arr stack:  Sonarr, Radarr, Prowlarr, qBittorrent
```

> **Dev infra is NOT in the curated table.** `node_modules/.cache`, `.next/cache`,
> and build caches are covered by the generic disposable-pattern heuristics at
> **LIKELY** tier (`§2.3`), which resolves to **ASK** at plan-build time
> (`backup-model.md §1`) — never a silent auto-exclude. Deliberately not authored
> as curated CONFIDENT rules: ASK is the safer direction (it never silently
> excludes), and the correction loop (`UserClassificationCorrection`, `§3.1`) is
> the intended path to a confident answer for these paths.

Confidence within this tier scales with match specificity:

- Exact known path for a positively-identified app (including a trailing `*` over its subpaths, e.g. `/config` or `/data*` on a detected app) → 95–99%
- Broader partial/pattern match within a known app's directory tree (e.g. a subpath pattern such as `/data/thumbs*`) → 85–94%

Example:
```
/cache
Data nature: DERIVED
Tier: CONFIDENT
Confidence: 98%
Reason: Known Jellyfin cache path
```

Curated rules should assign `data_nature` explicitly per path, not infer it — e.g. the Jellyfin curated rule set marks `/cache/transcodes` as `DERIVED` (cheap to rebuild), while an app whose derived data is expensive to regenerate (large-library thumbnail or ML-embedding caches, for instance) should be curated as `REGENERATABLE` instead. This is a per-rule authoring decision, same curate-don't-crowdsource discipline as the rules themselves.

### 2.3 LIKELY — generic heuristic patterns

No app identified, but the path/name matches a known disposable-data pattern:

```
cache, tmp, .cache, node_modules, __pycache__, build, .next/cache
```

The `cache` pattern is matched case-insensitively as a substring of any path
segment (so `docker-cache`, `mycache_data`, and `Cache` all fire); the other
six patterns keep strict full-segment equality, and `.next/cache` stays a
two-segment sequence. A false positive only surfaces an ASK prompt at
plan-build time — DERIVED + LIKELY resolves to ASK (backup-model.md §1) —
never a silent exclusion.

or the mount type itself is `tmpfs` (ephemeral by construction — Docker never persists it across container removal, so it's a strong independent signal).

Base confidence 50–75%, always surfaced for one-time confirmation.

### 2.4 UNKNOWN — no signal

```
/data/foo
Data nature: UNRESOLVED
Tier: UNKNOWN
Confidence: 0
[Mark as persistent] [Mark as regeneratable] [Mark as derived]
```

Confidence here is informational only (how close it came to tripping a heuristic) — it never gates behavior. A value of 0 is the honest "no signal" display value; any non-zero percentage would be fabricated. UNKNOWN always asks, and a user resolving an UNKNOWN now picks a `data_nature`, not just a binary persistent/cache split — see §5 for how that answer gets logged.

## 3. Corroborating and conflicting signals (adjustments within a tier)

These nudge confidence up or down inside the assigned tier — they never promote or demote a tier:

- **Corroborating:** many small, frequently-modified files under a path matching a cache-like pattern → confidence up within LIKELY.
- **User correction, personal scope:** if a user has already answered an UNKNOWN the same way for an identical path signature on a different host they manage, treat it as an EXPLICIT-tier rule *for that user's account only*. This is still deterministic and curated, not crowdsourced (crowdsourcing across users is explicitly deferred — see roadmap backlog). See §3.1 for where this lives and how it's looked up.

### 3.1 Where personal corrections live — `UserClassificationCorrection`, not the curated rule table

`config/classification_rules.php` (§6) is deploy-time, developer-authored, version-controlled config — it ships with the app and is effectively read-only at runtime. User corrections are the opposite: runtime data, written by users during normal use, queried on every classification run, and scoped per-account. Extending the rule table with a `user_id` would blur a config table and a user-data table together; instead this is its own model:

```
UserClassificationCorrection
├── user_id
├── path_signature                        (app_slug + normalized relative path — not a raw
│                                           absolute path, since those won't match across hosts)
├── data_nature
├── source_classification_resolution_id   (FK → the Classification row being corrected —
                                            the original UNKNOWN answer per §5, or the
                                            LIKELY/CONFIDENT row being confirmed/overridden)
```

`path_signature` needs real normalization to be useful — matching on raw absolute path only works if the same host reappears, which defeats the point. The signature should be built from the detected app slug (when one exists) plus a normalized relative path (e.g. strip container-instance-specific prefixes), so a correction made on one Jellyfin host applies to the next Jellyfin host the same user connects, not just the same literal path string.

Resolution order becomes:

```
0. EXPLICIT   — NOT_BACKABLE host fact (device/socket/pipe/single-file bind mount)  (host fact)
1. EXPLICIT   — app-declared metadata (docker label / .backup-policy file)          §2.1
2. EXPLICIT   — this user's own UserClassificationCorrection, scoped                §3.1
                 to their account, matched on path_signature
3. CONFIDENT  — curated config rule table (config/classification_rules.php)        §2.2
4. LIKELY     — generic heuristic pattern                                           §2.3
5. UNKNOWN    — no signal, always ask                                               §2.4
```

Implementation: one matcher class per resolution step, in resolution order — `app/Services/Classification/NotBackablePathMatcher.php` (host fact), `app/Services/Classification/ExplicitMetadataMatcher.php` (§2.1), `app/Services/Classification/UserClassificationCorrectionLookupMatcher.php` (§3.1), `app/Services/Classification/CuratedRuleMatcher.php` (§2.2), `app/Services/Classification/HeuristicPatternMatcher.php` (§2.3), `app/Services/Classification/UnknownFallbackMatcher.php` (§2.4). `app/Services/ClassificationEngine.php` calls them in order (and `app/Services/ClassificationRunner.php` persists the result); `app/Services/PathSignatureBuilder.php` builds `path_signature`.

A personal correction sits at EXPLICIT tier once matched — the user already resolved this exact shape of path once, so it isn't re-asked — but it is never merged into, or promoted toward, the shared curated table automatically. Promotion from logged corrections into `config/classification_rules.php` (§6) stays a manual, reviewed step you take across accounts, not something the app does on its own; if that stopped being true, personal corrections would function as backdoor crowdsourcing, which is explicitly deferred (see roadmap backlog).

## 4. Host-context escalation (Phase 4.5 dependency)

Section 4.3 specifically, since this is where classification hands off to the Disk Layout Advisor.

Classifying a path as CACHE is necessary but not sufficient to trigger the Proxmox advisory — that also depends on a host-level fact gathered once during connection (see `architecture.md`):

```
IF path.data_nature IN (DERIVED, REGENERATABLE)
   AND host.is_proxmox_guest == true
   AND path.disk == vzdump_included_disk
THEN flag path for Disk Layout Advisor
```

Important distinction: neither a path's `data_nature` nor its tier/confidence is affected by whether the host happens to be a Proxmox guest — a `DERIVED` path is exactly as confidently `DERIVED` either way. What changes is only whether the classification *triggers a downstream advisory*. Keep this as a separate escalation check, not a new confidence tier and not a new `data_nature` value — conflating either would make the classification model harder to reason about and harder for a competitor... and for you, six months from now... to audit. The escalation condition in v1 reads on `data_nature IN (DERIVED, REGENERATABLE)`, not on a single collapsed CACHE value.

Implementation: `app/Services/DiskLayout/EscalationResolver.php` evaluates the §4 flag; `app/Services/DiskLayout/ScriptGenerator.php` produces the reviewable scripts (see `backup-model.md` §5).

## 5. What gets logged

Every UNKNOWN resolution (user picks persistent / regeneratable / derived) is logged with: path, size, mount type, host OS/app context, the `data_nature` the user chose, and the tier the engine assigned before the user corrected it. This log is the raw material for expanding the curated rule table over time — not a v1 dependency, but the schema should support it from day one so nothing is lost during beta.

## 6. Where the rule table lives (v1)

The curated ~25-app rule table is a versioned config/seeder shipped inside the Laravel app (e.g. `config/classification_rules.php`), not an externally-published knowledge base with its own schema and contribution pipeline. Externalizing it — separate repo, YAML schema, community PR flow — is exactly the kind of infrastructure the roadmap says to defer until a concrete need forces it (same standard applied to the Go agent in `architecture.md`). Revisit only once community contribution is a real, active need, not before.

Implementation: `config/classification_rules.php` (curated table) + `app/Services/Classification/CuratedRuleMatcher.php` (§2.2 lookup). Personal corrections: `app/Models/UserClassificationCorrection.php`.

### Rule schema (v1)

Each rule entry in `config/classification_rules.php` carries:

- `match` (string) — exact path or glob (`*`) tested against the mount path.
- `data_nature` (DataNature) — assigned explicitly per path, never inferred.
- `tier` (Tier) — always `CONFIDENT` for the curated table.
- `confidence` (int, 85–99) — display detail within the tier.
- `reason` (string) — human-readable audit reason.
- `exclude_subpaths` (optional list of `{path, reason}`) — subpaths of the matched
  mount that are excluded from the backup. They are resolved to host paths on the
  plan item and passed to restic as `--exclude`; they are subpaths, not separate
  plan items. Example (Immich): the `/data` rule carries
  `exclude_subpaths => [['path' => 'thumbs', 'reason' => 'Generated thumbnails — costly to rebuild on a large library']]`.
