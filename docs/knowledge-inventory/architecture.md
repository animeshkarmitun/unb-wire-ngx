# Architecture Overview — UNB Wire

> Technical architecture per the locked stack (`DEC-006`, canonical:
> `app-data/v1-non-functional-requirements.md` §15–16).

---

## 1. System Architecture

```
[ Client users ]            [ Newsroom staff ]          [ Client systems ]
   (Next.js portal,             (Blade + Livewire          (REST API / FTP /
    CDN-hosted)                  admin, same app)           webhooks)
        │                            │                          │
        ▼                            ▼                          ▼
┌──────────────────────────────────────────────────────────────────────┐
│                 Laravel modular monolith (API + admin + workers)     │
│  Modules/: Stories · Media · Distribution · Clients · Portal ·       │
│            Access · Ai · Notifications   (Field — deferred, DEC-008) │
│  Layering per module (NFR §16.1):                                    │
│    Controllers/Livewire (thin) → Services (business logic + tx) →    │
│    Repositories (only Eloquent) → Models (dumb)                      │
│  Auth: session (staff admin) · hashed client_api_keys · Sanctum      │
│        (field devices — deferred)                                    │
└──────────────────────────────────────────────────────────────────────┘
     │            │              │               │             │
     ▼            ▼              ▼               ▼             ▼
 PostgreSQL 16   Redis      Meilisearch      S3 + CDN      Reverb
 (primary +    (cache +    (main + archive  (originals +  (admin live
  read replica)  Horizon)    indexes)        derivatives)  updates)
```

- **Portal** is the only decoupled frontend (highest-traffic human surface);
  browser-direct Meilisearch with tenant tokens — search never hits Laravel.
- **Field apps** (static PWAs) are deferred (DEC-008); prototypes in `app-data/`
  are reference-only.

---

## 2. Backend layering rules (NFR §16.1)

1. **Controllers / Livewire components (thin):** validate, authorize
   (`RbacService.assertCan`), call one service, shape the response. No queries, no
   business rules. Livewire never calls the internal REST API.
2. **Services** (the NFR §15/§15.1 inventory — 48 domain classes): all business
   logic; own transactions (content write + `index_outbox` row commit together).
   Cross-module talk is service-to-service, never model-to-model.
   - **`RevisionService`** (M10-HIST): `snapshot(Story, User)`, `diff(StoryVersion a, StoryVersion b)`,
     `restore(Story, int version, User, ?int expectedVersion)` — full-field version snapshots,
     field-level + word-level diff, non-destructive restore with optimistic version.
   - **`AuditQueryService`** (M10-HIST): `forEntity(type, id)`, `search(filters)` — paginated
     read-only queries over `audit_logs` for admin audit browser + per-entity drill.
3. **Repositories (one per aggregate):** the ONLY place Eloquent/query-builder is
   used — read-replica routing, partition-aware queries (date bounds on
   `deliveries`/`audit_logs`), eager loading, cursor pagination. Concrete classes;
   interfaces only where a real swap exists (`SearchService`, storage disk).
4. **Models (dumb):** relations, casts, scopes, optimistic-lock increment. No
   business logic, no observers.

Jobs call **services**, never controllers — a job is a deferred service call with
an idempotency key. Caching lives in services (`CacheAside`); controllers and
repositories never cache. Backed domain enums (`App\Enums\StoryStatus`,
`App\Enums\MediaKind`, `App\Enums\DeliveryStatus`) define canonical workflow,
media, and delivery states (`DEC-022`). Web/upload controllers delegate domain orchestration (such as TUS resumable
uploads via `UploadSessionService` and story reader gates via
`StoryReaderController`), and all primary admin Livewire components (`AddNews`,
`ClientsManager`, `DeliverySettings`, `PhotoManager`, `PackagesManager`,
`RolesManager`) operate as thin UI wrappers delegating domain workflows to
dedicated services (`StoryService`, `DocxImportService`, `AiService`,
`MediaUploadService`, `MediaDeskService`, `ClientService`,
`PortalAccountService`, `QuotaService`, `PackageService`,
`RoleManagementService`) and repositories (`DEC-023`).

---

## 3. Async jobs & distribution (NFR §6–7)

- **House rule:** anything >100ms or touching SMTP/FTP/S3/CDN/search runs in a
  Horizon worker. The request validates → writes state → enqueues → returns.
- **Fan-out:** publish/approve → `FanoutPlanner` writes one `deliveries` row per
  entitled client-channel (idempotency key, embargo hold) → `DeliveryService`
  attempts with backoff; auto-pause after N consecutive failures; `payload_hash`
  recorded per attempt.
- **Scheduler (defined in Dhaka wall-clock, executed as UTC instants):** embargo
  lifts (±60s), archival sweep, digests, backup drills.
- **Deliveries partition ops (DEC-018):** `partitions:ensure` (daily) creates the
  current + next month's `deliveries_YYYYMM` RANGE partitions (UTC bounds,
  default-partition-safe attach); `SweepDeliveryPartitions` (daily) detaches whole
  months older than 12 months into the `archive` schema. `deliveries_default` is
  the insert safety net so month rollover never blocks fan-out.
- **Production deploy reference configs** (M15-SCALE-002): `deploy/` carries
  PgBouncer (transaction pools), PG16 OLTC GUCs, PHP-FPM/OPcache references, and
  the CDN edge policy — tune per server, see `deploy/README.md`.
- **Database backups (M13-OPS-001):** `backup:run` daily at `BACKUP_SCHEDULE`
  (default 02:00) — pg_dump → gzip → `backups/db-YYYYMMDD-HHMMSS.sql.gz` on the
  local disk, optional copy to `BACKUP_DISK` (e.g. S3 offsite). Rotation keeps
  7 daily (`BACKUP_RETENTION_DAYS`) + 4 weekly (newest per ISO week) + 3 monthly
  (newest per month). `backup:list` inventories them; failures log + email
  `BackupFailed` to `BACKUP_ALERT_EMAIL` and exit 1.
- **Search sync:** `index_outbox` → indexer workers → Meilisearch `main`/`archive`;
  lag budget ≤5s after publish; full reindex from Postgres must stay a tested,
  scripted operation. A third **`staff`** index (all statuses) feeds the admin
  newsroom archive (`StaffSearchService`, M15-SCALE-004) — server-side master-key
  only, never tenant-token-reachable; staff upserts enqueue on every draft save
  + transition via `App\Support\IndexOutbox::enqueue` (pending-row dedupe
  collapses autosave bursts). Admin search falls back to trgm-assisted SQL LIKE
  when the engine is unavailable (NFR §5 graceful degradation).
- **Story filter pipeline (M8-NEWS-003):** the news-list filter set is a single
  validated value object `App\Support\StoryFilter` (whitelist-backed — Livewire
  state can never inject engine strings). `StoryFilterService::filter` composes
  structured clauses (author/tags/date-window/image); free text is scope-aware:
  `caption` is SQL-only (absent from the staff index) via a `story_media ⋈
  media_assets` ILIKE subquery, other scopes restrict Meili per-query via
  `attributesToSearchOn` with the trgm SQL fallback. Repository signatures
  (`filteredList/filteredIds/filteredCount/exportQuery`) take the DTO, so
  pagination, select-all and CSV export share one dataset definition. Date
  windows (`today`/`range`) compute inbound Dhaka day boundaries into UTC with
  an exclusive upper edge.
- **Feed payload split (M15-SCALE-005):** list endpoints (`/api/v1/portal/feed`)
  return brief-only (no `body_html`); `/api/v1/portal/story/{id}` carries the
  full body under epoch-keyed `Cache::flexible` — the portal lazy-fetches it on
  first card expand (`ensureStoryBody`).

---

## 4. Caching & performance

- Read path: PostgreSQL read replica + Redis hot feed + CDN for media; published
  stories are immutable → aggressive cache, versioned derivative URLs with infinite
  TTL.
- `CacheAside` get-or-load; feed caches use **epoch-versioned keys** (DEC-017):
  `feed:v1:{epoch}:{clientId}:{urlHash}` / `portal:feed:{epoch}:{clientId}:{urlHash}`
  via `App\Support\FeedCache` — publish/kill/archive/embargo-lift/published-re-edit
  `INCR feed:epoch`, making every feed entry unreachable instantly (no key
  enumeration). Feed entries ride `Cache::flexible([30, 120])` —
  stale-while-revalidate with a lock-guarded single regenerator (stampede guard).
- **Sessions** live in Redis (dedicated `session` connection, DB 2, own prefix) —
  no per-request session I/O on Postgres (M15-SCALE-001). Queue stays on the
  `default` Redis connection.
- Horizon runs two supervisor pools (M15-SCALE-001): `supervisor-quick`
  (default/outbox/notifications/billing, timeout 90s) and `supervisor-fanout`
  (fanout/derivatives, timeout 300s, more memory) so FTP/email bursts can't
  starve latency-sensitive queues.
- Dashboard KPI aggregates (`DashboardService`) ride a 60s `Cache::remember`
  (M13-PERF-001); lists stay fresh. Query hot paths are indexed (FK/pivot
  indexes added 2026-09-22; admin-list `(language,status,updated_at)` +
  pg_trgm GIN on headline/brief added 2026-10-11, M15-SCALE-001);
  `index_outbox` processing batch-prefetches stories. Append-heavy tables
  (`deliveries`, `downloads`, `notifications`, `audit_logs`, `story_events`,
  `index_outbox`) carry per-table autovacuum scale factor 0.02.
- Latency budgets (NFR §1/§5): feed API p95 < 200ms; portal/admin search p95
  < 300ms; publish → client feed visible within 60s.

---

## 5. Security topology (NFR §8)

- RBAC: `role_permissions` matrix → `RbacService.assertCan` on every endpoint;
  UI hides what the role can't do, the server still says no. Superadmin
  (`users.is_superadmin`) bypasses all RBAC checks. System roles (`is_locked`)
  editable only by superadmin. Last-superadmin self-demotion guard prevents lockout.
- Client API keys: sha256-hashed, scoped (`feed:read` enforced via
  `ResolveClient` middleware on feed, story detail/download, and search-token
  endpoints), per-key rate limit, rotation overlap. API responses append
  `SecurityHeaders` (`nosniff`, `DENY`, API CSP); media payloads expose opaque
  `public_id` identifiers rather than sequential `media_assets.id` (`DEC-022`).
- Intake & parser defenses (`DEC-022`): `IntakeService` inspects stream head bytes
  with `finfo_buffer` and rejects executable/active-content payloads regardless
  of filename extension; `DocxImportService` caps XML entry size (10 MiB) and
  blocks DTD/entity declarations (`<!DOCTYPE` / `<!ENTITY`).
- Environment-aware rate limiting (`config/rate-limiting.php` + `RateLimitHelper`):
  production strict, development 10x relaxed via `RATE_LIMIT_DEV_MULTIPLIER`,
  testing disabled via `RATE_LIMIT_ENABLED=false`. Named limiters registered in
  `AppServiceProvider`; per-key RPM in `EnsureClientApiKey` also respects multiplier.
- Channel secrets stored as vault references only (`credential_ref`/`secret_ref`).
- Audit log: append-only (DB-grant + PostgreSQL `BEFORE UPDATE OR DELETE` triggers
  via `2026_11_29_000001_harden_append_only_triggers.php`; `deliveries` kept mutable
  for delivery status & retries), before/after diffs, correlation ids, 7-year retention.
- Presigned, short-lived URLs for private media (`config/unb.php`); every download ledgered.
- All CSV exports pass through `App\Support\CsvSanitizer` to neutralize formula injection.
- Single `WebhookDispatcher` serves both `FanoutStory` and `ProcessDeliveriesCommand` with
  per-client media entitlement filtering and raw-body `HMAC-SHA256` signatures.
