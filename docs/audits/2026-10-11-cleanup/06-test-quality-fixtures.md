## Method and searches

Scope: **test fixtures** — do the canned payloads in `tests/` encode the shape the
real tool actually emits (docker, `restic --json`, POSIX/coreutils), or an invented
one? A fixture is "wrong" when it uses a key/header/field the real tool never emits,
or omits a key the production parser reads. The inverse failure — a fixture that
overlays a parser's *output* keys onto a *wire* sample — is also in scope.

Read-only: this slice names defects; it fixes nothing. The fixture's source of truth
was checked against the tools themselves (restic and docker/cli at pinned tags), not
against the parser's docblock. `git status --porcelain` is clean apart from this file.

Dedupe: `.scratch/test-audit-2026-10-08.md` (task-006), `docs/audits/2026-10-11-cleanup/05-test-quality-vacuous-weak.md`
(**mocks-the-unit-under-test** was already swept there and is NOT re-reported here),
`docs/build-order/phase-16-post-audit-improvements.md`, `.scratch/phase-14a|14b|14c-findings.md`,
`docs/build-order/phase-17-engineering-review-remediation.md`,
`docs/build-order/phase-18-backup-pipeline-review.md`, and
`docs/reviews/backup-pipeline-review-2026-10-03.md`. **B2E-17** (manifest totals vs restic
wire names) is referenced, not re-reported; AUD-06-04 below is the *unfixed live-test
remnant* of that rename, not the parser/manifest work B2E-17 tracked.

Searches run (all of `tests/`, plus the production parsers each fixture feeds):

1. **Parser→fixture pair sweep** — enumerated every `*Parser*Test.php`, `*Detector*Test.php`,
   `*Resolver*Test.php` and the `tests/Support/E2E/` harness (`WireFixtures.php`,
   `WireHost.php`, `RealisticWireExecutor.php`, `E2EFixture.php`), and for each read the
   production parser it feeds.
2. **Restic key sweep** — `rg 'message_type|data_added|total_files_processed|total_bytes_processed|snapshot_id|exclude|"host"`
   across `tests/`; each payload key compared with restic v0.17.0 source (`internal/ui/backup/json.go`
   for `statusOutput`/`errorOutput`/`verboseStatusOutput`/`summaryOutput`, `internal/restic/snapshot.go`
   for the Snapshot struct, `cmd/restic/cmd_forget.go` for `ForgetGroup`).
3. **Docker `system df -v` sweep** — `rg 'Local Volumes space usage|VOLUME NAME|NAME .*LINKS|Build Cache'`;
   headers compared with docker/cli `cli/command/formatter/volume.go` (`volumeNameHeader`),
   `buildcache.go` (`cacheIDHeader`/`cacheTypeHeader`), and `disk_usage.go` (the
   `Local Volumes space usage:` sentinel + section table formats) at `v18.09.9`,
   `v19.03.15`, `v20.10.24` and `master`.
4. **Docker inspect/version sweep** — verified `{{json .}}` container records
   (`Id`/`Name`/`Config`/`HostConfig`/`Mounts` with `Type/Name/Source/Destination/Driver/Mode/RW/Propagation`)
   and `docker version --format '{{json .}}'` (`Server.Version`).
5. **POSIX/coreutils sweep** — verified `du -sb`, `find -printf`, `stat -c '%F|%n'`,
   `lsblk -J`, `findmnt -J`, `df -h`, `df -Pk` (`Filesystem 1024-blocks …`), `df -B1 -P`
   (`Filesystem 1B-blocks …`), DMI `sys_vendor`, and `systemd-detect-virt` fixtures.
6. **Consumer sweep** — `rg` in `app/` for every suspect fixture key
   (`total_bytes_written`, `total_uncompressed_bytes`, `total_duplicates`, `total_pack_size`,
   `data_added_unpacked`, `exclude_paths`, `excludes`) to separate "wrong fixture the parser
   reads" from "inert invented key".
7. **Default-suite reach sweep** — `phpunit.xml:15-22` (only `e2e-live` is excluded) and the
   `tests/Feature/E2E/` scenario files, to establish which fixtures run on every gate.

Negative results (recorded so the gaps are not re-audited): **the large majority of fixtures
are real**. `docker inspect --format '{{json .}}'` records are correct down to the Mount
struct fields (StorageDiscoveryServiceTest:301-304, DatabaseContainerDetectorTest:35-40);
`docker version '{{json .}}'` (`DockerVersionParserTest:6`), `uname -a`, `lsblk -J`
(`ProxmoxGuestDetectorTest:9-14`, `DiskLayoutDiskMapperTest:5-22`), `findmnt -J`,
`stat -c '%F|%n'`, `du -sb`, `df -h`, `df -Pk` (`RestoreTestRunnerTest:178`) and
`df -B1 -P` (`StorageMeasurementCollectorTest:80,319`) all match the real tools; the restic
`summary`/`forget`/`snapshots` payloads in `ResticJsonParserTest.php:206-268` and
`BackupRunnerTest.php` already use the real keys (`data_added`, `total_files_processed`,
`total_bytes_processed`, `host`). No fixture was found that overlays a parser's OUTPUT keys
onto a wire sample in a way that changes a verdict — the one such case (`ResticJsonParserTest:62`,
`bytes_added`/`total_files`) is a parser-output-as-input round-trip test, which is legitimate.

---

### ID AUD-06-01 · bucket SHOULD-FIX · category: fixture invents keys the real tool never emits

· location: `tests/Support/E2E/WireFixtures.php:209-232` (`resticBackupLog` summary line)

· evidence: the summary row carries eight keys absent from restic's `summaryOutput` struct:
`total_bytes_written` (`:214`), `total_uncompressed_bytes` (`:215`), `total_duplicates`
(`:216`), `total_pack_size` (`:217`), `adds` (`:224`), `deletes` (`:225`),
`data_added_unpacked` (`:229`), and `seconds_elapsed` (`:211`) — the last is a **status**-only
field. Restic v0.17.0 `internal/ui/backup/json.go:228-244` emits exactly: `message_type`,
`files_new`, `files_changed`, `files_unmodified`, `dirs_new`, `dirs_changed`,
`dirs_unmodified`, `data_blobs`, `tree_blobs`, `data_added`, `data_added_packed`,
`total_files_processed`, `total_bytes_processed`, `total_duration`, `snapshot_id`, `dry_run`.
The parser and the frozen doc use the real set (`docs/backup-model.md:105-112`,
`app/Services/Backup/ResticJsonParser.php:44-46`), and `rg` in `app/` finds **no** reader of
any invented key. The file's own docblock (`:12-13`) claims the shapes are "taken from the
real tools".

· impact: false assurance in the Tier-A canned harness. This payload is the reply to **every**
restic command in `WireHost` (`tests/Support/E2E/WireHost.php:541,585-592`), and the E2E
scenario files run in the **default** suite (`phpunit.xml` excludes only `e2e-live`). The
invented keys are inert today, but the fixture teaches a reader that they are part of restic's
summary; a parser change keyed on a real field the fixture omits (e.g. switching
`bytes_added` to `data_added_packed`) would sail through green against a sample restic never
sends.

· proposed fix: rewrite the summary fixture to restic's real `summaryOutput` key set (keep
`data_added`, `data_added_packed`, `total_files_processed`, `total_bytes_processed`,
`total_duration`, `snapshot_id`, `dry_run`) and drop the eight fabricated keys.

· size: S · depends-on: none · confidence: VERIFIED

---

### ID AUD-06-02 · bucket SHOULD-FIX · category: fixture uses the wrong field name for a real restic struct

· location: `tests/Support/E2E/WireFixtures.php:261` (snapshot) and `:279` (forget)

· evidence: the snapshot object uses `exclude_paths` (`:261`), but restic's `Snapshot` json
tag is `excludes` (restic v0.17.0 `internal/restic/snapshot.go:24`: `Excludes []string
\`json:"excludes,omitempty"\``). The forget group uses `'hosts' => [$host]` (`:279`), but
restic's `ForgetGroup.Host` is a **single string** (v0.17.0 `cmd/restic/cmd_forget.go:340-343`:
`Host string \`json:"host"\``). The parser's own docblock renders the real shape
(`"host":"x"`, `app/Services/Backup/ResticJsonParser.php:60`) and `ResticJsonParserTest.php`
already uses `"host":"web01"` (`:213,228,244,258`).

· impact: the harness's snapshot/forget payloads contradict the parser's own documented,
real-world shape. `parseSnapshotPaths` and `parseForgetOutput` happen not to read `excludes`
or the forget grouping today, so nothing goes red — but any future read of snapshot excludes
or per-host grouping would be validated against a shape restic never emits.

· proposed fix: rename `exclude_paths` → `excludes` and emit `host` as a bare string
(`'host' => $host`) instead of `'hosts' => [$host]`.

· size: S · depends-on: none · confidence: VERIFIED

---

### ID AUD-06-03 · bucket SHOULD-FIX · category: fixture header does not match real `docker system df -v` output

· location: `tests/Unit/StorageDiscovery/DockerVolumeSizeParserTest.php:20,30,45,72,77,93,103,116,128,140`;
`tests/Feature/StorageDiscoveryServiceTest.php:320,664,716,768,1146,1465,1571,1648,327`;
`tests/Feature/Measurements/StorageMeasurementCollectorTest.php:79,287`; and the parser
comment `app/Services/StorageDiscovery/DockerVolumeSizeParser.php:68-69`

· evidence: the Local Volumes column header is written `NAME   LINKS   SIZE`, but docker/cli
maps the volume `Name` header to `VOLUME NAME` (`volumeNameHeader = "VOLUME NAME"` in
`cli/command/formatter/volume.go`, confirmed unchanged at `v18.09.9`, `v19.03.15`,
`v20.10.24` and `master`), so real output is `VOLUME NAME   LINKS   SIZE`. The Build Cache
header in the fixtures (`ID PARENT TYPE SIZE SHARED SIZE UNIQUE SIZE IN USE`,
`DockerVolumeSizeParserTest.php:30,77`) is likewise invented; the real verbose build-cache
context is `CACHE ID   CACHE TYPE   SIZE   CREATED   LAST USED   USAGE   SHARED`
(`cli/command/formatter/buildcache.go`, `disk_usage.go:22`).

· impact: low today — `DockerVolumeSizeParser::parseAll()` skips the first non-blank line
after the sentinel **positionally** (`:70-74`), so the wrong header never reaches a data row.
But the fixture is titled "a full docker system df -v document" (`:5`) and the parser comment
(`:68-69`) documents `NAME LINKS SIZE` as the real header; a robustness change that matched
the header by name would be authored against a header Docker never prints.

· proposed fix: change every fixture header to `VOLUME NAME   LINKS   SIZE`, replace the
fabricated Build Cache header with `CACHE ID   CACHE TYPE …`, and correct the parser comment.

· size: S · depends-on: none · confidence: VERIFIED

---

### ID AUD-06-04 · bucket SHOULD-FIX · category: live test asserts a wire key as a manifest key (unfixed B2E-17 remnant)

· location: `tests/Feature/E2E/BackupPipelineLiveE2ETest.php:172,176`

· evidence: asserts `$fresh->manifest['snapshot']['total_files_processed']` (twice, once
`>= 3`). The manifest key `BackupRunner` actually writes is `total_files`
(`app/Services/Backup/BackupRunner.php:140-147`), sourced from the parser's `total_files`
(`app/Services/Backup/ResticJsonParser.php:45`). `total_files_processed` is restic's **wire**
field; it is never a manifest key, so both lookups return `null` and
`toBeGreaterThan(0)` / `toBeGreaterThanOrEqual(3)` would fail. This is the manifest-side
leftover of **B2E-17** (`docs/reviews/backup-pipeline-review-2026-10-03.md:746`), whose
parser+manifest rename was completed but whose live-test assertion was not updated; the
review's own T-B1 description (`:834`) repeats the wrong key. The `e2e-live` group is
excluded from the default suite (`phpunit.xml:19-21`) and **has never run**
(`docs/reviews/backup-pipeline-review-2026-10-03.md:795,808`).

· impact: the only live end-to-end proof of the backup pipeline is an assertion that cannot
pass on a *correct* pipeline. The moment the live stack comes up, T-B1 reports a false
failure at `:172` before reaching the assertions that carry real signal, undermining the one
suite meant to prove restic actually accepts Stratum's commands.

· proposed fix: change both assertions to `manifest['snapshot']['total_files']`.

· size: S · depends-on: none · confidence: VERIFIED (static; live group not executed here)

---

### ID AUD-06-05 · bucket IDEA · category: fabricated tool vocabulary used as a "real output" sample

· location: `tests/Unit/Backup/ResticJsonParserTest.php:18,60,253` and
`tests/Feature/BackupRunnerTest.php:70,1552`

· evidence: samples use restic message types that do not exist: `{"message_type":"starting",
"files_total":100,"bytes_total":1024}` (`ResticJsonParserTest:18`, `:60`, `BackupRunnerTest:70`)
and `{"message_type":"forget_summary","pruned":[...]}` (`ResticJsonParserTest:253`,
`BackupRunnerTest:1552`). Restic's JSON printer defines only `status`, `error`,
`verbose_status`, `summary` (v0.17.0 `internal/ui/backup/json.go:197-244`); its status
fields are `total_files`/`total_bytes`, not `files_total`/`bytes_total`; and `forget --json`
emits a `ForgetGroup` **array**, which `ResticJsonParserTest:253` is explicitly testing
non-array handling for.

· impact: low — the assertions are valid (the parser must skip an unknown line and return `[]`
for a JSON object), and they pass for the right reason. Only the sample is not real, which
keeps "starting"/"forget_summary"/`files_total` alive as if they were restic vocabulary.

· proposed fix: use a real `status` line (with `total_files`/`total_bytes`) for the
ignored-line case and a real one-element `ForgetGroup` array for the non-array case.

· size: S · depends-on: none · confidence: VERIFIED

---

### ID AUD-06-06 · bucket IDEA · category: dead fixture property

· location: `tests/Unit/Backup/DatabaseContainerDetectorTest.php:19,28-33`

· evidence: `$dockerPs` is assigned raw `docker ps -q` output in `setUp()` but no test reads
it — every test calls `DatabaseContainerDetector::detect()` with the inspect stream only. The
file docblock (`:11-14`) states the container ID comes from each record's own `Id` field and
is deliberately **not** matched against `docker ps`.

· impact: trivial — the unused property implies `docker ps` participates in detection when
it does not.

· proposed fix: delete the `$dockerPs` property and its `setUp()` assignment.

· size: S · depends-on: none · confidence: VERIFIED

---

## Bucket-count summary

**MUST-FIX: 0** — no fixture was found that feeds a production parser a shape which makes a
defect invisible on a *shipping* path. The one genuinely broken test (AUD-06-04) lives in the
`e2e-live` group, excluded from the default gate and never run.

**SHOULD-FIX: 4** — the Tier-A canned harness invents eight restic summary keys (`WireFixtures.php:209-232`,
AUD-06-01); uses the wrong field names `exclude_paths`/`hosts` for real restic structs
(`:261,279`, AUD-06-02); every `docker system df -v` fixture labels the Local Volumes header
`NAME` where Docker prints `VOLUME NAME` and fabricates the Build Cache header (AUD-06-03);
and the live T-B1 test asserts the wire key `total_files_processed` as a manifest key that
`BackupRunner` never writes (AUD-06-04, unfixed remnant of B2E-17).

**IDEA: 2** — fabricated restic message types (`starting`, `forget_summary`) used as
"real output" samples (AUD-06-05); a `$dockerPs` fixture property that no test reads
(`DatabaseContainerDetectorTest.php:19`, AUD-06-06).

Deliberately **not** reported: the parser/manifest side of B2E-17 (tracked and fixed);
`tests/Support/E2E/RealisticWireExecutor.php`'s dispatcher (it keys on command shape, not on
payload shape, so it carries no wire-format claim); reduced (non-exhaustive) docker inspect /
lsblk / findmnt records whose omitted fields no parser reads; and `ResticJsonParserTest:62`,
a legitimate parser-output-as-input round trip.
