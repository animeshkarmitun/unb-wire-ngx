# Architecture Decision Log (ADR) — UNB Wire

> Permanent record of key architectural, domain, and technical decisions.
> Follows the format: Context → Decision → Consequences → Status.
> **Hygiene rule:** Never silently rewrite an old decision. Add a new `DEC-NNN` that supersedes the prior one.

---

## Decision Index

| Decision ID | Title | Date | Status |
|-------------|-------|------|--------|
| `DEC-001` | Multi-Agent Development Workflow Architecture | 2026-08-25 | Accepted |
| `DEC-002` | Framework & Stack Selection: Laravel 11/12 + Filament v3 | 2026-08-25 | Superseded by `DEC-006` |
| `DEC-003` | Immutable Editorial Revision Tracking Model | 2026-08-25 | Accepted |
| `DEC-004` | Sanctum-Based Token Scoping for Wire Subscribers | 2026-08-25 | Superseded by `DEC-007` |
| `DEC-005` | Queue-Backed Webhook & Push Distribution System | 2026-08-25 | Accepted |
| `DEC-006` | v1 Stack Lock per app-data NFR §16 | 2026-08-26 | Accepted |
| `DEC-007` | Canonical Domain Contracts from app-data FRD & DB Design | 2026-08-26 | Accepted |
| `DEC-008` | Field Apps (MoJo / Photo Desk PWA) Deferred | 2026-08-26 | Accepted |
| `DEC-020` | Package quotas, client overrides, and per-asset add-on entitlements (COS-79) | 2026-11-19 | Accepted |
| `DEC-024` | Client FTP/SFTP delivery made dormant behind feature flag (`FEATURE_FTP_DELIVERY=false`) | 2027-01-01 | Accepted |

---

## `DEC-001`: Multi-Agent Development Workflow Architecture

### Context
Engineering requires a systematic, verifiable development process for AI agents and human developers, minimizing hallucinations, scope creep, and breaking regressions.

### Decision
Adopt the multi-role pipeline (Architect, Planner, Coder, Reviewer, QA, Smoke) with ACT-DP task decomposition, independent reviewer subagents (`unb-wire-reviewer`), local quality hooks, and live pre-commit smoke tests.

### Consequences
- High traceability across all tasks (`docs/tasks/`).
- Prevents unverified commits.
- Reviewer subagent in isolated context prevents confirmation bias.

---

## `DEC-002`: Framework & Stack Selection

### Context
Need a high-performance, maintainable backend for managing editorial desks, rich content, API delivery, and subscriber portals.

### Decision
Use Laravel with Filament v3 for editorial administration, MySQL/MariaDB for storage, Redis for wire caching and queue processing, and Blade + Tailwind for client portals.

### Consequences
- Rapid development of admin workflows via Filament Resources.
- Robust Eloquent and Queue ecosystem.

---

## `DEC-003`: Immutable Editorial Revision Tracking Model

### Context
News agencies require audit trails and legal compliance for editorial modifications, corrections, and retractions.

### Decision
Implement an immutable `article_revisions` table that captures article snapshots upon every state transition to `published` or subsequent edit.

### Consequences
- Full diff capability between editorial versions.
- Safe rollback mechanism.

---

## `DEC-004`: Sanctum-Based Token Scoping for Wire Subscribers

### Context
Wire API subscribers require API tokens with distinct capabilities (rate limits, category restrictions, webhook registration).

### Decision
Use Laravel Sanctum abilities to encode subscriber tier capabilities into API tokens, enforced via route middleware and policies.

### Consequences
- Lightweight token authentication without OAuth2 complexity.
- Granular capability checks on wire endpoints.

---

## `DEC-005`: Queue-Backed Webhook & Push Distribution System

### Context
Publishing a breaking wire story must immediately notify hundreds of subscriber endpoints without blocking the editorial HTTP request cycle.

### Decision
Dispatch asynchronous jobs via Laravel Queues (Redis) to deliver webhook payloads and push alerts with exponential backoff retries.

### Consequences
- Fast response times on editorial publish actions.
- Resilient delivery against subscriber server downtime.

---

## `DEC-006`: v1 Stack Lock per app-data NFR §16

**Supersedes `DEC-002`.**

### Context
The approved UI prototypes and engineering contract arrived in `app-data/`
(`README.md`, `v1-non-functional-requirements.md`, `v1-functional-requirements.md`,
`v1-database-design.md`). NFR §16 locks the v1 stack based on the real load model;
the earlier Filament + MySQL assumption no longer holds.

### Decision
- **Backend:** Laravel modular monolith with **MVC + service + repository** layering
  (NFR §16.1): thin controllers/Livewire, §15 services own business logic and
  transactions, repositories are the only place Eloquent is used, models stay dumb.
- **Admin (newsroom, DAM, RBAC, distribution):** Blade + Livewire 3 + Alpine,
  converted from the prototypes in `app-data/`. **No Filament.**
- **Client portal:** decoupled **Next.js**, CDN-hosted, browser-direct Meilisearch
  with tenant tokens.
- **Field apps:** static PWAs (build deferred — see `DEC-008`).
- **Database:** PostgreSQL 16 (primary + read replica).
- **Search:** Meilisearch, `main` + `archive` indexes, synced via `index_outbox`.
- **Queue/workers:** Redis + Horizon; **realtime:** Reverb; **media:** S3-compatible
  + CDN + tus resumable uploads.

### Consequences
- No Filament resources; admin is built as Blade components + Livewire islands.
- PostgreSQL-only features are expected: `timestamptz`, monthly RANGE partitions,
  JSONB, `citext`.
- Portal and admin share only the REST API; Livewire never calls the internal API.

---

## `DEC-007`: Canonical Domain Contracts from app-data FRD & DB Design

**Supersedes `DEC-004`.**

### Context
`app-data/v1-functional-requirements.md` (86 FRs) and `v1-database-design.md`
define the editorial workflow states and the subscription model; the early docs
(domain.md lifecycle, tier table) predate them and conflict.

### Decision
- **Editorial states:** `draft → in_review → changes_requested → approved →
  published`, plus terminal `killed` and `archived` (FR-NWS-010). "Scheduled
  publish" is `embargo_until` / future-dated publish, **not** a workflow state.
  Direct publish from draft is allowed for roles with publish permission.
- **Subscription model:** packages with a declarative `entitlement_filter` (JSONB)
  replace fixed tiers. One entitlement definition compiles to delivery fan-out,
  portal visibility, and the Meilisearch tenant-token filter (FR-DST-002) — the
  three can never drift.
- **Client API access:** hashed `client_api_keys` (sha256, scoped, per-key rate
  limit, rotation with overlap). Sanctum remains for staff/field-device tokens only.
- `DEC-003` (immutable revisions → `story_versions`) and `DEC-005` (queue-backed
  fan-out → Horizon jobs) stand unchanged.

### Consequences
- `domain.md`, `data-model.md`, the `unb-wire-domain` skill, and the
  `unb-wire-reviewer` agent were updated to these contracts in the same change.

---

## `DEC-008`: Field Apps (MoJo / Photo Desk PWA) Deferred

### Context
Product owner decision (2026-08-26): the offline-first field PWAs are not needed
in the current build scope.

### Decision
- FR-FLD-001…010 and `Modules/Field` (`AssignmentService`, `FieldIngestService`,
  `OutboxSyncService`) are out of scope for now, along with `DeviceRegistry` /
  the `devices` table and the `assignments` table.
- Admin-side media review (`MediaReviewService`, approval queue UI) remains,
  fed by desk uploads (FR-MED-009) landing in pending review. The field-intake
  tab will only populate once field apps ship.
- `upload_sessions` (tus) stays — desk uploads use the same resumable path.
- `mojo-field-desk.html` / `photo-field-desk.html` prototypes are reference-only
  until the PWA track opens.

### Consequences
- Migration task list (DB design §10) drops `assignments`; `devices` moves out of
  the auth-base task.
 - No field-app notification recipients; editorial notifications scope to desk
   staff only.

---

## `DEC-009`: M4-M5 Feature Completion — Editorial Hardening, Search, Media, API, Billing, Portal, AI, Ops

### Context
v1 required RBAC/editorial 409+state machine, Meilisearch tenant-token with single entitlement source, S3/tus/derivatives+CDN presigned, scoped/rotatable/rate-limited client API keys with cursor feed, MRR/invoices, portal graceful degradation, AI kill-switch+budgets+auto-publish allowlist, and Horizon/embargo/archival ops.

### Decision
- `StoryService` with optimistic `version` 409, `TRANSITIONS` map, AI/embargo gates, `take_over` chain-of-custody, `index_outbox` transaction.
- `EntitlementResolver`+`TenantTokenIssuer` (HS256 JWT, 30m, searchRules main/archive/media, Cache 5m).
- `PresignedUrlService`+`GenerateDerivatives` (thumb/preview/large webp) + `TusController` (Upload-Offset/Length).
- `ApiKeyService` issue/rotate/revoke (sha256, two-key overlap) + `EnsureClientApiKey` (scope+60rpm→429) + cursor `?since` ISO feed.
- `BillingService` MRR + idempotent `invoices`/`invoice_lines` per client per month.
- Portal `search.ts` 5s timeout fallback to feed ISR (60s Cache-Control, STALE-IF-ERROR).
- `AiService` desk toggle + monthlyCap sum guard, `StoryService` autoCats allowlist.
- Horizon queues [default,outbox,fanout,derivatives,billing], `preventLazyLoading` in prod, `embargo-lift`/`archive-sweep` write `index_outbox` with fanout.

### Consequences
- Single entitlement source drives delivery+portal+search; no drift.
- AI publish blocked unless breaking or allowlisted routine cats.
- Feed tag-cache invalidated on publish; N+1 blocked in prod.

---

## `DEC-010`: v1 Perf & Security Lock

### Context
Admin routes lacked server-side RBAC; audit was append-only in spec but not enforced; perf had N+1 risks on feed.

### Decision
- All `/admin/*` now `rbac:module,action` (EnsureRbac alias) + global `preventLazyLoading` / `preventAccessingMissingAttributes` / `prohibitDestructiveCommands` in prod.
- `audit_logs` append-only (no UPDATE/DELETE grants on pgsql, app only INSERT).
- Feed portal + v1 feed use `Cache::remember` 60s with `Cache-Control public max-age=60`; Horizon `withoutOverlapping` on schedulers.

### Consequences
- UI hides buttons but API still 403; pgsql grants enforce audit immutability.
- FE CDN caches feed; schedulers never overlap.

---

## `DEC-011`: Schema-Code Parity Remediation (M9-SCHEMA batch)

### Context
Audit `docs/schema-code-mismatch-report.md` (2026-08-29, 25 mismatches) found drift between `v1-database-design.md` and `database/migrations/*` + `app/Models`. Critical: `users.role_id` FK was SET NULL vs RESTRICT, append-only grants missing, `assignments`/`media_batches.assignment_id` absent per §6, monthly RANGE partitioning unimplemented, `devices` contradicted DEC-008. Medium: `timestamptz` bare timestamps in skeleton tables, extra `updated_at` cols, `is_internal` patch, `invoices` extra tables, invented CHECKs, `word_count` nullability. Low: index DESC, model casts, factory CHECK coverage, seeder encoding.

### Decision
- `users.role_id` FK → `RESTRICT` (migration `2026_08_29_200001`). Nullable retained for sqlite test compat but `ON DELETE RESTRICT` enforced on pgsql.
- Append-only grants enforced via `2026_08_29_200003_append_only_grants.php` (`REVOKE UPDATE,DELETE` on `story_notes,story_events,deliveries,audit_logs,downloads`).
- `assignments` reintroduced (`2026_08_29_200002`) with `media_batches.assignment_id` FK — aligns with design §6; deferral in DEC-008 superseded for schema parity (table exists but unused until field apps return).
- `devices` retained despite DEC-008 — desk upload audit + `personal_access_tokens.device_id` require it; DEC-008 amended to defer only `Modules/Field` services, not the table.
- `invoices`/`invoice_lines` (M5) + `story_notes.is_internal` (M4) ratified into `v1-database-design.md` §7/§5.
- Invented CHECKs ratified: `packages.status IN ('active','archived')`, `client_packages.status IN ('active','expired','cancelled')`, `client_channels.status IN ('active','paused','disabled')`.
- `timestamptz` business tables fixed (`password_reset_tokens`, `failed_jobs` → `timestamptz`); `jobs`/`job_batches` epoch ints documented as framework tables, excluded from business-table `grep==0` rule.
- `word_count` kept nullable, cast `integer`, documented as app-set (not generated).
- `stories_status_published_at_index` recreated as `(status, published_at DESC)` for feed planner.
- Model casts added: `Story.version/word_count=>integer`, `InvoiceLine` decimals; factories expanded to cover all enum values.

### Consequences
- Schema now matches canonical design + DEC-011; `docs/schema-code-mismatch-report.md` appendix marks C/M/L as resolved or ratified with migration IDs.
- Partitioning remains deferred by design §9 guidance (revisit at ~5M rows); no RANGE partitions in v1 — documented, not implemented.
- `migrate:fresh --seed` green on pgsql+sqlite; `append_only_grants` is pgsql-only (sqlite no-op).

---

## `DEC-012`: RBAC `history` + `audit` Permission Modules (M10-HIST)

### Context
`role_permissions` had 8 modules (`stories…ai`). History visibility was uncontrolled: anyone who could view a story would implicitly see its timeline/versions once rendered (FR-NWS-019), and the Roles Manager "Activity" tab had no permission gate. FR-NTF-003 requires per-entity audit history "viewable by admins" only. Design §`role_permissions` module list is open-ended ("…"), so this is seed data, not a schema change.

### Decision
- Two view-only modules (`actions => ['view']` in RolesManager matrix):
  - `history` — story timeline + version history + diff visibility. Granted: Admin, Editor, Strategist, Admin Report, Uploader-Bangla, Uploader-English. Denied: Business Team, Client Bangla (newsroom-internal data, never client-facing).
  - `audit` — `audit_logs` browsing (global browser + per-entity drill). Granted: Admin, Admin Report (read-only management reporting). All others denied.
- Restore action additionally requires `stories.can_edit` + soft-lock + optimistic version (enforced in `RevisionService`, M10-HIST-003) — `history.can_view` alone never mutates.
- RolesManager `uploader`/`editor` presets grant `history.view`; `audit` stays manual-grant only.
- Logged in `RoleSeeder` matrix (idempotent `updateOrInsert` — existing installs pick it up on next `db:seed`).

### Consequences
- Server-side `RbacService.assertCan(user, 'history'|'audit', 'view')` gates every history/audit surface (M10-HIST-006…009); UI hides but API 403s.
- `php scripts/schema-parity-check.php` unaffected — no migration, no model change.

---

## `DEC-013`: Client API Hardening & Entitlement Convergence (M13-API)

### Context
A client-facing API audit revealed critical gaps in news and media distribution:
1. Client auth mismatch: `EnsureClientApiKey` vs `EnsurePortalSession` meant browser portal users (Sanctum `ClientUser`) could not download media (401) or load client context/tenant search tokens (fell back to guest with `client: null`).
2. Feeds (`GET /api/v1/feed`, `GET /api/v1/portal/feed`) and story view (`GET /api/v1/portal/story/{id}`) did not enforce package entitlement filters (`languages`, `category_ids`), and cached responses were not isolated between clients.
3. No API endpoint existed for subscribers to download structured wire formats (`json-unb-v1`, `nitf`, `newsml-g2`) on-demand (FR-PRT-004).
4. Retracted/killed published stories silently disappeared from the feed without kill notices/tombstones, leaving client CMSs unaware of retractions (FR-DST-008).
5. Monthly quotas (`stories_quota`, `media_quota`) were not enforced on download actions.
6. Bulk media download (FR-MED-009, NFR §7.1) was missing.

### Decision
- **Unified Client Resolver (`ResolveClient`):** Bridges Sanctum personal access tokens and programmatic `ClientApiKey` credentials. Supports `:optional` mode (for public/guest portal preview while hydrating authenticated client entitlements) and `:required` mode (rejects unauthenticated with 401, suspended clients or deactivated users with 403).
- **Entitlement Convergence:** Injected `EntitlementResolver` into both programmatic and portal feed controllers. All story queries filter by active package `languages` and `category_ids`. Feed caches partitioned by client ID (`feed:v1:{clientId}:{hash}`).
- **Story Wire Download & Audit (`DownloadGateService`):** Exposes `GET /api/v1/story/{publicId}/download` and `/api/v1/portal/story/{publicId}/download?format=json|nitf|newsml`. Enforces package language/category entitlement, generates wire outputs via `WireFormatFactory`, and audits each download in `downloads` table (`item_type = 'story'`).
- **Kill Tombstones:** Programmatic feed includes previously published stories that transitioned to `status = 'killed'`, mapping `is_killed = true`, `brief = 'STORY KILLED / RETRACTED'`, and `killed_at` timestamp.
- **Quota Enforcement Gate (`QuotaService`):** Computes monthly calendar consumption across deliveries and downloads. Throws 429 when `stories_quota` or `media_quota` limits are exceeded.
- **Bulk Media ZIP Export (`MediaZipExportService` / `ExportMediaZipJob`):** Exposes `POST /api/v1/media/export` supporting synchronous and background queued ZIP packaging with 5-minute presigned URLs and per-asset ledgering.

### Consequences
- True multi-tenant access control for both API key clients and Next.js portal users.
- Downstream subscriber CMS systems receive retractions and structured wire feeds conforming to wire agency standards.
- Full parity with FR-DST-002, FR-DST-008, FR-PRT-004, FR-CLT-004, and FR-MED-009.


---

## `DEC-014`: Duplicate News Detection Fingerprint Column (M13-DUP)

### Context
M13-DUP-001 (COS-20) requires pre-publish duplicate detection against published stories (exact + fuzzy title, body similarity). The check runs on every autosave and on publish; scanning `body_text` against all candidates is O(n�m) and needs a fast exact-body lookup path.

### Decision
- Add **`stories.body_fingerprint`** (varchar(40) nullable, sha1 of normalized `body_text`, indexed `stories_body_fingerprint_index`) � outside `v1-database-design.md`, ratified here per the schema-parity gate (workflow �6). Computed centrally in `StoryService::createDraft`/`updateDraft` alongside `body_text` (`DuplicateDetectionService::fingerprint`).
- Fuzzy matching (Levenshtein title ratio + trigram Jaccard body) runs in `DuplicateDetectionService` over published stories from the last 30 days (M13-DUP-001 performance rule). Meilisearch full-text similarity is the scale path � matching runs locally so it works without the search stack.
- Publish-time blocking + reason-required override (audited as `publish.duplicate_override`) lives in the AddNews wizard per the spec; the fingerprint column is the only schema change.

### Consequences
- Exact body duplicates resolve via index lookup; fuzzy runs in-process over a bounded window.
- Column nullable � pre-existing rows stay valid (null = no exact-match signal); no backfill required.

---

## `DEC-016`: `stories.en_search_tags` (English search-only tags) column

### Context
FR-AI-010: Bangla stories get AI-generated English search-only tags (NFR layer 3) confirmed by the uploader; they feed search indexes only and never display. No column existed for confirmed tags.

### Decision
- Add **`stories.en_search_tags`** (jsonb nullable) — outside `v1-database-design.md`, ratified here per the schema-parity gate (workflow 6). Suggestions themselves live in `ai_generations` (kind `en_tags`) — only *confirmed* tags are persisted on the story.
- Meilisearch documents gain a `search_tags` array field (`ProcessIndexOutbox::buildPayload`); wire formats and portal UI continue to render display `tags` only.

### Consequences
- Background `GenerateEnTags` job (dispatched on bn draft creation) produces suggestions; `AddNews::confirmEnTags` persists the confirmed set. Nullable — no backfill.

---

## `DEC-017`: Feed cache epoch-versioned invalidation + Redis sessions (M15-SCALE-001)

### Context
Scale research (`docs/research/scale-performance-optimization-research.md` P0-5/P0-6) found the feed cache invalidation effectively broken: `LiftEmbargoedStories::invalidatePortalFeedCache()` forgot only `feed:v1:{id}:{md5(base-url)}` without query strings (real keys hash `fullUrl()`) and never touched `portal:feed:*` keys — publish/kill left stale feeds for the full 60s TTL, breaching the publish→feed ≤ 60s SLO at the boundary. Plain `Cache::remember(60)` also has no stampede protection on the shared guest key at 1,000 concurrent users. Sessions rode Postgres (`SESSION_DRIVER=database`) — two session queries on every request against the write path. AGENTS/NFR wording said "tag-based invalidation"; Redis-store tags were never actually used.

### Decision
- **Epoch-versioned keys** via `App\Support\FeedCache`: `feed:v1:{epoch}:{clientId}:{urlHash}` and `portal:feed:{epoch}:{clientId}:{urlHash}`. Any client-visible state change (publish/kill/archive transition, published re-edit, embargo lift, archive sweep) does `Cache::increment('feed:epoch')` (O(1), covers every query-string variant and both key families — chosen over `Cache::tags()` because tag sets add bookkeeping and the old approach already drifted from real key formats).
- Feed entries cache via `Cache::flexible([30, 120])` (stale-while-revalidate, lock-guarded single regenerator) — epoch bumps make freshness event-driven, TTLs bound drift and stampedes.
- **Sessions → Redis** on a dedicated `session` connection (DB 2, own prefix; `SESSION_DRIVER=redis`, `SESSION_CONNECTION=session`) — Postgres leaves the per-request path.
- Bump sites stay client-visibility-scoped (draft→in_review does NOT bump — it changed per-transition before, wastefully).
### Consequences

- Publish → feed visible on the **next request** (seconds), not ≤ 60s; kill tombstones likewise.
- Old-epoch entries expire naturally (≤120s stale TTL) — no SCAN loops over clients.
- `.env.example` defaults `REDIS_CLIENT=phpredis` (ext required in production; local dev without the ext keeps `predis`).
- `deliveries` monthly partitioning (DEC-011 revisit) remains deferred to its own schema task.

---

## `DEC-018`: `deliveries` monthly RANGE partitioning live (DEC-011 revisit, M15-SCALE-003)

### Context

DEC-011 deferred partitioning to ~5M rows. Scale research (`docs/research/scale-performance-optimization-research.md` P1-3): at NFR volume (300–600 stories/day × 50–200 clients × channels) `deliveries` crosses 5M rows in **~55 days** (~33M/yr) — the trigger hits almost immediately in production, while the table is still small enough to convert cheaply. `v1-database-design.md` §7 already specced `RANGE (created_at)` monthly partitions + 12-month detach-to-archive.

### Decision

- `deliveries` is `PARTITION BY RANGE (created_at)` (migration `2026_10_11_000400`): PK becomes **`(id, created_at)`** (PG requires the partition key in the PK); FKs/CHECKs/append-only REVOKE preserved; indexes recreated on the partitioned parent (`(client_id, created_at)`, `(deliverable_type, deliverable_id)`, partial `(status, created_at) WHERE failed`).
- **Idempotency**: global `UNIQUE(idempotency_key)` is impossible on a partitioned table → replaced by `UNIQUE(idempotency_key, created_at)` + the existing app-level check-then-insert in `FanoutStory` (keys are `sha256(story-channel-version)`; realistic duplicate races are same-month only, which the composite unique still blocks).
- **Partition ops**: `partitions:ensure` (daily; current + next month, default-partition-safe attach via `App\Support\DeliveryPartitions`) + `SweepDeliveryPartitions` (daily; detaches partitions whose whole month is > 12 months old into the `archive` schema). `deliveries_default` is the safety net so month rollover never blocks inserts.

### Consequences

- Distribution log UI + idempotency lookups stay lean on the hot window; partition-pruned when date filters are present (`DeliveryRepository::paginateWithFilters`).
- Detached partitions leave the hot parent automatically (NFR §4); archived data stays queryable in the `archive` schema.
- Repository/job code untouched — all reads/writes go through the parent table.

---

## `DEC-019`: `index_outbox.index_name` CHECK extended with `staff` (M15-SCALE-004)

### Context

M15-SCALE-004 routes admin newsroom search through a new Meilisearch **`staff`** index (all story statuses, NFR §1 surface #1) fed via `index_outbox`. The pgsql-only CHECK constraint `index_outbox_index_name_check` allowed only `('main','archive','media')` — `'staff'` inserts violate it. sqlite tests don't create the pgsql CHECK (raw-SQL guard), so the bug surfaced only in live smoke on the pgsql dev DB — not in the 910-test sqlite suite.

### Decision

- Migration `2026_10_11_000500`: extend the enum to `('main','archive','media','staff')` (DROP + re-ADD constraint, pgsql-only; `down()` restores the original). `v1-database-design.md` §8 `index_outbox.index_name` ratifies the enum addition in the same PR.
- Staff index semantics: server-side master-key queries only (`StaffSearchService`) — never tenant-token-reachable (`TenantTokenIssuer` rules cover `main`/`archive`/`media` only); upserts enqueue on every draft save + transition via `App\Support\IndexOutbox::enqueue` (pending-row dedupe).

### Consequences

- Staff rows pass the CHECK; `ProcessIndexOutbox` builds staff payloads (same field set as main).
- **Process note:** pgsql-guarded CHECK/CHECK-enum migrations must be verified against a pgsql DB (feature suite is sqlite) — extend the pgsql verification habit to new outbox/search writes.

---

## `DEC-020`: Package quotas, client overrides, and per-asset add-on entitlements (COS-79)

### Context

Quota and access values were split across free-text strings in `packages.entitlement_filter`,
`clients.notes.tier_quotas`, hardcoded Clients UI fallbacks, and static Add News copy. This
made Admin, portal, delivery, and media access disagree. The owner confirmed Basic gets
full text + Word/XML export + accompanying images; media download quota is separate;
special images may be restricted to add-on packages. Package mutation/deletion is System
Admin-only, and package deletion must protect existing subscribers.

### Decision

- Numeric package defaults live on `packages.stories_quota` and `packages.media_quota`;
  `null` = unlimited, `0` = none. Initial defaults (editable by System Admin): Premium
  2000/1000, Standard 800/400, Basic 200/0.
- Per-client quota exceptions live in `client_entitlement_overrides`, not
  `clients.notes`. Per-dimension override-presence flags distinguish inherit from an
  explicit `null` (unlimited) override. Existing `notes.tier_quotas` is migrated.
- Active base-package quotas union by maximum; `null` on any active base package means
  unlimited. Add-ons grant asset access only; they do not silently increase quota.
- Story text entitlement is separate from media entitlement. Basic receives full story
  text/export and ordinary accompanying images; `media_quota=0` blocks original
  downloads but not authorized inline viewing. Special assets linked by `package_media`
  require an active linked package/add-on; inaccessible media is filtered without hiding
  the otherwise-entitled story.
- Only System Admin mutates packages/quotas/overrides. Any package referenced by
  `client_packages` cannot be hard-deleted; archive it instead.
- Preserve the existing calendar-month usage calculation in this rollout; quota counting
  semantics are not redefined by COS-79.

### Consequences

- Package quotas, client overrides, portal context, Clients usage, media downloads,
  delivery fanout, and media search resolve from one explicit contract.
- Existing client-specific quota values survive migration as overrides; seeded clients
  without legacy overrides inherit package defaults (no fabricated `/800` fallback).
- Basic can see accompanying images while its zero media-download quota still blocks
  original downloads.
- System Admin UI controls package defaults; subscription history is protected from
  destructive deletion.

---

## `DEC-021`: Architectural Convergence, Trigger-Backed Immutability & Fail-Closed Portal Access

### Context

Post-v1 architecture and security review identified fragmented `client_packages` queries across 7 code paths, duplicated webhook dispatch logic between fanout and retries, non-atomic multi-step publish transitions and scheduler bypasses, owner-bypassable `REVOKE UPDATE, DELETE FROM PUBLIC` grants that also contradicted mutable `deliveries` retry columns, `env()` calls breaking `config:cache`, unsanitized CSV exports, and an unauthenticated guest fallback on `/story/[id]`.

### Decision

- **Single Active-Subscription Query:** `ClientPackage::scopeCurrentlyActive()` and `scopeCurrentlyActiveJoined()` are the single canonical definition for active, in-window subscriptions on active packages; all resolvers, quota calculations, billing, media entitlements, and portal context resolve through them (fail-closed on 0 active subscriptions; no guest preview on `/api/v1/portal/*`).
- **Unified Webhook Dispatch & Publish Workflow:** `App\Services\Delivery\WebhookDispatcher` handles signed raw-body JSON delivery and `MediaEntitlementService` media filtering for both `FanoutStory` and `ProcessDeliveriesCommand`. Multi-step editorial publication runs atomically via `StoryService::publishThroughWorkflow()`, and `LiftEmbargoedStories` / `SweepArchivedStories` transition through `StoryService::transition(..., gate: 'scheduler')`.
- **PostgreSQL Trigger Immutability vs Mutable Delivery State:** `deliveries` is explicitly mutable state (`GRANT UPDATE ON deliveries TO PUBLIC`, no mutation trigger), whereas `audit_logs`, `story_notes`, `story_events`, and `downloads` are protected against mutation via PostgreSQL `BEFORE UPDATE/DELETE` triggers (`2026_11_29_000001_harden_append_only_triggers.php`) while permitting FK `SET NULL` cascades.
- **CSV & Runtime Hardening:** Shared `App\Support\CsvSanitizer` neutralizes formula prefixes on all CSV exports; runtime config lives under `config/unb.php` and `config/services.php` (zero `env()` calls inside `app/`); portal search, downloads, and `/story/[id]` send `combinedAuthHeaders()` and prompt sign-in when unauthenticated instead of showing mock stories.

### Consequences

- Every delivery, portal feed, quota, and invoice path agrees on subscription activity.
- `php artisan config:cache` succeeds safely without dropping Meilisearch or S3/CDN settings.
- Immutable logs cannot be tampered with even by the PostgreSQL table owner, while delivery retries continue to update `deliveries` status cleanly.

---

## `DEC-022`: Input Hardening, `public_id` Media Exposure, Scoped Feed APIs & Structural Layering (Phase 3A)

### Context

Audit Phase 3A addressed input-parsing edge cases (byte-level Bangla duplicate distance, extension-only MIME intake, unrestricted DOCX XML unzip/DTD parsing), numeric `media_assets.id` leakage in API/webhook URLs, unscoped client API keys reaching feed endpoints, missing API security headers, silent exception catches, unbacked string domain states, inline route closure logic preventing clean route caching, and direct Eloquent/DB access inside controllers, jobs, and non-decomposed Livewire components.

### Decision

- **Content & Parser Hardening:** `DuplicateDetectionService` computes Unicode codepoint Levenshtein distances; `IntakeService::assertSafeContent()` verifies uploaded head bytes via `finfo_buffer` and rejects executable/HTML/SVG/script content independently of extension; `DocxImportService` caps decompressed OOXML XML at 10 MiB and rejects `<!DOCTYPE` / `<!ENTITY` declarations.
- **Opaque Media Identifiers & API Scopes:** Webhook `download_url` values and portal media payloads expose `public_id` instead of sequential numeric `media_assets.id` (while `MediaAsset::scopeWhereIdentifier()` retains backwards compatibility for existing callers, and `client_user.id` / `channel.id` on portal auth/profile payloads stay deferred from scope). Client feed, story detail, story download, and search-token API routes enforce the `feed:read` scope via `ResolveClient` (`resolve.client:required,feed:read`), while `/api/v1/portal/context` requires a valid client without `feed:read`.
- **API Hardening & Observability:** `SecurityHeaders` (`X-Content-Type-Options: nosniff`, `X-Frame-Options: DENY`, API CSP) applies globally to API routes; `bootstrap/app.php` enriches exception log context with request metadata and correlation ID; malformed `since` cursors on `ClientFeedController` fail explicitly with HTTP 422; catch blocks in media delivery, index outbox processing, derivative generation, and FTP account helpers emit structured warnings instead of silent failures; admin Livewire catch toasts sanitize internal exception text.
- **Domain Enums & Thin Boundary Layering:** `App\Enums\StoryStatus`, `App\Enums\MediaKind`, and `App\Enums\DeliveryStatus` formalize core backed enum states; `TusController` delegates TUS session orchestration to `UploadSessionService`; `/admin/story/{publicId}` extracts from a route closure to `StoryReaderController`; `SettingRepository`, `RoleRepository`, `IndexOutboxRepository`, and `StoryRepository` are wired cleanly at existing call sites ahead of Phase 3B god-component decomposition.

### Consequences

- Bangla headline similarity matches UTF-8 character edits accurately.
- Disguised HTML/SVG/PHP payloads and XML bomb/XXE DOCX uploads fail safely at intake/import.
- Client feed keys without `feed:read` are rejected (`403`) at middleware boundaries, and media payloads no longer leak sequential database IDs.
- All web and admin routes remain cacheable (`php artisan route:cache`).

---

## `DEC-023`: Client Channel/Audit Migration & Livewire God-Component Decomposition (Phase 3B)

### Context

Following Phase 3A hardening, two structural debts remained: (1) `clients.notes` still held operational email alert configuration (`channels.email`) and timeline events (`activity`) inside a JSON string because `client_channels_type_check` only permitted `('api','ftp','webhook')`, and (2) six admin Livewire components (`AddNews`, `ClientsManager`, `DeliverySettings`, `PhotoManager`, `PackagesManager`, `RolesManager`) mixed persistence, external I/O, and duplicated upload/channel logic directly with UI state.

### Decision

- **First-Class `email` Channels & `audit_logs` Client Activity:** Migration `2026_11_30_000001_add_email_channel_type_and_backfill_client_notes.php` expands `client_channels_type_check` to `('api','ftp','webhook','email')` and backfills existing `clients.notes.channels.email` entries. All writes now target `client_channels` (`type = 'email'`) via `ClientRepository::upsertEmailChannel()` and `audit_logs` (`entity_type = 'client'`) via `AuditLogRepository::log()` — never rewriting `channels` or `activity` back into `clients.notes`.
- **Fail-Closed Legacy Read Fallback:** `SendStoryEmail`, `FanoutStory`, and `ClientService::resolveEmailConfig()` read `ClientChannel(type='email')` exclusively when present (so an explicit `disabled` channel overrides stale `notes` JSON) and fall back to `clients.notes.channels.email` only when no `'email'` channel row exists; `ClientService::getClientMeta()` merges `ClientRepository::recentActivityFor()` ahead of any legacy `notes.activity`.
- **Thin Livewire Components & Shared Services:**
  - `MediaUploadService` consolidates WebP conversion, dimensions/checksum extraction, and `GenerateDerivatives` dispatch for both `AddNews` and `PhotoManager`; `MediaDeskService` owns photo review, ZIP export, and AI tag suggestions.
  - `StoryService`, `DocxImportService`, and `AiService` absorb `AddNews` draft/publish/duplicate-override, DOCX mapping, and tag/event helpers (`AddNews::$version` declared explicitly).
  - `QuotaService`, `PortalAccountService`, `SettingRepository`, `ClientRepository`, and `ClientService` absorb client quota overrides, delivery manager toggles, shared SFTP latency testing, webhook/push settings, and license CSV exports from `ClientsManager` and `DeliverySettings`.
  - `PackageService` wires `PackageRepository` for `PackagesManager`, and `RoleManagementService` wires `RoleRepository` + `AuditLogRepository` for `RolesManager`.

### Consequences

- Email alert channels participate in the relational `client_channels` model with consistent status enforcement and zero double-dispatches in `FanoutStory`.
- Client activity streams live in append-only `audit_logs` with correlation IDs and actor tracking rather than mutable JSON blobs.
- All six primary Livewire admin components operate as thin validation/RBAC/UI layers delegating persistence and business logic to tested domain services and repositories.

---

## `DEC-024`: Client FTP/SFTP Delivery Made Dormant Behind Feature Flag

### Context

Product decision (2027-01-01): UNB Wire will no longer serve news to clients over FTP/SFTP for now. Rather than performing destructive schema or code removal, FTP/SFTP delivery should remain dormant and cleanly reversible via configuration.

### Decision

- **Central Feature Flag:** Added `unb.features.ftp_delivery` in `config/unb.php`, backed by `FEATURE_FTP_DELIVERY` (default `false`).
- **Preserve Infrastructure:** Existing `client_channels` (`type = 'ftp'`), `PushFtpDelivery`, `FtpDiskFactory`, `EncryptFtpCredentials`, and historical `deliveries` rows remain intact.
- **Pipeline Suppression:** `FanoutStory::handle()` and `FanoutStory::sendKillNotices()` skip FTP channels before inserting `deliveries` rows when `unb.features.ftp_delivery` is `false`.
- **API & UI Gating:**
  - `/api/v1/portal/context` exposes `features.ftp_delivery`.
  - `/api/v1/portal/ftp*` returns `404` when disabled.
  - Admin sidebar (`Client FTP`), `/admin/clients` (table icon, drawer section, FTP manager toggle, wizard option), `/admin/delivery-settings` (Auto-push FTP/SFTP card), and `/admin/distribution` (`ftp` filter option) hide FTP surfaces and guard FTP Livewire actions when disabled.
  - Customer portal hides FTP navigation links on `/` and shows a clean unavailable card on `/ftp` without issuing failing `/api/v1/portal/ftp` calls.

### Consequences

- No new FTP deliveries or FTP error rows are generated while the feature is dormant.
- API, webhook, and email alert channels continue unaffected.
- Re-enabling FTP later requires setting `FEATURE_FTP_DELIVERY=true` and clearing config cache.
