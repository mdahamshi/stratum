# Graph Report - stratum  (2026-09-12)

## Corpus Check
- Large corpus: 532 files · ~226,785 words. Semantic extraction will be expensive (many Claude tokens). Consider running on a subfolder.

## Summary
- 2281 nodes · 4291 edges · 253 communities (127 shown, 46 thin omitted)
- Extraction: 97% EXTRACTED · 3% INFERRED · 0% AMBIGUOUS · INFERRED: 142 edges (avg confidence: 0.84)
- Token cost: 0 input · 0 output

## Community Hubs (Navigation)
- Backup Planning Pipeline
- Data Nature & Tier Enums
- Backup Policy Matrix
- Backup Context Model
- App & Fortify Providers
- Mail & Migrations
- SSH Host Connection Errors
- Database Seeders
- Classification Matchers
- Frontend Dependencies
- User & Policies
- Profile & Request Validation
- Backup Run Jobs
- Verification Enums & Factories
- Domain Doc Concepts
- Storage & Rule Matchers
- Restore & Discovery Jobs
- DB Container Detection
- Command Result Contracts
- Restic JSON Parsing
- Fortify Account Actions
- Discovery Size Resolution
- Restore & Cleanup Jobs
- Backup Driver Enums
- SSH Key Models & Policies
- Backup Orchestration Rules
- Horizon Scheduling Notifications
- Horizon Queue Balancing
- Storage Mount Probes
- Laravel Query Builder
- CI & Dependabot
- LSBLK Output Parsing
- Domain Entity Cluster
- Config & User Factory
- Architecture Docs
- Flux UI Development
- Alpine Errors Skill
- Proxmox Guest Detection
- Cron Scheduling Support
- Disk Layout Script Generator
- Community 40
- Community 41
- Community 42
- Community 43
- Community 44
- Community 45
- Community 46
- Community 47
- Community 48
- Community 49
- Community 50
- Community 51
- Community 52
- Community 53
- Community 54
- Community 55
- Community 56
- Community 57
- Community 58
- Community 59
- Community 60
- Community 61
- Community 62
- Community 63
- Community 64
- Community 65
- Community 66
- Community 67
- Community 68
- Community 69
- Community 70
- Community 71
- Community 72
- Community 73
- Community 74
- Community 75
- Community 76
- Community 77
- Community 78
- Community 79
- Community 80
- Community 81
- Community 82
- Community 83
- Community 84
- Community 85
- Community 86
- Community 87
- Community 88
- Community 89
- Community 90
- Community 91
- Community 92
- Community 93
- Community 94
- Community 95
- Community 96
- Community 97
- Community 98
- Community 99
- Community 100
- Community 101
- Community 102
- Community 103
- Community 104
- Community 105
- Community 106
- Community 107
- Community 108
- Community 109
- Community 110
- Community 111
- Community 112
- Community 113
- Community 114
- Community 115
- Community 116
- Community 117
- Community 118
- Community 119
- Community 120
- Community 121
- Community 122
- Community 123
- Community 124
- Community 125
- Community 126
- Community 127
- Community 128
- Community 129
- Community 130
- Community 131
- Community 132
- Community 133
- Community 134
- Community 135
- Community 136
- Community 137
- Community 138
- Community 139
- Community 140
- Community 141
- Community 142
- Community 143
- Community 144
- Community 145
- Community 146
- Community 147
- Community 148
- Community 182
- Community 183
- Community 184
- Community 185
- Community 186
- Community 187
- Community 188
- Community 189
- Community 190
- Community 191
- Community 192
- Community 193
- Community 194
- Community 195
- Community 196
- Community 197
- Community 198
- Community 199
- Community 200
- Community 201
- Community 210
- Community 211
- Community 212
- Community 252

## God Nodes (most connected - your core abstractions)
1. `User` - 162 edges
2. `Server` - 150 edges
3. `StorageItem` - 112 edges
4. `Classification` - 61 edges
5. `Application` - 60 edges
6. `BackupPlan` - 54 edges
7. `Tier` - 52 edges
8. `DataNature` - 51 edges
9. `BackupDestination` - 49 edges
10. `Backup` - 41 edges

## Surprising Connections (you probably didn't know these)
- `classificationSignature()` --references--> `Classification`  [EXTRACTED]
  tests/Feature/ClassificationEngineResolutionOrderTest.php → app/Models/Classification.php
- `makeTesterServer()` --calls--> `Server`  [EXTRACTED]
  tests/Unit/HostConnectionTesterTest.php → app/Models/Server.php
- `cannedBackupExecutor()` --calls--> `CommandResult`  [EXTRACTED]
  tests/Feature/BackupRunnerTest.php → app/Contracts/CommandResult.php
- `cannedRestoreExecutor()` --calls--> `CommandResult`  [EXTRACTED]
  tests/Feature/RestoreRunnerTest.php → app/Contracts/CommandResult.php
- `cannedDiscoveryExecutor()` --calls--> `CommandResult`  [EXTRACTED]
  tests/Feature/StorageDiscoveryServiceTest.php → app/Contracts/CommandResult.php

## Import Cycles
- None detected.

## Hyperedges (group relationships)
- **Horizon configuration documentation set** — agents_skills_configuring-horizon_skill_doc, agents_skills_configuring-horizon_references_supervisors_doc, agents_skills_configuring-horizon_references_notifications_doc, agents_skills_configuring-horizon_references_tags_doc, agents_skills_configuring-horizon_references_metrics_doc [INFERRED 0.85]
- **Laravel best practices rule index** — agents_skills_laravel-best-practices_skill_doc, agents_skills_laravel-best-practices_skill_rule_index, agents_skills_laravel-best-practices_rules_advanced-queries_doc, agents_skills_laravel-best-practices_rules_architecture_doc, agents_skills_laravel-best-practices_rules_blade-views_doc, agents_skills_laravel-best-practices_rules_caching_doc, agents_skills_laravel-best-practices_rules_collections_doc, agents_skills_laravel-best-practices_rules_config_doc, agents_skills_laravel-best-practices_rules_db-performance_doc, agents_skills_laravel-best-practices_rules_eloquent_doc, agents_skills_laravel-best-practices_rules_error-handling_doc, agents_skills_laravel-best-practices_rules_events-notifications_doc [INFERRED 0.85]
- **Infer-conventions recording workflow** — agents_skills_infer-conventions_skill_doc, agents_skills_infer-conventions_references_checklist_doc, agents_skills_infer-conventions_skill_record_rule, agents_skills_infer-conventions_skill_ai_rules, agents_skills_infer-conventions_skill_glob_mapping [INFERRED 0.85]
- **Laravel Backend Best Practices** — _agents_skills_laravel_best_practices_rules_http_client_http_client, _agents_skills_laravel_best_practices_rules_mail_mail, _agents_skills_laravel_best_practices_rules_migrations_migrations, _agents_skills_laravel_best_practices_rules_queue_jobs_queue_jobs, _agents_skills_laravel_best_practices_rules_routing_routing, _agents_skills_laravel_best_practices_rules_scheduling_scheduling, _agents_skills_laravel_best_practices_rules_security_security, _agents_skills_laravel_best_practices_rules_style_style, _agents_skills_laravel_best_practices_rules_validation_validation [INFERRED 0.95]
- **Testing Best Practices Rule Suite** — _agents_skills_testing_best_practices_skill_skill, _agents_skills_testing_best_practices_rules_finding_features_finding_features, _agents_skills_testing_best_practices_rules_naming_naming, _agents_skills_testing_best_practices_rules_assertions_assertions, _agents_skills_testing_best_practices_rules_endpoint_tests_endpoint_tests, _agents_skills_testing_best_practices_rules_isolation_isolation, _agents_skills_testing_best_practices_rules_performance_performance, _agents_skills_testing_best_practices_rules_review_review [INFERRED 0.95]
- **Form Request and HTTP Concerns** — _agents_skills_laravel_best_practices_rules_routing_routing, _agents_skills_laravel_best_practices_rules_validation_validation, _agents_skills_laravel_best_practices_rules_security_security [INFERRED 0.75]
- **§3.1 Classification Resolution Chain (5 steps)** — explicit_metadata_matcher, user_classification_correction_lookup_matcher, curated_rule_matcher, heuristic_pattern_matcher, unknown_fallback_matcher [EXTRACTED 1.00]
- **Backup Engine D1-D8 Decisions (str-013)** — backup_runner, detached_container_pattern, parse_on_laravel_side, restic_json_parser, database_container_detector, create_backup_job, cleanup_old_backups_job, run_backup_plan_job, cron_schedule [EXTRACTED 1.00]
- **Storage Discovery Parser Suite** — storage_discovery_service, container_mount_parser, docker_volume_size_parser, backup_policy_declaration_parser [EXTRACTED 1.00]
- **Horizon Configuration Skill Files** — _pi_skills_configuring-horizon_skill_md_horizon_configuration, _pi_skills_configuring-horizon_references_supervisors_md_supervisor_balancing, _pi_skills_configuring-horizon_references_notifications_md_notifications_alerts [EXTRACTED 1.00]
- **Horizon Reference Documents** — _pi_skills_configuring-horizon_references_metrics_md_metrics_snapshots, _pi_skills_configuring-horizon_references_notifications_md_notifications_alerts, _pi_skills_configuring-horizon_references_supervisors_md_supervisor_balancing [EXTRACTED 1.00]
- **Laravel Best Practices Rule Files** — _pi_skills_laravel-best-practices_rules_architecture_md_architecture_best_practices, _pi_skills_laravel-best-practices_rules_eloquent_md_eloquent_best_practices, _pi_skills_laravel-best-practices_rules_db-performance_md_db_performance_best_practices [EXTRACTED 1.00]
- **Laravel Best Practices Rules** — _pi_skills_laravel_best_practices_rules_http_client, _pi_skills_laravel_best_practices_rules_mail, _pi_skills_laravel_best_practices_rules_migrations, _pi_skills_laravel_best_practices_rules_queue_jobs, _pi_skills_laravel_best_practices_rules_routing, _pi_skills_laravel_best_practices_rules_scheduling, _pi_skills_laravel_best_practices_rules_security, _pi_skills_laravel_best_practices_rules_style, _pi_skills_laravel_best_practices_rules_validation [EXTRACTED 1.00]
- **Testing Best Practices Rules** — _pi_skills_testing_best_practices_skill, _pi_skills_testing_best_practices_rules_assertions, _pi_skills_testing_best_practices_rules_endpoint_tests, _pi_skills_testing_best_practices_rules_finding_features, _pi_skills_testing_best_practices_rules_isolation, _pi_skills_testing_best_practices_rules_naming, _pi_skills_testing_best_practices_rules_performance, _pi_skills_testing_best_practices_rules_review [EXTRACTED 1.00]
- **Frontend Development Skills** — _pi_skills_livewire_development_skill, _pi_skills_livewire_development_reference_javascript_hooks, _pi_skills_tailwindcss_development_skill [INFERRED 0.75]
- **Laravel-first-party skill set** — skills_fluxui_development_skill, skills_fortify_development_skill, skills_infer_conventions_skill, skills_laravel_best_practices_skill [INFERRED 0.75]
- **Consistency-first methodology (document reality, don't improve)** — skills_infer_conventions_skill, skills_laravel_best_practices_skill, skills_infer_conventions_references_checklist [INFERRED 0.75]
- **Laravel best-practices rule index** — skills_laravel_best_practices_skill, skills_laravel_best_practices_rules_advanced_queries, skills_laravel_best_practices_rules_architecture, skills_laravel_best_practices_rules_blade_views, skills_laravel_best_practices_rules_caching, skills_laravel_best_practices_rules_collections, skills_laravel_best_practices_rules_config, skills_laravel_best_practices_rules_db_performance, skills_laravel_best_practices_rules_eloquent, skills_laravel_best_practices_rules_error_handling, skills_laravel_best_practices_rules_events_notifications, skills_laravel_best_practices_rules_http_client, skills_laravel_best_practices_rules_mail, skills_laravel_best_practices_rules_migrations, skills_laravel_best_practices_rules_queue_jobs, skills_laravel_best_practices_rules_routing [INFERRED 0.95]
- **Testing Best Practices Rule Files** — skills_testing_best_practices_rules_finding_features_finding_features, skills_testing_best_practices_rules_naming_naming, skills_testing_best_practices_rules_assertions_assertions, skills_testing_best_practices_rules_endpoint_tests_endpoint_tests, skills_testing_best_practices_rules_test_data_test_data, skills_testing_best_practices_rules_isolation_isolation, skills_testing_best_practices_rules_security_security_tests, skills_testing_best_practices_rules_performance_performance, skills_testing_best_practices_rules_review_review [INFERRED 0.85]
- **Laravel Best Practices Rule Files** — skills_laravel_best_practices_rules_scheduling_laravel_task_scheduling, skills_laravel_best_practices_rules_security_security_best_practices, skills_laravel_best_practices_rules_style_convention_style, skills_laravel_best_practices_rules_validation_validation_forms [INFERRED 0.75]
- **Laravel Frontend Stack Skills** — skills_livewire_development_skill_livewire_development, skills_livewire_development_reference_javascript_hooks_js_integration, skills_tailwindcss_development_skill_tailwind_development [INFERRED 0.65]
- **Classification Resolution Pipeline (5 matchers)** — docs_build_order_md_explicit_metadata_matcher, docs_build_order_md_user_classification_correction_lookup, docs_build_order_md_curated_rule_matcher, docs_build_order_md_heuristic_pattern_matcher, docs_build_order_md_unknown_fallback_matcher [EXTRACTED 1.00]
- **Domain Model Three Hard Boundaries** — docs_architecture_md_storage_item, docs_classification_model_md_classification, docs_backup_model_md_backup_plan_item [EXTRACTED 1.00]
- **Host Discovery Pipeline** — docs_build_order_md_connection_probe, docs_build_order_md_proxmox_guest_detector, docs_build_order_md_storage_discovery_service, docs_build_order_md_server_discovery_job [EXTRACTED 1.00]
- **Backup Engine Components** — docs_build_order_md_backup_runner, docs_build_order_md_restic_wrapper, docs_build_order_md_database_dump_engine, docs_build_order_md_run_backup_plan_job [EXTRACTED 1.00]
- **Plan Management Components** — docs_build_order_md_plan_finalization, docs_build_order_md_plan_diff_service, docs_backup_model_md_backup_plan, docs_backup_model_md_backup_plan_item [EXTRACTED 1.00]
- **Recovery Score Modifiers** — docs_verification_model_md_staleness_cap, docs_verification_model_md_unknown_data_penalty, docs_verification_model_md_recovery_score [EXTRACTED 1.00]
- **Core Spec Documents Cross-Reference Each Other** — docs_architecture_md, docs_classification_model_md, docs_backup_model_md, docs_verification_model_md, docs_roadmap_md [EXTRACTED 1.00]
- **Tier/DataNature/Policy Enums Share Color Rhythm** — docs_classification_model_md_tier_enum, docs_classification_model_md_data_nature_enum, docs_backup_model_md_policy_enum [EXTRACTED 1.00]
- **Security Boundary Testing Patterns** — agents_skills_testing_best_practices_rules_security_md_cross_tenant_access_testing, agents_skills_testing_best_practices_rules_security_md_escaping_user_content, agents_skills_testing_best_practices_rules_security_md_injection_testing, agents_skills_testing_best_practices_rules_security_md_unexpected_key_testing [EXTRACTED 1.00]
- **Mocking SSH2 for SshConnectionTest** — _ai_rules_unit_Mockery, _ai_rules_unit_SSH2, _ai_rules_unit_SshConnectionTest [INFERRED 0.85]
- **Clipboard mechanisms blocked without a secure context** — _ai_rules_views_navigator_clipboard_writeText, _ai_rules_views_document_execCommand, _ai_rules_views_secure_context [INFERRED 0.85]
- **CI job execution steps** — _github_workflows_tests_ci_job, _github_workflows_tests_checkout_action, _github_workflows_tests_setup_php_action, _github_workflows_tests_setup_node_action, _github_workflows_tests_composer_setup_script, _github_workflows_tests_composer_ci_check_script [EXTRACTED 1.00]
- **GitHub Actions tooling surface** — _github_dependabot_github_actions_ecosystem, _github_workflows_tests_checkout_action, _github_workflows_tests_setup_php_action, _github_workflows_tests_setup_node_action, _github_dependabot_dependabot_bot [EXTRACTED 1.00]
- **PHP CI pipeline stack** — _github_workflows_tests_php_8_5, _github_workflows_tests_composer_setup_script, _github_workflows_tests_composer_ci_check_script [INFERRED 0.85]
- **Security Test Cases** — _pi_skills_testing_best_practices_rules_security_cross_tenant_access, _pi_skills_testing_best_practices_rules_security_unprivileged_roles, _pi_skills_testing_best_practices_rules_security_escaping_user_provided_content, _pi_skills_testing_best_practices_rules_security_injection_into_dynamic_query_components, _pi_skills_testing_best_practices_rules_security_unexpected_key [EXTRACTED 1.00]
- **Laravel Factory Record Construction API** — _pi_skills_testing_best_practices_rules_test_data_create, _pi_skills_testing_best_practices_rules_test_data_make, _pi_skills_testing_best_practices_rules_test_data_recycle, _pi_skills_testing_best_practices_rules_test_data_sequence, _pi_skills_testing_best_practices_rules_test_data_beforeeach [EXTRACTED 1.00]
- **Classification system core fields** — agents_md_concept_data_nature, agents_md_concept_tier, agents_md_concept_classification_engine [EXTRACTED 0.95]
- **Services over fat models pattern** — agents_md_concept_classification_engine, agents_md_concept_backup_policy_resolver, agents_md_concept_recovery_score_calculator [EXTRACTED 1.00]
- **Frozen domain spec documents** — agents_md_docs_architecture, agents_md_docs_classification_model, agents_md_docs_backup_model [EXTRACTED 1.00]

## Communities (253 total, 46 thin omitted)

### Community 0 - "Backup Planning Pipeline"
Cohesion: 0.05
Nodes (53): App Rules, Backup Planning Rules, §3.1 Classification Resolution Chain (5 steps), ClassificationEngine, Classification Rules, ClassificationRunner, Classifications UI Rules, Connection Probe Rules (+45 more)

### Community 1 - "Data Nature & Tier Enums"
Cohesion: 0.11
Nodes (12): DataNature, Tier, Classification, UserClassificationCorrection, BackupPlanBuilder, BackupPolicyResolver, __construct(), makeCorrectionWithFullChain() (+4 more)

### Community 2 - "Backup Policy Matrix"
Cohesion: 0.08
Nodes (10): Policy, PlanBlockedException, BackupPlanItem, BackupPlanItemPolicy, Collection, PlanDiffService, PlanFinalization, PlanItemChange (+2 more)

### Community 3 - "Backup Context Model"
Cohesion: 0.12
Nodes (7): ClassificationRule, Illuminate\Database\Eloquent\Attributes\Fillable, Illuminate\Database\Eloquent\Attributes\Hidden, Illuminate\Database\Eloquent\Factories\HasFactory, Illuminate\Database\Eloquent\Model, Illuminate\Database\Eloquent\Relations\BelongsTo, Illuminate\Support\Carbon

### Community 4 - "App & Fortify Providers"
Cohesion: 0.06
Nodes (17): AppServiceProvider, FortifyServiceProvider, HorizonServiceProvider, CuratedRuleSnippetGenerator, Illuminate\Cache\RateLimiting\Limit, Illuminate\Console\Scheduling\Schedule, Illuminate\Foundation\Application, Illuminate\Foundation\Configuration\Exceptions (+9 more)

### Community 5 - "Mail & Migrations"
Cohesion: 0.10
Nodes (41): HTTP Client Best Practices, Laravel HTTP Client, Mail Best Practices, Mailable, Database Migrations, Migration Best Practices, Laravel Horizon, Queue and Job Best Practices (+33 more)

### Community 6 - "SSH Host Connection Errors"
Cohesion: 0.10
Nodes (16): AuthenticationException, ConnectionException, TimeoutException, HostConnectionTester, SshConnection, SshServerExecutor, phpseclib4\Crypt\RSA, phpseclib4\Exception\ConnectionClosedException (+8 more)

### Community 7 - "Database Seeders"
Cohesion: 0.07
Nodes (15): ApplicationSeeder, BackupDestinationSeeder, BackupPlanItemSeeder, BackupPlanSeeder, BackupSeeder, ClassificationRuleSeeder, ClassificationSeeder, DatabaseSeeder (+7 more)

### Community 8 - "Classification Matchers"
Cohesion: 0.10
Nodes (15): ExplicitMetadataMatcher, HeuristicPatternMatcher, UnknownFallbackMatcher, UserClassificationCorrectionLookupMatcher, ClassificationEngine, ClassificationRunner, Illuminate\Support\Collection, classificationSignature() (+7 more)

### Community 9 - "Frontend Dependencies"
Cohesion: 0.06
Nodes (35): dependencies, concurrently, @laravel/passkeys, laravel-vite-plugin, tailwindcss, @tailwindcss/vite, vite, vite-plus (+27 more)

### Community 10 - "User & Policies"
Cohesion: 0.10
Nodes (10): User, BackupDestinationPolicy, BackupPlanPolicy, ClassificationPolicy, UserClassificationCorrectionPolicy, Illuminate\Foundation\Auth\User, Illuminate\Notifications\Notifiable, Laravel\Fortify\Contracts\PasskeyUser (+2 more)

### Community 11 - "Profile & Request Validation"
Cohesion: 0.08
Nodes (13): ProfileValidationRules, StoreBackupDestinationRequest, StoreServerRequest, UpdateBackupDestinationRequest, UpdateServerRequest, Logout, Illuminate\Contracts\Validation\ValidationRule, Illuminate\Foundation\Http\FormRequest (+5 more)

### Community 12 - "Backup Run Jobs"
Cohesion: 0.10
Nodes (13): BackupStatus, Backup, BackupPlan, Carbon\Carbon, BackupFactory, BackupPlanFactory, static, RestoreFactory (+5 more)

### Community 13 - "Verification Enums & Factories"
Cohesion: 0.07
Nodes (14): VerificationRunKind, VerificationRunStatus, ApplicationFactory, BackupDestinationFactory, BackupPlanItemFactory, static, ClassificationFactory, static (+6 more)

### Community 14 - "Domain Doc Concepts"
Cohesion: 0.08
Nodes (31): AgentServerExecutor, BackupPlanItem, BackupPolicyResolver, BackupRecommendation (rejected), ClassificationEngine, data_nature, Disk Layout Advisor, Docker volumes (+23 more)

### Community 15 - "Storage & Rule Matchers"
Cohesion: 0.13
Nodes (13): Application, StorageItem, CuratedRuleMatcher, StorageItemSeeder, curatedDbRuleItem(), curatedMediaStackRuleItem(), curatedPlexRuleItem(), curatedRuleItem() (+5 more)

### Community 16 - "Restore & Discovery Jobs"
Cohesion: 0.13
Nodes (8): Server, ResticWrapper, RestoreRunner, Closure, Illuminate\Support\Facades\Config, cannedRestoreExecutor(), createRestorableFixtures(), makeRestoreRunner()

### Community 17 - "DB Container Detection"
Cohesion: 0.10
Nodes (3): DatabaseContainerDetector, ContainerMountParser, DatabaseContainerDetectorTest

### Community 18 - "Command Result Contracts"
Cohesion: 0.11
Nodes (11): CommandResult, ServerExecutor, ConnectionProbe, Mockery\MockInterface, cannedProbeExecutor(), runScanJob(), bindServingExecutorForPicker(), userWithKeyForPicker() (+3 more)

### Community 20 - "Fortify Account Actions"
Cohesion: 0.11
Nodes (11): CreateNewUser, ResetUserPassword, PasswordValidationRules, SshKeyGenerator, UserSshKeyFactory, Illuminate\Support\Facades\Validator, Illuminate\Validation\Rules\Password, Laravel\Fortify\Contracts\CreatesNewUsers (+3 more)

### Community 21 - "Discovery Size Resolution"
Cohesion: 0.08
Nodes (5): SizeUnresolvedReason, BackupPolicyDeclarationParser, DockerVolumeSizeParser, MountTypeDetector, cannedDiscoveryExecutor()

### Community 22 - "Restore & Cleanup Jobs"
Cohesion: 0.24
Nodes (11): RestoreStatus, CreateBackupJob, RunBackupPlanJob, RunRestoreJob, ServerDiscoveryJob, Illuminate\Bus\Queueable, Illuminate\Contracts\Queue\ShouldQueue, Illuminate\Foundation\Bus\Dispatchable (+3 more)

### Community 23 - "Backup Driver Enums"
Cohesion: 0.17
Nodes (6): BackupDriver, BackupDestination, ResticRepository, Illuminate\Database\QueryException, cannedBackupExecutor(), createBackupTestFixtures()

### Community 24 - "SSH Key Models & Policies"
Cohesion: 0.12
Nodes (6): UserSshKey, UserSshKeyPolicy, static, ServerFactory, UserSshKeySeeder, Illuminate\Support\Facades\DB

### Community 25 - "Backup Orchestration Rules"
Cohesion: 0.13
Nodes (24): Detached Launch + Poll Pattern, Build Order, BackupRunner, ClassificationRunner, CleanupOldBackupsJob, ConnectionProbe, CreateBackupJob, CuratedRuleMatcher (+16 more)

### Community 26 - "Horizon Scheduling Notifications"
Cohesion: 0.10
Nodes (22): Horizon Snapshot Scheduling, Metrics & Snapshots, Trim Snapshots Config, LongWaitDetected Event, Horizon Notification Routing, Notifications & Alerts, Waits Config, Balance Cooldown (+14 more)

### Community 27 - "Horizon Queue Balancing"
Cohesion: 0.14
Nodes (21): Metrics & Snapshots, metrics.trim_snapshots Retention, Notifications & Alerts, Horizon Built-In Notification Routing, waits Config (LongWaitDetected Threshold), Horizon Auto-Scaling Workers, Horizon Balancing Strategies (auto/simple/false), Supervisor & Balancing Configuration (+13 more)

### Community 28 - "Storage Mount Probes"
Cohesion: 0.10
Nodes (21): BackupPolicyDeclarationParser, Connection Cache Key Invariant (server_id + credential_hash), ConnectionProbe, ContainerMountParser, Discovery Batched Round Trips (max 7), DockerVolumeSizeParser, HostConnectionTester, Prefer Interface Extension Over Concrete Type-Hint (+13 more)

### Community 29 - "Laravel Query Builder"
Cohesion: 0.11
Nodes (21): Advanced Query Best Practices, addSelect() correlated subqueries, Composite indexes for queries, whereIn() IN subquery, setRelation() parent reuse, whereHas() EXISTS subquery, Collection Best Practices, #[CollectedBy] custom collections (+13 more)

### Community 30 - "CI & Dependabot"
Cohesion: 0.19
Nodes (20): Dependabot Configuration (dependabot.yml), Dependabot update cooldown, Dependabot, GitHub Actions package ecosystem, Dependabot grouped updates, Weekly update schedule, Tests CI Workflow (tests.yml), actions/checkout (v7.0.1) (+12 more)

### Community 31 - "LSBLK Output Parsing"
Cohesion: 0.13
Nodes (17): Security Tests, Cross-Tenant Access, Endpoint Tests (rules/endpoint-tests.md), Escaping User-Provided Content, Injection into Dynamic Query Components, Laravel Defenses (mass assignment / unauthorized access / unescaped output), Organization Factory, QuotaApproaching Notification (+9 more)

### Community 33 - "Config & User Factory"
Cohesion: 0.11
Nodes (9): static, UserFactory, Illuminate\Auth\Events\Verified, Illuminate\Auth\Notifications\ResetPassword, Illuminate\Support\Facades\Event, Illuminate\Support\Facades\Hash, Illuminate\Support\Facades\Notification, Illuminate\Support\Facades\URL (+1 more)

### Community 34 - "Architecture Docs"
Cohesion: 0.14
Nodes (20): Domain Docs, Frozen Spec, Architecture, AgentServerExecutor, Application, Data Flow Summary, Domain Model (Frozen for Phase 0), Server (+12 more)

### Community 35 - "Flux UI Development"
Cohesion: 0.13
Nodes (20): Flux UI Development skill, Blade components, Flux UI, Flux UI Pro, Heroicons, Livewire, Lucide, search-docs (+12 more)

### Community 36 - "Alpine Errors Skill"
Cohesion: 0.10
Nodes (18): $errors Magic Property, $intercept Magic Property, Livewire 4 JavaScript Integration, Alpine.js Integration, Async Actions, Class-Based Components, Livewire Islands, Livewire 4 (+10 more)

### Community 37 - "Proxmox Guest Detection"
Cohesion: 0.13
Nodes (5): ProxmoxGuestType, OsParser, ProxmoxGuestDetector, HostFactFactory, static

### Community 38 - "Cron Scheduling Support"
Cohesion: 0.19
Nodes (6): CronSchedule, Carbon\CarbonImmutable, Carbon\CarbonInterface, CarbonImmutable, Cron\CronExpression, CronScheduleTest

### Community 39 - "Disk Layout Script Generator"
Cohesion: 0.12
Nodes (3): ScriptGenerator, ByteSize, self

### Community 40 - "Community 40"
Cohesion: 0.12
Nodes (17): Composite Index Design, Advanced Query Best Practices, Correlated Subqueries & Conditional Aggregates, Atomic Cache Locks, Cache-Aside Reads (remember/flexible/memo/once), Caching Best Practices, Configuration Best Practices, env() Only in Config Files (+9 more)

### Community 42 - "Community 42"
Cohesion: 0.20
Nodes (4): VerificationRun, VerificationRunPolicy, RecoveryScoreFactory, VerificationRunSeeder

### Community 43 - "Community 43"
Cohesion: 0.13
Nodes (16): Backup Model, Backup, BackupDestination, BackupPlan, Backup Policy Pure Function, BackupPolicyResolver, Per-Destination Retention, Per-Plan Schedule (+8 more)

### Community 44 - "Community 44"
Cohesion: 0.14
Nodes (16): Authorization (Policies and Gates), Blade Output Escaping, Composer Audit, CSRF Protection, Encrypted Attribute Casts, Secure File Uploads, Mass Assignment Control, Query Parameter Binding (+8 more)

### Community 47 - "Community 47"
Cohesion: 0.24
Nodes (5): RecoveryScore, RecoveryScorePolicy, Illuminate\Auth\Access\AuthorizationException, Illuminate\Support\Facades\Date, Illuminate\Support\Facades\Gate

### Community 48 - "Community 48"
Cohesion: 0.17
Nodes (15): DiskLayoutAdvisory, Proxmox Detection as Host-Level Fact, Two-Script Split (Hypervisor vs Guest), EscalationResolver, RecoveryScoreCalculator, ScriptGenerator, Host-Context Escalation, Verification Model (+7 more)

### Community 49 - "Community 49"
Cohesion: 0.13
Nodes (14): /home/mohammad/opencode/**, command, enabled, type, command, extensions, lsp, laravel-lsp (+6 more)

### Community 50 - "Community 50"
Cohesion: 0.16
Nodes (3): MountType, static, StorageItemFactory

### Community 51 - "Community 51"
Cohesion: 0.14
Nodes (14): scripts, ci:check, dev, lint, lint:check, post-autoload-dump, post-create-project-cmd, post-root-package-install (+6 more)

### Community 52 - "Community 52"
Cohesion: 0.14
Nodes (13): Events and Notifications Best Practices, ShouldDispatchAfterCommit, Event/listener discovery, event:cache production optimization, HasLocalePreference, On-demand notifications, Queued notifications, viaQueues() channel routing (+5 more)

### Community 53 - "Community 53"
Cohesion: 0.17
Nodes (13): Architecture & Organization Conventions, Controllers & Routing Conventions, Database & Migrations Conventions, Detection Checklist, Eloquent & Models Conventions, Frontend & Views Conventions, Testing Conventions, Validation & HTTP Input Conventions (+5 more)

### Community 54 - "Community 54"
Cohesion: 0.18
Nodes (13): Security Tests Rule, Cross-Tenant Access Testing, Escaping User-Provided Content, Injection Into Dynamic Query Components, Mass Assignment Defense Testing, Unexpected Key Testing, Unprivileged Role Testing, Factories and Test Data Rule (+5 more)

### Community 55 - "Community 55"
Cohesion: 0.26
Nodes (3): HostFact, HostFactPolicy, HostFactSeeder

### Community 56 - "Community 56"
Cohesion: 0.24
Nodes (12): search-docs Documentation Tool, Architecture-Tagged Checklist Rows, 49 Detection Dimensions (Groups A-J), Detection Checklist (Genuine Forks), .ai/rules Path-Scoped Rules Store, Consistency First Principle, Infer Conventions Skill, Glob Mapping for Rule Scoping (+4 more)

### Community 57 - "Community 57"
Cohesion: 0.18
Nodes (5): DiskLayoutAdvisoryStatus, DiskLayoutAdvisoryFactory, static, makeAdvisoryUiHostFixture(), makeAdvisoryUiServer()

### Community 58 - "Community 58"
Cohesion: 0.17
Nodes (11): autoload-dev, psr-4, description, keywords, license, minimum-stability, name, prefer-stable (+3 more)

### Community 59 - "Community 59"
Cohesion: 0.17
Nodes (12): require, dragonmantank/cron-expression, laravel/chisel, laravel/fortify, laravel/framework, laravel/horizon, laravel/tinker, livewire/blaze (+4 more)

### Community 60 - "Community 60"
Cohesion: 0.17
Nodes (12): require-dev, fakerphp/faker, larastan/larastan, laravel/boost, laravel/pail, laravel/pao, laravel/pint, laravel/sail (+4 more)

### Community 61 - "Community 61"
Cohesion: 0.23
Nodes (12): HostFact, PathSignatureBuilder, Classification Model, Classification, ClassificationRule, Confidence Display-Only Constraint, Curated Rule Table, data_nature and tier Never Merged (+4 more)

### Community 62 - "Community 62"
Cohesion: 0.18
Nodes (11): Mail Best Practices, After-Commit Mail Dispatch, Markdown Mailables, Queued Mailables, Assertions Rule, Arrange-Act-Assert, Assert a Known Value, Subject-Specific Assertions (+3 more)

### Community 63 - "Community 63"
Cohesion: 0.20
Nodes (10): Migration Best Practices, Immutable Migrations, Design Indexes for Real Queries, Staged Schema Changes, Queue and Job Best Practices, Backoff for Transient Failures, Laravel Horizon, Job Batches (Bus::batch) (+2 more)

### Community 67 - "Community 67"
Cohesion: 0.20
Nodes (10): BackupRunner, BackupStatus Enum (RUNNING/COMPLETED/FAILED), CleanupOldBackupsJob, CreateBackupJob, CronSchedule, DatabaseContainerDetector, Detached Container Execution Pattern (launch-poll-finalize), Parse on Laravel Side, Never on Host (+2 more)

### Community 71 - "Community 71"
Cohesion: 0.22
Nodes (3): Illuminate\Foundation\Testing\TestCase, Illuminate\Support\Facades\Route, TestCase

### Community 72 - "Community 72"
Cohesion: 0.24
Nodes (10): Laravel Fortify Development skill, Fortify Actions (app/Actions/Fortify), Fortify Contracts, Fortify Features, FortifyServiceProvider, Laravel Fortify, Laravel Sanctum, SPA Authentication (+2 more)

### Community 73 - "Community 73"
Cohesion: 0.22
Nodes (10): Infer Conventions skill, .ai/rules, DTOs, Form Request validation, Laravel, PHPStan, Pint, record-rule (Boost MCP tool) (+2 more)

### Community 74 - "Community 74"
Cohesion: 0.22
Nodes (9): Routing and Controller Best Practices, Resource Controllers, Resource Routes, Implicit Route Model Binding, Validation and Forms Best Practices, after() Cross-Field Validation, Conditional Validation Rules, Form Requests (+1 more)

### Community 75 - "Community 75"
Cohesion: 0.22
Nodes (9): Security Best Practices, Authorization (Policies & Gates), CSRF Protection, Encrypted Attribute Casts, Mass Assignment Protection, Endpoint Tests Rule, Endpoint Coverage, Policy-Level Authorization Tests (+1 more)

### Community 76 - "Community 76"
Cohesion: 0.22
Nodes (9): Fakes, Mocks, and Determinism Rule, Time and Randomness Control, Framework Fakes, Mocking, Test Suite Performance Rule, Parallel Test Runs, Slow Test Profiling, CI Test Sharding (+1 more)

### Community 77 - "Community 77"
Cohesion: 0.25
Nodes (9): Naming and Structure Rule, it() vs test() Declaration Style, describe() Groups, Test File Layout, Reviewing Tests Rule, Test Value Review Checklist, Testing Best Practices Skill, Consistency First (+1 more)

### Community 79 - "Community 79"
Cohesion: 0.22
Nodes (9): Action classes, Architecture Best Practices, Action classes (handle/execute), Atomic locks (Cache::lock / lockForUpdate), Concurrency::run() parallel execution, Context facade, Contracts at boundaries, defer() post-response work (+1 more)

### Community 80 - "Community 80"
Cohesion: 0.22
Nodes (9): Queue and Job Best Practices, Failure backoff, Bus::batch() coordination, failed() terminal handling, Horizon, RateLimited queue middleware, retry_after reservation, retryUntil() time limits (+1 more)

### Community 81 - "Community 81"
Cohesion: 0.25
Nodes (9): Endpoint Tests Rule, Policy-Level Authorization Testing, Rule-Class Test Ownership, Tenant Isolation, Validation Testing, Cross-Tenant Access Tests, Escaping User-Provided Content Tests, Dynamic Query Injection Tests (+1 more)

### Community 82 - "Community 82"
Cohesion: 0.39
Nodes (8): Unit rule: mocked SSH2 in SshConnectionTest, CommandResult, Mockery, SSH2, SshConnection, SshConnectionTest, TimeoutException, isTimeout() stub

### Community 83 - "Community 83"
Cohesion: 0.25
Nodes (8): Action Class Pattern, Architecture Best Practices, Atomic Locks for Race Conditions, Constructor Injection, Context Facade for Request-Scoped Data, Contract Boundaries, Deferred Post-Response Work, Cache::add Atomic Conditional Write

### Community 84 - "Community 84"
Cohesion: 0.29
Nodes (8): Chunking for Large Datasets, Database Performance Best Practices, Eager Loading, Index Design for Query Patterns, Prevent Lazy Loading, Queries Out of Blade Templates, Select Only Needed Columns, withCount Relationship Counting

### Community 85 - "Community 85"
Cohesion: 0.25
Nodes (8): Livewire JavaScript Hooks Reference, Livewire Interceptor System, Livewire Magic Properties, Livewire Development Skill, Livewire Component Formats, Islands and Async Actions, Livewire 4, Test Impact Analysis

### Community 86 - "Community 86"
Cohesion: 0.46
Nodes (8): app/Actions/Fortify Action Classes, Laravel Fortify Development Skill, Fortify Email Verification, Fortify Headless Authentication Backend, Passkeys (WebAuthn), Fortify Login Rate Limiting, Fortify SPA Authentication Mode, Two-Factor Authentication (2FA/TOTP)

### Community 88 - "Community 88"
Cohesion: 0.32
Nodes (3): EscalationResolver, PathSignatureBuilder, Illuminate\Database\Eloquent\Collection

### Community 89 - "Community 89"
Cohesion: 0.25
Nodes (7): closeDeleteModal, confirmDelete({{ $passkey[, deletePasskey, disable, $dispatch(, pages, partials.settings-heading

### Community 90 - "Community 90"
Cohesion: 0.25
Nodes (7): confirmLikely({{ $classification->id }}), overrideConfident({{ $classification->id }}, , overrideLikely({{ $classification->id }}, , resolveUnknown({{ $classification->id }}, , toggleServer({{ $server->id }}), toggleEdit(, togglePromote({{ $correction->id }})

### Community 91 - "Community 91"
Cohesion: 0.32
Nodes (8): Caching Best Practices, Cache::add() atomic writes, Failover cache stores, Cache::flexible() stale-while-revalidate, Cache::memo() store memoization, once() in-process memoization, Cache::remember() cache-aside, Cache tags invalidation

### Community 92 - "Community 92"
Cohesion: 0.25
Nodes (7): Error Handling Best Practices, bootstrap/app.php handler callbacks, context() structured exception data, Exception report()/render() methods, JSON exception rendering policy, Exception report throttling (Lottery/Limit), ShouldntReport

### Community 93 - "Community 93"
Cohesion: 0.25
Nodes (8): Migration Best Practices, make:migration generation, Mirrored $attributes defaults, constrained() foreign keys, Deployed migrations immutable, Indexes for real queries, Honest down() rollbacks, Staged schema changes

### Community 94 - "Community 94"
Cohesion: 0.29
Nodes (7): Advanced Query Best Practices, Conditional Aggregates, Correlated Subquery Pattern, Component Attribute Merge, Blade and View Best Practices, View Composer Pattern, Laravel Best Practices Skill

### Community 95 - "Community 95"
Cohesion: 0.33
Nodes (7): Attribute Casts Method, Eloquent Best Practices, Global Scopes Sparingly, Local Scopes, Model-Aware Queries, Precise Relationship Types, whereBelongsTo

### Community 96 - "Community 96"
Cohesion: 0.29
Nodes (7): HTTP Client Best Practices, Explicit HTTP Client Timeouts, Idempotent Retry, HTTP Request Pooling, HTTP Client Testing Fakes, Unique Jobs (ShouldBeUnique), Outbound HTTP Testing

### Community 97 - "Community 97"
Cohesion: 0.29
Nodes (7): Convention and Style Best Practices, Laravel Helpers and Utilities, Project Naming Conventions, Tailwind CSS Development Skill, CSS-First Configuration (@theme), Tailwind Dark Mode, Tailwind CSS v4

### Community 98 - "Community 98"
Cohesion: 0.48
Nodes (7): Flux UI Development Skill, Flux UI Component Library, flux:icon Artisan Command, Flux UI Free Edition Components, Heroicons Default Icon Set, Lucide Icon Set, Tailwind CSS Styling for Flux

### Community 99 - "Community 99"
Cohesion: 0.43
Nodes (7): cursor() vs lazy() Tradeoff, Collection Best Practices, Higher-Order Collection Messages, lazy()/lazyById() Chunked Iteration, Database Performance Best Practices, preventLazyLoading Development Guard, N+1 Prevention & Eager Loading

### Community 101 - "Community 101"
Cohesion: 0.29
Nodes (7): pestphp/pest-plugin, php-http/discovery, config, allow-plugins, optimize-autoloader, preferred-install, sort-packages

### Community 102 - "Community 102"
Cohesion: 0.29
Nodes (6): confirmDelete({{ $destination->id }}), create, edit({{ $destination->id }}), pages.backups.partials.destination-form, setActiveTab(, toggleDetails({{ $backup->id }})

### Community 103 - "Community 103"
Cohesion: 0.33
Nodes (7): Policy Enum, ByteSize, DataNature Enum, Tier Enum, UI Foundations, Flux Component Library, Tier/DataNature/Policy Color Sync

### Community 104 - "Community 104"
Cohesion: 0.29
Nodes (6): Eloquent Best Practices, casts() attribute casts, Global scopes, Local scopes (#[Scope]), Model-aware queries, Precise relationship return types

### Community 105 - "Community 105"
Cohesion: 0.33
Nodes (4): Atomic Locks, Laravel Scheduler, Laravel Task Scheduling Best Practices, onOneServer()

### Community 106 - "Community 106"
Cohesion: 0.29
Nodes (7): Pest Architecture Testing, Finding Test Framework Features, Higher-Order Expectations, Built-in Laravel Assertions, Mutation Testing, Pest Test Features, Pest

### Community 107 - "Community 107"
Cohesion: 0.29
Nodes (7): Coverage and Determinism Checklists, Reviewing Tests Rule, Test Value Checklists, Architecture Tests, Feature Tests, Testing Rule Index, Testing Best Practices Skill

### Community 108 - "Community 108"
Cohesion: 0.47
Nodes (6): Laravel Fortify Development Skill, Fortify Features Array, Headless Authentication Backend, Passkeys WebAuthn, SPA Authentication, Two-Factor Authentication

### Community 109 - "Community 109"
Cohesion: 0.40
Nodes (6): Dispatch Queued Notifications After Commit, Event Discovery, Events and Notifications Best Practices, HasLocalePreference, Queue Slow Notifications, ShouldDispatchAfterCommit

### Community 110 - "Community 110"
Cohesion: 0.33
Nodes (6): Larastan, Laravel 13, Livewire 4, Pest, PHP 8.5, Pint

### Community 116 - "Community 116"
Cohesion: 0.33
Nodes (5): confirmHostRun({{ $advisory->id }}), generateScript({{ $advisory->id }}), regenerateScript({{ $advisory->id }}), reScan, retryScan

### Community 117 - "Community 117"
Cohesion: 0.33
Nodes (6): Blade and View Best Practices, $attributes->merge() attribute bags, @aware nested component props, Blade fragments, @pushOnce per-response scripts, View composers

### Community 118 - "Community 118"
Cohesion: 0.33
Nodes (5): Configuration Best Practices, App::environment() checks, env() only in config files, Encrypted .env secrets, Named domain values (enums/constants)

### Community 119 - "Community 119"
Cohesion: 0.33
Nodes (6): HTTP Client Best Practices, Explicit response error handling, Http::fake() test isolation, Http::pool() request concurrency, Retries and idempotency, Explicit HTTP timeouts

### Community 120 - "Community 120"
Cohesion: 0.33
Nodes (5): Routing and Controller Best Practices, Controllers focused on HTTP concerns, Implicit route model binding, Resource controllers, Scoped nested bindings

### Community 121 - "Community 121"
Cohesion: 0.33
Nodes (5): Laravel Convention and Style Best Practices, Str, Arr, Number, Uri Utilities, Idiomatic Laravel Syntax, Project Naming Conventions, Why-Focused Comments

### Community 122 - "Community 122"
Cohesion: 0.33
Nodes (6): Arrange-Act-Assert, Assertions Rule, expect() Chains, Format Expectations, Asserting Known Values, Named Response Assertions

### Community 123 - "Community 123"
Cohesion: 0.33
Nodes (6): Framework Fakes, Fakes, Mocks, and Determinism, LazilyRefreshDatabase, Mocking and Spies, Outbound HTTP Testing, Time and Randomness Control

### Community 124 - "Community 124"
Cohesion: 0.33
Nodes (6): Global Suite Fakes, Parallel Testing, Test Suite Performance Rule, CI Test Sharding, Fast Test Environment, Test Impact Analysis (--tia)

### Community 125 - "Community 125"
Cohesion: 0.50
Nodes (5): Views rule: clipboard copy over plain HTTP, Clipboard API, document.execCommand('copy'), navigator.clipboard.writeText(), Secure context (HTTPS/localhost)

### Community 126 - "Community 126"
Cohesion: 0.60
Nodes (5): Cache::flexible Stale-While-Revalidate, Cache::memo In-Store Memoization, Cache::remember Cache-Aside, Caching Best Practices, once() In-Process Memoization

### Community 127 - "Community 127"
Cohesion: 0.50
Nodes (5): Collection Best Practices, Cursor vs Lazy Iteration, Higher-Order Messages, lazyById for Safe Iteration, toQuery Bulk Operations

### Community 128 - "Community 128"
Cohesion: 0.40
Nodes (5): Error Handling Best Practices, Exception Context, Exception Report/Render Methods, ShouldntReport Interface, Throttle Exception Reports

### Community 130 - "Community 130"
Cohesion: 0.40
Nodes (5): autoload, psr-4, App\\, Database\\Factories\\, Database\\Seeders\\

### Community 131 - "Community 131"
Cohesion: 0.40
Nodes (5): extra, laravel, post-create-project, dont-discover, installer

### Community 132 - "Community 132"
Cohesion: 0.40
Nodes (4): Monolog\Handler\NullHandler, Monolog\Handler\StreamHandler, Monolog\Handler\SyslogUdpHandler, Monolog\Processor\PsrLogMessageProcessor

### Community 133 - "Community 133"
Cohesion: 0.40
Nodes (5): Apple Touch Icon (Laravel brand mark), Favicon ICO, Favicon SVG (Laravel brand mark), Shared Head Partial (links favicons), Welcome Blade View (links favicon)

### Community 134 - "Community 134"
Cohesion: 0.40
Nodes (4): Datasets and Bound Datasets, Parameterized Datasets, Eloquent Factories, Factories and Test Data Rule

### Community 135 - "Community 135"
Cohesion: 0.50
Nodes (4): Flux UI Components, Flux UI Free Edition, Flux UI Development Skill, Heroicons/Lucide Icon Integration

### Community 136 - "Community 136"
Cohesion: 0.50
Nodes (4): Configuration Best Practices, Encrypted Environment Files, env() Only in Config Files, Named Domain Values

### Community 137 - "Community 137"
Cohesion: 0.50
Nodes (4): Task Scheduling Best Practices, onOneServer, runInBackground, withoutOverlapping Lock

### Community 138 - "Community 138"
Cohesion: 0.67
Nodes (4): Action Class Extraction, Contracts at System Boundaries, Constructor & Method Dependency Injection, Architecture Best Practices

### Community 140 - "Community 140"
Cohesion: 0.50
Nodes (3): closeConfirm, confirmRestore, openConfirm

### Community 141 - "Community 141"
Cohesion: 0.50
Nodes (3): confirmTwoFactor, resetVerification, showVerificationIfNecessary

### Community 142 - "Community 142"
Cohesion: 0.50
Nodes (4): Issue Tracker, Gitea Issue Tracker, Triage Labels, Canonical Triage Labels

### Community 143 - "Community 143"
Cohesion: 0.67
Nodes (4): Stratum Site Favicon, Isometric 3D Cube/Box Shape, Storage Container Metaphor, Stratum Brand Identity

### Community 144 - "Community 144"
Cohesion: 0.50
Nodes (4): Crawler Policy, Disallow All Crawlers, Robots.txt, User-agent Wildcard

### Community 145 - "Community 145"
Cohesion: 0.50
Nodes (4): describe() Groups, Test File Layout, Naming and Structure Rule, it() and test() Functions

### Community 146 - "Community 146"
Cohesion: 0.67
Nodes (3): Component Attribute Bag & @pushOnce, Blade and View Best Practices, View Composers & @aware

### Community 147 - "Community 147"
Cohesion: 1.00
Nodes (3): Eloquent Best Practices, Global Scopes Applied Sparingly, Local Scopes (#[Scope])

## Ambiguous Edges - Review These
- `Livewire 4` → `Tailwind CSS v4`  [AMBIGUOUS]
  .agents/skills/tailwindcss-development/SKILL.md · relation: conceptually_related_to
- `main branch` → `Pull request trigger`  [AMBIGUOUS]
  .github/workflows/tests.yml · relation: conceptually_related_to
- `Apple Touch Icon (Laravel brand mark)` → `Shared Head Partial (links favicons)`  [AMBIGUOUS]
  public/apple-touch-icon.png · relation: conceptually_related_to

## Knowledge Gaps
- **535 isolated node(s):** `Controller`, `$schema`, `name`, `type`, `description` (+530 more)
  These have ≤1 connection - possible missing edges or undocumented components. (Counts symbols only; 911 node(s) total have ≤1 connection when file, concept and rationale nodes are included.)
- **46 thin communities (<3 nodes) omitted from report** — run `graphify query` to explore isolated nodes.

## Suggested Questions
_Questions this graph is uniquely positioned to answer:_

- **What is the exact relationship between `Livewire 4` and `Tailwind CSS v4`?**
  _Edge tagged AMBIGUOUS (relation: conceptually_related_to) - confidence is low._
- **What is the exact relationship between `main branch` and `Pull request trigger`?**
  _Edge tagged AMBIGUOUS (relation: conceptually_related_to) - confidence is low._
- **What is the exact relationship between `Apple Touch Icon (Laravel brand mark)` and `Shared Head Partial (links favicons)`?**
  _Edge tagged AMBIGUOUS (relation: conceptually_related_to) - confidence is low._
- **Why does `User` connect `User & Policies` to `Community 129`, `Backup Policy Matrix`, `Backup Context Model`, `Data Nature & Tier Enums`, `Database Seeders`, `Classification Matchers`, `Profile & Request Validation`, `Backup Run Jobs`, `Verification Enums & Factories`, `Command Result Contracts`, `Fortify Account Actions`, `Restore & Cleanup Jobs`, `Backup Driver Enums`, `SSH Key Models & Policies`, `Domain Entity Cluster`, `Config & User Factory`, `Proxmox Guest Detection`, `Community 42`, `Community 46`, `Community 47`, `Community 55`, `Community 57`, `Community 64`, `Community 65`, `Community 100`, `Community 111`, `Community 112`, `Community 113`?**
  _High betweenness centrality (0.086) - this node is a cross-community bridge._
- **Why does `Server` connect `Restore & Discovery Jobs` to `Data Nature & Tier Enums`, `Backup Policy Matrix`, `Backup Context Model`, `Community 129`, `SSH Host Connection Errors`, `Database Seeders`, `Classification Matchers`, `Backup Run Jobs`, `Verification Enums & Factories`, `Storage & Rule Matchers`, `Command Result Contracts`, `Discovery Size Resolution`, `Restore & Cleanup Jobs`, `Backup Driver Enums`, `SSH Key Models & Policies`, `Domain Entity Cluster`, `Proxmox Guest Detection`, `Community 41`, `Community 42`, `Community 46`, `Community 47`, `Community 50`, `Community 55`, `Community 57`, `Community 71`, `Community 78`, `Community 87`, `Community 100`?**
  _High betweenness centrality (0.076) - this node is a cross-community bridge._
- **Why does `Laravel Fortify Development skill` connect `Community 72` to `Config & User Factory`, `Flux UI Development`?**
  _High betweenness centrality (0.063) - this node is a cross-community bridge._
- **What connects `Controller`, `$schema`, `name` to the rest of the system?**
  _535 weakly-connected nodes found - possible documentation gaps or missing edges._