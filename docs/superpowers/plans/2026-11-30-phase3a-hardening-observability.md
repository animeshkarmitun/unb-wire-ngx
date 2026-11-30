# Phase 3A: Hardening, Observability, Type Safety & Repository Cleanup Plan

> **For agentic workers:** Follow `AGENTS.md` §10–11, `test-driven-development`, `verification-before-completion`, and `.agents/skills/unb-wire-domain/SKILL.md`. Steps use checkbox (`- [ ]`) syntax for tracking. This covers **PR #1 (Phase 3A)**; Livewire god-component decomposition and `clients.notes` migration follow in **PR #2 (Phase 3B)**.

**Goal:** Resolve remaining runtime bugs (Bangla UTF-8 Levenshtein duplicate detection), MIME/XXE/scope/`public_id` media security gaps, silent exception swallowing and raw toast leakage, missing backed enums/return types, unused repository / route layering drift, and hollow test assertions.

**Architecture:** Fix multi-byte Levenshtein using codepoint arrays in `DuplicateDetectionService`; harden `IntakeService` with `finfo` magic-byte inspection and `DocxImportService` with uncompressed XML size/XXE guards; add scoped checks (`resolve.client:required,feed:read`) and `public_id` media payload URLs; extract inline route/controller persistence (`UploadSessionService`, `StoryReaderController`); introduce backed PHP 8.2 enums (`StoryStatus`, `MediaKind`, `DeliveryStatus`) and return types; log ignored errors and add explicit exception reporting in `bootstrap/app.php`; wire `SettingRepository`/`RoleRepository`/`IndexOutboxRepository` cleanly.

**Tech Stack:** Laravel 12 (PHP ^8.2), PostgreSQL 16 (SQLite feature tests), Livewire 3, PHPUnit 11, Laravel Pint.

**Spec:** Audit Roadmap Phase 3 (`audit-report.md` lines 266–268) + user-confirmed choices (`ask_question` A1=1, A2=1, A3=1).

## Global Constraints

- Preserve all existing API routes and backward compatibility for previously minted numeric media URLs via `MediaAsset::scopeWhereIdentifier()`, while emitting `public_id` in `WebhookPayloadBuilder` and `PortalController` media payloads.
- Leave `client_user.id` / `channel.id` on auth/profile endpoints intact per A2=1.
- Preserve existing `MediaIngestPipelineTest` and `TusUploadTest` behavior when rejecting executable/HTML/SVG spoofed uploads in `IntakeService`.
- Keep `Model::preventLazyLoading(! app()->isProduction())` and `Model::preventAccessingMissingAttributes(! app()->isProduction())` satisfied.
- Update `docs/knowledge-inventory/*` (`DEC-022` / `architecture.md`) in the same PR.

## Review Focus

- **Bangla UTF-8 Duplicate Scoring:** Codepoint Levenshtein must work cleanly on multi-byte Bangla headlines (`> 255` UTF-8 bytes) without byte inflation or `255`-byte truncation clamping `titleScore` to `0.0`.
- **Spoofed Upload Payloads:** Uploading HTML (`text/html`), SVG (`image/svg+xml`), PHP (`text/x-php`), or shell scripts renamed to `.jpg`/`.png` through `TusController` / `IntakeService` must throw and reject ingest cleanly without deleting/breaking legitimate test bytes (`text/plain` / `application/octet-stream` test payloads).
- **XXE & ZIP Bomb Defense:** `.docx` imports whose `word/document.xml` exceeds safe uncompressed size (`10 MB`) or declare `<!DOCTYPE` / `<!ENTITY` must be rejected cleanly before XML parsing.
- **Malformed `since` Cursor:** `/api/v1/feed?since=invalid-cursor` must return HTTP `422` cleanly rather than silently swallowing errors and returning page 1.
- **Authenticated Scope Enforcement:** API keys scoped only to `media:read` (lacking `feed:read`) must receive `403` on `/api/v1/portal/feed`, `/story/{publicId}`, `/story/{publicId}/download`, and `/search-token`.

---

### Task 1: Fix Bangla UTF-8 `levenshtein()`, `IntakeService` Magic-Byte MIME, and `DocxImportService` XXE / ZIP Bomb Guards

**Files:**
- Modify: `app/Services/DuplicateDetectionService.php:94-108`
- Modify: `app/Services/Media/IntakeService.php:14-40`
- Modify: `app/Services/DocxImportService.php:193-225`
- Test: `tests/Feature/Phase3HardeningTest.php`

- [ ] **Step 1: Write failing tests**
  - Bangla multi-byte duplicate headline test (`DuplicateDetectionService`) where UTF-8 bytes > 100 and 1 Bangla character edit scores `> 0.9` instead of `0.0`.
  - Spoofed HTML/PHP/SVG payload uploaded via `IntakeService::ingest()` (`<!DOCTYPE html><html>...</html>` or `<?php echo 1;` with `.jpg` extension) fails validation cleanly.
  - `.docx` archive with `<!DOCTYPE foo [<!ENTITY xxe ...>]>` or oversized `word/document.xml` fails cleanly before XML parsing (`DocxImportService`).
- [ ] **Step 2: Run targeted tests to confirm RED**
- [ ] **Step 3: Implement fixes**
  - Add pure-PHP UTF-8 codepoint Wagner-Fischer Levenshtein helper (`utf8Levenshtein(string $a, string $b): int`) inside `DuplicateDetectionService`.
  - Inspect `$tmpPath` with `finfo` (`FILEINFO_MIME_TYPE`) in `IntakeService::ingest()`, rejecting executable/script/HTML/SVG MIME types & leading HTML/PHP/SVG signatures (`<html`, `<svg`, `<?php`, `<!doctype`), and preferring `finfo` MIME when `image/*`, `video/*`, `audio/*`, or `application/pdf`.
  - Check `statName('word/document.xml')['size'] <= 10 * 1024 * 1024` and reject `<!DOCTYPE` / `<!ENTITY` plus pass `LIBXML_NONET | LIBXML_NOCDATA | LIBXML_NOERROR` in `DocxImportService`.
- [ ] **Step 4: Run targeted + `AddNewsDocxImportTest` + `DuplicateDetectionTest` + `MediaIngestPipelineTest` + `TusUploadTest`**

---

### Task 2: Emit `public_id` in Media Payloads, Enforce `feed:read` Scopes & Add Security Headers on APIs

**Files:**
- Modify: `app/Services/Delivery/WebhookPayloadBuilder.php:44-48`
- Modify: `app/Http/Controllers/Api/PortalController.php:241-251`
- Modify: `app/Http/Middleware/ResolveClient.php:31-108`
- Modify: `routes/api.php:21-26,53-57`
- Modify: `bootstrap/app.php` (apply `SecurityHeaders` to API group or shared security headers)
- Modify: `tests/Feature/WebhookPayloadTest.php:67`
- Test: `tests/Feature/Phase3HardeningTest.php`

- [ ] **Step 1: Write failing tests**
  - Test `WebhookPayloadBuilder::build()` uses `$media->public_id` in `download_url`.
  - Test `PortalController::feed()` / `show()` omits sequential numeric `id` from `data.*.media.*`.
  - Test `media:read`-only API key gets `403` on `/api/v1/portal/feed` and `/api/v1/story/{publicId}/download`, while `feed:read` key still gets `200`.
  - Test API responses include `X-Content-Type-Options: nosniff` and `X-Frame-Options`.
- [ ] **Step 2: Implement fixes**
  - Update `WebhookPayloadBuilder.php:47` to `url("/api/v1/media/{$m->public_id}/download")` and update `WebhookPayloadTest.php:67`.
  - Remove `'id' => $m->id` from `PortalController::formatStoryList()` media array (retain `public_id`, `caption`, `kind`, `credit`).
  - Add optional `?string $requiredScope = null` param to `ResolveClient::handle()` (mirroring `EnsureClientApiKey` for API-key callers while Sanctum `ClientUser` tokens keep portal access) + remove unused `$apiKeySvc` constructor param or delegate key auth cleanly; apply `:required,feed:read` on `v1/portal/*` feed/story/search-token and `/story/{publicId}/download`.
  - Append API-safe security headers (`X-Content-Type-Options: nosniff`, `X-Frame-Options: DENY`) on API routes via `SecurityHeaders` or `bootstrap/app.php`.
- [ ] **Step 3: Run `WebhookPayloadTest`, `PortalApiTest`, `MediaTest`, `Phase3HardeningTest`**

---

### Task 3: Observability, Malformed Cursor 422 & Eliminating Silent Catches

**Files:**
- Modify: `bootstrap/app.php:34-36`
- Modify: `app/Http/Controllers/Api/ClientFeedController.php:47-60`
- Modify: `app/Http/Controllers/MediaFileController.php:65-74`
- Modify: `app/Jobs/GenerateDerivatives.php:30-38`
- Modify: `app/Jobs/ProcessIndexOutbox.php:85-98`
- Modify: `app/Http/Controllers/Api/PortalFtpController.php:244-246,310-312`
- Modify: `app/Livewire/Admin/NewsList.php`, `StoryView.php` (user-friendly toast error mapping while logging exception details)
- Test: `tests/Feature/Phase3HardeningTest.php`

- [ ] **Step 1: Write failing tests**
  - `GET /api/v1/feed?since=!!!not-base64!!!` returns `422` (not unfiltered HTTP 200).
  - `ProcessIndexOutbox::lagSeconds()` returns `null` or logged fallback rather than silently reporting `0` on parse error.
  - `GenerateDerivatives` logs warning on unreadable storage disk rather than silently swallowing.
- [ ] **Step 2: Implement observability fixes & logging**
  - Configure structured exception logging/context in `bootstrap/app.php`.
  - Validate/reject malformed `since` cursors in `ClientFeedController` with HTTP `422`.
  - Replace silent `catch` blocks in `MediaFileController`, `GenerateDerivatives`, `ProcessIndexOutbox`, and `PortalFtpController` with contextual `Log::warning(...)`.
  - Map unexpected internal `\Throwable` messages in Livewire catches (`NewsList`, `StoryView`) to safe messages while logging `$e`.
- [ ] **Step 3: Run `ClientApiKeyTest`, `MediaFileTest`, `JobExecutionTest`, `Phase3HardeningTest`**

---

### Task 4: Backed PHP 8.2 Enums, Return Types & Layering Cleanup

**Files:**
- Create: `app/Enums/StoryStatus.php`, `app/Enums/MediaKind.php`, `app/Enums/DeliveryStatus.php`
- Create: `app/Services/Media/UploadSessionService.php`
- Create: `app/Http/Controllers/Admin/StoryReaderController.php`
- Modify: `routes/web.php:80-88` (replace inline Story query/closure with `StoryReaderController`)
- Modify: `app/Http/Controllers/TusController.php` (delegate to `UploadSessionService`, add `: JsonResponse|Response` return types)
- Modify: `app/Http/Controllers/Api/PortalFtpController.php` (move bare `DBChannelUsed()` function inside class)
- Modify: `app/Repositories/StoryRepository.php` & `app/Services/StoryFilterService.php` (remove inverted `app(StoryFilterService::class)` lookup in repository by injecting or accepting query builder cleanly)
- Wire unused repositories (`SettingRepository` in `DeliverySettings`/`AiSettings`, `RoleRepository` in `RolesManager`, `IndexOutboxRepository` in `IndexOutbox`/`ProcessIndexOutbox`) and remove dead `BillingService` if unused in production or document retention? *(Decision check: `BillingService` is already covered in `BillingTest` & `Phase2WorkflowConvergenceTest`, keep `BillingService` and wire the 3 unused repos cleanly.)*
- Add explicit return types across Livewire `render(): \Illuminate\Contracts\View\View` and untyped controller/middleware methods.

- [ ] **Step 1: Create `StoryStatus`, `MediaKind`, `DeliveryStatus` backed enums + unit test (`tests/Unit/EnumsTest.php`) pinning exact DB CHECK values**
- [ ] **Step 2: Extract `UploadSessionService` from `TusController` and `StoryReaderController` from `routes/web.php` (`php artisan route:cache && php artisan route:clear` verified)**
- [ ] **Step 3: Wire `SettingRepository`, `RoleRepository`, `IndexOutboxRepository` cleanly and add missing return types**
- [ ] **Step 4: Run `TusUploadTest`, `MediaIngestPipelineTest`, `RolesManagerTest`, `DeliverySettingsTest`, `StoryHistoryDiffTest`, `StaffSearchTest`**

---

### Task 5: Fix Test Quality Debt & Final PR #1 (Phase 3A) Verification

**Files:**
- Modify: `tests/Unit/OpenAiProviderTest.php:82` (replace tautological literal assertion)
- Modify: `tests/Feature/AiCaptionsAndEnTagsTest.php:171` (assert real `index_outbox` state instead of `assertTrue(true)`)
- Modify: `docs/knowledge-inventory/decisions.md` (`DEC-022`), `docs/knowledge-inventory/architecture.md`

- [ ] **Step 1: Replace tautological assertions in `OpenAiProviderTest` and `AiCaptionsAndEnTagsTest`**
- [ ] **Step 2: Run full `php artisan test --compact`, `php vendor/bin/pint --dirty --test`, `php scripts/schema-parity-check.php`, `php -l`, `php artisan route:cache && php artisan route:clear`, `npm run build`, `npm --prefix portal run build`**
- [ ] **Step 3: Commit on `refactor/phase3a-hardening-observability`, push, and open PR**
