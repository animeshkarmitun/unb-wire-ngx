# Phase 3B — Client Channels/Audit Migration & God-Component Decomposition Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Eliminate `clients.notes` JSON overloading (migrate email channel config to `client_channels` and activity events to `audit_logs` with legacy read fallback) and decompose the 6 Livewire god components (`AddNews`, `ClientsManager`, `PhotoManager`, `DeliverySettings`, `PackagesManager`, `RolesManager`) into thin UI wrappers backed by cohesive domain services and repositories.

**Architecture:** One additive PostgreSQL-safe migration expands `client_channels_type_check` to allow `'email'` and backfills existing `clients.notes.channels.email` rows into `client_channels`; writes stop mutating `notes.channels.email` and `notes.activity`, while reads prefer `client_channels` / `audit_logs` and fall back to legacy `notes` (`DEC-023` parity with `A1=1`). Each of the 6 Livewire components keeps every Blade `wire:*` property/method and JS hook signature intact while delegating orchestration, persistence, and duplicate upload/channel/package/role logic into focused services/repositories (`StoryService`, `DocxImportService`, `AiService`, `MediaUploadService`, `MediaDeskService`, `ClientService`, `PortalAccountService`, `PackageService`, `RoleManagementService`).

**Tech Stack:** Laravel 12, PHP 8.4, PostgreSQL 16 (production/CI) / SQLite (local tests), Livewire 3, Blade + Alpine, PHPUnit 11, Laravel Pint.

**Spec:** [`audit-report.md`](file:///C:/Users/WEB/.gemini/antigravity/brain/bf923ad4-59d5-4b98-9388-af690e55e8bb/audit-report.md) (Phase 3 #1), [`app-data/v1-database-design.md`](../../app-data/v1-database-design.md) §1/§3/§7, [`AGENTS.md`](../../AGENTS.md) §2 & §6.

## Global Constraints

- **No silent overwrites or lazy-loading crashes:** `Model::preventLazyLoading(! app()->isProduction())` and `Model::preventAccessingMissingAttributes()` remain active; eager-load every relation touched by extracted services/views.
- **Database rules (`v1-database-design.md` §1):** All timestamps are `timestamptz` (never bare `$table->timestamp()`); PostgreSQL `CHECK` constraints must drop cleanly and re-add in migrations; SQLite runs skip raw PG constraint SQL (`DB::getDriverName() === 'pgsql'`).
- **RBAC server-side checks:** Every mutating Livewire action retains `RbacService::assertCan()` (or `auth()->user()?->isSuperAdmin()` where required in `PackagesManager`/`RolesManager`).
- **Blade & JS contract stability:** Public properties, URL `#[QueryString]`/`$queryString`, Livewire event names (`toast`, `quill-set-content`, `draft-autosaved`, `archive-uploaded`), and `resources/js/wizard/wizard-main.js` `wireComponent.call(...)` method names stay 100% compatible without breaking views.
- **No duplicate logic or unused god helpers:** Extract shared WebP/media upload persistence (`AddNews::storeUploadedAsset` + `PhotoManager::handleUploads`) once into `MediaUploadService`; wire unused `PackageRepository` and `RoleRepository` methods instead of bypassing them.
- **CI Quality Gates:** `php artisan test --coverage-clover=coverage.xml --min=85`, `php scripts/schema-parity-check.php`, `php vendor/bin/pint --dirty --test`, `php -l`, `npm run build`, `npm --prefix portal run build`.

## Review Focus

1. **Legacy un-migrated `clients.notes` email config on existing tests/fixtures:** Factories or pre-migration rows with only `clients.notes['channels']['email']` (no `client_channels` `type = 'email'` row) must still deliver/skip correctly via legacy read fallback in `SendStoryEmail` and `FanoutStory`, without double-sending when an active `email` `ClientChannel` row exists.
2. **`email` channel in `FanoutStory` vs `deliveries`:** Once `client_channels` contains `type = 'email'`, `FanoutStory` loops `client->clientChannels` (`active`) — an active `'email'` channel must trigger `SendStoryEmail` cleanly and update delivery status without falling through unhandled or double-dispatching.
3. **Deactivated/paused `'email'` `ClientChannel` status:** If a client has a `disabled`/`paused` `'email'` row in `client_channels` whose stale `clients.notes` still says `channels.email.on = true`, the `client_channels` row status MUST win (fail closed; never revive from stale JSON fallback).
4. **AddNews `$version` property & wizard JS bridge:** Restoring a version or autosaving in `AddNews` sets `$this->version` (`public int $version = 1;` must be declared so Livewire state/missing-attribute checks don't miss it), and `wizard-main.js` calls (`go`, `syncBody`, `setFeatured`, `toggleMedia`, `attachInline`, `updateAttachedMedia`, `promoteToFeatured`, `reorderMedia`, `addTag`) stay directly on `AddNews`.
5. **SQLite vs PostgreSQL migration & `audit_logs` immutability:** The new migration must run cleanly on both PostgreSQL 16 (where `client_channels_type_check` exists and `audit_logs` is append-only) and SQLite (where `CHECK` alter uses Laravel's schema or PG guard without failing), and `ClientService::getClientMeta()` merges `audit_logs` with legacy `notes.activity` chronologically without writing into `audit_logs` triggers illegally (only inserts).

---

## File Map (Overview)

- **Database:**
  - Create: `database/migrations/2026_11_30_000001_add_email_channel_type_and_backfill_client_notes.php`
  - Modify: `database/seeders/ClientSeeder.php`
  - Modify: `scripts/schema-parity-check.php`
- **Services & Repositories (Task 1–7):**
  - Modify: `app/Repositories/ClientRepository.php`
  - Modify: `app/Services/ClientService.php`, `app/Services/PortalAccountService.php`
  - Modify: `app/Jobs/FanoutStory.php`, `app/Jobs/SendStoryEmail.php`
  - Create: `app/Services/Media/MediaUploadService.php`, `app/Services/Media/MediaDeskService.php`
  - Modify: `app/Services/DocxImportService.php`, `app/Services/AiService.php`, `app/Services/StoryService.php`, `app/Services/Billing/QuotaService.php`
  - Create: `app/Services/PackageService.php`, `app/Services/RoleManagementService.php`
  - Modify: `app/Repositories/RoleRepository.php` (reuse existing methods, add only missing query helpers if needed)
- **Livewire Components (thin wrappers, Task 2–7):**
  - Modify: `app/Livewire/Admin/ClientsManager.php`, `app/Livewire/Admin/DeliverySettings.php` (plus `resources/views/livewire/admin/delivery-settings.blade.php` if still reading `$client->notes` for email)
  - Modify: `app/Livewire/Admin/AddNews.php`
  - Modify: `app/Livewire/Admin/PhotoManager.php`
  - Modify: `app/Livewire/Admin/PackagesManager.php`
  - Modify: `app/Livewire/Admin/RolesManager.php`
- **Docs:**
  - Modify: `docs/knowledge-inventory/decisions.md` (`DEC-023`), `docs/knowledge-inventory/architecture.md`, `docs/knowledge-inventory/data-model.md`

---

### Task 1: Migrate `email` channel & client activity out of `clients.notes`

**Files:**
- Create: `database/migrations/2026_11_30_000001_add_email_channel_type_and_backfill_client_notes.php`
- Modify: `app/Repositories/ClientRepository.php:154-218`
- Modify: `app/Services/ClientService.php:102-159, 195-280, 300-760`
- Modify: `app/Jobs/FanoutStory.php:158-215`
- Modify: `app/Jobs/SendStoryEmail.php:31-87`
- Modify: `database/seeders/ClientSeeder.php`
- Modify: `scripts/schema-parity-check.php`
- Test: `tests/Feature/ClientNotesMigrationTest.php` (new), `tests/Feature/EmailFanoutTest.php`, `tests/Feature/SendStoryEmailTest.php`, `tests/Feature/DeliverySettingsTest.php`, `tests/Feature/FtpConnectionTest.php`, `tests/Feature/ClientsManagerTest.php`

**Interfaces:**
- Produces:
  - `ClientRepository::emailChannelFor(int $clientId): ?ClientChannel`
  - `ClientRepository::upsertEmailChannel(int $clientId, array $config, string $status): ClientChannel`
  - `ClientRepository::recentActivityFor(int $clientId, int $limit = 20): array` (queries `audit_logs` for `entity_type = 'client'` and maps to `[{c, t, w}]`)
  - `ClientService::resolveEmailConfig(Client $client): array` (returns `['on' => bool, 'list' => string[], 'alerts' => array]`, preferring `ClientChannel(type='email')` over legacy `notes.channels.email`)

- [ ] **Step 1: Write failing tests for `'email'` channel type, backfill migration, read fallback, disabled-channel precedence, and `audit_logs` activity**
  - In `tests/Feature/ClientNotesMigrationTest.php`:
    1. `test_client_channel_allows_email_type()`: creates `ClientChannel::create(['client_id' => ..., 'type' => 'email', 'config' => ['list' => ['a@b.com'], 'alerts' => ['breaking' => true]], 'status' => 'active'])` and asserts persistence.
    2. `test_fanout_and_send_story_email_use_email_channel_and_respect_disabled_channel_over_stale_notes()`: seeds active client with BOTH `notes.channels.email.on = true` AND `ClientChannel(type='email', status='disabled')`, asserts `SendStoryEmail` is NOT queued / sends 0 mail; then enables `ClientChannel` (`status='active'`), asserts `SendStoryEmail` dispatches once (no double dispatch) and sends to `ClientChannel.config['list']`.
    3. `test_legacy_notes_email_fallback_still_works_when_no_email_channel_row_exists()`: asserts existing `EmailFanoutTest` / `SendStoryEmailTest` contract holds when `ClientChannel(type='email')` is absent.
    4. `test_migration_backfills_notes_email_config_to_client_channels()`: inserts row with `notes` containing `channels.email`, invokes migration `up()`, asserts `client_channels` row (`type='email'`, `status='active'|'disabled'`, `config.list`, `config.alerts`) exists.
    5. `test_channel_and_ftp_mutations_write_audit_logs_not_notes_activity()`: toggles email/ftp channel and asserts `audit_logs` row exists for `entity_type = 'client'` and `ClientService::getClientMeta()` returns it in `activity` without overwriting `clients.notes['activity']`.
- [ ] **Step 2: Run tests to verify failure**
  - Run: `php artisan test tests/Feature/ClientNotesMigrationTest.php` -> Expected FAIL (missing methods / check constraint).
- [ ] **Step 3: Create migration `2026_11_30_000001_add_email_channel_type_and_backfill_client_notes.php`**
  - When `DB::getDriverName() === 'pgsql'`, `ALTER TABLE client_channels DROP CONSTRAINT IF EXISTS client_channels_type_check` and `ADD CONSTRAINT client_channels_type_check CHECK (type IN ('api','ftp','webhook','email'))`.
  - In `up()`, extract idempotent backfill helper scanning `clients` in chunks (`whereNotNull('notes')`): for each client having `notes.channels.email` array and no existing `client_channels` (`type = 'email'`) row, insert row into `client_channels` (`status => ! empty($em['on']) ? 'active' : 'disabled'`, `config => ['list' => $em['list'] ?? [], 'alerts' => $em['alerts'] ?? [], 'health' => $em['health'] ?? null]`). Strip `'channels'` key from `clients.notes` JSON when updating only if needed or keep non-channel metadata clean (keep `down()` safe).
- [ ] **Step 4: Add `emailChannelFor`, `upsertEmailChannel`, and `recentActivityFor` to `ClientRepository`, and update `ClientService`, `FanoutStory`, `SendStoryEmail`, `ClientSeeder`, and `schema-parity-check.php`**
  - Update `ClientService`:
    - `onboardClient()`: insert `'email'` into `client_channels` instead of `notes.channels.email`; log `'client.onboarded'` via `AuditLogRepository::log(..., 'client', $client->id, ...)` instead of writing `notes['activity']`. Fix any UTF-8 mojibake em-dashes in `ClientService` (`—`).
    - `toggleChannel('email')`, `addEmailRecipient()`, `removeEmailRecipient()`: mutate `client_channels` (`type='email'`) via `ClientRepository::upsertEmailChannel()` + log via `AuditLogRepository::log()` — do NOT write `channels` or `activity` to `clients.notes`.
    - `testFtpConnection()`, `saveFtpCredentials()`, `regenerateApiKey()`, `saveWebhookUrl()`, `changePackage()`, `pauseClient()`, `resumeClient()`, `deactivateClient()`, `reactivateClient()`: log client events to `AuditLogRepository` instead of mutating `clients.notes['activity']`.
    - `getClientMeta()`: merge `ClientRepository::recentActivityFor($client->id)` ahead of any legacy `notes['activity']`, and populate `$meta['channels']['email']` from `resolveEmailConfig($client)` so Livewire/Blade consumers keep reading `$meta['channels']['email']` without DB schema breakage.
    - `exportCsv()`: read email channel enabled state from eager-loaded `$client->clientChannels` (falling back to `notes.channels.email.on` only when no `email` channel row exists).
  - Update `FanoutStory`:
    - Handle `$ch->type === 'email'` inside the `foreach ($client->clientChannels as $ch)` loop (dispatch `SendStoryEmail`, mark `deliveries` row `'sent'`); if client has NO `email` channel row at all, retain legacy fallback check on `notes.channels.email.on`. Never dispatch `SendStoryEmail` twice for the same client.
  - Update `SendStoryEmail`:
    - Load `ClientRepository::emailChannelFor($client->id)`. If a `ClientChannel` (`type='email'`) exists, use its `status === 'active'` and `config` (`list`, `alerts`) exclusively (do NOT fall back to `notes` if disabled!). Only fall back to `notes.channels.email` when no `email` `ClientChannel` row exists.
  - Update `ClientSeeder.php`, `DeliverySettingsTest.php`, `FtpConnectionTest.php`, `ClientsManagerTest.php` (if any assert `notes['activity']` / `notes['channels']['email']`), and add parity check in `scripts/schema-parity-check.php` confirming `client_channels_type_check` includes `'email'`.
- [ ] **Step 5: Run tests to verify pass**
  - Run: `php artisan test tests/Feature/ClientNotesMigrationTest.php tests/Feature/EmailFanoutTest.php tests/Feature/SendStoryEmailTest.php tests/Feature/ClientsManagerTest.php tests/Feature/DeliverySettingsTest.php tests/Feature/FtpConnectionTest.php tests/Feature/Repositories/ClientRepositoryTest.php` -> All PASS.

---

### Task 2: Decompose `ClientsManager` & `DeliverySettings` (Client Channel/Portal/Quota Operations)

**Files:**
- Modify: `app/Services/ClientService.php`, `app/Services/PortalAccountService.php`, `app/Services/Billing/QuotaService.php`
- Modify: `app/Repositories/ClientRepository.php`
- Modify: `app/Livewire/Admin/ClientsManager.php` (reduce from 863 lines to thin Livewire UI layer)
- Modify: `app/Livewire/Admin/DeliverySettings.php` (reduce from 706 lines to thin Livewire UI layer; wire `ClientService`, `ClientRepository`, `SettingRepository`, `CsvSanitizer`)
- Modify: `resources/views/livewire/admin/delivery-settings.blade.php` (if any direct `notes` usage remains for email/activity; preserve wire bindings)
- Test: `tests/Feature/ClientsManagerTest.php`, `tests/Feature/DeliverySettingsTest.php`, `tests/Feature/FtpConnectionTest.php`, `tests/Feature/PortalAccountTest.php`, `tests/Feature/QuotaEnforcementTest.php`

**Interfaces:**
- Consumes from Task 1: `ClientService::resolveEmailConfig()`, `ClientRepository::upsertEmailChannel()`, `SettingRepository` (`getDeliveryConfig()`, `set()`).
- Produces:
  - `QuotaService::saveClientOverrides(Client $client, ?int $storiesQuota, ?int $mediaQuota, int $actorId): void`
  - `QuotaService::clearClientOverrides(Client $client, int $actorId): void`
  - `PortalAccountService::toggleDeliveryManager(Client $client, int $clientUserId): ClientUser`
  - `ClientRepository::paginateAdminList(string $search, string $statusFilter, string $tierFilter, string $sort, int $perPage = 15): LengthAwarePaginator` (plus `statusStats(): array` replacing unpaginated `->get()` scan in `ClientsManager::render()`)
  - `ClientService::saveDeliveryCredentials(Client $client, array $sftpInput, array $channels, string $wireFormat, string $pushSchedule): void`
  - `ClientService::saveWebhookAndApiConfig(Client $client, string $webhookUrl, array $triggers): void`
  - `ClientService::saveEmailAlertsConfig(Client $client, array $recipients, array $alerts): void`
  - `ClientService::exportDeliveriesCsv(Client $client): string` (using `CsvSanitizer`)

- [ ] **Step 1: Write failing tests covering extracted `QuotaService` override helpers, `PortalAccountService::toggleDeliveryManager()`, `ClientRepository::paginateAdminList()`, and `DeliverySettings` engine/alert/SFTP/webhook delegation**
- [ ] **Step 2: Run tests to verify failure**
  - Run: `php artisan test tests/Feature/ClientsManagerTest.php tests/Feature/DeliverySettingsTest.php` -> Expected FAIL on new service methods.
- [ ] **Step 3: Move direct Eloquent/DB logic out of `ClientsManager` into `QuotaService`, `PortalAccountService`, and `ClientRepository`**
  - Replace `ClientsManager::render()` full-table `->get()` with `ClientRepository::paginateAdminList(...)` + `statusStats()`.
  - Delegate `saveQuotaOverrides`, `clearQuotaOverrides`, `toggleDeliveryManager`, and `initDrawerFields` queries to services/repositories while keeping all public Livewire properties, validation rules, RBAC assertions, and `$this->getClientMeta` / `$this->clientHasIssue` / `$this->clientRoles` Blade contracts intact.
- [ ] **Step 4: Move direct FTP/channel/webhook/alert/CSV/settings DB logic out of `DeliverySettings` into `ClientService`, `ClientRepository`, and `SettingRepository`**
  - Replace duplicated `DeliverySettings::testConnection()` FTP check with `ClientService::testFtpConnection()`.
  - Route `saveAlertSettings()` to `ClientService::saveEmailAlertsConfig()` (`client_channels` `type='email'`, never `clients.notes`).
  - Route `saveEngineRules()` to `SettingRepository::set('delivery', ...)`, and `fetchDownloads()` to `ClientRepository::recentDownloads()`.
  - Keep every `wire:model` property (`sftpHost`, `chanEnglishWire`, `emailRecipients`, `alertBreaking`, etc.) and action (`togglePushMaster`, `testConnection`, `saveCredentials`, `savePushSettings`, `confirmRegenerateKey`, `saveApiSettings`, `addEmailRecipient`, `removeEmailRecipient`, `saveAlertSettings`, `exportCsv`, `saveEngineRules`) working identically.
- [ ] **Step 5: Run tests to verify pass**
  - Run: `php artisan test tests/Feature/ClientsManagerTest.php tests/Feature/DeliverySettingsTest.php tests/Feature/FtpConnectionTest.php tests/Feature/PortalAccountTest.php` -> All PASS.

---

### Task 3: Extract `MediaUploadService` & `MediaDeskService` — Decompose `PhotoManager`

**Files:**
- Create: `app/Services/Media/MediaUploadService.php` (shared upload + WebP conversion + `MediaAsset` creation + `GenerateDerivatives::dispatch`, eliminating duplication with `AddNews::storeUploadedAsset`)
- Create: `app/Services/Media/MediaDeskService.php` (approval/rejection/reedit workflow, bulk approve/assign package, stack cover, ZIP export, AI metadata suggestions)
- Modify: `app/Repositories/MediaRepository.php` (add client download usage summary query extracted from `PhotoManager::selectAsset`)
- Modify: `app/Livewire/Admin/PhotoManager.php` (reduce from 759 lines to thin Livewire UI layer)
- Test: `tests/Feature/PhotoManagerTest.php`, `tests/Feature/WebpUploadConversionTest.php`, `tests/Feature/MediaEmbargoTest.php`, `tests/Feature/MediaDuplicateTest.php`, `tests/Feature/ApPhotoManagerTest.php`

**Interfaces:**
- Produces:
  - `MediaUploadService::storeUploadedAsset(UploadedFile $file, User $actor, bool $keepOriginalFormat = false, ?int $batchId = null, array $meta = []): MediaAsset`
  - `MediaDeskService::approveAsset(MediaAsset $asset, User $actor, array $metadata = []): MediaAsset`
  - `MediaDeskService::approveBatch(MediaBatch $batch, User $actor): int`
  - `MediaDeskService::rejectOrRequestEdit(string $type, int $targetId, string $reason, ?string $note, User $actor): void`
  - `MediaDeskService::setStackCover(int $batchId, int $assetId): void`
  - `MediaDeskService::suggestMetadata(MediaAsset $asset, User $actor): array`
  - `MediaDeskService::buildAdminZip(array $assetIds, User $actor): string` (returns temporary ZIP file path)

- [ ] **Step 1: Write unit/feature test assertions for `MediaUploadService::storeUploadedAsset()` and `MediaDeskService` batch/asset review flows**
- [ ] **Step 2: Run tests to verify failure**
- [ ] **Step 3: Implement `MediaUploadService` and `MediaDeskService`**
  - Keep `IntakeService::assertSafeContent()` safety guarantees for uploaded media bytes.
  - Consolidate duplicate `$duplicateIds` calculation in `PhotoManager::render()` (`L721-728`) into one call via `MediaRepository`.
- [ ] **Step 4: Refactor `PhotoManager.php` into thin validation + RBAC + service delegation**
  - Preserve `$queryString`, `#[On('echo:photo-desk,MediaUploaded')]`, all modal/inspector properties, and Blade method names (`selectAsset`, `approveFieldAsset`, `approveFieldBatch`, `confirmModalAction`, `bulkApprove`, `bulkAssignPackage`, `downloadZip`, `suggestAiMetadata`, `applyAiSuggestion`, `saveAssetMetadata`, `approveInspected`, `linkAssetStory`, `setStackCover`).
- [ ] **Step 5: Run tests to verify pass**
  - Run: `php artisan test tests/Feature/PhotoManagerTest.php tests/Feature/WebpUploadConversionTest.php tests/Feature/MediaEmbargoTest.php tests/Feature/MediaDuplicateTest.php` -> All PASS.

---

### Task 4: Thin `AddNews` via `StoryService`, `DocxImportService`, `AiService`, and `MediaUploadService`

**Files:**
- Modify: `app/Services/Media/MediaUploadService.php` (shared from Task 3)
- Modify: `app/Services/DocxImportService.php` (absorb block-to-story mapping & assignment lookup)
- Modify: `app/Services/AiService.php` (absorb `runWizardAction()` & `loadPendingEnTagSuggestions()`)
- Modify: `app/Services/StoryService.php` (absorb wizard draft save/duplicate/inline-image pruning/publish-with-embargo/review transitions orchestration)
- Modify: `app/Livewire/Admin/AddNews.php` (reduce from 1,254 lines to thin Livewire UI layer; declare missing `public int $version = 1;`)
- Test: `tests/Feature/AddNewsTest.php`, `tests/Feature/AddNewsDocxImportTest.php`, `tests/Feature/AddNewsFactGuardUiTest.php`, `tests/Feature/AiCaptionsAndEnTagsTest.php`, `tests/Feature/DuplicateNewsTest.php`, `tests/Feature/RevisionRestoreTest.php`, `tests/Feature/PublishChainTest.php`, `tests/Feature/Phase2WorkflowConvergenceTest.php`

**Interfaces:**
- Consumes: `MediaUploadService::storeUploadedAsset()`, `DocxImportService::importAndBuildDraft()`, `AiService`, `StoryService`, `NoteService`, `RevisionService`.
- Produces:
  - `DocxImportService::mapToStoryPayload(array $parsed, ?string $categoryName = null): array`
  - `AiService::suggestionsForStory(int $storyId): array` (extracts `AiGeneration` query from `AddNews::loadEnTagSuggestions`)
  - `StoryService::saveWizardDraft(?int $storyId, array $attributes, User $actor): Story` (handles create/update, inline img pruning, tag & media sync, version increment)
  - `StoryService::publishFromWizard(?int $storyId, array $attributes, User $actor, ?string $dupOverrideReason = null): array` (handles duplicate gate, embargo parsing, publish transition or embargo persist, and audit log)

- [ ] **Step 1: Write failing unit/feature tests covering `StoryService::saveWizardDraft()`, `StoryService::publishFromWizard()` (including duplicate block & override), `AiService::suggestionsForStory()`, and `AddNews::$version` declaration on restore**
- [ ] **Step 2: Run tests to verify failure**
- [ ] **Step 3: Move DOCX payload mapping, AI suggestion queries, WebP upload persistence (`storeUploadedAsset`), inline body image sanitization/pruning, and wizard draft/publish orchestration into the respective domain services**
- [ ] **Step 4: Slim `AddNews.php` and fix declared `public int $version = 1;` property**
  - Preserve every Livewire property, method (`go`, `next`, `prev`, `syncBody`, `setFeatured`, `toggleMedia`, `attachInline`, `updateAttachedMedia`, `promoteToFeatured`, `reorderMedia`, `addTag`, `removeTag`, `callAi`, `applyAi`, `confirmEnTags`, `openDocImport`, `applyDocImport`, `sendToReview`, `requestChanges`, `publish`, `quickPublish`, `autosave`, `addNote`, `listVersions`, `restoreVersion`, `takeOver`), and dispatched browser events (`quill-set-content`, `draft-autosaved`, `archive-uploaded`, `toast`).
- [ ] **Step 5: Run tests to verify pass**
  - Run: `php artisan test tests/Feature/AddNewsTest.php tests/Feature/AddNewsDocxImportTest.php tests/Feature/AddNewsFactGuardUiTest.php tests/Feature/AiCaptionsAndEnTagsTest.php tests/Feature/DuplicateNewsTest.php tests/Feature/RevisionRestoreTest.php tests/Feature/PublishChainTest.php` -> All PASS.

---

### Task 5: Extract `PackageService` (wire `PackageRepository`) — Decompose `PackagesManager`

**Files:**
- Create: `app/Services/PackageService.php`
- Modify: `app/Repositories/PackageRepository.php` (add any missing add-on/package lookup helpers alongside existing `findOrFail`, `codeExists`, `all`, `activeSubscribersWithClients`, `create`, `update`, `delete`, `reassignSubscribers`)
- Modify: `app/Livewire/Admin/PackagesManager.php` (reduce from 652 lines to thin Livewire UI layer)
- Test: `tests/Feature/PackagesManagerTest.php`, `tests/Feature/Repositories/PackageRepositoryTest.php`, `tests/Feature/BillingTest.php`

**Interfaces:**
- Produces:
  - `PackageService::listDashboardData(): array` (`packages`, `addons`, `stats`, `subscribersByPkg` eager-loaded — reading `clients.notes` metadata safely)
  - `PackageService::savePackage(?int $id, array $payload, User $actor): Package`
  - `PackageService::duplicatePackage(int $id, User $actor): Package`
  - `PackageService::archiveAndReassign(int $id, ?int $reassignPkgId, User $actor): void`
  - `PackageService::restorePackage(int $id, User $actor): Package`
  - `PackageService::deletePackage(int $id, User $actor): void`
  - `PackageService::saveAddon(?int $id, array $payload, User $actor): Package`
  - `PackageService::toggleAddonStatus(int $id, User $actor): Package`
  - `PackageService::deleteAddon(int $id, User $actor): void`

- [ ] **Step 1: Write failing tests for `PackageService` methods (`savePackage`, `duplicatePackage`, `archiveAndReassign`, `deletePackage` referenced-subscriber guard)**
- [ ] **Step 2: Run tests to verify failure**
- [ ] **Step 3: Implement `PackageService` wired through `PackageRepository` (and `AuditLogRepository`)**
- [ ] **Step 4: Slim `PackagesManager.php` to thin auth/validation/service calls**
  - Keep all public properties (`pkgName`..`aoTiers`, `reassignPkgId`, `stats`), `$assertSystemAdmin`, and Blade methods (`openPkgModal`, `savePkg`, `duplicatePkg`, `openArchiveModal`, `confirmArchive`, `restorePkg`, `deletePkg`, `openAoModal`, `saveAo`, `toggleAoStatus`, `deleteAo`).
- [ ] **Step 5: Run tests to verify pass**
  - Run: `php artisan test tests/Feature/PackagesManagerTest.php tests/Feature/Repositories/PackageRepositoryTest.php` -> All PASS.

---

### Task 6: Extract `RoleManagementService` (wire `RoleRepository`) — Decompose `RolesManager`

**Files:**
- Create: `app/Services/RoleManagementService.php`
- Modify: `app/Repositories/RoleRepository.php` (reuse `findOrFail`, `findWithPermissions`, `findWithUsers`, `allWithUserCounts`, `create`, `update`, `delete`, `syncPermissions`, `clonePermissions`, `getAllStaff`, `createUser`, `updateUser`; add `nameExists(string $name): bool` / `purgeUserSessions(int $userId): void` if needed)
- Modify: `app/Livewire/Admin/RolesManager.php` (reduce from 635 lines to thin Livewire UI layer)
- Test: `tests/Feature/RolesManagerTest.php`, `tests/Feature/Repositories/RoleRepositoryTest.php`, `tests/Feature/AuditRoleUserActionsTest.php`, `tests/Feature/SuperadminTest.php`

**Interfaces:**
- Produces:
  - `RoleManagementService::saveRole(int $roleId, string $name, ?string $desc, string $grad, array $perms, User $actor): Role`
  - `RoleManagementService::createRole(string $name, ?string $desc, string $grad, ?int $copyFromId, User $actor): Role`
  - `RoleManagementService::duplicateRole(int $roleId, User $actor): Role`
  - `RoleManagementService::deleteRole(int $roleId, User $actor): string` (returns deleted role name; checks lock & member count)
  - `RoleManagementService::presetPermissions(string $preset, array $modules): array`
  - `RoleManagementService::updateUserRole(User $target, int $newRoleId, User $actor): Role`
  - `RoleManagementService::deactivateUser(User $target, User $actor): void` (purges sessions & revokes devices)
  - `RoleManagementService::activateUser(User $target, User $actor): void`
  - `RoleManagementService::toggleSuperadmin(User $target, User $actor): bool` (enforces last-superadmin guard)
  - `RoleManagementService::inviteMember(array $input, User $actor): User`
  - `RoleManagementService::resendInvite(User $target, User $actor): void`

- [ ] **Step 1: Write failing tests for `RoleManagementService` role CRUD/duplication/member-delete guard and user role/deactivation/superadmin last-admin guard**
- [ ] **Step 2: Run tests to verify failure**
- [ ] **Step 3: Implement `RoleManagementService` backed exclusively by `RoleRepository` + `AuditLogRepository` (zero raw `Role::` / `User::` queries in `RolesManager`)**
- [ ] **Step 4: Slim `RolesManager.php` while preserving Blade direct helpers (`getRoleGradient`, `getUserGradient`, `getInitials`) and all modal/drawer state**
- [ ] **Step 5: Run tests to verify pass**
  - Run: `php artisan test tests/Feature/RolesManagerTest.php tests/Feature/Repositories/RoleRepositoryTest.php tests/Feature/AuditRoleUserActionsTest.php tests/Feature/SuperadminTest.php` -> All PASS.

---

### Task 7: Documentation Sync, Line-Count Audit, Full Regression & PR Handoff

**Files:**
- Modify: `docs/knowledge-inventory/decisions.md` (`DEC-023`)
- Modify: `docs/knowledge-inventory/architecture.md`
- Modify: `docs/knowledge-inventory/data-model.md`

- [ ] **Step 1: Update `docs/knowledge-inventory/decisions.md` (`DEC-023`), `architecture.md`, and `data-model.md` documenting `'email'` in `client_channels`, `audit_logs` activity tracking, legacy `clients.notes` read fallback, and thin-component service boundaries**
- [ ] **Step 2: Verify line-count reduction across all 6 Livewire components (target: well under 350 lines each) and check no unused private helpers remain**
- [ ] **Step 3: Run full quality gates:**
  - `php vendor/bin/pint --dirty --test`
  - `php scripts/schema-parity-check.php`
  - `php artisan migrate:fresh --seed` (non-destructive local verify or test runner DB)
  - `php -l` on all changed/new PHP files
  - `npm run build` & `npm --prefix portal run build`
  - `php artisan test --compact`
- [ ] **Step 4: Commit on `refactor/phase3b-notes-migration-and-components`, push, and open PR targeting `main` via `gh pr create` (merge only after CI green + explicit user instruction)**
