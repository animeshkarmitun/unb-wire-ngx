# Phase 2: Architectural Convergence & Reliability Implementation Plan

> **For agentic workers:** Follow `AGENTS.md` §10–11, `test-driven-development`, `verification-before-completion`, and `.agents/skills/unb-wire-domain/SKILL.md`. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Unify UNB Wire's fragmented subscription/entitlement queries, webhook delivery pipeline, editorial publish/scheduler transitions, transaction boundaries, PostgreSQL append-only triggers, runtime config resolution, CSV formula sanitization, and Next.js portal client auth cleanly without changing external API contracts.

**Architecture:** Converge 7 ad-hoc `client_packages` query sites onto `ClientPackage::scopeCurrentlyActive()` and `PackageRepository`; extract a shared `WebhookDispatcher` used by both `FanoutStory` and `ProcessDeliveriesCommand`; centralize multi-step publish and scheduled embargo-lift/archival transitions inside `StoryService`; wrap remaining unguarded multi-table mutations in `DB::transaction()`; enforce PostgreSQL append-only triggers strictly on immutable audit/ledger tables (`audit_logs`, `story_notes`, `story_events`, `downloads`) while preserving mutable `deliveries` status; eliminate `env()` outside `config/`; neutralize CSV formula injection; and update `portal/` search, download, and `/story/[id]` views to send `combinedAuthHeaders()` without unauthenticated mock fallback.

**Tech Stack:** Laravel 12 (PHP ^8.2), PostgreSQL 16 (with SQLite feature tests), Livewire 3, Next.js 16 (TypeScript), PHPUnit 11, Laravel Pint.

**Spec:** Audit Roadmap Phase 2 (`audit-report.md` lines 261–265) + user-confirmed architectural choices (`ask_question` A1=1, A2=1, A3=1).

## Global Constraints

- Preserve all existing API/Livewire RBAC guarantees and fail-closed Phase 1 security behavior (no guest preview on `/api/v1/portal/*`, active staff/client checks, SSRF `NetworkGuard`, embargo `whereIdentifier`).
- `Model::preventLazyLoading(! app()->isProduction())` and `Model::preventAccessingMissingAttributes(! app()->isProduction())` remain enabled; no N+1 queries or missing-attribute accesses.
- Preserve `scripts/schema-parity-check.php` compatibility (`REVOKE UPDATE, DELETE` migration presence in `C4`, `timestamptz` columns, casts).
- Update `docs/knowledge-inventory/*` in the same commit/PR if architecture/domain contracts change (`DEC-NNN` / `architecture.md`).
- Run `php artisan test --compact`, `php vendor/bin/pint --dirty --test`, `php scripts/schema-parity-check.php`, `php -l`, `npm run build`, and `npm --prefix portal run build` before PR handoff.

## Review Focus

- **Expired / Future-Dated / Inactive Package Subscripts:** Any query touching `client_packages` must enforce `client_packages.status = 'active'`, `packages.status = 'active'`, `starts_at IS NULL OR starts_at <= now()`, and `ends_at IS NULL OR ends_at > now()`, with no fail-open fallback on empty sets.
- **Retry Settings Key Skew:** `DeliverySettings` persists `retryAttempts`, `backoffSeconds`, and `autoPauseAfter`; `ProcessDeliveriesCommand` must honor those keys (with backward fallback to legacy `max_retries` / `backoff_seconds` / `auto_pause_threshold`) instead of silently falling back to defaults.
- **Partial Multi-Step Publish Failures:** If a publish gate (active embargo or AI-review gate) rejects publication during `draft/changes_requested -> published`, the DB transaction must roll back cleanly rather than stranding the story in `approved`.
- **PostgreSQL `BEFORE UPDATE OR DELETE` Triggers vs SQLite Test Compatibility:** Append-only triggers apply to `pgsql` in forward migrations; `deliveries` must stay updatable for retries/delivery state transitions.
- **Portal Auth Switching & No Mock Fallback:** Switching or clearing API key / Bearer token in `portal` must invalidate the cached Meilisearch client, and `/story/[id]` must prompt sign-in on `401` rather than leaking `INITIAL_STORIES` mock articles.

---

### Task 1: Canonical Active Subscription Scope & Entitlement Convergence

**Files:**
- Modify: `app/Models/ClientPackage.php`
- Modify: `app/Repositories/PackageRepository.php`
- Modify: `app/Repositories/ClientRepository.php:221-246`
- Modify: `app/Services/Search/EntitlementResolver.php`
- Modify: `app/Services/Billing/QuotaService.php:59-103`
- Modify: `app/Services/Delivery/MediaEntitlementService.php:30-116`
- Modify: `app/Http/Controllers/Api/PortalController.php:38-143,205-256`
- Modify: `app/Services/BillingService.php:11-59`
- Modify: `app/Services/ClientService.php:71-135,535-610`
- Test: `tests/Feature/EntitlementResolverTest.php`, `tests/Feature/Services/QuotaServiceTest.php`, `tests/Feature/Api/FeedPayloadSlimTest.php`

**Interfaces:**
- Produces: `ClientPackage::scopeCurrentlyActive(Builder $query, bool $excludeAddons = false): Builder`
- Produces: `PackageRepository::activeSubscriptionsForClient(int $clientId, bool $excludeAddons = false): Collection`
- Produces: `MediaEntitlementService::visibleMediaForWithLinks(Client $client, iterable $media, array $linked, array $activeIds, ?array $entitlement = null): array`

- [ ] **Step 1: Write failing tests**
  - Test `ClientPackage::currentlyActive()` excludes inactive packages, future `starts_at`, expired `ends_at`, and add-on packages when `$excludeAddons = true`.
  - Test `PortalController::context()` ignores an add-on package when resolving `tier`/`package` and excludes inactive/expired subscriptions.
  - Test `PortalController::feed()` issues only 1 entitlement query across N stories (using `DB::enableQueryLog()` or `preventLazyLoading` + assertion).
- [ ] **Step 2: Run targeted tests to confirm failure**
  - Run: `php artisan test tests/Feature/EntitlementResolverTest.php`
- [ ] **Step 3: Implement canonical scope and replace ad-hoc queries**
  - Add `scopeCurrentlyActive(Builder $query, bool $excludeAddons = false)` on `ClientPackage` checking `client_packages.status = 'active'`, `starts_at`, `ends_at`, and active `packages` (`status = 'active'`, optional `kind != 'addon'`).
  - Update `PackageRepository` (`subscriberCount`, `activeSubscribersWithClients`, `getActiveEntitlements`, `activeSubscriptionsForClient`) and `ClientRepository` (`activeSubscriptionsFor`, `updateOrCreateSubscription` keyed on `['client_id', 'package_id', 'status' => 'active']`) to use `scopeCurrentlyActive`.
  - Delegate `EntitlementResolver::currentRows()`, `QuotaService::getQuotaLimits()`, `MediaEntitlementService::activePackageIds()`, `BillingService::mrr()`/`generateInvoices()`, `ClientService` meta/update helpers, and `PortalController::context()` to the canonical queries.
  - Accept pre-resolved `?array $entitlement = null` in `MediaEntitlementService::visibleMediaForWithLinks()` and pass `$client` + `$entitlement` explicitly into `PortalController::formatStoryList()` (removing `request()->attributes->get('client')` inside `Cache::flexible`).
- [ ] **Step 4: Run entitlement, quota, billing, and feed tests**
  - Run: `php artisan test tests/Feature/EntitlementResolverTest.php tests/Feature/Services/QuotaServiceTest.php tests/Feature/PortalApiTest.php tests/Feature/Api/FeedPayloadSlimTest.php`

---

### Task 2: Extract `WebhookDispatcher` & Eliminate N+1 Delivery Queries

**Files:**
- Create: `app/Services/Delivery/WebhookDispatcher.php`
- Modify: `app/Jobs/FanoutStory.php`
- Modify: `app/Console/Commands/ProcessDeliveriesCommand.php`
- Test: `tests/Feature/PublishToAllSurfacesTest.php`, `tests/Feature/ProcessDeliveriesCommandTest.php` (or new `tests/Feature/Services/WebhookDispatcherTest.php`)

**Interfaces:**
- Produces: `WebhookDispatcher::send(Story $story, Client $client, ClientChannel $channel, string $event = 'story.published', ?array $linkedPackageIds = null, ?array $activePackageIds = null, ?array $entitlement = null): array{status: int, ok: bool, payload_hash: string, body_excerpt: ?string, error: ?string}`

- [ ] **Step 1: Write failing tests**
  - Test `ProcessDeliveriesCommand` reads `retryAttempts`/`backoffSeconds`/`autoPauseAfter` from `settings['delivery.rules']` (not only `max_retries` etc.).
  - Test webhook retry filters story media through `MediaEntitlementService` even when triggered from `ProcessDeliveriesCommand`, and sends identical raw JSON bytes matching `X-UNB-Signature`.
  - Test `FanoutStory` handles multiple active clients without per-client N+1 `Client::find` / `Package` lookups.
- [ ] **Step 2: Run delivery tests to confirm failure**
- [ ] **Step 3: Implement `WebhookDispatcher` and refactor `FanoutStory` + `ProcessDeliveriesCommand`**
  - Implement `WebhookDispatcher::send()` using `WebhookPayloadBuilder::build()`, `MediaEntitlementService`, `WebhookSigner::headers($jsonPayload, $secret)`, and `Http::withHeaders(...)->timeout(5)->withBody($jsonPayload, 'application/json')->post($url)`.
  - Update `FanoutStory` to batch-load active `Client` rows (with active `ClientPackage` / `ClientChannel` / `ClientUser` relations) instead of per-client queries, filter email dispatch by story entitlement upfront, and delegate webhooks to `WebhookDispatcher`.
  - Update `ProcessDeliveriesCommand` to read canonical rule keys (`retryAttempts ?? max_retries`, `backoffSeconds ?? backoff_seconds`, `autoPauseAfter ?? auto_pause_threshold`), eager-load `Story` and `Client` models in batch for queued retry rows, pre-batch `linkedPackageIds`, and call `WebhookDispatcher::send()`.
- [ ] **Step 4: Run delivery tests**
  - Run: `php artisan test tests/Feature/WebhookPayloadTest.php tests/Feature/WebhookSignerTest.php tests/Feature/PublishToAllSurfacesTest.php`

---

### Task 3: Atomic Multi-Step Publish Workflow & Unified Scheduler Transitions

**Files:**
- Modify: `app/Services/StoryService.php`
- Modify: `app/Console/Scheduling/LiftEmbargoedStories.php`
- Modify: `app/Console/Scheduling/SweepArchivedStories.php`
- Modify: `app/Livewire/Admin/AddNews.php:1095-1240`
- Modify: `app/Livewire/Admin/NewsList.php:215-325`
- Test: `tests/Feature/Phase2WorkflowConvergenceTest.php`

**Interfaces:**
- Produces: `StoryService::publishThroughWorkflow(Story $story, User $actor, ?Carbon $customPublishedAt = null, string $gate = 'manual'): Story`

- [ ] **Step 1: Write failing tests**
  - Test `StoryService::publishThroughWorkflow()` atomically publishes a `draft` or `changes_requested` story, and rolls back completely (stays `draft`, no `approved` version left behind) if an active embargo or AI review gate blocks publishing.
  - Test `NewsList::togglePublish()` / `bulkPublish()` handle `changes_requested` stories and dispatch `FanoutStory` once (not twice).
  - Test `LiftEmbargoedStories` and `SweepArchivedStories` create `story_versions` snapshots, increment `version`, log `story_events` with `gate: 'scheduler'`, enqueue `index_outbox` (`main` delete + `archive` upsert on archive), and bump `FeedCache`.
- [ ] **Step 2: Run new workflow convergence test to verify failures**
- [ ] **Step 3: Implement `publishThroughWorkflow()` and unify callers**
  - Implement `StoryService::publishThroughWorkflow()` inside a single `DB::transaction()` (advancing `draft`/`changes_requested` → `in_review` → `approved` → `published` only if publish gates pass, validating `$story->embargo_until` cleanly when invoked directly vs from embargo lift).
  - In `StoryService::transition()`, when `$to === 'archived'`, insert `main` (`delete`) and `archive` (`upsert`) into `index_outbox` atomically inside the transaction.
  - Route `LiftEmbargoedStories` and `SweepArchivedStories` through `StoryService::transition($s, ..., $actor, gate: 'scheduler')` resolving `$actor = $s->owner ?? User::find($s->created_by) ?? active Admin`, and dispatch `ProcessIndexOutbox` once per batch.
  - Update `AddNews::publish()`, `NewsList::togglePublish()`, and `NewsList::bulkPublish()` to call `StoryService::publishThroughWorkflow()` (removing manual multi-step loops and duplicate `FanoutStory` / `ProcessIndexOutbox` dispatches), and delegate `AddNews::addNote()` to `NoteService::add()`.
- [ ] **Step 4: Run story workflow, embargo, and feed invalidation tests**

---

### Task 4: Transaction Safety & PostgreSQL Append-Only Triggers

**Files:**
- Modify: `app/Services/NoteService.php:17-67`
- Modify: `app/Services/BillingService.php:24-59`
- Modify: `app/Services/RevisionService.php:81-132`
- Modify: `app/Services/Media/MediaZipExportService.php:105-145`
- Create: `database/migrations/2026_11_29_000001_harden_append_only_triggers.php`
- Test: `tests/Feature/Phase2WorkflowConvergenceTest.php`

- [ ] **Step 1: Write failing tests**
  - Test `RevisionService::restore()` leaves `$story->locked_by` unchanged and enters no partial mutation when target `$version` does not exist.
  - Test `NoteService::add()`, `BillingService::generateInvoices()`, and `MediaZipExportService::export()` roll back cleanly on mid-operation failure and remove temp ZIP files via `try/finally`.
  - Test PostgreSQL migration syntax/execution cleanly via `migrate:fresh --seed` and `php scripts/schema-parity-check.php`.
- [ ] **Step 2: Run targeted tests**
- [ ] **Step 3: Implement transactions and forward append-only trigger migration**
  - Wrap `NoteService::add()` creation + event + audit log in `DB::transaction()` (sending notifications after commit).
  - Wrap per-client invoice + lines creation in `BillingService::generateInvoices()` inside `DB::transaction()` and prefetch existing monthly invoices + subscriptions to avoid N+1 queries.
  - Move `$story->update(['locked_by' => ...])` inside `DB::transaction()` **after** validating `$target` exists in `RevisionService::restore()`.
  - Wrap `downloads` ledger insert + `download_count` increment in `DB::transaction()` and wrap `Storage::put` in `try/finally` unlink in `MediaZipExportService::export()`.
  - Add migration `2026_11_29_000001_harden_append_only_triggers.php` creating PostgreSQL `unb_prevent_append_only_mutation()` trigger (`BEFORE UPDATE OR DELETE`) on `audit_logs`, `story_notes`, `story_events`, and `downloads`, while leaving `deliveries` mutable (no trigger).
- [ ] **Step 4: Verify transactions, `migrate:fresh`, and `schema-parity-check.php`**

---

### Task 5: Remove `env()` Calls Outside `config/` & Add `config/unb.php`

**Files:**
- Create: `config/unb.php`
- Modify: `.env.example` (remove duplicate `OPENAI_*` lines 96–99)
- Modify: `app/Jobs/ProcessIndexOutbox.php:35-36`
- Modify: `app/Services/Search/StaffSearchService.php:31-32`
- Modify: `app/Services/Search/TenantTokenIssuer.php:16-17`
- Modify: `app/Services/Media/PresignedUrlService.php:13,35`
- Modify: `app/Services/Media/MediaZipExportService.php:134,137,143`
- Test: `tests/Unit/ConfigNoEnvOutsideConfigTest.php`

- [ ] **Step 1: Write test verifying zero `env(` calls exist inside `app/`**
- [ ] **Step 2: Run test to verify failure**
- [ ] **Step 3: Create `config/unb.php` and replace all 8 `env()` calls in `app/` with `config(...)`**
- [ ] **Step 4: Run test + `php artisan config:cache && php artisan config:clear` to verify**

---

### Task 6: Shared CSV Formula-Injection Sanitizer & Export Fixes

**Files:**
- Create: `app/Support/CsvSanitizer.php`
- Modify: `app/Livewire/Admin/NewsList.php:343-370`
- Modify: `app/Services/ClientService.php:715-763`
- Modify: `app/Livewire/Admin/DeliverySettings.php:579-605`
- Test: `tests/Unit/CsvSanitizerTest.php`, `tests/Feature/ClientsManagerTest.php`

**Interfaces:**
- Produces: `CsvSanitizer::sanitizeCell(mixed $value): string`
- Produces: `CsvSanitizer::sanitizeRow(array $row): array`

- [ ] **Step 1: Write failing unit & feature tests for CSV formula payloads (`=cmd|...`, `+1`, `-1`, `@SUM`, `\t=1`, `\r=1`) and `DeliverySettings` full export (>10 rows)**
- [ ] **Step 2: Run tests to confirm failure**
- [ ] **Step 3: Implement `CsvSanitizer` and wire across all 3 CSV export endpoints**
  - Prefix any string cell whose trimmed or raw value begins with `=`, `+`, `-`, `@`, `\t`, or `\r` with `'`.
  - Apply `CsvSanitizer::sanitizeRow()` in `NewsList::export()`, `ClientService::exportCsv()`, and `DeliverySettings::exportCsv()`.
  - Remove the `limit(10)` truncation when `DeliverySettings::exportCsv()` exports client downloads, and preload usage/keys/packages in `ClientService::exportCsv()`.
- [ ] **Step 4: Run CSV & client tests**

---

### Task 7: Portal Search Auth Headers, Typo Fix, Download Auth & `/story/[id]` Auth Prompt

**Files:**
- Modify: `portal/lib/search.ts`
- Modify: `portal/lib/download.ts`
- Create: `portal/components/StoryDetailClient.tsx`
- Modify: `portal/app/story/[id]/page.tsx`

- [ ] **Step 1: Update `portal/lib/search.ts` and `portal/lib/download.ts`**
  - Switch `search.ts` to `combinedAuthHeaders()`, fix `NEXT_PUBLIC_MEILISEARCH_INDEX` typo, track `lastCredentialKey` so login/token changes refresh the cached `Meilisearch` client, and export `resetSearchClient()`.
  - Update `download.ts` to check `getApiKey() || getPortalToken()` and pass `combinedAuthHeaders()`.
- [ ] **Step 2: Replace unauthenticated mock fallback on `portal/app/story/[id]/page.tsx`**
  - Extract client view `StoryDetailClient` fetching `/api/v1/portal/story/${id}` with `combinedAuthHeaders()`, showing an explicit sign-in prompt link to `/` on `401`, "Story not found" on `404`/network error, and preserving `<p>{s.brief}</p>` XSS-safe JSX rendering (removing `INITIAL_STORIES` fallback from `/story/[id]`).
- [ ] **Step 3: Verify Next.js TypeScript & production build**
  - Run: `npm --prefix portal run build`

---

### Final Verification & Handoff

- [ ] Run full verification gates:
  - `php artisan test --compact`
  - `php vendor/bin/pint --dirty --test`
  - `php scripts/schema-parity-check.php`
  - `php -l` across all changed PHP files
  - `npm run build` and `npm --prefix portal run build`
- [ ] Update `docs/knowledge-inventory/architecture.md` / `decisions.md` in the same PR for `WebhookDispatcher`, `ClientPackage::scopeCurrentlyActive`, and PostgreSQL append-only triggers.
- [ ] Commit on `refactor/phase2-architectural-convergence`, push, and open PR targeting `main`.
