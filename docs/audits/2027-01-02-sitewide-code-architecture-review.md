# Site-Wide Code & Architectural Review Report

**Audit Date:** 2027-01-02  
**Status:** Completed (Fixes shipped on `feat/ui-ux-enhancements-and-site-audit`)  
**Scope:** Full Laravel backend (`app/`, `routes/`, `resources/`) and Next.js Customer Portal (`portal/`), covering correctness, readability, architecture, security, and performance.

---

## 1. Five-Axis Summary

| Axis | Rating | Highlights & Findings |
|------|--------|-----------------------|
| **Correctness** | Good | Fixed `liveStories` mapper dropping `media` array (broke photo ZIP downloads), `/admin/story/{id}` & `/admin/service/en` using `Storage::url()` on privatized `local` assets, `AuditLogBrowser` double-escaped `&amp;`, and contradictory `/admin/photos` download copy. |
| **Readability & Simplicity** | Good | Clean service/repository separation in core domains; `UiUxEnhancementsTest` added for all new behaviors. One oversized frontend file noted (`portal/app/page.tsx` ~3,900 lines). |
| **Architecture** | Good | `DEC-021`/`DEC-023`/`DEC-024` layering holds cleanly. Zero `env()` calls inside `app/`. Minor follow-ups noted below for inline route closures and inline Blade `Package` query. |
| **Security** | Strong | Zero unsafe `{!! !!}` outputs (all 4 pass through `HtmlSanitizer::clean`, `safe_body_html`, or `strip_tags`). Zero unparameterized raw SQL injections. New `/admin/export-report` route enforces `rbac:clients,view` and `CsvSanitizer::sanitizeRow()`. |
| **Performance** | Good | Fixed N+1 `Story::find()` per row in `audit-log-browser.blade.php` by preloading `$storyPublicIds` in `AuditLogBrowser::render()`. Portal feed filter params (`since_minutes`, `media`, `sort`) run server-side in SQL with pagination. |

---

## 2. Static & Automated Scan Results

- **`env()` inside `app/`:** `0` hits (safe for `php artisan config:cache`).
- **Unescaped Blade `{!! !!}`:** `4` hits — all sanitized (`roles-manager.blade.php:260`, `story-view.blade.php:403`, `add-news-ai-drawer.blade.php:65`, `add-news-step1-write.blade.php:224`).
- **Raw SQL (`DB::raw` / `whereRaw` / `selectRaw` / `orderByRaw`):** `15` hits — all static literals, integer casts, or bound `?` parameters (`0` SQLi risk).
- **Changed PHP/Blade lint (`php -l`):** `17/17` clean (`0` syntax errors).
- **Schema parity (`scripts/schema-parity-check.php`):** PASSED.

---

## 3. Changes Implemented in This PR

### Phase 1 — Admin Panel UI/UX Enhancements
- Wired `/admin` `Export report` button to `GET /admin/export-report` (`DashboardService::exportReportCsv`, RBAC `clients:view`, formula-safe CSV via `CsvSanitizer`).
- Branded guest auth layout (`layouts/guest.blade.php`) with UNB Wire crimson `U` mark, `Newsroom` subtitle, dynamic `<title>`, and `role="alert"` crimson errors in `components/input-error.blade.php`.
- Routed story reader & wire service images through `$media->staffUrl('original')` (fixes 404s on `local`-disk demo assets after `COS-74`).
- Fixed `/admin/photos` contradictory download copy, `/admin/ap-photos` empty sync log state, and `/admin/roles` KPI label (`Active & invited`).
- Preloaded `$storyPublicIds` (eliminates N+1) and decoded HTML entities in `/admin/audit`.
- Converted `/admin/ai-settings` floating `.save-bar` to a docked footer card bar.
- Wrapped `.stepper` in `add-news-wizard.css` so Step 4 never clips at `1440px` with Live Preview open.
- Replaced misleading `docs.unbnews.org/api` link on `/admin/delivery-settings` with `/api/v1/feed` inline text.
- Added `@keydown.escape.window` close handlers across `topnav`, `roles-manager`, `clients-manager`, `packages-manager`, and `photo-manager`.

### Phase 2 — Customer Portal UI/UX Enhancements
- Removed hardcoded `SAVED_SEARCHES`, fake `My recent downloads`, and fake `buildAllMedia()` (`m1` 404s); derived `Media library` from live entitled wire stories with real `public_id`s.
- Fixed `liveStories` mapper in `portal/app/page.tsx` to preserve `media` arrays (making `Photos ZIP` downloads work end-to-end).
- Added server-side `since_minutes`, `media` (`photo`/`video`/`text`), and `sort` (`new`/`old`) filters to `PortalController::feed()` and wired them from `portal/app/page.tsx` with `AbortController` cleanup.
- Added `"Open full story →"` links on feed cards and **Copy / Word / XML / Media Download** buttons on `StoryDetailClient.tsx`.
- Added prominent top expired-subscription banner on `/` when `clientInfo && !clientInfo.tier`.
- Added client-side validation on `/account` Change password (current required, min 8 chars, confirmation match).

---

## 4. Follow-Up Recommendations (Low Priority / Dedicated Refactor PRs)

1. **Decompose `portal/app/page.tsx` (~3,900 lines):** Split into `WireFeedTab`, `MediaLibraryTab`, `PhotosTab`, and `PortalSidebar` modules so future edits stay small and isolated.
2. **Replace remaining `PHOTO_STREAM` / `GALLERIES` / `COLLECTIONS` / `TRENDING` mock data** on the `UNB Photos` tab once a dedicated `/api/v1/portal/photos` endpoint ships.
3. **Move `Package::whereIn(...)` query out of `add-news-step3-organize.blade.php:129`** into `AddNews::render()` for stricter NFR §16.1 separation.
4. **Extract inline route closures in `routes/web.php`** into thin controllers when convenient (currently cacheable via `route:cache`).
5. **Change `{!! Str::limit(strip_tags($aiPack['body']), ...) !!}`** in `add-news-ai-drawer.blade.php:65` to plain `{{ ... }}` for defense in depth.
