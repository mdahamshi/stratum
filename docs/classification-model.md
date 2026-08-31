# Classification Model

This is the core IP. Deterministic rules only — no ML in v1. Every classification carries a **classification value**, a **tier**, a **confidence score**, and a **reason string**. Never silently guess on data that matters.

## 0. Two separate concepts: classification vs. tier

These answer different questions and must not be collapsed into one field:

```
classification  →  WHAT the data is        (PERSISTENT / CACHE / UNKNOWN)
tier            →  HOW SURE we are,
                    and how we got there    (EXPLICIT / CONFIDENT / LIKELY / UNKNOWN)
```

A path is always both. For example:

```
classification: CACHE
tier: CONFIDENT
confidence: 98
reason: Known Jellyfin cache path
```

or:

```
classification: CACHE
tier: LIKELY
confidence: 72
reason: Generic cache directory pattern
```

Both enums happen to include a value literally named `UNKNOWN` — `classification: UNKNOWN` ("we don't know what this data is") and `tier: UNKNOWN` ("no rule fired"). In practice a path with `tier: UNKNOWN` will also have `classification: UNKNOWN`, since there's no rule to have determined anything else — but they are still two distinct fields, not one collapsed value, and implementation should use two separate enums (e.g. `ClassificationValue::UNKNOWN` and `ClassificationTier::UNKNOWN`) so the two can never be silently confused in code.

## 1. Tiers

| Tier | Meaning | Behavior |
|---|---|---|
| **EXPLICIT** | User (or the app itself, via metadata) has directly declared intent | Final. Never asked again, never overridden by heuristics. |
| **CONFIDENT** | Known app + known path, matched against the curated rule table | Auto-classified, shown for review, not confirmation. |
| **LIKELY** | Heuristic pattern match, no specific app rule | Ask for confirmation on first backup; remember the answer per exact path afterward. |
| **UNKNOWN** | No rule fires | Always ask. Never auto-exclude. Logged — this is the growth mechanism for the rule table (Phase 13). |

A confidence *number* is only ever a display detail within a tier — it never changes what the tier does, and it never changes the classification value either. An adjustment can move a path from 85% to 95% LIKELY; it can't promote LIKELY to CONFIDENT, and it can't flip CACHE to PERSISTENT. Only an actual rule match does either of those.

## 2. Signal sources, in priority order

### 2.1 EXPLICIT — user- or app-declared metadata

Checked first, before any rule table lookup:

- Docker Compose volume label convention: `labels: { backup: "none" | "daily" | "hourly" | "weekly" }`
- A `.backup-policy` file at the volume root (`persistent` / `cache`)

If either is present, `tier` is settled at EXPLICIT with 100% confidence, and `classification` is set directly from the declared value. This also doubles as a self-service escape hatch for users whose stack isn't in the curated app table.

### 2.2 CONFIDENT — curated app table

Hand-written rules for ~25 apps, matched via detected image/process name + known path:

```
Databases:   PostgreSQL, MySQL/MariaDB, MongoDB, Redis
Media:       Jellyfin, Plex, Immich
Self-host:   Nextcloud, Vaultwarden, Ghost, WordPress, n8n, Gitea
*arr stack:  Sonarr, Radarr, Prowlarr, qBittorrent
Dev infra:   node_modules/.cache, .next/cache, build caches
```

Confidence within this tier scales with match specificity:

- Exact known path for a positively-identified app (e.g. `/config` on a detected Jellyfin container) → 95–99%
- Partial/pattern match within a known app's directory tree → 85–94%

Example:
```
/cache
Classification: CACHE
Tier: CONFIDENT
Confidence: 98%
Reason: Known Jellyfin cache path
```

### 2.3 LIKELY — generic heuristic patterns

No app identified, but the path/name matches a known disposable-data pattern:

```
cache, tmp, .cache, node_modules, __pycache__, build, .next/cache
```

or the mount type itself is `tmpfs` (ephemeral by construction — Docker never persists it across container removal, so it's a strong independent signal).

A LIKELY-tier match always produces `classification: CACHE` in v1 — the heuristic patterns above only exist to detect disposable data, not persistent data. Base confidence 50–75%, always surfaced for one-time confirmation.

### 2.4 UNKNOWN — no signal

```
/data/foo
Classification: UNKNOWN
Tier: UNKNOWN
Confidence: 42%
[Mark as persistent] [Mark as cache]
```

Confidence here is informational only (how close it came to tripping a heuristic) — it never gates behavior. `tier: UNKNOWN` always asks, and the user's answer sets `classification` directly (PERSISTENT or CACHE), which in turn settles `tier` at EXPLICIT for that exact path going forward.

## 3. Corroborating and conflicting signals (adjustments within a tier)

These nudge confidence up or down inside the assigned tier — they never promote or demote a tier, and never change the classification value:

- **Corroborating:** many small, frequently-modified files under a path matching a cache-like pattern → confidence up within LIKELY.
- **Conflicting / anomaly flag:** a path matched by a CONFIDENT rule (e.g. expected to be a "hot" cache) shows zero growth over 30 days → don't silently override the rule, but surface a warning on the classification review screen. This is a flag, not a reclassification.
- **User correction, personal scope:** if a user has already answered an UNKNOWN the same way for an identical path signature on a different host they manage, treat it as an EXPLICIT-tier rule *for that user's account only*. This is still deterministic and curated, not crowdsourced (crowdsourcing across users is explicitly deferred — see roadmap backlog). See `domain-model.md` §8 for how this is represented as a `ClassificationRule` scoped to a `user_id`, distinct from the global curated table.

## 4. Host-context escalation (Phase 4.5 dependency)

Section 4.3 specifically, since this is where classification hands off to the Disk Layout Advisor.

`classification: CACHE` is necessary but not sufficient to trigger the Proxmox advisory — that also depends on a host-level fact gathered once during connection (see `architecture.md`):

```
IF storageItem.classification == CACHE
   AND host.is_proxmox_guest == true
   AND storageItem.disk == vzdump_included_disk
THEN generate a DiskLayoutAdvisory for this path
```

Important distinction: neither `classification` nor `tier`/confidence is affected by whether the host happens to be a Proxmox guest — a CACHE path is exactly as confidently CACHE either way. What changes is only whether the classification *triggers a downstream advisory record* (see `domain-model.md` §17 for the `DiskLayoutAdvisory` entity this produces). Keep this as a separate escalation check, not a new tier and not a new classification value — conflating either would make the classification model harder to reason about and harder for a competitor... and for you, six months from now... to audit.

## 5. What gets logged

Every UNKNOWN resolution (user picks persistent/cache) is logged with: path, size, mount type, host OS/app context, the classification the user chose, and the tier the engine assigned before the user corrected it. This log is the raw material for expanding the curated rule table over time — not a v1 dependency, but the schema should support it from day one so nothing is lost during beta. See `domain-model.md` §9 for the `ClassificationResolution` entity that persists this.
