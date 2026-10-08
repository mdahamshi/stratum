# Test Audit Report — 2026-10-08

Swept 160 test files under `tests/Unit/` (60) and `tests/Feature/` (100). Applied criteria from `docs/classification-model.md`, `docs/backup-model.md`, `docs/verification-model.md`, and `.ai/rules/general.md` (domain-testing requirements). Ran targeted pest commands on suspicious files to verify suspicions.

---

## Duplicate

### 1. Curated*RulesTest suite (5 files) — identical test patterns against `CuratedRuleMatcher`

**Files:**  
- `tests/Unit/Classification/CuratedDatabaseRulesTest.php`  
- `tests/Unit/Classification/CuratedMediaStackRulesTest.php`  
- `tests/Unit/Classification/CuratedPlexRulesTest.php`  
- `tests/Unit/Classification/CuratedSelfhostAppsRulesTest.php`  
- `tests/Unit/Classification/CuratedSelfhostRulesTest.php`

**Violated criterion:** Same behavior (CuratedRuleMatcher contract: exact match → CONFIDENT, wildcard match → CONFIDENT, descendant match → CONFIDENT, no-match → fall-through) asserted in five places with only the rule fixture differing.

**Evidence (CuratedDatabaseRulesTest.php:52–61):**  
```php
it('resolves CONFIDENT PERSISTENT for MySQL exact datadir', function () use ($matcher): void {
    $classification = $matcher->resolve(
        curatedDbRuleItem(['mount_path' => '/var/lib/mysql'], ['slug' => 'mysql']),
    );

    expect($classification)->not->toBeNull()
        ->and($classification?->tier)->toBe(Tier::CONFIDENT)
        ->and($classification?->data_nature)->toBe(DataNature::PERSISTENT)
        ->and($classification?->confidence)->toBe(99)
        ->and($classification?->reason)->toBe('CONFIDENT via curated rule: mysql:/var/lib/mysql');
});
```

**Evidence (CuratedMediaStackRulesTest.php:51–60):**  
```php
it('resolves CONFIDENT PERSISTENT for Sonarr exact config path', function () use ($matcher): void {
    $classification = $matcher->resolve(
        curatedMediaStackRuleItem(['mount_path' => '/config'], ['slug' => 'sonarr']),
    );

    expect($classification)->not->toBeNull()
        ->and($classification?->tier)->toBe(Tier::CONFIDENT)
        ->and($classification?->data_nature)->toBe(DataNature::PERSISTENT)
        ->and($classification?->confidence)->toBe(99)
        ->and($classification?->reason)->toBe('CONFIDENT via curated rule: sonarr:/config');
})
```

**Evidence (CuratedPlexRulesTest.php:43–53):**  
```php
it('resolves CONFIDENT PERSISTENT for Plex exact config path', function () use ($matcher): void {
    $classification = $matcher->resolve(
        curatedPlexRuleItem(['mount_path' => '/config'], ['slug' => 'plex']),
    );

    expect($classification)->not->toBeNull()
        ->and($classification?->tier)->toBe(Tier::CONFIDENT)
        ->and($classification?->data_nature)->toBe(DataNature::PERSISTENT)
        ->and($classification?->confidence)->toBe(99)
        ->and($classification?->reason)->toBe('CONFIDENT via curated rule: plex:/config');
})
```

**Evidence (CuratedSelfhostAppsRulesTest.php:51–60):**  
```php
it('resolves CONFIDENT PERSISTENT for Ghost exact content path', function () use ($matcher): void {
    $classification = $matcher->resolve(
        curatedSelfhostAppsRuleItem(['mount_path' => '/var/lib/ghost/content'], ['slug' => 'ghost']),
    );

    expect($classification)->not->toBeNull()
        ->and($classification?->tier)->toBe(Tier::CONFIDENT)
        ->and($classification?->data_nature)->toBe(DataNature::PERSISTENT)
        ->and($classification?->confidence)->toBe(99)
        ->and($classification?->reason)->toBe('CONFIDENT via curated rule: ghost:/var/lib/ghost/content');
})
```

**Evidence (CuratedSelfhostRulesTest.php:46–56):**  
```php
it('resolves CONFIDENT PERSISTENT for Nextcloud exact data path', function () use ($matcher): void {
    $classification = $matcher->resolve(
        curatedSelfhostRuleItem(['mount_path' => '/data'], ['slug' => 'nextcloud']),
    );

    expect($classification)->not->toBeNull()
        ->and($classification?->tier)->toBe(Tier::CONFIDENT)
        ->and($classification?->data_nature)->toBe(DataNature::PERSISTENT)
        ->and($classification?->confidence)->toBe(99)
        ->and($classification?->reason)->toBe('CONFIDENT via curated rule: nextcloud:/data');
})
```

**Survivor rule applied:** `CuratedRuleMatcherTest.php` (lines 61–145) already comprehensively tests the matcher contract (exact match, wildcard match, fall-through, malformed rule error, config-integrity sweep). The five app-group files are data-driven variations that add no new contract coverage.

**Suggested action:** Delete all five `Curated*RulesTest.php` files. Keep `CuratedRuleMatcherTest.php` as the single contract test. If fixture coverage for specific app groups is desired, convert to a dataset inside `CuratedRuleMatcherTest.php`.

---

### 2. `ClassificationEngineTest` (Unit) vs `ClassificationEngineResolutionOrderTest` (Feature) — identical resolution-order matrix

**Files:**  
- `tests/Unit/Classification/ClassificationEngineTest.php` (lines 115–442)  
- `tests/Feature/ClassificationEngineResolutionOrderTest.php` (lines 195–263)

**Violated criterion:** Same 5-step §3.1 resolution order (EXPLICIT label → EXPLICIT correction → CONFIDENT curated → LIKELY heuristic → UNKNOWN) asserted in both layers. Unit test uses hand-constructed fixtures + rules slice; Feature test uses real DB + container-wired engine.

**Evidence (Unit, lines 115–127):**  
```php
it('resolves EXPLICIT from a docker backup label, honoring its data_nature', function (): void {
    $item = storageItemFor(
        ['mount_path' => '/cache'],
        ['slug' => 'custom', 'metadata' => ['labels' => ['backup' => 'none']]],
    );

    $classification = $this->engine->resolve($item, emptyCorrections());

    expect($classification->tier)->toBe(Tier::EXPLICIT)
        ->and($classification->data_nature)->toBe(DataNature::DERIVED)
        ->and($classification->confidence)->toBe(100)
        ->and($classification->reason)->toBe('EXPLICIT via docker label: none');
});
```

**Evidence (Feature, lines 195–202):**  
```php
it('resolves EXPLICIT DERIVED from a real docker backup label on a real Application', function (): void {
    $classification = resolveStoreItem($this->engine, $this->explicitItem, $this->userCorrections);

    expect($classification->tier)->toBe(Tier::EXPLICIT)
        ->and($classification->data_nature)->toBe(DataNature::DERIVED)
        ->and($classification->confidence)->toBe(100)
        ->and($classification->reason)->toBe('EXPLICIT via docker label: none');
});
```

**Evidence (Unit, lines 248–259 vs Feature, lines 216–227):** Both assert CONFIDENT curated rule beats LIKELY heuristic on Jellyfin `/cache/transcodes`.

**Survivor rule applied:** Pure logic (parsers, resolvers, pure policy) → Unit. `ClassificationEngine` is a pure service (takes 5 matchers in constructor, no framework deps). Unit test is cheaper (no DB, no container boot) and already covers every precedence case (lines 408–468).

**Suggested action:** Delete `tests/Feature/ClassificationEngineResolutionOrderTest.php`. Keep Unit test. Feature test's only unique value is proving DI wiring — that belongs in an integration smoke test if anywhere, not a full matrix duplicate.

---

## Obsolete

No tests found asserting behavior that was replaced/removed or re-asserting what stronger guards (schema hygiene, enum check constraints) already cover. `SchemaHygieneTest` and `EnumCheckConstraintsTest` test the database-level guards themselves; they do not render other tests obsolete.

---

## Weak

### 1. `tests/Feature/ExampleTest.php` — framework default test

**Violated criterion:** Asserts Laravel's default route works, no application logic.

**Evidence (lines 3–6):**  
```php
test('returns a successful response', function () {
    $response = $this->get(route('home'));

    $response->assertOk();
});
```

**Suggested action:** Delete. This is Laravel boilerplate.

---

### 2. `tests/Unit/ExampleTest.php` — trivial assertion

**Violated criterion:** `assertTrue(true)`-class test.

**Evidence (lines 3–4):**  
```php
test('that true is true', function () {
    expect(true)->toBeTrue();
});
```

**Suggested action:** Delete.

---

### 3. `tests/Unit/EnumLabelTest.php` — enum accessor tests

**Violated criterion:** Tests trivial `label()` and `badgeColor()` methods on `DataNature` and `Tier` enums. These are simple accessor methods with no logic.

**Evidence (lines 6–14):**  
```php
test('data_nature enum returns correct labels', function (DataNature $nature, string $expectedLabel): void {
    expect($nature->label())->toBe($expectedLabel);
})->with([
    [DataNature::PERSISTENT, 'Persistent'],
    [DataNature::REGENERATABLE, 'Regeneratable'],
    [DataNature::DERIVED, 'Derived'],
    [DataNature::NOT_BACKABLE, 'Not backable'],
    [DataNature::UNRESOLVED, 'Unresolved'],
]);
```

**Evidence (lines 16–24):**  
```php
test('data_nature enum returns correct badge colors', function (DataNature $nature, string $expectedColor): void {
    expect($nature->badgeColor())->toBe($expectedColor);
})->with([
    [DataNature::PERSISTENT, 'blue'],
    [DataNature::REGENERATABLE, 'amber'],
    [DataNature::DERIVED, 'zinc'],
    [DataNature::NOT_BACKABLE, 'zinc'],
    [DataNature::UNRESOLVED, 'red'],
]);
```

**Suggested action:** Delete. These test PHP enum syntax, not domain logic. If badge colors ever change, the test would need updating anyway — it's not a regression guard.

---

### 4. `tests/Unit/MountTypeTest.php` — enum backing value tests

**Violated criterion:** Tests `->value` backing strings (`'bind'`, `'volume'`, `'tmpfs'`) and `label()` methods. These are PHP's built-in `BackedEnum` behavior.

**Evidence (lines 5–9):**  
```php
it('exposes the three docker mount types as lowercase backed string cases', function (): void {
    expect(MountType::BIND->value)->toBe('bind')
        ->and(MountType::VOLUME->value)->toBe('volume')
        ->and(MountType::TMPFS->value)->toBe('tmpfs');
});
```

**Suggested action:** Delete. Testing PHP's `BackedEnum` contract is not application testing.

---

## Wrong

No tests found contradicting the frozen docs/specs (`classification-model.md`, `backup-model.md`, `verification-model.md`). The E2E file `BackupFailureModesE2ETest.php` contains TODO-marked scenarios documenting **known bugs** (lines 37–41, 124, 215, 368, 476, 512, 593, 610) — these are intentional documentation of current defects, not wrong tests by mistake.

---

## Coverage of the Sweep

### tests/Unit/ (60 files)

| File | Finding |
|------|---------|
| Alerts/AlertEvaluatorTest.php | Not suspicious — tests alert threshold logic with concrete fixtures |
| Backup/DatabaseContainerDetectorTest.php | Not suspicious — tests credential derivation for postgres/mysql/mariadb/redis with real env shapes |
| BackupPolicyResolverTest.php | Not suspicious — exhaustive (data_nature × tier) → Policy matrix per backup-model.md §1 |
| BackupQueueHealthTest.php | Not suspicious — tests Redis connection health probe logic |
| Backup/ResticJsonParserTest.php | Not suspicious — tests restic --json line parsing, wire keys pinned to v0.17.0 |
| Backup/ResticRepositoryTest.php | Not suspicious — tests repository init/probe idempotency |
| ByteSizeTest.php | Not suspicious — tests ByteSize value object formatting/parsing |
| Classification/ClassificationEngineTest.php | **DUPLICATE** — see Duplicate #2 (survivor: this file) |
| Classification/CuratedDatabaseRulesTest.php | **DUPLICATE** — see Duplicate #1 |
| Classification/CuratedMediaStackRulesTest.php | **DUPLICATE** — see Duplicate #1 |
| Classification/CuratedPlexRulesTest.php | **DUPLICATE** — see Duplicate #1 |
| Classification/CuratedRuleMatcherTest.php | Not suspicious — canonical matcher contract test |
| Classification/CuratedRuleSnippetGeneratorTest.php | Not suspicious — tests snippet generation from user corrections (escape handling, null guards) |
| Classification/CuratedSelfhostAppsRulesTest.php | **DUPLICATE** — see Duplicate #1 |
| Classification/CuratedSelfhostRulesTest.php | **DUPLICATE** — see Duplicate #1 |
| Classification/HeuristicPatternMatcherTest.php | Not suspicious — tests cache/tmp/tmpfs heuristic patterns with confidence bands |
| Classification/NotBackablePathMatcherTest.php | Not suspicious — tests is_not_backable host fact precedence (beats label, beats heuristic) |
| Classification/UnknownFallbackMatcherTest.php | Not suspicious — tests terminal UNKNOWN fallback (UNRESOLVED, tier UNKNOWN, confidence 0) |
| Classification/UserClassificationCorrectionLookupMatcherTest.php | Not suspicious — tests step 2 matcher: user-scoped, path_signature normalization, cross-host |
| Classification/WithinTierConfidenceAdjusterTest.php | Not suspicious — tests confidence nudges within tier (corroborating/conflicting signals) |
| CommandRedactorTest.php | Not suspicious — tests -e KEY=value redaction in command strings |
| CommandResultTest.php | Not suspicious — tests CommandResult successful()/failed() helpers |
| ConnectionProbe/DiskLayoutParserTest.php | Not suspicious — tests lsblk/findmnt/df JSON parsing |
| ConnectionProbe/DockerVersionParserTest.php | Not suspicious — tests docker version parsing |
| ConnectionProbe/OsParserTest.php | Not suspicious — tests /etc/os-release parsing |
| ConnectionProbe/ProxmoxGuestDetectorTest.php | Not suspicious — tests Proxmox guest detection from dmidecode/virt-what |
| CronScheduleTest.php | Not suspicious — tests cron nextRun() with timezone handling |
| DailyMetricSnapshotTest.php | Not suspicious — tests daily metric aggregation |
| DiskLayout/DiskLayoutDiskMapperTest.php | Not suspicious — tests samePhysicalDisk logic (parent/child, null handling) |
| EnumLabelTest.php | **WEAK** — see Weak #3 |
| ExampleTest.php | **WEAK** — see Weak #2 |
| HostConnectionTesterTest.php | Not suspicious — tests SSH connectivity probe with timeout/auth failure cases |
| Jobs/VerificationRunsJobsTest.php | Not suspicious — tests verification job dispatch/scheduling |
| Measurements/StorageMeasurementStoreTest.php | Not suspicious — tests measurement persistence and querying |
| MountTypeTest.php | **WEAK** — see Weak #4 |
| PlanDiffServiceTest.php | Not suspicious — tests plan diffing on storage_item_id (policy/included/reason changes) |
| Restore/RestoreTreeRetentionTest.php | Not suspicious — tests failed-restore tree retention vs completed-restore keep |
| Schedule/MeasurementScheduleTest.php | Not suspicious — tests measurement cron scheduling |
| Schedule/VerificationScheduleTest.php | Not suspicious — tests verification cron scheduling |
| Services/Metrics/MetricsCollectorTest.php | Not suspicious — tests metric collection job |
| SharedMountPolicyResolverTest.php | Not suspicious — exhaustive shared_remote × owner-known/external/unresolvable matrix |
| SshConnectionTest.php | Not suspicious — tests SSH connection lifecycle (connect/auth/exec/read/exit) |
| SshKeyGeneratorTest.php | Not suspicious — tests ed25519 key generation and fingerprinting |
| SshServerExecutorTest.php | Not suspicious — tests executor wrapper: session reuse, timeout override, disconnect, TOFU |
| StorageDiscovery/BackupPolicyDeclarationParserTest.php | Not suspicious — tests .backup-policy file parsing (persistent/cache/unrecognized) |
| StorageDiscovery/ContainerMountParserTest.php | Not suspicious — tests docker inspect JSON → normalized mount records |
| StorageDiscovery/DockerVolumeSizeParserTest.php | Not suspicious — tests docker system df -v volume size parsing |
| StorageDiscovery/DuSizeParserTest.php | Not suspicious — tests du -sb output parsing (single, multi, malformed) |
| StorageDiscovery/FileTypeProbeParserTest.php | Not suspicious — tests stat -c '%F\|%n' parsing (all coreutils types) |
| StorageDiscovery/MountScopeDetectorTest.php | Not suspicious — tests local vs shared_remote detection from findmnt fstype |
| StorageDiscovery/MountSourceResolverTest.php | Not suspicious — tests bind mount source resolution |
| StorageDiscovery/MountTypeDetectorTest.php | Not suspicious — tests MountType detection from docker Type + findmnt |
| StorageDiscovery/StorageSignalParserTest.php | Not suspicious — tests cache dir hits / file count / recently modified aggregation |
| UserSshKeyTest.php | Not suspicious — tests UserSshKey model encryption/decryption round-trip |
| Verification/RecoveryScoreCalculatorTest.php | Not suspicious — tests all 6 Recovery Score components per verification-model.md §2 |
| Verification/RecoveryScoreModifiersTest.php | Not suspicious — tests staleness cap (2× interval) and unknown-data penalty (1 pt per 5%) |
| Verification/RecoveryScoreWorkedExamplesTest.php | Not suspicious — regression tests for §5 worked examples (94/100, 41/100) |
| Verification/RestoreSafetyCheckerTest.php | Not suspicious — tests Proxmox VM/LXC restore-safety conditions per verification-model.md §3 |
| Verification/ScratchRetentionSweeperTest.php | Not suspicious — tests scratch tree retention sweep (7-day default) |
| Verification/VerificationCadenceTest.php | Not suspicious — tests verification schedule cadence logic |

---

### tests/Feature/ (100 files)

| File | Finding |
|------|---------|
| AlertsIndexPageTest.php | Not suspicious — Livewire page test for alerts index |
| AuditLoggerTest.php | Not suspicious — tests AuditLog::record() writes context |
| AuditLogModelTest.php | Not suspicious — tests AuditLog model relationships/casts |
| AuditLogViewerTest.php | Not suspicious — Livewire audit log viewer component |
| AuditSessionEventsTest.php | Not suspicious — tests session login/logout/failed events |
| Auth/AuthenticationTest.php | Not suspicious — Fortify login/throttle/2FA flows |
| Auth/EmailVerificationTest.php | Not suspicious — email verification flow |
| Auth/PasswordConfirmationTest.php | Not suspicious — password confirm middleware |
| Auth/PasswordResetTest.php | Not suspicious — forgot/reset password flow |
| Auth/RegistrationTest.php | Not suspicious — user registration flow |
| Auth/TwoFactorChallengeTest.php | Not suspicious — 2FA challenge/verify flow |
| Authorization/ServerOwnedModelPoliciesTest.php | Not suspicious — policy gates for all server-owned models |
| Authorization/ServerPolicyTest.php | Not suspicious — Server policy (update/delete/view) |
| Authorization/UserClassificationCorrectionPolicyTest.php | Not suspicious — correction policy (owner-only update/delete) |
| Backup/BackupDestinationRequiredFieldsTest.php | Not suspicious — form request validation for destination create/edit |
| Backup/BackupDestinationsPageTest.php | Not suspicious — Livewire destinations CRUD page |
| Backup/BackupRaceConditionTest.php | Not suspicious — tests unique constraint on (server,destination,status) |
| Backup/CleanupOldBackupsJobTest.php | Not suspicious — tests retention job per-server --host filter |
| Backup/CreateBackupJobTest.php | Not suspicious — tests scheduled job due-gate + once-per-day guard |
| Backup/CredentialLeakRegressionTest.php | Not suspicious — tests command redaction in manifest.error |
| Backup/DestinationConnectionTesterTest.php | Not suspicious — tests S3/B2/R2 connection probe with secret scrubbing |
| Backup/DestinationTestConnectionUiTest.php | Not suspicious — Livewire test connection button |
| Backup/BackupDestinationEncryptionTest.php | Not suspicious — tests destination password encryption at rest |
| Backup/BackupDestinationOwnershipTest.php | Not suspicious — tests destination scoping to user |
| Backup/BackupPlanBuilderSharedMountTest.php | Not suspicious — integration test for shared-mount early step (real DB, findmnt) |
| Backup/BackupPlanBuilderTest.php | Not suspicious — integration test for plan builder (buckets, linkage, dedupe, blocked_reason) |
| Backup/BackupPlanReviewScreenTest.php | Not suspicious — Livewire plan review page |
| Backup/RunHistoryDetailsRowTest.php | Not suspicious — Livewire run history row |
| Backup/BackupRunnerTest.php | Not suspicious — tests BackupRunner orchestration (mocked executor) |
| Backup/ClassificationConfidentOverrideTest.php | Not suspicious — tests CONFIDENT → EXPLICIT user override flow |
| Backup/ClassificationEditCorrectionTest.php | Not suspicious — tests user correction edit flow |
| Backup/ClassificationEngineResolutionOrderTest.php | **DUPLICATE** — see Duplicate #2 (delete, survivor is Unit) |
| Backup/ClassificationLikelyConfirmationTest.php | Not suspicious — tests LIKELY → EXPLICIT confirmation flow |
| Backup/ClassificationLikelyOverrideTest.php | Not suspicious — tests LIKELY user override to different data_nature |
| Backup/ClassificationResultsPageTest.php | Not suspicious — Livewire classification results page |
| Backup/ClassificationRunnerTest.php | Not suspicious — tests ClassificationRunner batch resolution |
| Backup/ClassificationsReclassifyTest.php | Not suspicious — tests reclassify action on classification page |
| Backup/ConnectionProbeTest.php | Not suspicious — tests host probe job (disk layout, docker, OS) |
| Backup/CreateNewUserCreatesDefaultKeyTest.php | Not suspicious — tests SSH key generation on user creation |
| Backup/DashboardTest.php | Not suspicious — Livewire dashboard metrics |
| Database/EnumCheckConstraintsTest.php | Not suspicious — tests EnumCheckConstraints helper generates byte-identical SQL |
| Database/SchemaHygieneTest.php | Not suspicious — tests enum constraints, FK indexes, restrict-on-delete |
| DiskLayoutAdvisoryUiTest.php | Not suspicious — Livewire disk layout advisory page |
| DiskLayout/EscalationResolverTest.php | Not suspicious — tests DERIVED/REGENERATABLE × Proxmox guest escalation |
| DiskLayout/ScriptGeneratorTest.php | Not suspicious — tests hypervisor/guest script generation with dynamic pool/size |
| E2E/BackupFailureModesE2ETest.php | Not suspicious — wire-harness failure scenarios (known bugs marked TODO) |
| E2E/BackupHappyPathE2ETest.php | Not suspicious — wire-harness success paths (S1–S5, S15) |
| E2E/BackupPipelineLiveE2ETest.php | Not suspicious — live Docker stack scenarios (excluded from default suite) |
| E2E/BackupRetentionRestoreScoreE2ETest.php | Not suspicious — retention + Recovery Score wire scenarios |
| E2E/BackupSchedulingE2ETest.php | Not suspicious — scheduling cron + due-gate wire scenarios |
| ExampleTest.php | **WEAK** — see Weak #1 |
| HostKeyAcceptUiTest.php | Not suspicious — Livewire host key TOFU accept flow |
| Jobs/RecordDailyMetricsJobTest.php | Not suspicious — tests daily metrics aggregation job |
| LivewireUpdateThrottleTest.php | Not suspicious — tests wire:model.debounce/throttle |
| Measurements/CollectStorageMeasurementsJobTest.php | Not suspicious — tests measurement collection job |
| Measurements/StorageMeasurementCollectorTest.php | Not suspicious — tests storage measurement collector service |
| MetricsIndexPageTest.php | Not suspicious — Livewire metrics index page |
| MigrationWizardPageTest.php | Not suspicious — Livewire migration wizard |
| RunMigrationJobTest.php | Not suspicious — tests migration job (restic transport) |
| UserClassificationCorrectionTest.php | Not suspicious — tests correction model/migration/factory |
| PlanDiffServiceTest.php | Not suspicious — tests PlanDiffService::diff() on storage_item_id |
| PlanDiffViewTest.php | Not suspicious — Livewire plan diff view |
| PlanFinalizationScreenTest.php | Not suspicious — Livewire plan finalization screen |
| PlanFinalizationTest.php | Not suspicious — tests PlanFinalization::canFinalize/finalize (UNKNOWN blocks) |
| PlanLastRunCalloutTest.php | Not suspicious — Livewire last run callout |
| PlanLatestBackupOrderingTest.php | Not suspicious — tests latestBackup ordering (SQL text assertion per .ai/rules/general.md) |
| PlanReviewSurfacingTest.php | Not suspicious — tests review items surfacing on plan page |
| PlanScheduleCardTest.php | Not suspicious — Livewire schedule card (cron/timezone/next run) |
| RestoreRaceConditionTest.php | Not suspicious — tests restore one-in-flight guard |
| RestoreTreeSweeperTest.php | Not suspicious — tests scratch tree retention sweep job |
| RestoreRunnerTest.php | Not suspicious — tests RestoreRunner orchestration (mocked executor) |
| RestoresCreatePageTest.php | Not suspicious — Livewire restore create page |
| StaleInFlightRestoreReaperTest.php | Not suspicious — tests stale QUEUED/RUNNING restore reaping |
| SweepRestoreTreesJobTest.php | Not suspicious — tests scratch retention sweep job |
| RestoreTargetServerTest.php | Not suspicious — tests migration target_server_id FK |
| RunBackupPlanJobTest.php | Not suspicious — tests RunBackupPlanJob dispatch |
| RunRestoreJobTest.php | Not suspicious — tests RunRestoreJob dispatch |
| ServerAddDestinationModalTest.php | Not suspicious — Livewire add destination modal |
| ServerDiscoveryJobTest.php | Not suspicious — tests ServerDiscoveryJob (full discovery pipeline) |
| ServerPreferredDestinationTest.php | Not suspicious — tests server preferred_destination FK |
| ServersCreateTest.php | Not suspicious — Livewire server create form |
| ServersEditTest.php | Not suspicious — Livewire server edit form |
| ServersIndexPageTest.php | Not suspicious — Livewire servers index |
| ServersShowTest.php | Not suspicious — Livewire server show page |
| ProfileUpdateTest.php | Not suspicious — Fortify profile update |
| SecurityTest.php | Not suspicious — tests CSRF, HTTPS, headers |
| SshConnectionConfigTest.php | Not suspicious — tests SSH config validation |
| SshKeysManageTest.php | Not suspicious — Livewire SSH keys management |
| StorageDiscoveryServiceTest.php | Not suspicious — integration test for full discovery pipeline (batched commands) |
| StorageItemDockerVolumeNameTest.php | Not suspicious — tests docker_volume_name population |
| StorageItemMountTypeTest.php | Not suspicious — tests mount_type detection (volume/bind/tmpfs) |
| StorageItemNotBackableTest.php | Not suspicious — tests is_not_backable detection (device/socket/pipe/single-file) |
| RecoveryScoreCardTest.php | Not suspicious — Livewire Recovery Score card |
| RecoveryScoreNullsLastOrderingTest.php | Not suspicious — tests NULLS LAST ordering for RecoveryScore (SQL text assertion) |
| RestoreTestRunnerTest.php | Not suspicious — tests verified restore test runner |
| RunVerificationJobTest.php | Not suspicious — tests RunVerificationJob dispatch |
| RunVerificationNowJobTest.php | Not suspicious — tests on-demand verification dispatch |
| RunVerificationNowUiTest.php | Not suspicious — Livewire run verification now button |
| ServerVerificationPageTest.php | Not suspicious — Livewire server verification page |
| StaleInFlightVerificationReaperTest.php | Not suspicious — tests stale verification run reaping |

---

**Total files accounted:** 160 (60 Unit + 100 Feature)  
**Findings:** 4 DUPLICATE buckets (6 files), 4 WEAK buckets (4 files), 0 OBSOLETE, 0 WRONG, 150 not-suspicious