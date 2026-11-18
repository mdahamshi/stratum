# Storage policies (`.backup-policy`, docker label)

Stratum honors two explicit, user-controlled signals that settle classification at **EXPLICIT** tier with 100% confidence — before any curated rule or heuristic runs. Both signals are **host facts gathered during storage discovery**; the classifier reads them like it reads `is_tmpfs` and never SSHs to re-derive them (`docs/classification-model.md` §2.1).

## 1. Docker Compose `backup` label

Add a label to any compose volume:

```yaml
services:
  myservice:
    volumes:
      - mydata:/data
volumes:
  mydata:
    labels:
      backup: "daily"   # or "hourly" | "weekly" | "none"
```

| Label value | User intent | `data_nature` | Resulting policy (via resolver) |
|---|---|---|---|
| `none` | "Treat this volume as disposable — it should not be backed up." | `DERIVED` | `EXCLUDE` |
| `hourly` | "This data matters and deserves frequent protection." | `PERSISTENT` | `REQUIRED` |
| `daily` | "This data matters and should be kept safe." (common default) | `PERSISTENT` | `REQUIRED` |
| `weekly` | "This data matters; a slower backup cadence is acceptable." | `PERSISTENT` | `REQUIRED` |

**Rationale** (`docs/classification-model.md` §2.1, lines 83–102):
- All three cadence values collapse to `PERSISTENT` — the label's contract is "backup disposition: keep or don't," so an explicit opt-out (`none`) wins and maps to `DERIVED` → `EXCLUDE`.
- Nothing maps to `REGENERATABLE`: if a user marks a costly-to-rebuild volume `none`, that's a deliberate contradiction, and the label contract still honors their explicit opt-out.
- The cadence value is kept non-functionally in `BackupPlanItem.reason` (e.g. `EXPLICIT via docker label: hourly`) in case per-item scheduling is added later (`backup-model.md` §3.1), but the classifier never uses it.

**Code:** `app/Services/Classification/ExplicitMetadataMatcher.php:35-40,65-95` — `LABEL_NATURE_MAP` and `resolveFromDockerLabel()`. The label lives on `Application.metadata.labels.backup`, set during `StorageDiscoveryService` Step 1 (`ContainerMountParser` parses `docker inspect` labels).

## 2. `.backup-policy` file at the volume root

Create a file named `.backup-policy` at the root of any bind mount or named volume (the host path Docker reports as `Source`):

```bash
# On the host, at the volume root:
echo "persistent" > /path/to/volume/.backup-policy
# or
echo "cache" > /path/to/volume/.backup-policy
```

| Declaration | User intent | `data_nature` | Resulting policy |
|---|---|---|---|
| `persistent` | "Keep this data." | `PERSISTENT` | `REQUIRED` |
| `cache` | "Dispose of this data." | `DERIVED` | `EXCLUDE` |

**Mechanics** (`docs/classification-model.md` §2.1, lines 113–124):
- `StorageItem.backup_policy_declaration` is one nullable string column; presence is checked with `IS NOT NULL` — there is no separate boolean.
- The trimmed raw content is stored as-is; only `persistent` and `cache` fire the EXPLICIT signal. Unrecognized content is stored but treated as no signal — the path falls through to later resolution steps.
- Discovery reads the file via `cat <path>/.backup-policy 2>/dev/null || true` (batched in a for-loop with `[P:<path>]` sentinels); `BackupPolicyDeclarationParser::parse()` returns the trimmed content or `null` (`app/Services/StorageDiscovery/BackupPolicyDeclarationParser.php:16-25`).

**Code:** `app/Services/Classification/ExplicitMetadataMatcher.php:47-50,97-129` — `FILE_DECLARATION_MAP` and `resolveFromBackupPolicyFile()`.

## Resolution order

These EXPLICIT signals are checked **first**, before the curated rule table or any heuristic (`docs/classification-model.md` §3.1, lines 224–231):

```
0. EXPLICIT — NOT_BACKABLE host fact (device/socket/pipe/single-file bind mount)
1. EXPLICIT — app-declared metadata (docker label / .backup-policy file)     ← this page
2. EXPLICIT — this user's own UserClassificationCorrection
3. CONFIDENT  — curated config rule table (config/classification_rules.php)
4. LIKELY     — generic heuristic pattern
5. UNKNOWN    — no signal, always ask
```

## Practical notes

- **Volume root only:** The `.backup-policy` file is read at the mount's `Source` path (the host path). For named volumes this is `/var/lib/docker/volumes/<name>/_data`; for bind mounts it is the user-specified host path.
- **No filesystem access needed for named volumes:** Discovery reads the file through the SSH user. If the volume root is root-owned (typical for named volumes), the `cat` will fail silently (empty stdout → `null` declaration) — the signal only works when the SSH user can read the file. For bind mounts this is usually fine; for named volumes consider the docker label instead.
- **Labels win for compose stacks:** The docker label is on the `Application` (compose service), so it applies to all of that service's volumes uniformly. The `.backup-policy` file is per-volume and can differ across volumes of the same service.
- **Personal corrections are separate:** A user's own confirmation/override of a `LIKELY` or `UNKNOWN` path is stored as a `UserClassificationCorrection` (runtime data, per-account), not in the curated rule table (`docs/classification-model.md` §3.1, §6). It sits at EXPLICIT tier once matched but is never auto-promoted to the shared curated table.

See also: [`docs/classification-model.md`](https://git.l/mdahamshi/stratum/src/branch/main/docs/classification-model.md) §2.1; [`docs/backup-model.md`](https://git.l/mdahamshi/stratum/src/branch/main/docs/backup-model.md) §1 (policy matrix); [`site/concepts/rule-resolution-order.md`](../concepts/rule-resolution-order.md); [`site/concepts/policy-matrix.md`](../concepts/policy-matrix.md).