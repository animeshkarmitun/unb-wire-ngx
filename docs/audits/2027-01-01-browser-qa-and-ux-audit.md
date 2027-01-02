# Comprehensive Browser QA & UI/UX Audit Report

**Audit Date:** 2027-01-01  
**Status:** Completed (Critical/high bugs fixed in PR #97; UI/UX backlog enhancements + site-wide review shipped in follow-up branch `feat/ui-ux-enhancements-and-site-audit` — see `docs/audits/2027-01-02-sitewide-code-architecture-review.md`)  
**Environment:** Local Laravel (`http://127.0.0.1:8001`) + Local Next.js Portal (`http://localhost:3000` targeting `http://127.0.0.1:8001`)  
**Safety Note:** Port `8000` belonged to a separate local project (`Unb-project/unb-backend`) and was left untouched. Staging/production (`147.93.171.193`) was never accessed.

---

## 1. Executive Summary

- **Client FTP/SFTP Delivery Made Dormant (`DEC-024`):** Preserved all tables, jobs (`PushFtpDelivery`), services (`FtpDiskFactory`), commands (`EncryptFtpCredentials`), and historical rows behind a central feature flag `unb.features.ftp_delivery` (`FEATURE_FTP_DELIVERY`, default `false`). Pipeline fan-out, kill notices, portal FTP APIs (`404`), admin sidebar/UI/Livewire controls, and customer portal UI/links all respect the flag.
- **Admin Panel QA:** All 19 routes audited across `Admin` (`admin@unbnews.org`) and `Uploader-English` (`maria@unbnews.org`). Caught and fixed a **critical HTTP 500** crash blocking `/admin/add-news`, **68 double-encoded UTF-8 mojibake** sequences in `clients-manager.blade.php`, **CSP font blocks** across every page, validation attribute leaks, immediate internal-note rendering, duplicate `Photo:`/`←` labels, broken `Preferences` dropdown link, low-contrast `Field apps` sidebar labels, modal keyboard/wrapping defects, and generic `<title>` tags.
- **Customer Portal QA:** All 5 routes (`/`, `/story/[id]`, `/account`, `/notifications`, `/ftp`) audited across both an **expired** client (`newsdesk@thedailystar.net`, expired `2026-12-26`) and an **active** client (`cne@prothomalo.com`, active until `2027-02-09`). Caught and fixed unreadable button contrast on `/ftp`, severe mobile horizontal overflow (`814.9px` on `390px`), `downloadPhotoZip` `404` regression (passing index `0` instead of `public_id`), logout abort + redundant login modal, duplicate empty states, expired-plan `0/0` progress bars, hardcoded `"Daily Star"` labels, and double `<select>` dropdown arrows.

---

## 2. Dormant FTP Implementation (`FEATURE_FTP_DELIVERY=false`)

| Layer | Change | Verified Behavior |
|-------|--------|-------------------|
| Config | `config/unb.php` (`features.ftp_delivery`, default `false`) | Defaults to `false` when env var unset |
| Portal Context API | `PortalController::context()` returns `features.ftp_delivery` | Returns `false` by default |
| Fan-out & Kill Notices | `FanoutStory::handle()` & `sendKillNotices()` | Skips `type === 'ftp'` before inserting `deliveries` rows |
| Portal FTP API | `PortalFtpController` (`show`, `update`, `test`, `pause`, `resume`, `destroy`) | Returns HTTP `404` when disabled |
| Admin Sidebar | `resources/views/components/sidebar.blade.php` | Hides `Client FTP`; also fixed real `in_review` badge count and Bangla-only route language |
| Admin Clients | `clients-manager.blade.php` & `ClientsManager.php` | Hides FTP table icon, drawer FTP card, `FTP manager` toggle, and wizard checkbox; guards FTP Livewire actions |
| Delivery Settings | `delivery-settings.blade.php` & `DeliverySettings.php` | Hides Card 1 (`Auto-push (FTP / SFTP)`); keeps API, Webhooks, Email, History, and Engine Rules active |
| Distribution Log | `distribution-log.blade.php` | Hides `ftp` filter option while preserving historical rows |
| Customer Portal | `portal/app/page.tsx` & `portal/app/ftp/page.tsx` | Hides FTP links on `/`; `/ftp` checks context first and renders unavailable card without calling `/api/v1/portal/ftp` |
| Landing Page | `resources/views/welcome.blade.php` | Updated distribution card copy to remove FTP reference |
| Tests & ADR | `DormantFtpDeliveryTest.php`, `DEC-024`, opt-in flag in 5 existing FTP test suites | 60 passed (289 assertions) |

---

## 3. Browser QA Matrix (Admin Panel & Customer Portal)

### 3.1 Admin Panel (`http://127.0.0.1:8001`)

| Route | Initial Result | Post-Fix Result | Key Findings |
|-------|----------------|-----------------|--------------|
| `/login` | CSP font errors | **PASS** | Invalid & valid login work; `fonts.bunny.net` allowed in CSP |
| `/admin` | Field apps low contrast; `Preferences` `#`; CSP | **PASS** | No `Client FTP`; real `Content pipeline` badge (`0`→`1` after review submit) |
| `/admin/add-news` | **500 CRASH** (`Package::$code`) | **PASS** | `#aiStartToggle`, live preview, category, tags, Flash priority, draft save all work |
| `/admin/news/en` | CSP font errors | **PASS** | Search, category, status filters work; QA draft `01MB8MJPTZV3Y7WEKGCN5DT8W0` persisted |
| `/admin/news/bn` | OK (Admin) / 403 (Maria) | **PASS** | Clean empty state & RBAC 403 |
| `/admin/story/{publicId}` | `Photo: Photo:`, dup `←`, delayed note, demo 404s | **PASS** *(demo 404s noted below)* | Internal note renders immediately; `Submit for Editor Review` persists `in_review` |
| `/admin/photos` | CSP font errors; placeholder thumbs | **PASS** *(UX recs below)* | Search & drawer work |
| `/admin/ap-photos` | Clipped `Election` pill; no Escape close | **PASS** | Pills wrap cleanly; `Escape` closes lightbox |
| `/admin/clients` | **68 mojibake** chars; `w email` validation leak | **PASS** | All UTF-8 fixed; human labels; FTP completely dormant |
| `/admin/packages` | CSP font errors | **PASS** | Clean `৳` rendering; modals work |
| `/admin/distribution` | Status caret wrap | **PASS** | No `ftp` option; single-line select caret |
| `/admin/delivery-settings` | Confusing `Reveal` button | **PASS** | FTP card hidden; `Reveal` disabled with explanatory tooltip when hashed |
| `/admin/service/en` & `/bn` | Demo 404s on `/en`; clean `/bn` | **PASS** *(demo 404s noted below)* | Clean Bengali & English wire rendering |
| `/admin/roles` | OK (Admin) / 403 (Maria) | **PASS** | Tabs & permission matrix work (`People 15` vs `16` KPI noted below) |
| `/admin/ai-settings` | Sticky bar overlap | **PASS** | `pb-24` clears bottom save bar below kill switch |
| `/admin/audit` | Generic `<title>` | **PASS** | `<title>Audit log — UNB Wire</title>` |
| `/admin/notifications` | Generic `<title>` | **PASS** | `<title>Notifications — UNB Wire</title>` |
| `/admin/preferences` & `/profile` | CSP font errors | **PASS** | Clean forms |

*RBAC Clarification:* `Uploader-English` (`maria@unbnews.org`) seeing `UNB Photos` and `AP Photo Manager` is intentional per `database/seeders/RoleSeeder.php` (`'media' => [1, 1, 0, 0, 0]`). `Bangla News` (`/admin/news/bn`) and `Roles & access` (`/admin/roles`) properly return HTTP `403`.

### 3.2 Customer Portal (`http://localhost:3000` → `http://127.0.0.1:8001`)

| Route | Initial Result | Post-Fix Result | Key Findings |
|-------|----------------|-----------------|--------------|
| `/` (Unauth Gate) | Redundant `Login` button; `401` on context | **PASS** | Clean login gate, Forgot password modal, Email/API Key tabs |
| `/` (Active: Prothom Alo) | Hardcoded Daily Star; double select arrows; mobile overflow; photo ZIP `404` | **PASS** *(mock media tabs noted)* | 5 live stories load; `0px` mobile overflow at `390x844`; no FTP links; `downloadPhotoZip` sends `public_id` |
| `/` (Expired: Daily Star) | Blank `★ · renews`; `100%` `0/0` bars; duplicate empty states | **PASS** | Shows `"No active plan"`, `0 / —`, `0%` bars, single empty state |
| `/story/[id]` | Untested initially (expired Daily Star) | **PASS** | Live story `01M7T03EEPFFW279KBGWTTKYJM` loads headline, brief, `body_html`, caption, back link |
| `/account` | Clean | **PASS** | Profile update persists; password validation surfaces 422 clearly |
| `/notifications` | Clean | **PASS** | Empty state & All/Unread tabs return 200 |
| `/ftp` | Dark-on-dark button contrast | **PASS** | Clean unavailable card, crisp white-on-navy `"Back to wire feed"` button, zero `/api/v1/portal/ftp` calls |
| Logout | Aborted request + duplicate modal | **PASS** *(browser abort HUD noted)* | Clean return to full-page login gate with zero duplicate modal |

---

## 4. Bugs Fixed & Regression Coverage

| # | Severity | Surface | Bug & Root Cause | Fix |
|---|----------|---------|------------------|-----|
| 1 | **CRITICAL** | Admin | `/admin/add-news` HTTP 500 (`MissingAttributeException` on `App\Models\Package::$code`) | Added `'code'` to `Package::...->get([...])` in `add-news-step3-organize.blade.php` |
| 2 | **HIGH** | Portal | `downloadPhotoZip` sent index `0` → `404` (`/api/v1/media/0/download`) | Iterate `s.media` and pass `m.public_id` in `portal/app/page.tsx` |
| 3 | **HIGH** | Admin | 68 double-encoded UTF-8 mojibake sequences in `clients-manager.blade.php` | Re-decoded Windows-1252 → UTF-8 sequences cleanly (0 remaining) |
| 4 | **HIGH** | Portal | Severe mobile overflow (`814.9px` on `390px` viewport) | Added `min-width: 0`, `flex-wrap`, `whitespace-nowrap`, responsive rules in `portal/app/globals.css` |
| 5 | **MEDIUM** | Admin | CSP blocked `https://fonts.bunny.net` webfonts on every page | Added `https://fonts.bunny.net` to `font-src` in `SecurityHeaders.php` |
| 6 | **MEDIUM** | Portal | Unreadable dark-on-dark `"Back to wire feed"` button on `/ftp` | Wrapped `a { color: inherit; }` inside `@layer base` in `portal/app/globals.css` |
| 7 | **MEDIUM** | Admin | `w email` / `w name` raw property leak in Onboard wizard validation | Added `$validationAttributes` in `ClientsManager.php` |
| 8 | **MEDIUM** | Admin | Internal note on Story Reader didn't appear until reload | Reloaded `$this->story` inside `StoryView::addNote()` |
| 9 | **MEDIUM** | Admin | `Field apps` sidebar items near-zero contrast; `Preferences` link `href="#"` | Added `text-navy-text` in `sidebar.blade.php`; linked `route('admin.preferences')` in `topnav.blade.php` |
| 10 | **MEDIUM** | Portal | Logout aborted & popped redundant `Client Login` modal; redundant header `Login` button | Awaited logout, removed `setShowLogin(true)`, hid header `Login` on gate |
| 11 | **MEDIUM** | Portal | Expired plan rendered blank `★ · renews`, `100%` `0/0` bars, duplicate empty states, hardcoded `"Daily Star"` | Guarded null tier/zero quotas, removed duplicate `.feed-empty`, dynamic client name & generic `<title>` |
| 12 | **LOW** | Admin | `Photo: Photo:` dup prefix, dup `←`, generic `<title>`, AP pills clip & missing Escape, distribution caret wrap, AI bar padding, Reveal tooltip, landing FTP copy | Fixed across `story-view.blade.php`, `audit.blade.php`, `notifications.blade.php`, `ap-photo-manager.blade.php`, `distribution-log.blade.php`, `ai-settings.blade.php`, `delivery-settings.blade.php`, `welcome.blade.php` |
| 13 | **LOW** | Portal | Double `<select>` chevron arrows | Removed custom SVG background arrow from `.select-input` & `.omni-scope` in `portal/app/globals.css` |

---

## 5. Prioritized UI/UX Enhancement Recommendations (Backlog)

### Quick Wins
1. **Replace or hide mock tabs/widgets in Customer Portal (`/`):** `Media library`, `UNB Photos`, `Saved searches`, and `My recent downloads` currently display hardcoded Aug 2026 mock items (and mock `m1` download 404s). Wire them to live API endpoints or show honest empty states when empty.
2. **Wire headline click on Portal cards to `/story/[id]`:** Add an explicit `"Open full story"` link or navigate to `/story/${s.public_id}` so clients can easily share/bookmark story URLs.
3. **Wire `/admin` `Export report` button to a real CSV download** (currently dispatches a toast with no file).
4. **Fix contradictory `/admin/photos` drawer copy** (`"11 downloads all time"` alongside `"No client downloads yet"`) and empty `/admin/ap-photos` Sync Log table when `"Last synced"` timestamp is displayed.
5. **Align `/admin/roles` counts:** KPI says `15 People with access` while `People` tab badge says `16` (clarify active vs total/invited/deactivated).
6. **Add `<title>` metadata on `/login` and `/admin/preferences`** and replace the default Laravel Breeze logo on `/login` with the UNB Wire brand mark.
7. **Fix unescaped `&amp;` in `/admin/audit` diff text** and remove/clarify the `docs.unbnews.org/api` placeholder link on `/admin/delivery-settings` (currently links to `/admin/distribution`).

### Workflow & Usability
8. **Pass Portal left-rail filters & Sort params to `/api/v1/portal/feed`:** `Published`, `Media`, `Exclusive`, and `Sort` currently only filter client-side on page 1 instead of querying the full server dataset.
9. **Add download/export buttons & real `<img>` thumbnails on Portal `/story/[id]`:** Currently export buttons only exist on feed cards, and story previews render gradient boxes instead of presigned thumbnails.
10. **Add client-side validation on Portal `/account` password change** (min 8 chars + confirm match) before sending `PATCH /api/v1/portal/password`.
11. **Prevent `/admin/add-news` Live Preview horizontal squeeze at `1440px`:** Opening Live Preview clips Step 4 stepper label to `4 R`; tighten side-by-side grid widths or stack preview cleanly below `1536px`.
12. **Seed real image files for demo stories (or fallback SVG)** so `/storage/media/demo/*.jpg` never 404s on `/admin/story/{publicId}` and `/admin/service/en` after `media:privatize`.
13. **Show real `<img>` thumbnails on `/admin/photos` and `/admin/ap-photos`** instead of uniform gradient SVG placeholders.

### Visual Hierarchy & Accessibility
14. **Floating save bar on `/admin/ai-settings`:** Position as a static/sticky footer container at the bottom of the card flow (rather than floating over the right viewport edge) so it never covers content while scrolling mid-page.
15. **Keyboard support & focus trapping:** Add `Escape` closing and focus restoration across all remaining Admin/Portal modals, drawers, and dropdown menus.
16. **High-contrast auth errors on `/login`:** Style `"These credentials do not match our records."` in crimson (`text-crimson-dark`) with an `alert` role for screen readers.
17. **Dedicated Expired-Subscription Banner on Portal:** When `client.tier === null`, show a clear renewal CTA banner across the top of the News wire feed (instead of relying on the collapsed left rail).

### Technical / Hygiene Follow-up
18. **Clean up QA test story:** Local test DB contains QA story `01MB8MJPTZV3Y7WEKGCN5DT8W0` (`"QA Browser Audit Test Story 2027"`, `in_review`) created during verification; run `php artisan migrate:fresh --seed` locally when resetting dev seed data.
19. **Seeded date drift:** `ClientSeeder` sets relative `renewal_date`/`ends_at` based on seed time; re-running `migrate:fresh --seed` refreshes all clients' windows relative to current date (`2027-01-01`).
20. **React StrictMode double fetches on Portal:** Gate initial `/context`, `/profile`, `/story/[id]`, and `/notifications` effects with abort controllers or deduplicated fetches to keep Network panels clean.
