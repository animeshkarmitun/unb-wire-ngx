"use client";

import React, { useEffect, useMemo, useRef, useState } from "react";
import { combinedAuthHeaders } from "../../lib/auth";
import { LARAVEL_API_BASE } from "../../lib/config";
import { downloadMedia, exportMediaZip } from "../../lib/download";
import { GRADS } from "../../lib/format";
import type { MediaLibraryItem, WireStory } from "../../app/types";
import MediaThumb from "./MediaThumb";

interface MediaLibraryTabProps {
  isActive: boolean;
  stories?: WireStory[];
  mlSearch: string;
  onMlSearchChange: (q: string) => void;
  flashStates: Record<string, string>;
  onFlash: (btnKey: string, text: string) => void;
  onSelectAsset: (asset: MediaLibraryItem) => void;
  onConsumeMediaQuota: (count: number) => void;
}

interface PortalMediaApiItem {
  public_id: string;
  src?: "unb" | "ap";
  type?: "photo" | "video";
  cap?: string;
  credit?: string;
  by?: string;
  date?: string | null;
  loc?: string;
  dim?: string;
  cat?: string;
  ent?: "inc" | "addon" | "lock" | "ex" | "emb";
  download_count?: number;
  thumb_url?: string | null;
  preview_url?: string | null;
  story_public_id?: string | null;
  story_headline?: string | null;
}

interface PortalMediaApiResponse {
  data?: PortalMediaApiItem[];
  meta?: {
    current_page?: number;
    last_page?: number;
    per_page?: number;
    total?: number;
  };
}

function mapApiMedia(item: PortalMediaApiItem, idx: number): MediaLibraryItem {
  const formattedDate = item.date
    ? (() => {
        const d = new Date(item.date);
        return Number.isNaN(d.getTime()) ? "—" : d.toLocaleDateString();
      })()
    : "—";

  return {
    id: item.public_id,
    src: item.src === "ap" ? "ap" : "unb",
    type: item.type === "video" ? "video" : "photo",
    grad: GRADS[idx % 8],
    cap: item.cap || "UNB Media",
    credit: item.credit || "UNB",
    by: item.by || item.credit || "UNB",
    date: formattedDate,
    d: idx,
    loc: item.loc || "",
    dim: item.dim || "Original",
    ent: item.ent || "inc",
    cat: item.cat || "Bangladesh",
    thumb_url: item.thumb_url ?? null,
    preview_url: item.preview_url ?? null,
    story_public_id: item.story_public_id ?? null,
    story_headline: item.story_headline ?? null,
    download_count: typeof item.download_count === "number" ? item.download_count : 0,
  };
}

export default function MediaLibraryTab({
  isActive,
  mlSearch,
  onMlSearchChange,
  flashStates,
  onFlash,
  onSelectAsset,
  onConsumeMediaQuota,
}: MediaLibraryTabProps) {
  const [mlPage, setMlPage] = useState<number>(1);
  const [mlSrc, setMlSrc] = useState<string>("all");
  const [mlFilterOpen, setMlFilterOpen] = useState<boolean>(false);
  const [mlCat, setMlCat] = useState<string>("All");
  const [mlEnt, setMlEnt] = useState<string>("all");
  const [mlDate, setMlDate] = useState<string>("all");
  const [mlSort, setMlSort] = useState<"new" | "old">("new");
  const [mlDensity, setMlDensity] = useState<"cozy" | "compact">("cozy");
  const [selectedMedia, setSelectedMedia] = useState<Set<string>>(new Set());

  const [items, setItems] = useState<MediaLibraryItem[]>([]);
  const [totalAssets, setTotalAssets] = useState<number>(0);
  const [lastPage, setLastPage] = useState<number>(1);
  const [loading, setLoading] = useState<boolean>(false);
  const [error, setError] = useState<string | null>(null);
  const [reloadKey, setReloadKey] = useState<number>(0);

  const sentinelRef = useRef<HTMLDivElement>(null);

  const filterKey = `${mlSrc}|${mlCat}|${mlDate}|${mlSort}|${mlSearch.trim()}`;
  const [prevFilterKey, setPrevFilterKey] = useState<string>(filterKey);
  if (filterKey !== prevFilterKey) {
    setPrevFilterKey(filterKey);
    if (mlPage !== 1) setMlPage(1);
    if (selectedMedia.size > 0) setSelectedMedia(new Set());
  }

  useEffect(() => {
    if (!isActive) return;

    const params = new URLSearchParams();
    params.set("page", String(mlPage));
    params.set("limit", "24");
    if (mlSrc !== "all") params.set("source", mlSrc);
    if (mlCat !== "All") params.set("category", mlCat);
    if (mlDate !== "all") params.set("since_days", mlDate);
    if (mlSort === "old") params.set("sort", "old");
    const q = mlSearch.trim();
    if (q) params.set("search", q);

    const controller = new AbortController();
    const timer = setTimeout(() => {
      setLoading(true);
      setError(null);
      fetch(`${LARAVEL_API_BASE}/api/v1/portal/media?${params.toString()}`, {
        headers: { ...combinedAuthHeaders() },
        signal: controller.signal,
      })
        .then(async (res) => {
          if (!res.ok) {
            throw new Error(`Media library request failed (${res.status})`);
          }
          return (await res.json()) as PortalMediaApiResponse;
        })
        .then((data) => {
          if (controller.signal.aborted) return;
          const mapped = (data.data ?? []).map((item, idx) =>
            mapApiMedia(item, (mlPage - 1) * 24 + idx)
          );
          setItems((prev) => {
            if (mlPage === 1) return mapped;
            const seen = new Set(prev.map((p) => p.id));
            return [...prev, ...mapped.filter((m) => !seen.has(m.id))];
          });
          setTotalAssets(data.meta?.total ?? mapped.length);
          setLastPage(data.meta?.last_page ?? 1);
          setError(null);
        })
        .catch((err: unknown) => {
          if (!(err instanceof Error && err.name === "AbortError")) {
            setError("Could not load media library assets. Please try again.");
            if (mlPage === 1) setItems([]);
          }
        })
        .finally(() => {
          if (!controller.signal.aborted) setLoading(false);
        });
    }, 250);

    return () => {
      clearTimeout(timer);
      controller.abort();
    };
  }, [isActive, mlPage, mlSrc, mlCat, mlDate, mlSort, mlSearch, reloadKey]);

  const visibleItems = useMemo(() => {
    if (mlEnt === "all") return items;
    if (mlEnt === "dl") return items.filter((m) => ["inc", "ex", "addon"].includes(m.ent));
    return items.filter((m) => m.ent === mlEnt);
  }, [items, mlEnt]);

  useEffect(() => {
    if (!sentinelRef.current || !isActive || loading || mlPage >= lastPage) return;
    const observer = new IntersectionObserver(
      (entries) => {
        if (entries[0].isIntersecting) {
          setMlPage((curr) => (curr < lastPage ? curr + 1 : curr));
        }
      },
      { rootMargin: "400px" }
    );
    observer.observe(sentinelRef.current);
    return () => observer.disconnect();
  }, [isActive, loading, mlPage, lastPage]);

  const handleBasketZip = async () => {
    const selected = items.filter(
      (m) => selectedMedia.has(m.id) && m.type === "photo" && m.ent !== "lock" && m.ent !== "emb"
    );
    if (!selected.length) {
      onFlash("basketZip", "Select downloadable photos first");
      return;
    }
    onFlash("basketZip", "Downloading…");
    try {
      if (selected.length === 1) {
        await downloadMedia(selected[0].id, "original");
      } else {
        const status = await exportMediaZip(
          selected.map((m) => m.id),
          "original"
        );
        if (status === "queued") {
          onFlash("basketZip", "Queued");
          return;
        }
      }
      onFlash("basketZip", "Saved");
      const regularPhotos = selected.filter((m) => m.ent !== "addon").length;
      onConsumeMediaQuota(regularPhotos);
    } catch {
      onFlash("basketZip", "Failed");
    }
  };

  const activeFilterCount =
    (mlCat === "All" ? 0 : 1) + (mlEnt === "all" ? 0 : 1) + (mlDate === "all" ? 0 : 1);

  return (
    <div id="packsPanel" hidden={!isActive}>
      <div className="ml-filters">
        <div className="src-chips" id="srcChips">
          {["all", "unb", "ap"].map((s) => (
            <button
              key={s}
              type="button"
              className={`src-chip ${mlSrc === s ? "active" : ""}`}
              data-src={s}
              onClick={() => {
                setMlSrc(s);
                setMlPage(1);
              }}
            >
              {s === "all" ? "All sources" : s.toUpperCase()}
            </button>
          ))}
        </div>

        <div className="ml-search">
          <svg
            viewBox="0 0 24 24"
            fill="none"
            strokeWidth="1.8"
            strokeLinecap="round"
            strokeLinejoin="round"
          >
            <circle cx="11" cy="11" r="8" />
            <path d="m21 21-4.35-4.35" />
          </svg>
          <input
            type="text"
            id="mlSearch"
            aria-label="Search media library"
            value={mlSearch}
            placeholder="Search captions, photographers, locations…"
            onChange={(e) => {
              onMlSearchChange(e.target.value);
              setMlPage(1);
            }}
          />
        </div>

        <button
          className="ml-filter-toggle"
          id="mlFilterToggle"
          type="button"
          aria-expanded={mlFilterOpen}
          onClick={() => setMlFilterOpen((o) => !o)}
        >
          <svg viewBox="0 0 24 24" fill="none" strokeWidth="2" strokeLinecap="round">
            <line x1="4" y1="21" x2="4" y2="14" />
            <line x1="4" y1="10" x2="4" y2="3" />
            <line x1="12" y1="21" x2="12" y2="12" />
            <line x1="12" y1="8" x2="12" y2="3" />
            <line x1="20" y1="21" x2="20" y2="16" />
            <line x1="20" y1="12" x2="20" y2="3" />
            <line x1="1" y1="14" x2="7" y2="14" />
            <line x1="9" y1="8" x2="15" y2="8" />
            <line x1="17" y1="16" x2="23" y2="16" />
          </svg>
          Filters
          <span className="ml-fbadge" id="mlFBadge" hidden={activeFilterCount === 0}>
            {activeFilterCount}
          </span>
        </button>

        <div className="density-btns">
          <button
            type="button"
            className={`density-btn ${mlDensity === "cozy" ? "active" : ""}`}
            aria-label="Comfortable view"
            title="Comfortable view"
            onClick={() => setMlDensity("cozy")}
          >
            <svg viewBox="0 0 24 24" fill="none" strokeWidth="2" strokeLinecap="round">
              <rect x="3" y="3" width="8" height="8" rx="1.5" />
              <rect x="13" y="3" width="8" height="8" rx="1.5" />
              <rect x="3" y="13" width="8" height="8" rx="1.5" />
              <rect x="13" y="13" width="8" height="8" rx="1.5" />
            </svg>
          </button>
          <button
            type="button"
            className={`density-btn ${mlDensity === "compact" ? "active" : ""}`}
            aria-label="Compact view"
            title="Compact view"
            onClick={() => setMlDensity("compact")}
          >
            <svg viewBox="0 0 24 24" fill="none" strokeWidth="2" strokeLinecap="round">
              <rect x="3" y="3" width="4" height="4" rx="1" />
              <rect x="10" y="3" width="4" height="4" rx="1" />
              <rect x="17" y="3" width="4" height="4" rx="1" />
              <rect x="3" y="10" width="4" height="4" rx="1" />
              <rect x="10" y="10" width="4" height="4" rx="1" />
              <rect x="17" y="10" width="4" height="4" rx="1" />
              <rect x="3" y="17" width="4" height="4" rx="1" />
              <rect x="10" y="17" width="4" height="4" rx="1" />
              <rect x="17" y="17" width="4" height="4" rx="1" />
            </svg>
          </button>
        </div>
      </div>

      <div className="ml-filters2" id="mlFiltersRow" hidden={!mlFilterOpen}>
        <select
          className="ml-sel"
          id="mlCat"
          aria-label="Filter by category"
          value={mlCat}
          onChange={(e) => {
            setMlCat(e.target.value);
            setMlPage(1);
          }}
        >
          <option value="All">All categories</option>
          <option>Bangladesh</option>
          <option>Politics</option>
          <option>World</option>
          <option>Sports</option>
          <option>Business</option>
          <option>Environment</option>
          <option>Weather</option>
        </select>

        <select
          className="ml-sel"
          id="mlEnt"
          aria-label="Filter by access level"
          value={mlEnt}
          onChange={(e) => {
            setMlEnt(e.target.value);
          }}
        >
          <option value="all">All access levels</option>
          <option value="dl">✓ Downloadable by me</option>
          <option value="ex">★ Exclusive to me</option>
          <option value="addon">AP add-on</option>
          <option value="lock">🔒 Locked</option>
        </select>

        <select
          className="ml-sel"
          id="mlDate"
          aria-label="Filter by date"
          value={mlDate}
          onChange={(e) => {
            setMlDate(e.target.value);
            setMlPage(1);
          }}
        >
          <option value="all">Any time</option>
          <option value="2">Last 48 hours</option>
          <option value="7">Last 7 days</option>
          <option value="21">Last 3 weeks</option>
        </select>

        <select
          className="ml-sel"
          id="mlSort"
          aria-label="Sort media"
          value={mlSort}
          onChange={(e) => {
            setMlSort(e.target.value as "new" | "old");
            setMlPage(1);
          }}
        >
          <option value="new">Newest first</option>
          <option value="old">Oldest first</option>
        </select>

        {activeFilterCount > 0 && (
          <button
            className="ml-reset"
            id="mlResetBtn"
            type="button"
            onClick={() => {
              setMlCat("All");
              setMlEnt("all");
              setMlDate("all");
              setMlPage(1);
            }}
          >
            Reset filters
          </button>
        )}
      </div>

      {error && !loading && (
        <div
          role="alert"
          className="mb-3 p-4 rounded-xl border border-red-200 bg-red-50 text-red-700 flex flex-wrap items-center justify-between gap-3 text-sm"
        >
          <span>{error}</span>
          <button
            type="button"
            onClick={() => setReloadKey((k) => k + 1)}
            className="px-3 py-1.5 rounded-lg bg-[#e5484d] text-white text-xs font-semibold hover:bg-[#d13438] transition-colors cursor-pointer"
          >
            Retry
          </button>
        </div>
      )}

      <div className="ml-count" id="mlCount">
        {totalAssets > 0 && (
          <>
            Showing <b>{visibleItems.length}</b> of <b>{totalAssets.toLocaleString()}</b> assets
          </>
        )}
      </div>

      <div className={`bulk-bar ${selectedMedia.size > 0 ? "show" : ""}`} id="basketBar">
        <span className="bulk-count" id="basketCount">
          {selectedMedia.size} selected
        </span>
        <button
          className="bulk-btn accent"
          id="basketZip"
          type="button"
          onClick={handleBasketZip}
        >
          <svg
            viewBox="0 0 24 24"
            fill="none"
            strokeWidth="1.8"
            strokeLinecap="round"
            strokeLinejoin="round"
          >
            <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4" />
            <polyline points="7 10 12 15 17 10" />
            <line x1="12" y1="15" x2="12" y2="3" />
          </svg>
          {flashStates["basketZip"] || "Download ZIP + license"}
        </button>
        <button
          className="bulk-clear"
          id="basketClear"
          type="button"
          onClick={() => setSelectedMedia(new Set())}
        >
          Clear selection
        </button>
      </div>

      <div className={`ml-grid ${mlDensity === "compact" ? "compact" : ""}`} id="mediaGrid">
        {visibleItems.length === 0 && !loading && !error ? (
          <div className="feed-empty" style={{ gridColumn: "1/-1" }}>
            No media matches your filters — try widening the date range or clearing the search.
          </div>
        ) : (
          visibleItems.map((m) => {
            const isSelected = selectedMedia.has(m.id);
            const entText =
              m.ent === "inc"
                ? "✓ Included"
                : m.ent === "addon"
                ? "AP add-on"
                : m.ent === "lock"
                ? "🔒 AP World pack"
                : m.ent === "ex"
                ? "★ Exclusive to you"
                : "Embargoed";

            return (
              <div
                key={m.id}
                className={`ml-card${isSelected ? " selected" : ""}`}
                onClick={() => onSelectAsset(m)}
              >
                <div className={`ml-thumb ${m.grad}`}>
                  <MediaThumb
                    src={m.thumb_url || m.preview_url}
                    alt={m.cap}
                    isVideo={m.type === "video"}
                  />
                  <span className={`ml-src ${m.src === "ap" ? "ap" : ""}`}>
                    {m.src.toUpperCase()}
                  </span>
                  <input
                    type="checkbox"
                    aria-label={`Select media: ${m.cap}`}
                    className="ml-check"
                    checked={isSelected}
                    onClick={(e) => e.stopPropagation()}
                    onChange={(e) => {
                      const checked = e.target.checked;
                      setSelectedMedia((prev) => {
                        const next = new Set(prev);
                        if (checked) {
                          next.add(m.id);
                        } else {
                          next.delete(m.id);
                        }
                        return next;
                      });
                    }}
                  />
                  {m.type === "video" && (
                    <span className="ml-dur">{m.dim.includes("·") ? m.dim.split("· ")[1] : m.dim}</span>
                  )}
                  {m.ent === "emb" && (
                    <div className="ml-embargo">
                      <svg
                        viewBox="0 0 24 24"
                        fill="none"
                        strokeWidth="1.8"
                        strokeLinecap="round"
                        strokeLinejoin="round"
                      >
                        <rect x="3" y="11" width="18" height="11" rx="2" />
                        <path d="M7 11V7a5 5 0 0 1 10 0v4" />
                      </svg>
                      <span>Embargoed</span>
                    </div>
                  )}
                </div>

                <div className="ml-body">
                  <button
                    type="button"
                    className="ml-cap"
                    onClick={(e) => {
                      e.stopPropagation();
                      onSelectAsset(m);
                    }}
                  >
                    {m.cap}
                  </button>
                  <div className="ml-meta">
                    {[m.by, m.loc, m.date].filter(Boolean).join(" · ")}
                  </div>
                  <span className={`ml-ent ${m.ent}`}>{entText}</span>
                </div>
              </div>
            );
          })
        )}
      </div>

      <div className="ml-load" id="mlSentinel" ref={sentinelRef}>
        {loading
          ? "Loading media assets…"
          : mlPage < lastPage
          ? "Scroll for more assets…"
          : visibleItems.length > 0
          ? "That's everything matching your filters"
          : null}
      </div>
    </div>
  );
}
