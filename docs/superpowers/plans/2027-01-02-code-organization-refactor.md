# Code Organization Refactor Plan (2027-01-02)

**Audit Date:** 2027-01-02  
**Baseline:** `main` @ `f13e3e6` (after PR #100 portal `page.tsx` decomposition and PR #101 Blade inline query & `routes/web.php` cleanup)

## Global Constraints
- **1 PR per phase:** Merge each phase after CI passes and sync `main` before starting the next.
- **Preserve behavior exactly:** Zero breaking changes to routes, HTTP status codes, JSON shapes, Livewire public properties/events, DOM IDs, or RBAC gates.
- **Dormant FTP (`DEC-024`):** Leave `app/Http/Controllers/Api/PortalFtpController.php` untouched unless explicitly requested.
- **No `portal/.env.local` edits** and **never touch port `8000`** (use `127.0.0.1:8001` for local Laravel smoke tests).
- **CSS & mid-size Blade files deferred:** Do not split `add-news-wizard.css`, `clients-manager.css`, `story-view.blade.php`, or `photo-manager.blade.php` during this initiative.

## Review Focus
- Strict NFR §16.1 layering: repositories own Eloquent/DB queries, services own business logic, Form Requests own API validation, Livewire components & controllers stay thin.
- Maintain `>= 85%` coverage gate, schema parity check, Vite build, Next.js build, and live smoke checks on every phase.

---

## Phase Checklist

- [x] **Phase 1 — Livewire & API Controller Layering Cleanup** *(completed)*
  - Move remaining direct queries in `ApPhotoManager`, `AiSettings`, `AuditLogBrowser`, `DistributionLog`, `StoryView`, and `StoryReaderController` to repositories/services.
  - Extract `PortalAuthService` and 6 API Form Requests (`PortalLoginRequest`, `PortalForgotPasswordRequest`, `PortalResetPasswordRequest`, `UpdatePortalProfileRequest`, `UpdatePortalPasswordRequest`, `ExportMediaRequest`).
  - Add static layering guard & unit/feature coverage in `BackendHygieneTest.php`.
- [x] **Phase 2 — Decompose `ClientService` (`1,149` lines → 3 cohesive services)** *(completed)*
  - `ClientService` (listing, stats, metadata, notes, lifecycle, package assignment, CSV export).
  - `ClientChannelService` (email recipients/alerts, webhooks, API keys, push settings, delivery snapshots, dormant FTP/SFTP config).
  - `ClientLicenseService` (license/download history rows & CSV export).
- [x] **Phase 3 — Modularize `AddNews` & `ClientsManager` (PHP + Blade)** *(completed)*
  - `AddNews` traits: `HandlesWizardMedia`, `HandlesWizardDocxImport`, `HandlesWizardAi`.
  - `ClientsManager` traits: `HandlesClientPortalUsers`, `HandlesClientOnboarding`.
  - Split `clients-manager.blade.php` into `clients-drawer.blade.php`, `clients-modals.blade.php`, `clients-onboard-wizard.blade.php`.
- [x] **Phase 4 — Modularize `resources/js/wizard/wizard-main.js` (`1,379` lines → ES modules)** *(completed)*
  - Split into `stepper-review.js`, `quill-toolbar.js`, `find-replace.js`, `wizard-modals.js`, `archive-picker.js` wired from `wizard-main.js`.
- [x] **Phase 5 — Next.js Portal Full ESLint Green-Out & Shared Config** *(completed)*
  - Centralize `LARAVEL_API_BASE` & `ADMIN_URL` in `portal/lib/config.ts`, extract `toWireStory()` in `StoryDetailClient.tsx`.
  - Fix all remaining `22` ESLint errors + `1` warning across `portal/` so `npm run lint` exits `0`.
