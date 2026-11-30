# Development Workflow — UNB Wire

> Lean skills-driven workflow for AI-assisted engineering on **UNB Wire**.
> Combines lightweight planning and TDD execution (`.agents/skills/`) with UNB Wire's executable quality, schema-parity, and live-smoke gates.

---

## 1. Overview

```
Request / Linear Issue (COS-XX)
        ↓
  Small / Focused? ──Yes──▶ systematic-debugging (if bug) → TDD → Gates + Live Smoke → Commit / PR
        │
        No (Large / Multi-Subsystem)
        ↓
  brainstorming (clarify design)
        ↓
  writing-plans (docs/superpowers/plans/YYYY-MM-DD-<feature>.md)
    • Global Constraints
    • Review Focus (edge-case failure modes pinned with tests)
    • Task-by-task TDD steps
        ↓
  Execute (TDD + verification-before-completion)
        ↓
  Gates + Live Smoke → Commit → Push → PR
```

> Historical ACT-DP artifacts in `docs/tasks/` and `docs/workflow/reviews/` are kept as archive only; new tasks do not require per-ticket markdown task files or separate review report files.
> **Dated Audits:** All architecture, security, and code-quality audit reports must be committed under `docs/audits/YYYY-MM-DD-<topic>.md` with an explicit `**Audit Date:** YYYY-MM-DD` header (and updated `**Status:**` once phases ship).

---

## 2. Skills & Execution Discipline

Project skills live in `.agents/skills/` (tracked via `skills-lock.json`):

- **Workflow:** `brainstorming`, `writing-plans`, `systematic-debugging`, `test-driven-development`, `verification-before-completion`
- **Refactoring & Quality:** `code-simplification`, `code-review-and-quality`, `improve-codebase-architecture`, `codebase-design`
- **Domain:** `unb-wire-domain` (editorial state machine, concurrency locks, `FeedCache` epoch keys, compiled entitlements, server safety)
- **Security:** `security-review`, `owasp-security`, `laravel-security`
- **Stack & Testing:** `laravel-best-practices`, `laravel-tdd`, `laravel-verification`, `alpine-js`, `supabase-postgres-best-practices`, `meilisearch`, `vercel-react-best-practices`, `vercel-composition-patterns`, `tailwind-4-docs`, `webapp-testing`

### Execution Rules
1. **Plan before big changes:** Non-trivial multi-subsystem work gets a single plan in `docs/superpowers/plans/YYYY-MM-DD-<feature>.md` with `Global Constraints` and `Review Focus` before implementation.
2. **TDD first:** Write or update the failing test before implementing the fix/feature (`test-driven-development`).
3. **Verify before claiming done:** Run actual commands and inspect output (`verification-before-completion`), plus live smoke runtime routes per `docs/workflow/live-test-runbook.md`.

---

## 3. Git Strategy & Handoff

> **Core Rule:** `main` = production truth. Feature branch = same-day PR. Merge when PR CI is green.

| Action | Timing | Ask First? |
|--------|--------|------------|
| **Commit** | Gates pass; clean diff; no secrets | Only if mixing unrelated WIP or user said don't |
| **Push** | After commit on feature branch | Only if directly on `main` |
| **Open PR** | Same session as push | No (automatic) |
| **Merge** | CI green + human approval | Agent merges only when instructed |

Commit format: `<type>(<scope>): <short description> [<issue-or-scope>]` (e.g. `feat(wire): add rss feed generator [COS-42]`). See `docs/workflow/git-strategy.md`.

---

## 4. Schema Parity Gate (prevents M9-SCHEMA drift)

Every PR that touches `database/migrations/*`, `app/Models/*`, `database/factories/*`, `app-data/v1-database-design.md` or `docs/knowledge-inventory/decisions.md` must pass:

1. `php scripts/schema-parity-check.php` — checks FK `RESTRICT` vs `SET NULL`, `timestamptz` bare-timestamp == 0 (business tables), CHECK enums, indexes `DESC`, model `$casts` coverage. See `docs/workflow/schema-parity-runbook.md`.
2. `php artisan migrate:fresh --seed` on sqlite (CI) + pgsql (when available).
3. `DEC-NNN` required in `docs/knowledge-inventory/decisions.md` for any new table/column/CHECK outside `v1-database-design.md`.
4. **Same-PR rule:** a new column must ship with its migration, Model `$fillable`/`$casts`, and a Feature test that fails without it.

---

## 5. Anti-Pattern Bans (Livewire / Alpine / Editorial)

1. **Fake success banned.** `onclick` handlers that add `.show` classes or DOM nodes without a server round-trip are forbidden for persistent state. E2E must assert DB/API (`/admin/news/en`, `/api/v1/portal/feed`), not just DOM.
2. **`wire:ignore` + `innerHTML` only inside a wrapper.** Live preview sync (`syncPreview()`) is allowed only when the target has `wire:ignore`.
3. **No `Alpine.start()` duplicate.** `resources/js/app.js` must not call `Alpine.start()` — Livewire starts Alpine.
4. **No `wire:click` double-fire on nav.** Pick either JS `showStep()` + `syncLivewireStep()` or `wire:click="next"`, never both.
5. **Workflow transitions are explicit.** `StoryService::TRANSITIONS` requires explicit step transitions (`draft → in_review → approved → published`) so every transition is audited.

---

## 6. CI & Quality Gates

Required on PRs (`.github/workflows/ci.yml` and `AGENTS.md` §10):

- `php -l` on changed PHP files
- `php artisan test` (with `--min=85` coverage) + `php scripts/coverage-gate.php`
- `npm run build` (Vite must compile clean)
- `php scripts/schema-parity-check.php`

Playwright E2E (`npx playwright test --workers=2`) runs nightly + on demand via `.github/workflows/e2e.yml` (pending `M14-COV-028` fixes).
