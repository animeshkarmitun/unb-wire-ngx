---
name: unb-wire-domain
description: >-
  UNB Wire domain logic, editorial workflow states, package entitlements and
  distribution, concurrency locking, revision history tracking, feed caching,
  Horizon/Reverb workers, and client API keys. Load when working on story
  publishing, editorial review, wire REST APIs, client entitlements, webhooks,
  FTP/SFTP/S3 delivery, Livewire editorial UI, or feed caching.
---

# UNB Wire — Domain Knowledge Skill

Domain rules and architectural invariants for the UNB Wire news service platform.

## Companion Documents

| Doc | Purpose |
|-----|---------|
| `app-data/v1-functional-requirements.md` | **Canonical behavior** — 86 FRs with acceptance criteria |
| `app-data/v1-non-functional-requirements.md` | **Canonical engineering contract** (search, jobs, security, time, AI, stack) |
| `app-data/v1-database-design.md` | **Canonical schema** (PostgreSQL 16) + migration task order |
| `docs/knowledge-inventory/domain.md` | Domain glossary and editorial state machine |
| `docs/knowledge-inventory/decisions.md` | Architecture Decision Log (`DEC-NNN`) |
| `docs/knowledge-inventory/architecture.md` | Layering, caching, queue workers, distribution architecture |
| `docs/knowledge-inventory/data-model.md` | Schema conventions + pointer to canonical DB design |

---

## Core Invariants

1. **State Machine Integrity (FR-NWS-010, DEC-007):**
   - Stories transition strictly: `draft` → `in_review` → `changes_requested` → `approved` → `published`, plus `killed` and `archived`. "Scheduled publish" is `embargo_until` (explicit-tz input, stored UTC, worker-enforced ±60s), **not** a workflow state.
   - `StoryService::TRANSITIONS` enforces explicit step transitions (e.g., `draft → published` must walk `draft → in_review → approved → published` when auditing each step).
   - Every transition is permission-checked server-side (`RbacService::assertCan`) and written to `story_events`; every save/publish writes an immutable `story_versions` snapshot.
   - Internal notes (`is_internal`) are newsroom-only and immutable — never exposed on client APIs, feeds, or search.

2. **Concurrency & Handover:**
   - Soft edit lock (`locked_by`/`locked_at`) plus optimistic `version` check — a stale save returns 409 with a merge prompt, never a silent overwrite.
   - Take-over transfers ownership, force-releases the lock, and records chain-of-custody (FR-NWS-013/014).

3. **Search Outbox & Epoch Feed Caching (DEC-017):**
   - Content writes commit in `DB::transaction()` alongside `index_outbox` rows (transactional outbox → Horizon worker → Meilisearch `main`/`archive` indexes).
   - Wire feeds cache in Redis using **epoch-versioned keys** (`App\Support\FeedCache`, `feed:epoch`) with `Cache::flexible([30, 120])`. Publish, kill, archive, embargo-lift, or published-re-edit must bump `feed:epoch` so all feed keys invalidate atomically. Never build feed cache keys without the epoch segment.
   - Real-time editorial/breaking alerts broadcast over **Laravel Reverb** (`laravel-echo` + `pusher-js`).

4. **Entitlements, Delivery & Client API Keys (FR-DST-002, DEC-007):**
   - Packages declare a declarative `entitlement_filter` (languages, categories, media kinds). One compiled definition drives delivery fan-out, portal visibility, and Meilisearch tenant-token filters.
   - Overlapping subscriptions union entitlements; expiry immediately cuts delivery + portal + API access.
   - Delivery fan-out (webhooks, FTP/SFTP/S3 drops) is at-least-once with idempotency keys, exponential backoff, auto-pause after N failures, and `payload_hash` per attempt. Kills/corrections fan out to every client that received the item.
   - Client API keys are `sha256`-hashed (raw shown once), scoped, per-key rate-limited (default 60 rpm), with two-key rotation overlap.

5. **Admin UI & Media Invariants:**
   - Admin / editorial surfaces use **Blade + Livewire 3 + Alpine** (no Filament — `DEC-006`). Components stay thin: validate, authorize, call one service.
   - Never call `Alpine.start()` manually in `resources/js/app.js` (Livewire starts Alpine).
   - JS `innerHTML` live-preview sync is allowed only inside an explicit `wire:ignore` wrapper; persistent state transitions must never fake DOM success without server round-trip confirmation.
   - Media originals/derivatives live on S3-compatible storage behind CDN; private media uses short-lived presigned URLs with download ledgering.

6. **Live Server Safety:**
   - Staging/production details live in `.secrets/production-access.md` (gitignored): UNB Wire runs on ports `8090` (Admin) and `3000` (Portal). **Never touch One Group ERP on port 80.**
