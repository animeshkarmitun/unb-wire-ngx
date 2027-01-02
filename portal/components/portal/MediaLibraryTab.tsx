"use client";

import React, { useEffect, useMemo, useRef, useState } from "react";
import { downloadMedia } from "../../lib/download";
import { GRADS } from "../../lib/format";
import type { MediaLibraryItem, WireStory } from "../../app/types";

interface MediaLibraryTabProps {
  isActive: boolean;
  stories: WireStory[];
  mlSearch: string;
  onMlSearchChange: (q: string) => void;
  flashStates: Record<string, string>;
  onFlash: (btnKey: string, text: string) => void;
  onSelectAsset: (asset: MediaLibraryItem) => void;
  onConsumeMediaQuota: (count: number) => void;
}

export default function MediaLibraryTab({
  isActive,
  stories,
  mlSearch,
  onMlSearchChange,
  flashStates,
  onFlash,
  onSelectAsset,
  onConsumeMediaQuota,
}: MediaLibraryTabProps) {
  const [mlShown, setMlShown] = useState<number>(24);
  const [mlSrc, setMlSrc] = useState<string>("all");
  const [mlFilterOpen, setMlFilterOpen] = useState<boolean>(false);
  const [mlCat, setMlCat] = useState<string>("All");
  const [mlEnt, setMlEnt] = useState<string>("all");
  const [mlDate, setMlDate] = useState<string>("all");
  const [mlSort, setMlSort] = useState<"new" | "old">("new");
  const [mlDensity, setMlDensity] = useState<"cozy" | "compact">("cozy");
  const [selectedMedia, setSelectedMedia] = useState<Set<string>>(new Set());
  const sentinelRef = useRef<HTMLDivElement>(null);

  const allMedia = useMemo<MediaLibraryItem[]>(() => {
    const items: MediaLibraryItem[] = [];
    stories.forEach((s, sIdx) => {
      (s.media ?? []).forEach((m, mIdx) => {
        if (!m.public_id) return;
        const credit = m.credit || "UNB";
        items.push({
          id: m.public_id,
          src: credit.toUpperCase().includes("AP") ? "ap" : "unb",
          type: m.kind === "video" ? "video" : "photo",
          grad: GRADS[(sIdx + mIdx) % 8],
          cap: m.caption || s.headline,
          credit,
          by: credit,
          date: s.published_at ? new Date(s.published_at).toLocaleDateString() : "—",
          d: sIdx,
          loc: "",
          dim: "Original",
          ent: "inc",
          cat: s.category || "Bangladesh",
        });
      });
    });
    return items;
  }, [stories]);

  const filteredMediaList = useMemo(() => {
    let list = allMedia.filter((m) => {
      if (mlSrc !== "all" && m.src !== mlSrc) return false;
      if (mlCat !== "All" && m.cat !== mlCat) return false;
      if (mlDate !== "all" && m.d > +mlDate) return false;
      if (mlEnt === "dl" && !["inc", "ex", "addon"].includes(m.ent)) return false;
      if (mlEnt !== "all" && mlEnt !== "dl" && m.ent !== mlEnt) return false;
      if (
        mlSearch &&
        !(m.cap + " " + m.by + " " + m.loc + " " + m.cat).toLowerCase().includes(mlSearch)
      ) {
        return false;
      }
      return true;
    });

    if (mlSort === "old") {
      list = [...list].reverse();
    }
    return list;
  }, [allMedia, mlSrc, mlCat, mlDate, mlEnt, mlSearch, mlSort]);

  useEffect(() => {
    if (!sentinelRef.current || !isActive) return;
    const observer = new IntersectionObserver(
      (entries) => {
        if (entries[0].isIntersecting) {
          setMlShown((curr) => curr + 24);
        }
      },
      { rootMargin: "500px" }
    );
    observer.observe(sentinelRef.current);
    return () => observer.disconnect();
  }, [isActive]);

  const handleBasketZip = async () => {
    const items = allMedia.filter(
      (m) => selectedMedia.has(m.id) && m.type === "photo" && m.ent !== "lock" && m.ent !== "emb"
    );
    if (!items.length) {
      onFlash("basketZip", "Select downloadable photos first");
      return;
    }
    onFlash("basketZip", "Downloading…");
    try {
      for (let i = 0; i < items.length; i++) {
        await downloadMedia(items[i].id, "original");
      }
      onFlash("basketZip", "Saved");
      const regularPhotos = items.filter((m) => m.ent !== "addon").length;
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
                setMlShown(24);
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
            value={mlSearch}
            placeholder="Search captions, photographers, locations…"
            onChange={(e) => {
              onMlSearchChange(e.target.value.toLowerCase());
              setMlShown(24);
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
          value={mlCat}
          onChange={(e) => {
            setMlCat(e.target.value);
            setMlShown(24);
          }}
        >
          <option value="All">All categories</option>
          <option>Bangladesh</option>
          <option>Politics</option>
          <option>World</option>
          <option>Sports</option>
          <option>Business</option>
          <option>Environment</option>
        </select>

        <select
          className="ml-sel"
          id="mlEnt"
          value={mlEnt}
          onChange={(e) => {
            setMlEnt(e.target.value);
            setMlShown(24);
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
          value={mlDate}
          onChange={(e) => {
            setMlDate(e.target.value);
            setMlShown(24);
          }}
        >
          <option value="all">Any time</option>
          <option value="1">Last 48 hours</option>
          <option value="7">Last 7 days</option>
          <option value="20">Last 3 weeks</option>
        </select>

        <select
          className="ml-sel"
          id="mlSort"
          value={mlSort}
          onChange={(e) => setMlSort(e.target.value as "new" | "old")}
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
              setMlShown(24);
            }}
          >
            Reset filters
          </button>
        )}
      </div>

      <div className="ml-count" id="mlCount">
        {filteredMediaList.length > 0 && (
          <>
            Showing <b>{Math.min(mlShown, filteredMediaList.length)}</b> of{" "}
            <b>{filteredMediaList.length.toLocaleString()}</b> matching · 2,847 assets in your
            library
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
        {filteredMediaList.length === 0 ? (
          <div className="feed-empty" style={{ gridColumn: "1/-1" }}>
            No media matches your filters — try widening the date range or clearing the search.
          </div>
        ) : (
          filteredMediaList.slice(0, mlShown).map((m) => {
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
                  <span className={`ml-src ${m.src === "ap" ? "ap" : ""}`}>
                    {m.src.toUpperCase()}
                  </span>
                  <input
                    type="checkbox"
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
                  {m.type === "video" ? (
                    <>
                      <svg
                        className="big"
                        viewBox="0 0 24 24"
                        fill="rgba(255,255,255,0.9)"
                        stroke="none"
                      >
                        <polygon points="7 4 20 12 7 20 7 4" />
                      </svg>
                      <span className="ml-dur">{m.dim.split("· ")[1] || "01:00"}</span>
                    </>
                  ) : (
                    <svg
                      className="big"
                      viewBox="0 0 24 24"
                      fill="none"
                      strokeWidth="1.4"
                      strokeLinecap="round"
                      strokeLinejoin="round"
                    >
                      <rect x="3" y="3" width="18" height="18" rx="2" />
                      <circle cx="8.5" cy="8.5" r="1.5" />
                      <polyline points="21 15 16 10 5 21" />
                    </svg>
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
                      <span className="t">Available in 2h 14m</span>
                    </div>
                  )}
                </div>

                <div className="ml-body">
                  <a className="ml-cap">{m.cap}</a>
                  <div className="ml-meta">
                    {m.by} · {m.loc} · {m.date}
                  </div>
                  <span className={`ml-ent ${m.ent}`}>{entText}</span>
                </div>
              </div>
            );
          })
        )}
      </div>

      <div className="ml-load" id="mlSentinel" ref={sentinelRef}>
        {mlShown < filteredMediaList.length
          ? "Loading more as you scroll…"
          : filteredMediaList.length > 24
          ? "That's everything matching — refine filters to dig into the rest of the archive"
          : null}
      </div>
    </div>
  );
}
