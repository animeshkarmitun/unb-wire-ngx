# UNB Wire — Architecture, Security & Code Refactor Audit

**Audit Date:** 2026-11-29
**Status:** Phases 1–3B merged into `main` via PR #92 (`03e6c40`), PR #93 (`925ea83`), PR #94 (`19846d1`), and PR #95 (`8dc581b`).
**Audit Scope & Basis:** Static code and configuration audit across the Laravel modular monolith (`app/`, `routes/`, `config/`, `bootstrap/`, `database/migrations/`, `resources/views/`, `.env.example`, `composer.json`) and the decoupled Next.js client portal (`portal/`), measured against `AGENTS.md`, `docs/knowledge-inventory/*`, and `app/Repositories/README.md`. Runtime test execution (`php artisan test` / Playwright) was **not** performed in this session.

---

## Executive Summary

UNB Wire has a strong core engineering foundation — epoch-versioned stale-while-revalidate feed caching (`FeedCache`), declarative `entitlement_filter` compilation, UTC-anchored monthly PostgreSQL `deliveries` partitioning (`DeliveryPartitions`), non-production Eloquent strict guards (`preventLazyLoading`, `preventAccessingMissingAttributes`), and `StoryFilter` input allowlisting.

However, rapid feature delivery across Livewire admin screens and parallel client APIs has introduced **critical security exposures, authorization gaps, fail-open entitlement logic, architectural layering drift, and strict-mode runtime bugs** that should be remediated before production rollout.

| Severity | Architecture | Security | Code Quality / Refactor | Total |
|---|---|---|---|---|
| **Critical** | 1 | 4 | 2 | **7** |
| **High** | 4 | 8 | 5 | **17** |
| **Medium** | 4 | 5 | 6 | **15** |
| **Low** | 2 | 2 | 5 | **9** |

### Top 7 Critical Findings (Fix Immediately)

1. **Open Staff Self-Registration + Unprotected Presigned/Upload Endpoints** — `GET/POST /register` is enabled publicly (`routes/auth.php:14-18`, `RegisteredUserController.php:31-50`), creating `users` rows and logging in immediately; combined with `/api/media/{id}/presigned` lacking `rbac` (`routes/api.php:63`), any internet user can register and download any media asset (including embargoed/exclusive assets).
2. **Unparenthesized `orWhere` Bypasses Embargo (`scopeClientVisible()`)** — Six client-facing media queries chain `MediaAsset::clientVisible()->where('public_id', $id)->orWhere('id', (int)$id)` without grouping (`MediaFileController.php:22-24`, `MediaController.php:48-51,143-147`, `ExportMediaZipJob.php:30-35`). SQL `AND`/`OR` precedence evaluates `(embargo AND public_id = ?) OR id = ?`, allowing any numeric ID to bypass embargo restrictions.
3. **Fail-Open Entitlement & Quota Resolution When Subscriptions Are Missing/Expired** — `EntitlementResolver::forClient()` defaults to `['en', 'bn']` with `category_ids = null` and `media_kinds = null` when a client has 0 active rows (`EntitlementResolver.php:32-36`), `QuotaService::unionQuota([])` returns `null` (**unlimited**) on 0 base packages (`QuotaService.php:104-108`), and `MediaController::clientPresigned()` (`L82`) + `MediaZipExportService::export()` (`L40`) skip media-kind checks when no active subscription exists. Unsubscribed or expired clients receive unrestricted access and unlimited quotas.
4. **Deactivated Staff & Suspended Client Access Not Revoked** — `LoginRequest::authenticate()` (`L46`) and web middleware never check `User::$status === 'active'`, while `RolesManager::deactivateUser()` (`L488`) deletes from `DB::table('sessions')` even though production sessions live in Redis (`DEC-017`, `.env.example:32`). On the client side, `PortalAuthController::login()` (`L25-33`) does not check `$user->client->status === 'active'`, and `EnsurePortalSession` (`L27-38`) checks neither `$user->status` nor `$client->status`.
5. **Client-Controllable SSRF via FTP Connection Probe** — `POST /api/v1/portal/ftp/test` (`PortalFtpController.php:96-147`) allows any client admin (`can_manage_delivery`) to supply arbitrary `host` and `port` (`1..65535`) with no private-IP, loopback, or metadata-IP block (`127.0.0.1`, `169.254.169.254`, Docker internal hosts), returning up to 200 chars of connection error text.
6. **Public `Cache-Control` Header on Tenant-Specific API Feed** — `ClientFeedController::index()` returns `Cache-Control: public, max-age=60` (`L80`) on an authenticated, per-client-entitled endpoint, risking cross-tenant feed leakage via shared CDNs/proxies.
7. **Append-Only DB Grants Are Ineffective Against Table Owner & Broken by `deliveries` Updates** — `2026_08_29_200003_append_only_grants.php:13-22` only runs `REVOKE UPDATE, DELETE ... FROM PUBLIC` (leaving the table owner / `postgres` unaffected), while `FanoutStory`, `PushFtpDelivery`, `ProcessDeliveriesCommand`, and `DeliveryRepository` execute `UPDATE` on `deliveries` (which will fail if a restricted non-owner DB role is ever enforced).

---

## Part 1: Architecture Audit

Measured against `NFR §16.1` (thin Controllers/Livewire → Services owning business logic & transactions → Repositories as the sole Eloquent/query layer → dumb Models) and `docs/knowledge-inventory/architecture.md`.

### 1.1 Layering Compliance (Controllers & Livewire)

- **[High] God Livewire Components Bypassing Service & Repository Layers**
  - **Locations:** [AddNews.php](file:///c:/laragon/www/unb-wire-ngx/app/Livewire/Admin/AddNews.php) (1,283 lines), [ClientsManager.php](file:///c:/laragon/www/unb-wire-ngx/app/Livewire/Admin/ClientsManager.php) (856 lines), [PhotoManager.php](file:///c:/laragon/www/unb-wire-ngx/app/Livewire/Admin/PhotoManager.php) (759 lines), [PackagesManager.php](file:///c:/laragon/www/unb-wire-ngx/app/Livewire/Admin/PackagesManager.php) (652 lines), [DeliverySettings.php](file:///c:/laragon/www/unb-wire-ngx/app/Livewire/Admin/DeliverySettings.php) (640 lines), [RolesManager.php](file:///c:/laragon/www/unb-wire-ngx/app/Livewire/Admin/RolesManager.php) (628 lines), [NewsList.php](file:///c:/laragon/www/unb-wire-ngx/app/Livewire/Admin/NewsList.php) (380 lines), [ApPhotoManager.php](file:///c:/laragon/www/unb-wire-ngx/app/Livewire/Admin/ApPhotoManager.php) (254 lines), [AiSettings.php](file:///c:/laragon/www/unb-wire-ngx/app/Livewire/Admin/AiSettings.php) (229 lines).
  - **Details:** Livewire components directly run Eloquent/DB queries, manage transactions (`RolesManager::saveRole`, `createRole`, `deleteRole`), encrypt credentials (`DeliverySettings::saveCredentials`), probe FTP sockets (`DeliverySettings::testConnection`), mutate `clients.notes` JSON, and orchestrate multi-step publish workflows (`AddNews::publish`, `NewsList::togglePublish`, `bulkPublish`).
  - **Fix:** Move persistence into dedicated services (`PackageService`, `ClientChannelService`, `RoleService`, `StoryPublishService`) and repositories; keep Livewire components strictly to UI state, validation, RBAC assertion, and single-service calls.

- **[High] Controllers Embedding Domain Logic, Raw SQL, and Transport Coupling**
  - **Locations:** [MediaController.php#L53-L109](file:///c:/laragon/www/unb-wire-ngx/app/Http/Controllers/Api/MediaController.php#L53-L109), [PortalController.php#L38-L139,L205-L254](file:///c:/laragon/www/unb-wire-ngx/app/Http/Controllers/Api/PortalController.php#L38-L139), [PortalFtpController.php#L44-L147,L295-L298](file:///c:/laragon/www/unb-wire-ngx/app/Http/Controllers/Api/PortalFtpController.php#L44-L147), [ClientFeedController.php#L27-L78](file:///c:/laragon/www/unb-wire-ngx/app/Http/Controllers/Api/ClientFeedController.php#L27-L78), [TusController.php#L14-L79](file:///c:/laragon/www/unb-wire-ngx/app/Http/Controllers/TusController.php#L14-L79).
  - **Details:**
    - `MediaController` and `PortalController` execute raw `DB::table('client_packages')` / `package_media` / `Story::with(...)` queries directly, bypassing `StoryRepository` (even though `StoryRepository` is injected in `PortalController::__construct` and `ClientFeedController::__construct`).
    - `PortalController::formatStoryList()` (`L212`) reaches into ambient `request()->attributes->get('client')` inside a `Cache::flexible` closure instead of receiving `$client` explicitly.
    - `PortalFtpController.php:295-298` declares a standalone function `DBChannelUsed()` in `App\Http\Controllers\Api` outside the class.
    - `TusController` performs direct `DB::table('upload_sessions')` writes and raw `fopen`/`fseek`/`fwrite` file I/O inside the controller.
  - **Fix:** Extract `UploadSessionService`, `FtpChannelService`, and `PortalFeedService`; inject `MediaEntitlementService` into `MediaController`; move API payload shaping into Laravel JsonResource / DTO classes.

- **[Medium] Route Closures Invoking Models & Services Inline**
  - **Location:** [routes/web.php#L80-L88](file:///c:/laragon/www/unb-wire-ngx/routes/web.php#L80-L88) (`/admin/story/{publicId}` queries `Story::where('public_id', $publicId)->firstOrFail()` in the route closure, then `StoryView::mount()` queries it a second time by `public_id`).
  - **Fix:** Use a thin controller or route model binding / middleware so `routes/web.php` remains cacheable (`php artisan route:cache` cannot cache routes with closures if any exist? Wait: Laravel caches closures only poorly or serializes them via `SerializableClosure`, and `/admin/story/{publicId}` duplicates the Story lookup).

### 1.2 Service, Repository, and Model Layer Violations

- **[Critical] Single Source of Truth Broken: 7 Divergent Subscription / Entitlement Implementations**
  - **Contract:** `DEC-007` and `FR-DST-002` mandate **one** entitlement definition driving delivery fan-out, portal visibility, and Meilisearch tenant tokens.
  - **Actual:** Seven separate implementations exist with conflicting rules:
    1. [EntitlementResolver.php#L11-L81](file:///c:/laragon/www/unb-wire-ngx/app/Services/Search/EntitlementResolver.php#L11-L81): `forClient()` falls back to `['en', 'bn']` on 0 active rows; `strictEntitlement()` returns `[]`; `currentRows()` omits `packages.status = 'active'`; `compileMeiliFilter()` (`L119`) uses `forClient()` instead of `strictEntitlement()`.
    2. [QuotaService.php#L59-L80](file:///c:/laragon/www/unb-wire-ngx/app/Services/Billing/QuotaService.php#L59-L80): omits `packages.status = 'active'`; `unionQuota([])` (`L106`) treats 0 base packages as `null` (unlimited).
    3. [MediaEntitlementService.php#L97-L113](file:///c:/laragon/www/unb-wire-ngx/app/Services/Delivery/MediaEntitlementService.php#L97-L113): checks both statuses and date bounds, yet calls `EntitlementResolver::forClient()` at `L55`.
    4. [MediaZipExportService.php#L40-L72](file:///c:/laragon/www/unb-wire-ngx/app/Services/Media/MediaZipExportService.php#L40-L72): ignores `$entitlementResolver` (unused constructor property `L21`), omits date bounds (`starts_at`/`ends_at`), and fails open if no active packages exist.
    5. [MediaController.php#L60-L108](file:///c:/laragon/www/unb-wire-ngx/app/Http/Controllers/Api/MediaController.php#L60-L108): queries `client_packages` twice, with the second query (`L82-89`) omitting date bounds.
    6. [PortalController.php#L111-L116](file:///c:/laragon/www/unb-wire-ngx/app/Http/Controllers/Api/PortalController.php#L111-L116): requires non-null `starts_at`/`ends_at` (excluding open-ended subscriptions where `starts_at`/`ends_at` are `null`) and ignores `packages.status`.
    7. [PackageRepository.php#L60-L86](file:///c:/laragon/www/unb-wire-ngx/app/Repositories/PackageRepository.php#L60-L86): unused in production.
  - **Fix:** Unify on `ClientPackage::scopeCurrentlyActive()` / `PackageRepository`, make `EntitlementResolver` fail-closed for authenticated clients without active subscriptions (explicit guest mode only if product requires unauthenticated preview), and delete all inline subscription SQL.

- **[High] Repository Layer Bypassed Across Services, Commands, and Livewire**
  - **Details:** `app/Repositories/README.md` designates repositories as "The ONLY layer that touches Eloquent/query-builder". In practice:
    - **4 repositories have zero production callers:** [IndexOutboxRepository.php](file:///c:/laragon/www/unb-wire-ngx/app/Repositories/IndexOutboxRepository.php), [PackageRepository.php](file:///c:/laragon/www/unb-wire-ngx/app/Repositories/PackageRepository.php), [RoleRepository.php](file:///c:/laragon/www/unb-wire-ngx/app/Repositories/RoleRepository.php), [SettingRepository.php](file:///c:/laragon/www/unb-wire-ngx/app/Repositories/SettingRepository.php).
    - Core services ([StoryService.php](file:///c:/laragon/www/unb-wire-ngx/app/Services/StoryService.php), [ClientService.php](file:///c:/laragon/www/unb-wire-ngx/app/Services/ClientService.php), [AiService.php](file:///c:/laragon/www/unb-wire-ngx/app/Services/AiService.php), [PortalAccountService.php](file:///c:/laragon/www/unb-wire-ngx/app/Services/PortalAccountService.php), [WireFeedService.php](file:///c:/laragon/www/unb-wire-ngx/app/Services/WireFeedService.php), [DuplicateDetectionService.php](file:///c:/laragon/www/unb-wire-ngx/app/Services/DuplicateDetectionService.php)) directly invoke `DB::table()` and Eloquent `Model::query()`.
    - Conversely, [ClientRepository.php#L189-L217](file:///c:/laragon/www/unb-wire-ngx/app/Repositories/ClientRepository.php#L189-L217) (`recordChannelFailure`) contains business policy (auto-pause threshold, email queuing, portal notifications) inside a repository, violating `app/Repositories/README.md` rule 3.
    - [StoryRepository.php#L27,L34,L43,L198](file:///c:/laragon/www/unb-wire-ngx/app/Repositories/StoryRepository.php#L27) resolves `StoryFilterService` via `app()`, creating a circular layer dependency (`Service` ↔ `Repository`).

- **[High] `clients.notes` JSON Blob Acting as Operational Multi-Domain Store**
  - **Locations:** [ClientService.php#L196-L208,L509-L520](file:///c:/laragon/www/unb-wire-ngx/app/Services/ClientService.php#L196-L208), [FanoutStory.php#L110-L117](file:///c:/laragon/www/unb-wire-ngx/app/Jobs/FanoutStory.php#L110-L117), [SendStoryEmail.php#L44-L45](file:///c:/laragon/www/unb-wire-ngx/app/Jobs/SendStoryEmail.php#L44-L45), [DeliverySettings.php#L159-L161,L238-L250,L513-L522](file:///c:/laragon/www/unb-wire-ngx/app/Livewire/Admin/DeliverySettings.php#L513-L522), [PortalController.php#L118,L137](file:///c:/laragon/www/unb-wire-ngx/app/Http/Controllers/Api/PortalController.php#L118).
  - **Details:** `clients.notes` holds UI styling (`ini`, `grad`), cached tier labels, activity feed arrays, email alert channel configuration (`channels.email`), and `saved_searches`. Unbounded `activity` arrays grow on every mutation, and email delivery config bypasses `client_channels`.
  - **Fix:** Move email delivery configuration into `client_channels` (`type = 'email'`), move activity entries to `audit_logs`, and wrap remaining metadata in a typed value object / cast.

- **[Medium] Models Carrying Storage/URL/Sanitizer Logic & `booted()` Hooks**
  - **Locations:** [MediaAsset.php#L95-L134](file:///c:/laragon/www/unb-wire-ngx/app/Models/MediaAsset.php#L95-L134) (`thumbUrl`, `staffUrl`, `fileUrl` touch `Storage::disk()`), [Story.php#L143-L146](file:///c:/laragon/www/unb-wire-ngx/app/Models/Story.php#L143-L146) (calls `HtmlSanitizer`).
  - **Note:** Minor compared to controller/Livewire violations, but moving `fileUrl` to `PresignedUrlService` keeps `MediaAsset` storage-agnostic.

- **[Medium] Scheduled Jobs & Admin Shortcuts Bypass `StoryService::transition()`**
  - **Locations:** [LiftEmbargoedStories.php#L24-L27](file:///c:/laragon/www/unb-wire-ngx/app/Console/Scheduling/LiftEmbargoedStories.php#L24-L27) and [SweepArchivedStories.php#L23](file:///c:/laragon/www/unb-wire-ngx/app/Console/Scheduling/SweepArchivedStories.php#L23).
  - **Details:** Both mutate `$s->update(['status' => ...])` directly instead of calling `StoryService::transition()`. As a result, embargo lifts and archival sweeps skip `version` increment, `story_versions` snapshots, `story_events` audit entries, `audit_logs`, `StoryPublished` Reverb broadcasts, and staff notifications.
  - **Fix:** Route both through `StoryService::transition()` (with an embargo-lift bypass or system actor) so state-machine invariants hold uniformly.

- **[Medium] Read-Replica Routing Stubbed / Unused**
  - **Locations:** [config/database.php#L60-L69](file:///c:/laragon/www/unb-wire-ngx/config/database.php#L60-L69) configures `read`/`write` hosts on `pgsql`, while `app/Repositories/README.md` rule 7 notes read-replica routing is stubbed; `sticky => true` is set, which is good, though direct `DB::table()` calls in controllers/services always hit the default connection.

- **[Low] Portal Search & Story Pages Have Guest-Mode Mismatch**
  - **Locations:** [routes/api.php#L21-L26](file:///c:/laragon/www/unb-wire-ngx/routes/api.php#L21-L26) uses `resolve.client` (default `'optional'`), yet `PortalController::feed()` (`L41`), `context()` (`L111`), and `show()` (`L144`) dereference `$client->id` unconditionally — crashing with a 500 error whenever `$client` is `null`! Consequently, the Next.js Server Component in [portal/app/story/[id]/page.tsx#L9](file:///c:/laragon/www/unb-wire-ngx/portal/app/story/[id]/page.tsx#L9) fetches `/api/v1/portal/story/{id}` without credentials, hits 500, and silently falls back to `INITIAL_STORIES` mock data unless `NEXT_PUBLIC_DISABLE_MOCK_FALLBACK=1`. Meanwhile, [portal/lib/search.ts#L13](file:///c:/laragon/www/unb-wire-ngx/portal/lib/search.ts#L13) only sends `authHeaders()` (`X-API-Key`) and omits `Authorization: Bearer` tokens from `portalAuthHeaders()`, causing logged-in portal users to receive guest search tokens.

- **[Low] Deprecated / Unused `BillingService` & Mixed Service Namespacing**
  - **Location:** [BillingService.php](file:///c:/laragon/www/unb-wire-ngx/app/Services/BillingService.php) has zero production callers (only tests), while active billing logic (`QuotaService`) lives under `app/Services/Billing/`.

---

## Part 2: Security Audit

### 2.1 Authentication, Session & Access Control

- **[Critical] Open Public Staff Self-Registration (`routes/auth.php`)**
  - **OWASP:** A01:2021 Broken Access Control / A07:2021 Identification & Authentication Failures
  - **Location:** [routes/auth.php#L14-L19](file:///c:/laragon/www/unb-wire-ngx/routes/auth.php#L14-L19), [RegisteredUserController.php#L31-L50](file:///c:/laragon/www/unb-wire-ngx/app/Http/Controllers/Auth/RegisteredUserController.php#L31-L50).
  - **Details:** `GET /register` and `POST /register` remain enabled from Laravel Breeze. Any external user can register an account in the staff `users` table, verify their own email address, and log in. Because `GET /admin` (`routes/web.php:15-17`), `/admin/preferences`, `/admin/notifications`, `/api/uploads/*`, and `/api/media/{id}/presigned` have no `rbac` middleware on the route, a self-registered user immediately gains access to newsroom dashboard stories/headlines (`DashboardService`) and **unrestricted media downloads** via `/api/media/{id}/presigned`.
  - **Remediation:** Remove `/register` (`RegisteredUserController` routes) completely — staff onboarding happens solely via `RolesManager::inviteMember` (`settings,create`) — and enforce `rbac:media,view` on `/api/media/{id}/presigned`.

- **[Critical] Deactivated Staff & Suspended Client Accounts Retain Access**
  - **OWASP:** A01:2021 Broken Access Control / A07:2021 Identification & Authentication Failures
  - **Locations:**
    - Staff: [LoginRequest.php#L46](file:///c:/laragon/www/unb-wire-ngx/app/Http/Requests/Auth/LoginRequest.php#L46), [RolesManager.php#L486-L490](file:///c:/laragon/www/unb-wire-ngx/app/Livewire/Admin/RolesManager.php#L486-L490), [bootstrap/app.php#L20-L28](file:///c:/laragon/www/unb-wire-ngx/bootstrap/app.php#L20-L28).
    - Client Portal: [PortalAuthController.php#L25-L33](file:///c:/laragon/www/unb-wire-ngx/app/Http/Controllers/Api/PortalAuthController.php#L25-L33), [EnsurePortalSession.php#L27-L38](file:///c:/laragon/www/unb-wire-ngx/app/Http/Middleware/EnsurePortalSession.php#L27-L38).
  - **Details:**
    - `RolesManager::deactivateUser()` deletes from `DB::table('sessions')`, which is a **no-op under `SESSION_DRIVER=redis`** (`.env.example:32`, `DEC-017`). Neither `LoginRequest` nor any web middleware checks `$user->status === 'active'`, so deactivated staff keep active sessions and can even log back in.
    - `PortalAuthController::login()` checks `$user->status !== 'active'` but does **not** check `$user->client->status === 'active'`. Furthermore, `EnsurePortalSession` checks **neither** `$user->status` nor `$client->status`, allowing suspended clients or deactivated portal users with existing Sanctum tokens to keep calling `/api/v1/portal/ftp`, `/profile`, `/password`, and `/notifications`.
  - **Remediation:** Add `status === 'active'` checks in `LoginRequest::authenticate()`, an `EnsureActiveStaff` web middleware, `PortalAuthController::login()`, and `EnsurePortalSession` (or consolidate `EnsurePortalSession` onto `ResolveClient` logic). Invalidate user sessions cleanly across Redis or on request via middleware.

- **[High] Missing Server-Side RBAC on Admin Routes, Livewire Actions, and Media APIs**
  - **OWASP:** A01:2021 Broken Access Control
  - **Locations:**
    - [routes/api.php#L63](file:///c:/laragon/www/unb-wire-ngx/routes/api.php#L63) & [MediaController.php#L20-L38](file:///c:/laragon/www/unb-wire-ngx/app/Http/Controllers/Api/MediaController.php#L20-L38): `/api/media/{id}/presigned` lacks `rbac:media,view` middleware and performs no authorization check.
    - [DeliverySettings.php#L254-L579](file:///c:/laragon/www/unb-wire-ngx/app/Livewire/Admin/DeliverySettings.php#L254-L579): `togglePushMaster`, `testConnection`, `saveCredentials`, `savePushSettings`, `confirmRegenKey`, `saveApiSettings`, `saveAlertSettings`, and `saveEngineRules` have **zero** `RbacService::assertCan()` calls (only `mount()` checks `distribution,view`, allowing any view-only user to mutate FTP credentials, regenerate API keys, and alter delivery engine rules via Livewire action calls).
    - [StoryView.php#L56-L71,L105-L131](file:///c:/laragon/www/unb-wire-ngx/app/Livewire/Admin/StoryView.php#L56-L71): `compareVersions()` does not check `history,view`; `confirmRestore()` omits `RbacService::assertCan` (relying solely on `requestRestore()`), allowing any user with `stories,view` to set `$restoreTarget` and invoke `confirmRestore()`.
    - [NewsList.php#L215-L231](file:///c:/laragon/www/unb-wire-ngx/app/Livewire/Admin/NewsList.php#L215-L231): `addNote()` lacks `RbacService::assertCan(..., 'edit')`.
    - [ApPhotoManager.php#L166-L173](file:///c:/laragon/www/unb-wire-ngx/app/Livewire/Admin/ApPhotoManager.php#L166-L173): `downloadOriginal()` increments download count without `RbacService::assertCan`.
    - [RolesManager.php#L603](file:///c:/laragon/www/unb-wire-ngx/app/Livewire/Admin/RolesManager.php#L603): queries and passes `audit_logs` to the view without checking `audit,view`.
    - [routes/api.php#L66](file:///c:/laragon/www/unb-wire-ngx/routes/api.php#L66) & [AiAssistRequest.php#L17](file:///c:/laragon/www/unb-wire-ngx/app/Http/Requests/AiAssistRequest.php#L17): `/api/ai/{kind}` uses `auth:sanctum`, which also authenticates portal `ClientUser` tokens; passing `ClientUser` into `RbacService::can(User $user, ...)` causes an unhandled `TypeError` (500) instead of 403.
    - [HorizonServiceProvider.php#L28-L35](file:///c:/laragon/www/unb-wire-ngx/app/Providers/HorizonServiceProvider.php#L28-L35): `viewHorizon` gate uses an empty allowlist `in_array(optional($user)->email, [])`, locking out superadmins in production.
  - **Remediation:** Add `RbacService::assertCan()` inside every mutating Livewire action (never trust UI state or `mount()` alone), guard `/api/media/{id}/presigned` with `rbac:media,view`, restrict `/api/ai/{kind}` to `User` instances (or `auth:web` if field apps are deferred), and authorize `viewHorizon` via `$user?->isSuperAdmin()`.

- **[High] Client Portal Tokens Stored in `sessionStorage` + Potential XSS in Story Detail Fallback**
  - **OWASP:** A03:2021 Injection / A07:2021 Authentication Failures
  - **Locations:** [portal/lib/auth.ts#L1-L28](file:///c:/laragon/www/unb-wire-ngx/portal/lib/auth.ts#L1-L28), [portal/app/story/[id]/page.tsx#L86](file:///c:/laragon/www/unb-wire-ngx/portal/app/story/[id]/page.tsx#L86).
  - **Details:** `portal` stores Sanctum bearer tokens (`unb_portal_token`) and API keys (`unb_api_key`) in `sessionStorage`, making them readable by any script executing in the portal origin. Simultaneously, `portal/app/story/[id]/page.tsx:86` renders `dangerouslySetInnerHTML={{ __html: s.body_html || \`<p>${s.brief}</p>\` }}` — if `body_html` is empty and `s.brief` contains HTML, `s.brief` is injected unescaped. (Note `Story::$brief` is plain text, not run through `HtmlSanitizer`!)
  - **Remediation:** Escape `s.brief` when `body_html` is absent (render `<p>{s.brief}</p>` via JSX instead of template-string `dangerouslySetInnerHTML`), sanitize `body_html` defensively on the portal if needed, and consider moving portal auth to `HttpOnly; Secure; SameSite=Lax` cookies or CSP-hardening the Next.js portal.

- **[High] Unchecked `TusController::patch()` Upload Size & Missing RBAC on `head()`/`patch()`**
  - **OWASP:** A01:2021 Broken Access Control / A04:2021 Insecure Design
  - **Location:** [TusController.php#L34-L79](file:///c:/laragon/www/unb-wire-ngx/app/Http/Controllers/TusController.php#L34-L79).
  - **Details:** `create()` uses `TusCreateRequest` (which checks `media,create` and `max:104857600`), but `patch()` does not verify `$newOffset <= $s->size_bytes`, `$s->status === 'active'`, or `expires_at`, nor does it lock against concurrent PATCHes or check `fopen()` failure. Furthermore, `IntakeService::ingest()` (`L20-29`) derives `$mime` purely from filename extension rather than inspecting actual file magic bytes (`finfo` / `mime_content_type`).
  - **Remediation:** Enforce `$newOffset <= $s->size_bytes`, `$s->status === 'active'`, `expires_at->isFuture()`, and DB row locking (`lockForUpdate()`) inside `TusController::patch()`, and verify MIME magic bytes in `IntakeService::ingest()`.

### 2.2 API Key, Secrets, SSRF & Transport Security

- **[Critical] Unauthenticated/Wide-Scope Guest Search Token & Missing Scope Enforcement on `ResolveClient`**
  - **OWASP:** A01:2021 Broken Access Control
  - **Locations:** [ResolveClient.php#L61-L91](file:///c:/laragon/www/unb-wire-ngx/app/Http/Middleware/ResolveClient.php#L61-L91), [ClientService.php#L265-L280,L458-L479](file:///c:/laragon/www/unb-wire-ngx/app/Services/ClientService.php#L265-L280), [TenantTokenIssuer.php#L23-L26,L44-L47](file:///c:/laragon/www/unb-wire-ngx/app/Services/Search/TenantTokenIssuer.php#L23-L26).
  - **Details:**
    - `ResolveClient` never validates API key scopes (`media:read` check is duplicated only in `MediaController`, while `/api/v1/story/{publicId}/download` performs **no scope check at all**). It also skips `RateLimitHelper::disabled()` and `dev_multiplier`, and updates `last_used_at` on every request without debouncing.
    - `ClientService::onboardClient()` (`L217`) seeds default portal users with hardcoded password `'password'`.
    - `ClientService::onboardClient()` (`L265-269`) and `regenerateApiKey()` (`L458-479`) issue 16-char keys (`unb_live_...`), store the **plaintext API key** inside `client_channels.config['key']` (revealed in `ClientsManager`), and double-JSON-encode `'scopes' => json_encode(['feed:read', 'media:download'])` on `ClientApiKey` (which already casts `scopes => 'array'` and mismatches `MediaController`'s `'media:read'` check).
    - `TenantTokenIssuer::issueFor(null)` (`L24-25`) issues a public Meilisearch tenant token (`language IN [en, bn]`) across `main`, `archive`, and `media` indexes to unauthenticated requests on `POST /api/v1/portal/search-token`, and falls back to signing JWTs with `config('app.key').'-fallback'` when `MEILISEARCH_KEY` is missing.
  - **Remediation:** Unify API key auth in `ApiKeyService` + `EnsureClientApiKey`/`ResolveClient`; require scope checks per endpoint; remove plaintext key storage from `client_channels.config`; fix `ClientService` to delegate key issuance to `ApiKeyService` and generate random invite passwords via `PortalAccountService`; require authentication on `/api/v1/portal/search-token` if guest browsing is not intended (or restrict guest tokens strictly).

- **[Critical] SSRF in Client-Accessible FTP Probe & Admin Channel Configuration**
  - **OWASP:** A10:2021 Server-Side Request Forgery (SSRF)
  - **Locations:** [PortalFtpController.php#L96-L147](file:///c:/laragon/www/unb-wire-ngx/app/Http/Controllers/Api/PortalFtpController.php#L96-L147), [ClientService.php#L369-L424](file:///c:/laragon/www/unb-wire-ngx/app/Services/ClientService.php#L369-L424), [DeliverySettings.php#L271-L335](file:///c:/laragon/www/unb-wire-ngx/app/Livewire/Admin/DeliverySettings.php#L271-L335), [FtpDiskFactory.php#L19-L109](file:///c:/laragon/www/unb-wire-ngx/app/Services/Delivery/FtpDiskFactory.php#L19-L109).
  - **Details:** `PortalFtpController::test()` and `update()` accept arbitrary `host` and `port` (`1..65535`) from client users (`can_manage_delivery = true`) and connect synchronously in production, returning exception substrings (`L142`). An attacker can scan internal services (Postgres, Redis, Meilisearch, cloud metadata `169.254.169.254`, or co-located services like One Group ERP on port 80).
  - **Remediation:** Resolve hostnames via `dns_get_record` / `gethostbynamel`, reject private/loopback/link-local/reserved IPv4 & IPv6 ranges (`FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE`), restrict ports to standard FTP/SFTP ports (or explicit allowlist), and return generic error messages on failure. Apply the same check to webhook URLs (`DeliverySettings::saveApiSettings`, `ClientService::saveWebhookUrl`) and `FtpDiskFactory`.

- **[High] Public `Cache-Control` Header on Authenticated Client Feed & Unencrypted Legacy FTP Fallback**
  - **OWASP:** A01:2021 Broken Access Control / A02:2021 Cryptographic Failures
  - **Locations:** [ClientFeedController.php#L80](file:///c:/laragon/www/unb-wire-ngx/app/Http/Controllers/Api/ClientFeedController.php#L80) (`public, max-age=60`), [FtpDiskFactory.php#L45-L47](file:///c:/laragon/www/unb-wire-ngx/app/Services/Delivery/FtpDiskFactory.php#L45-L47) & [DeliverySettings.php#L177-L179](file:///c:/laragon/www/unb-wire-ngx/app/Livewire/Admin/DeliverySettings.php#L177-L179) (swallows `DecryptException` silently and treats value as plaintext password).
  - **Remediation:** Change `ClientFeedController` header to `private, no-store` (or `private, max-age=60` with `Vary: Authorization, X-API-Key`), and log/flag `DecryptException` while migrating any legacy plaintext channel secrets via `EncryptFtpCredentials`.

### 2.3 Input Validation, Injection & Data Exposure

- **[High] `HtmlSanitizer` `href` Blocklist Bypass & Unsafe `DOMDocument` Handling**
  - **OWASP:** A03:2021 Injection (XSS)
  - **Location:** [HtmlSanitizer.php#L56-L68](file:///c:/laragon/www/unb-wire-ngx/app/Services/HtmlSanitizer.php#L56-L68).
  - **Details:** `href` validation trims only leading/trailing whitespace and uses a small blocklist (`javascript:`, `data:text/html`, `vbscript:`). Embedded control/tab characters (`java\tscript:` via `&#x09;`) or `data:image/svg+xml` bypass `str_starts_with()`, while `src` properly uses an allowlist regex.
  - **Remediation:** Strip ASCII control/whitespace characters (`[\x00-\x20]`) before scheme inspection and apply a strict allowlist regex to `href` (`^(https?://|/|mailto:|#|tel:)`).

- **[Medium] Internal Numeric IDs Exposed Across Client APIs & Webhook Payloads**
  - **OWASP:** A01:2021 Broken Access Control (IDOR surface / `data-model.md` §1 violation)
  - **Locations:** [WebhookPayloadBuilder.php#L47](file:///c:/laragon/www/unb-wire-ngx/app/Services/Delivery/WebhookPayloadBuilder.php#L47) (`/api/v1/media/{$m->id}/download`), [PortalController.php#L239](file:///c:/laragon/www/unb-wire-ngx/app/Http/Controllers/Api/PortalController.php#L239) (`'id' => $m->id`), [PortalAuthController.php#L47](file:///c:/laragon/www/unb-wire-ngx/app/Http/Controllers/Api/PortalAuthController.php#L47), [PortalProfileController.php#L24,L58](file:///c:/laragon/www/unb-wire-ngx/app/Http/Controllers/Api/PortalProfileController.php#L24), [PortalFtpController.php#L250](file:///c:/laragon/www/unb-wire-ngx/app/Http/Controllers/Api/PortalFtpController.php#L250).
  - **Details:** `data-model.md` §1 mandates that sequential bigint IDs never leak to clients (`public_id` ULIDs only). Exposing sequential `$m->id` combined with the unparenthesized `orWhere` embargo bug lets clients enumerate sequential unreleased media assets.
  - **Remediation:** Emit `public_id` exclusively in webhook/portal payloads and remove numeric `id` fallback from client-facing media lookups.

- **[Medium] CSV Formula Injection Across All 3 Export Endpoints**
  - **OWASP:** A03:2021 Injection
  - **Locations:** [NewsList.php#L350-L361](file:///c:/laragon/www/unb-wire-ngx/app/Livewire/Admin/NewsList.php#L350-L361), [ClientService.php#L729-L740](file:///c:/laragon/www/unb-wire-ngx/app/Services/ClientService.php#L729-L740), [DeliverySettings.php#L544-L549](file:///c:/laragon/www/unb-wire-ngx/app/Livewire/Admin/DeliverySettings.php#L544-L549).
  - **Remediation:** Sanitize CSV cell values through a shared helper that prefixes cells starting with `=`, `+`, `-`, `@`, `\t`, or `\r` with `'`.

- **[Medium] Password Reset / Update Does Not Revoke Existing Sanctum Tokens & Missing `SESSION_SECURE_COOKIE` Default**
  - **Locations:** [PortalAuthController.php#L115-L120](file:///c:/laragon/www/unb-wire-ngx/app/Http/Controllers/Api/PortalAuthController.php#L115-L120), [PortalProfileController.php#L89](file:///c:/laragon/www/unb-wire-ngx/app/Http/Controllers/Api/PortalProfileController.php#L89), [config/session.php#L50,L172](file:///c:/laragon/www/unb-wire-ngx/config/session.php#L50), [.env.example#L4,L35](file:///c:/laragon/www/unb-wire-ngx/.env.example#L4).
  - **Remediation:** Revoke `$user->tokens()->delete()` upon password reset (and other tokens on password change); document `SESSION_SECURE_COOKIE=true`, `SESSION_ENCRYPT=true`, and `APP_DEBUG=false` in a production env checklist; apply `SecurityHeaders` to API responses as well (`nosniff`, `frame-ancestors 'none'`).

- **[Medium] Missing Rate-Limiters When `RATE_LIMIT_ENABLED=false` & Missing `audit_logs` Coverage on Client Admin Ops**
  - **Locations:** [AppServiceProvider.php#L28-L30](file:///c:/laragon/www/unb-wire-ngx/app/Providers/AppServiceProvider.php#L28-L30) (returns early before registering named rate limiters when disabled — risk if any route keeps `throttle:*` middleware without `RateLimitHelper::disabled()` handling), [ClientService.php#L456-L696](file:///c:/laragon/www/unb-wire-ngx/app/Services/ClientService.php#L456-L696) & [DeliverySettings.php](file:///c:/laragon/www/unb-wire-ngx/app/Livewire/Admin/DeliverySettings.php) (do not log `audit_logs` on client pause/deactivate/package/channel/API key actions), [WebhookPayloadBuilder.php](file:///c:/laragon/www/unb-wire-ngx/app/Services/Delivery/WebhookPayloadBuilder.php) vs [FanoutStory.php#L181-L186](file:///c:/laragon/www/unb-wire-ngx/app/Jobs/FanoutStory.php#L181-L186) (HMAC signature calculated over `json_encode($payload)` while `Http::post($url, $payload)` re-serializes the array separately — use `->withBody($jsonPayload, 'application/json')->post(...)` so signature bytes match wire bytes exactly).

- **[Low] ZIP Bomb / Unbounded XML Read in `.docx` Import & Missing CSP/CORS Hardening on API**
  - **Location:** [DocxImportService.php#L193-L225](file:///c:/laragon/www/unb-wire-ngx/app/Services/DocxImportService.php#L193-L225) (reads `word/document.xml` without checking uncompressed `statName` size limit and parses without `LIBXML_NONET`), [SecurityHeaders.php#L27-L38](file:///c:/laragon/www/unb-wire-ngx/app/Http/Middleware/SecurityHeaders.php#L27-L38) (only on `web` group; includes `'unsafe-inline'` for `style-src` and `'unsafe-eval'` required by Livewire's bundled Alpine).

---

## Part 3: Code Quality & Refactoring Audit

### 3.1 Runtime Correctness & Strict-Mode Bugs

- **[High] Eloquent Strict-Mode Violations Causing Non-Prod / Runtime Crashes**
  - [AppServiceProvider.php#L19-L20](file:///c:/laragon/www/unb-wire-ngx/app/Providers/AppServiceProvider.php#L19-L20) enables `preventLazyLoading()` and `preventAccessingMissingAttributes()`, which expose 4 concrete defects:
    1. [PortalController.php#L243](file:///c:/laragon/www/unb-wire-ngx/app/Http/Controllers/Api/PortalController.php#L243): accesses `$m->credit`, whereas `MediaAsset` has `credit_line` (`MediaAsset.php:25`).
    2. [StoryPublished.php#L12-L33](file:///c:/laragon/www/unb-wire-ngx/app/Events/StoryPublished.php#L12-L33): implements `ShouldBroadcast` with `SerializesModels`, then accesses `$this->story->category?->name` in `broadcastWith()` (`L29`) — unserializing strips eager-loaded `category` (`LazyLoadingViolationException`) AND `Category` defines `name_en`/`name_bn`, not `name` (`MissingAttributeException`).
    3. [WireServiceView.php#L62](file:///c:/laragon/www/unb-wire-ngx/app/Livewire/Admin/WireServiceView.php#L62): fallback checks `auth()->user()?->role?->code !== 'admin'`, but `Role` (`Role.php:13`) has no `code` column (`MissingAttributeException`).
    4. [StoryService.php#L123](file:///c:/laragon/www/unb-wire-ngx/app/Services/StoryService.php#L123): `$story->lockedBy ?? $story->owner` triggers `LazyLoadingViolationException` if called without preloaded relations.

- **[High] Retry Webhook Media Leakage & Duplicate Publish Dispatches**
  - **Locations:** [ProcessDeliveriesCommand.php#L73](file:///c:/laragon/www/unb-wire-ngx/app/Console/Commands/ProcessDeliveriesCommand.php#L73) passes `null` (unfiltered media) to `WebhookPayloadBuilder::build()`, bypassing `MediaEntitlementService::visibleMediaFor()` during retries.
  - [AddNews.php#L1174-L1200](file:///c:/laragon/www/unb-wire-ngx/app/Livewire/Admin/AddNews.php#L1174-L1200) and [NewsList.php#L246-L258,L295-L307](file:///c:/laragon/www/unb-wire-ngx/app/Livewire/Admin/NewsList.php#L246-L258) duplicate the `draft → in_review → approved → published` loop and manually re-dispatch `FanoutStory` + `ProcessIndexOutbox` synchronously on top of `StoryService::transition()` (`L244-253`).

- **[High] Byte-Level `levenshtein()` Breaks Bangla Duplicate Detection**
  - **Location:** [DuplicateDetectionService.php#L103-L106](file:///c:/laragon/www/unb-wire-ngx/app/Services/DuplicateDetectionService.php#L103-L106).
  - **Details:** `levenshtein($a, $b)` counts UTF-8 bytes while `$max = max(mb_strlen($a), mb_strlen($b))` counts characters. For multi-byte Bangla headlines (3 bytes/char), `$dist` regularly exceeds `$max`, clamping `titleScore` to `0.0`.

- **[Medium] UTF-8 Mojibake Including an Active Logic Bug**
  - **Locations:** [ClientService.php#L515](file:///c:/laragon/www/unb-wire-ngx/app/Services/ClientService.php#L515) (`explode(' Ã¢â‚¬â€ ', $effectiveText)[0]` fails to split on UTF-8 `—`); plus corrupted UI/notification strings in [FanoutStory.php#L235](file:///c:/laragon/www/unb-wire-ngx/app/Jobs/FanoutStory.php#L235) (`'ðŸš¨ [BREAKING] '`), [PushFtpDelivery.php#L115](file:///c:/laragon/www/unb-wire-ngx/app/Jobs/PushFtpDelivery.php#L115), [AddNews.php#L1116,L1160](file:///c:/laragon/www/unb-wire-ngx/app/Livewire/Admin/AddNews.php#L1116), and [PortalController.php#L209](file:///c:/laragon/www/unb-wire-ngx/app/Http/Controllers/Api/PortalController.php#L209).

### 3.2 Performance, Transactions & Error Handling

- **[High] N+1 Queries, Unbounded Partition Scans & Missing `DB::transaction()`**
  - **N+1 loops:** [FanoutStory.php#L57-L60,L179,L222](file:///c:/laragon/www/unb-wire-ngx/app/Jobs/FanoutStory.php#L57-L60) (queries subscriptions, `Client::find`, and `ClientUser` inside per-client loops); [ProcessDeliveriesCommand.php#L59,L72](file:///c:/laragon/www/unb-wire-ngx/app/Console/Commands/ProcessDeliveriesCommand.php#L59) (loads `Story::find` + `hasPriorSuccess` per delivery); [BillingService.php#L37-L55](file:///c:/laragon/www/unb-wire-ngx/app/Services/BillingService.php#L37-L55); [ClientService.php#L118-L120](file:///c:/laragon/www/unb-wire-ngx/app/Services/ClientService.php#L118-L120).
  - **Unbounded / non-pruned partitioned queries:** [QuotaService.php#L27-L43](file:///c:/laragon/www/unb-wire-ngx/app/Services/Billing/QuotaService.php#L27-L43) wraps `created_at` in `whereYear`/`whereMonth` (preventing PostgreSQL partition pruning on `deliveries` — use `whereBetween('created_at', [now()->startOfMonth(), now()->endOfMonth()])` instead); [DeliveryRepository.php#L53-L70](file:///c:/laragon/www/unb-wire-ngx/app/Repositories/DeliveryRepository.php#L53-L70) runs unbounded counts on partitioned `deliveries`; [ClientsManager.php#L835-L837](file:///c:/laragon/www/unb-wire-ngx/app/Livewire/Admin/ClientsManager.php#L835-L837) loads all filtered clients with `->get()`.
  - **Missing transactions:** [NoteService.php#L30-L52](file:///c:/laragon/www/unb-wire-ngx/app/Services/NoteService.php#L30-L52), [BillingService.php#L37-L56](file:///c:/laragon/www/unb-wire-ngx/app/Services/BillingService.php#L37-L56), [MediaZipExportService.php#L137-L140](file:///c:/laragon/www/unb-wire-ngx/app/Services/Media/MediaZipExportService.php#L137-L140), [RevisionService.php#L89-L95](file:///c:/laragon/www/unb-wire-ngx/app/Services/RevisionService.php#L89-L95) (acquires lock before entering transaction and before checking version existence), and `IndexOutbox::enqueue('staff', ...)` called outside `DB::transaction()` in `LiftEmbargoedStories` and `SweepArchivedStories`.

- **[High] Silent `catch` Blocks & Empty Exception Handler**
  - **Locations:** [bootstrap/app.php#L29-L31](file:///c:/laragon/www/unb-wire-ngx/bootstrap/app.php#L29-L31) (empty `withExceptions`), [ClientFeedController.php#L46-L57](file:///c:/laragon/www/unb-wire-ngx/app/Http/Controllers/Api/ClientFeedController.php#L46-L57) (malformed `since` cursor silently returns page 1 with HTTP 200), [MediaFileController.php#L70-L74](file:///c:/laragon/www/unb-wire-ngx/app/Http/Controllers/MediaFileController.php#L70-L74), [GenerateDerivatives.php#L30-L34](file:///c:/laragon/www/unb-wire-ngx/app/Jobs/GenerateDerivatives.php#L30-L34), [NewsList.php#L309-L311](file:///c:/laragon/www/unb-wire-ngx/app/Livewire/Admin/NewsList.php#L309-L311), [ProcessIndexOutbox.php#L91-L93](file:///c:/laragon/www/unb-wire-ngx/app/Jobs/ProcessIndexOutbox.php#L91-L93) (`lagSeconds()` returns `0` on parse error). Meanwhile raw `$e->getMessage()` strings leak directly to UI toasts in `AddNews`, `NewsList`, `DeliverySettings`, and `StoryView`.

- **[Medium] `env()` Calls Outside `config/` & Unpinned Dependencies**
  - **Locations:** 8 `env()` calls in `app/` ([ProcessIndexOutbox.php#L35-L36](file:///c:/laragon/www/unb-wire-ngx/app/Jobs/ProcessIndexOutbox.php#L35-L36), [StaffSearchService.php#L31-L32](file:///c:/laragon/www/unb-wire-ngx/app/Services/Search/StaffSearchService.php#L31-L32), [TenantTokenIssuer.php#L16-L17](file:///c:/laragon/www/unb-wire-ngx/app/Services/Search/TenantTokenIssuer.php#L16-L17), [PresignedUrlService.php#L35](file:///c:/laragon/www/unb-wire-ngx/app/Services/Media/PresignedUrlService.php#L35), [MediaZipExportService.php#L147](file:///c:/laragon/www/unb-wire-ngx/app/Services/Media/MediaZipExportService.php#L147)) break under `php artisan config:cache`.
  - **Composer / `.env.example`:** [composer.json#L16-L17](file:///c:/laragon/www/unb-wire-ngx/composer.json#L16-L17) pins `league/flysystem-ftp` and `league/flysystem-sftp-v3` to `"*"`; `.env.example` duplicates the `OPENAI_*` block (`L56-59` & `L96-99`).

- **[Low] Typing, PHP 8.2+ Adoption & Test Quality Debt**
  - 30+ named methods lack return types (Livewire `render()` methods, `TusController`, `EnsureClientApiKey`, `EnsureRbac`); 0 backed `enum`s are used across domain statuses (`Story`, `MediaAsset`, `Delivery`); `tests/` contains tautological assertions (`OpenAiProviderTest.php:82`), reflection on private methods (`AiCaptionsAndEnTagsTest.php:170-190`), substring-based coverage touches (`CoverageTouchTest.php`), and a known-red Playwright suite (`e2e.yml`, `M14-COV-028`).

---

## Part 4: Patterns Worth Preserving

- **`App\Support\FeedCache` ([FeedCache.php](file:///c:/laragon/www/unb-wire-ngx/app/Support/FeedCache.php)):** Atomic `feed:epoch` counter paired with `Cache::flexible([30, 120])` gives instant, stampede-safe cache invalidation without `KEYS` scans or tag bookkeeping.
- **`App\Support\StoryFilter` ([StoryFilter.php](file:///c:/laragon/www/unb-wire-ngx/app/Support/StoryFilter.php)):** Immutable `readonly` filter DTO with strict allowlists and Dhaka→UTC day-boundary conversion.
- **`App\Support\DeliveryPartitions` ([DeliveryPartitions.php](file:///c:/laragon/www/unb-wire-ngx/app/Support/DeliveryPartitions.php)):** UTC-normalized monthly PostgreSQL RANGE partition management with `deliveries_default` rescue.
- **`RbacService::storiesModuleFor()` ([RbacService.php](file:///c:/laragon/www/unb-wire-ngx/app/Services/RbacService.php)):** Clean language-aware module resolution (`stories` vs `stories_bn`).
- **`WebhookSigner` ([WebhookSigner.php](file:///c:/laragon/www/unb-wire-ngx/app/Services/Delivery/WebhookSigner.php)):** Timestamp-prefixed `HMAC-SHA256` signatures (once paired with raw-body HTTP dispatch).
- **Non-Production Eloquent Strict Guards ([AppServiceProvider.php](file:///c:/laragon/www/unb-wire-ngx/app/Providers/AppServiceProvider.php)):** Immediately surfaces N+1 queries and schema/attribute mismatches.

---

## Part 5: Phased Remediation Roadmap

### Phase 1 — Security & Runtime Containment (Immediate)
1. **Disable public registration & lock down auth:** Remove `/register` routes in `routes/auth.php`; add `status === 'active'` enforcement in `LoginRequest`, an `EnsureActiveStaff` web middleware (invalidating Redis sessions cleanly), `PortalAuthController::login()`, and `EnsurePortalSession`.
2. **Close authorization & SSRF holes:** Add `rbac:media,view` to `/api/media/{id}/presigned`; add `RbacService::assertCan()` to every mutating action in `DeliverySettings`, `StoryView` (`compareVersions`, `confirmRestore`), `NewsList` (`addNote`), and `ApPhotoManager`; block `ClientUser` tokens from `/api/ai/{kind}`; update `HorizonServiceProvider` gate to `isSuperAdmin()`; add private-IP / loopback / metadata SSRF validation before all FTP/SFTP/webhook network calls.
3. **Fix fail-open media & entitlement leaks:** Introduce `MediaAsset::scopeWhereIdentifier()` / `scopeWhereIdentifiers()` to fix all 6 unparenthesized `orWhere` embargo bypasses; make `EntitlementResolver::forClient()`, `QuotaService::unionQuota()`, `MediaController::clientPresigned()`, and `MediaZipExportService::export()` fail-closed when a client has 0 active base packages; change `ClientFeedController` `Cache-Control` to `private, max-age=60` (or `private, no-store`); stop storing plaintext API keys in `client_channels.config['key']` and replace hardcoded `'password'` in `ClientService::onboardClient()`.
4. **Fix runtime crashes & XSS:** Replace `$m->credit` → `credit_line` (`PortalController:243`), make `StoryPublished` payload primitive-backed, fix `WireServiceView` invalid `role->code` check, harden `HtmlSanitizer` `href` allowlist, escape `s.brief` in `portal/app/story/[id]/page.tsx`, and fix `ClientService.php:515` mojibake `explode`.

### Phase 2 — Architectural Convergence & Reliability
1. **Unify entitlement & delivery pipelines:** Route all 7 subscription queries through `PackageRepository` / `ClientPackage::scopeCurrentlyActive()`; extract `WebhookDispatcher` (using `MediaEntitlementService` and raw-body `->withBody($jsonPayload, 'application/json')` so `ProcessDeliveriesCommand` and `FanoutStory` match); extract `StoryService::publishThroughWorkflow()` and route `LiftEmbargoedStories` + `SweepArchivedStories` through `StoryService::transition()`.
2. **Fix DB constraints & partition queries:** Separate `deliveries` mutability from truly append-only tables (`audit_logs`, `story_notes`, `story_events`, `downloads`) and enforce real non-owner DB role grants on PostgreSQL; replace `whereYear`/`whereMonth` in `QuotaService` with `whereBetween` for partition pruning; batch-load clients/stories in `FanoutStory` and `ProcessDeliveriesCommand`; wrap `NoteService::add()`, `BillingService::generateInvoices()`, `MediaZipExportService` ledgering, and `RevisionService::restore()` in `DB::transaction()`.
3. **Clean up portal & config:** Require valid client or clean guest fallback in `PortalController` + send `combinedAuthHeaders()` in `portal/lib/search.ts`; remove all 8 `env()` calls in `app/`; add CSV formula sanitization helper.

### Phase 3 — Structural Refactor & Hardening
1. **Decompose God Components & Services:** Split `AddNews`, `ClientsManager`, `PhotoManager`, `PackagesManager`, `DeliverySettings`, `RolesManager`, and `ClientService` into thin UI components + focused domain services; migrate `clients.notes` email config to `client_channels` and activity feed to `audit_logs`; wire unused repositories (`SettingRepository`, `RoleRepository`, `PackageRepository`, `IndexOutboxRepository`) or prune dead methods.
2. **Harden observability, types & tests:** Configure exception mapping in `bootstrap/app.php`, eliminate silent `catch` blocks, fix UTF-8 `levenshtein` for Bangla duplicate detection, add backed enums (`StoryStatus`, `MediaKind`, `DeliveryStatus`) and return types, and replace hollow test assertions (`CoverageTouchTest`, `OpenAiProviderTest`) with behavioral unit/feature tests plus E2E triage (`M14-COV-028`).
