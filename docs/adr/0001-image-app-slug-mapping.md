# ADR 0001: Stable image to app slug mapping for curated rules

## Per-key table: curated keys, official image repositories, and slug from `imageSlug()`

`ContainerMountParser::imageSlug()` (app/Services/StorageDiscovery/ContainerMountParser.php:90-96) takes the repository part before `:` or `@`, explodes by `/`, and returns the last segment. The table below lists every key in `config/classification_rules.php` (19 keys total), a common/official image repository for that app, and the slug `imageSlug()` derives from that repository.

| Curated key (config) | Common/official image repository (example) | Slug from `imageSlug()` | Notes |
|---------------------|-------------------------------------------|--------------------------|-------|
| `jellyfin` | `jellyfin/jellyfin` (or `lscr.io/linuxserver/jellyfin`) | `jellyfin` | Matches (last segment). |
| `immich` | `ghcr.io/immich-app/immich-server` | `immich-server` | **Mismatch** vs key `immich` (key `immich-server` also exists). |
| `immich-server` | `ghcr.io/immich-app/immich-server` | `immich-server` | Matches. |
| `postgres` | `library/postgres` (or `postgres`) | `postgres` | Matches. |
| `mysql` | `library/mysql` (or `mysql`) | `mysql` | Matches. |
| `mariadb` | `library/mariadb` (or `mariadb`) | `mariadb` | Matches. |
| `mongo` | `library/mongo` (or `mongo`) | `mongo` | Matches. |
| `redis` | `library/redis` (or `redis`) | `redis` | Matches. |
| `plex` | `plexinc/pms-docker` | `pms-docker` | **Mismatch** vs key `plex`. |
| `nextcloud` | `library/nextcloud` (or `nextcloud`) | `nextcloud` | Matches. |
| `vaultwarden` | `vaultwarden/server` | `server` | **Mismatch** vs key `vaultwarden`. |
| `ghost` | `library/ghost` (or `ghost`) | `ghost` | Matches. |
| `wordpress` | `library/wordpress` (or `wordpress`) | `wordpress` | Matches. |
| `n8n` | `n8nio/n8n` | `n8n` | Matches. |
| `gitea` | `gitea/gitea` | `gitea` | Matches. |
| `sonarr` | `lscr.io/linuxserver/sonarr` (or `linuxserver/sonarr`) | `sonarr` | Matches. |
| `radarr` | `lscr.io/linuxserver/radarr` (or `linuxserver/radarr`) | `radarr` | Matches. |
| `prowlarr` | `lscr.io/linuxserver/prowlarr` (or `linuxserver/prowlarr`) | `prowlarr` | Matches. |
| `qbittorrent` | `qbittorrentofficial/qbittorrent-nox` (official) / `linuxserver/qbittorrent` variants | `qbittorrent-nox` (official) / `qbittorrent` (linuxserver) | **Mismatch risk** vs key `qbittorrent` when using the official image whose repo basename is `qbittorrent-nox`. |

## Confirmed mismatches

The following real image names fail to map to their curated keys under the current `imageSlug()` behavior (last-segment of repo):

| Image reference | Derived slug (`imageSlug()`) | Expected curated key | Impact |
|-----------------|----------------------------|---------------------|--------|
| `ghcr.io/immich-app/immich-server` | `immich-server` | `immich` (and `immich-server` exists as a separate key) | Current curated table includes both `immich` and `immich-server` keys pointing to the same ruleset, but lookup must hit the correct key. The basename matches `immich-server` key; relying only on last-segment is fragile across naming conventions. |
| `plexinc/pms-docker` | `pms-docker` | `plex` | No rule key `pms-docker` exists; curated rules for Plex live under key `plex`. |
| `vaultwarden/server` | `server` | `vaultwarden` | No rule key `server` exists; curated rules for Vaultwarden live under key `vaultwarden`. |
| Official qBittorrent image (e.g. `qbittorrentofficial/qbittorrent-nox`) | `qbittorrent-nox` | `qbittorrent` | Curated rules live under key `qbittorrent`; the official repo basename is `qbittorrent-nox` (mismatch). Linuxserver image `linuxserver/qbittorrent` gives `qbittorrent` (matches). |

## Three candidate strategies

### Strategy 1: Per-key safe aliases inside the curated table
**What changes:**
- Extend `config/classification_rules.php` so each curated app key can accept aliases (e.g. add `'aliases' => ['pms-docker', ...]` per key, or duplicate the rule array under alias keys like `immich` already duplicates to `immich-server`).
- Rule lookup would try the derived slug first, then check any aliases defined on matching keys (or build a reverse index from alias → key at load time).
- Keep curated rules version-controlled and in-repo per the existing discipline.

**Impact on existing `Application.slug` / `path_signature` rows and corrections:**
- `Application.slug` is set from `ContainerMountParser::imageSlug()` at discovery (app/Services/StorageDiscoveryService.php:234-238) and is image-derived, never the curated key. Strategy 1 is lookup-only, so stored `Application.slug` values remain as they were stored (no automatic rename required).
- `path_signature` returns `{application.slug}:{mount_path}` for every row (app/Services/PathSignatureBuilder.php:40-41). Aliasing lookup never rewrites stored slugs, so every existing `path_signature` and every `UserClassificationCorrection` stays byte-identical; the aliases only decide which curated rule set applies.

**Collision risks:**
- Aliases must be app-scoped and non-overlapping across different apps. A generic alias like `server` could collide if another app ever uses it; `server` is common and high-risk.
- Duplicating rule arrays (as done for `immich`/`immich-server`) is simple but can drift if not kept in sync.
- Aliases expand the "accepted keys" surface and must remain curated (not user-extensible) to avoid accidental cross-app matches.

**Tests that would cover it:**
- Unit test: rule lookup resolves `pms-docker` → `plex` rules, `server` → `vaultwarden` rules, `immich-server` still resolves, `qbittorrent-nox` → `qbittorrent` rules.
- Regression test: existing slugs/keys still resolve identically.
- Collision test: ensure no alias maps to two different apps.
- Snapshot test: config structure remains valid and curated-only.

### Strategy 2: A full-repository alias map consulted only for rule lookup
**What changes:**
- Introduce a dedicated alias map (e.g. `config/image_repo_aliases.php` or a map inside classification service/config) keyed by repository basename or full repository (e.g. `['pms-docker' => 'plex', 'server' => 'vaultwarden', 'qbittorrent-nox' => 'qbittorrent', 'immich-server' => 'immich']`).
- Rule lookup uses: derive slug via `imageSlug()` → consult alias map → resolve to curated key → load rules from `config/classification_rules.php`. The curated table remains unchanged as the source of truth.
- Map is consulted only for rule lookup (not for renaming stored identities globally).

**Impact on existing `Application.slug` / `path_signature` rows and corrections:**
- `Application.slug` is set from `ContainerMountParser::imageSlug()` at discovery (app/Services/StorageDiscoveryService.php:234-238). Strategy 2 consults the alias map only for rule lookup, so stored `Application.slug` values are never rewritten; no automatic rename required.
- `path_signature` returns `{application.slug}:{mount_path}` for every row (app/Services/PathSignatureBuilder.php:40-41). Lookup-only aliasing leaves every existing `path_signature` and every `UserClassificationCorrection` byte-identical; the map only decides which curated rule set applies.

**Collision risks:**
- Map is global; basename collisions across different registries/repos are possible in principle (e.g. different orgs using same repo name) though less common than last-segment collisions. Must be scoped carefully (prefer repo-level keys where possible) and curated.
- If map grows unreviewed, risk of incorrect mapping increases.
- Lookup-only indirection adds complexity.

**Tests that would cover it:**
- Unit tests for alias map resolution covering all four confirmed mismatches.
- Test ensuring map is not used outside rule lookup.
- Collision/precedence tests (alias map vs direct key).
- Regression tests for unchanged behavior.

### Strategy 3: Changing `imageSlug()` itself
**What changes:**
- Modify `ContainerMountParser::imageSlug()` to produce more stable slugs (e.g. prefer known app patterns, map specific repos to canonical app slugs, or derive from registry+org+repo with a curated mapping). For example: detect `immich-app/immich-server` → `immich`, `plexinc/pms-docker` → `plex`, `vaultwarden/server` → `vaultwarden`, `qbittorrentofficial/qbittorrent-nox` → `qbittorrent`.
- This affects the `slug` returned by `ContainerMountParser::parse()` for all containers.

**Impact on existing `Application.slug` / `path_signature` rows and corrections:**
- **High impact**: `Application.slug` is set from `ContainerMountParser::imageSlug()` at discovery (app/Services/StorageDiscoveryService.php:234-238). Changing `imageSlug()` changes `Application.slug` on re-discovery, so every existing `Application.slug` row stops matching by slug unless migrated.
- `path_signature` returns `{application.slug}:{mount_path}` (app/Services/PathSignatureBuilder.php:40-41), so changing `imageSlug()` changes every existing `path_signature`, not just possibly affected ones.
- `UserClassificationCorrection` rows keyed by old slugs break or point at the wrong app unless migrated; corrections stop matching unless a backfill migration rewrites them to the new `{slug}:{mount_path}` signatures. A backfill migration is mandatory; this is a cross-cutting identity change, not just lookup.

**Collision risks:**
- Over-broad heuristics in `imageSlug()` could incorrectly canonicalize unrelated images to curated app slugs.
- Changing identity semantics is risky and harder to reason about; violates separation (slug derivation vs rule mapping).
- Harder to make reversible without migrations.

**Tests that would cover it:**
- Unit tests for `imageSlug()` with all confirmed cases and regressions.
- Integration tests for discovery/classification ensuring identity remains stable or migration is covered.
- Migration tests for existing `Application`/correction rows.
- Safety tests preventing accidental canonicalization.

## Recommendation

**Recommend Strategy 1 (per-key safe aliases inside the curated table) as the primary approach, with Strategy 2 as a fallback if alias sprawl becomes an issue.**

**Rationale:**
- Keeps curated rules as the single source of truth in `config/classification_rules.php` (aligns with classification-model §6: curated-only, in-repo, version-controlled).
- Minimal blast radius: aliasing is lookup-time only and doesn't require changing `imageSlug()` semantics or mass-migrating stored `Application.slug` / `path_signature` / `UserClassificationCorrection` rows if implemented as lookup aliases.
- Explicit and reviewable: aliases live next to the rules they apply to, making collisions and intent visible in code review.
- Backward compatible: existing keys continue to work; adding aliases fixes mismatches without renaming identities.

**Migration/compatibility note:**
- **No DB migration required** if aliases are consulted only during rule lookup (do not rewrite stored slugs). 
- If `Application.slug` is currently set from `imageSlug()` and must remain stable, ensure lookup uses aliases without re-persisting different slugs. 
- Prefer adding alias keys (e.g. also map `pms-docker` → same rules as `plex`) as done with `immich`/`immich-server` to avoid indirection complexity, or add an explicit `aliases` array per key with a reverse index built at config load. 
- Any future change to stored identities should be a separate, explicit migration with backfill; do not conflate with fixing lookup mismatches.
- Treat `server` and other generic basenames as aliases only when unambiguously scoped to their app (Vaultwarden's official repo is `vaultwarden/server`), and add collision tests to prevent cross-app ambiguity.
