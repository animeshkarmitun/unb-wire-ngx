"use client";

import React, { useCallback, useEffect, useMemo, useRef, useState } from "react";
import { csvHeadlines, saveBlob, wordDoc, xmlBundle } from "../../lib/format";
import type { ClientContext, OmniScope, WireStory, WireViewMode } from "../../app/types";
import WireCardsView from "./WireCardsView";
import WireGridView from "./WireGridView";
import WireTableView from "./WireTableView";

interface WireFeedTabProps {
  isActive: boolean;
  hasModalOpen: boolean;
  clientInfo: ClientContext;
  stories: WireStory[];
  pendingNewCount: number;
  freshIds: Set<number | string>;
  wireView: WireViewMode;
  searchQuery: string;
  onSearchQueryChange: (q: string) => void;
  selectedCat: string;
  onSelectCat: (cat: string) => void;
  filterDate: string;
  filterMedia: string;
  filterExclusive: boolean;
  filterLang: "all" | "en" | "bn";
  onFilterLangChange: (lang: "all" | "en" | "bn") => void;
  filterBreaking: boolean;
  onFilterBreakingChange: (val: boolean) => void;
  sortOrder: "new" | "old";
  onSortOrderChange: (order: "new" | "old") => void;
  currentPage: number;
  totalPages: number;
  totalStories: number;
  perPage: number;
  onPageChange: (page: number) => void;
  onPerPageChange: (perPage: number) => void;
  loadingFeed: boolean;
  feedError: string | null;
  onRetryFeed: () => void;
  flashStates: Record<string, string>;
  onFlash: (btnKey: string, text: string) => void;
  onTrackDownload: (label: string) => void;
  onLoadNewStories: () => void;
  onResetFilters: () => void;
  ensureStoryBody: (s: WireStory) => Promise<void>;
  onCopyStory: (s: WireStory, key: string) => void;
  onDownloadWord: (s: WireStory, key: string) => void;
  onDownloadXml: (s: WireStory, key: string) => void;
  onDownloadPhotoZip: (s: WireStory, key: string) => void;
  onOpenLightbox: (s: WireStory, startIndex: number | "video") => void;
}

const CATEGORIES = [
  "All",
  "Bangladesh",
  "Politics",
  "World",
  "Sports",
  "Business",
  "Environment",
  "Weather",
];

export default function WireFeedTab({
  isActive,
  hasModalOpen,
  clientInfo,
  stories,
  pendingNewCount,
  freshIds,
  wireView,
  searchQuery,
  onSearchQueryChange,
  selectedCat,
  onSelectCat,
  filterDate,
  filterMedia,
  filterExclusive,
  filterLang,
  onFilterLangChange,
  filterBreaking,
  onFilterBreakingChange,
  sortOrder,
  onSortOrderChange,
  currentPage,
  totalPages,
  totalStories,
  perPage,
  onPageChange,
  onPerPageChange,
  loadingFeed,
  feedError,
  onRetryFeed,
  flashStates,
  onFlash,
  onTrackDownload,
  onLoadNewStories,
  onResetFilters,
  ensureStoryBody,
  onCopyStory,
  onDownloadWord,
  onDownloadXml,
  onDownloadPhotoZip,
  onOpenLightbox,
}: WireFeedTabProps) {
  const [omniScope, setOmniScope] = useState<OmniScope>("all");
  const selectionKey = `${currentPage}|${selectedCat}|${searchQuery}|${filterDate}|${filterMedia}|${filterExclusive}|${filterLang}|${filterBreaking}`;
  const [selectedStories, setSelectedStories] = useState<Set<number | string>>(new Set());
  const [prevSelectionKey, setPrevSelectionKey] = useState<string>(selectionKey);
  if (selectionKey !== prevSelectionKey) {
    setPrevSelectionKey(selectionKey);
    if (selectedStories.size > 0) {
      setSelectedStories(new Set());
    }
  }
  const [expandedCards, setExpandedCards] = useState<Set<number | string>>(new Set());
  const [expandedGrid, setExpandedGrid] = useState<Set<number | string>>(new Set());
  const [expandedTable, setExpandedTable] = useState<Set<number | string>>(new Set());
  const [twDensity, setTwDensity] = useState<"cozy" | "compact">("cozy");
  const [twSort, setTwSort] = useState<"time" | "cat" | null>(null);
  const [twActiveIdx, setTwActiveIdx] = useState<number>(-1);
  const omniInputRef = useRef<HTMLInputElement>(null);

  const matchWhere = useCallback(
    (s: WireStory): string | null => {
      if (!searchQuery) return null;
      const q = searchQuery.toLowerCase();
      const inHead =
        s.headline.toLowerCase().includes(q) ||
        s.brief.toLowerCase().includes(q) ||
        Boolean(s.body_html && s.body_html.toLowerCase().includes(q));
      const inTags = s.tags.some((t) => t.toLowerCase().includes(q));
      const capHit = s.caps.find((c) => c.toLowerCase().includes(q));

      if (omniScope === "headline") return s.headline.toLowerCase().includes(q) ? "headline" : null;
      if (omniScope === "tags") return inTags ? "tag" : null;
      if (omniScope === "captions") return capHit ?? null;

      if (inTags) return "tag";
      if (capHit) return capHit;
      return inHead ? "headline" : null;
    },
    [searchQuery, omniScope]
  );

  const filteredStories = useMemo(() => {
    const q = searchQuery.trim().toLowerCase();
    const list = stories.filter((s) => {
      if (filterMedia === "photo" && !s.caps.length) return false;
      if (filterMedia === "video" && !s.has_video) return false;
      if (filterMedia === "text" && (s.caps.length > 0 || s.has_video)) return false;
      if (filterExclusive && s.ex !== "you") return false;
      if (q && omniScope !== "all") {
        if (omniScope === "headline" && !s.headline.toLowerCase().includes(q)) return false;
        if (omniScope === "tags" && !s.tags.some((t) => t.toLowerCase().includes(q))) return false;
        if (omniScope === "captions" && !s.caps.some((c) => c.toLowerCase().includes(q))) return false;
      }
      return true;
    });

    if (twSort === "cat") {
      list.sort((a, b) => a.category.localeCompare(b.category));
    } else if (sortOrder === "old") {
      list.sort((a, b) => new Date(a.published_at).getTime() - new Date(b.published_at).getTime());
    }

    return list;
  }, [stories, filterMedia, filterExclusive, searchQuery, omniScope, sortOrder, twSort]);

  useEffect(() => {
    function handleKeyDown(e: KeyboardEvent) {
      const activeTag = (document.activeElement?.tagName || "").toUpperCase();
      const isInput = ["INPUT", "TEXTAREA", "SELECT"].includes(activeTag);

      if (e.key === "/" && !isInput) {
        e.preventDefault();
        omniInputRef.current?.focus();
        return;
      }

      if (hasModalOpen) return;

      if (isActive && wireView === "table" && !isInput) {
        if (e.key === "j") {
          setTwActiveIdx((idx) => Math.min(idx + 1, filteredStories.length - 1));
          e.preventDefault();
        } else if (e.key === "k") {
          setTwActiveIdx((idx) => Math.max(idx - 1, 0));
          e.preventDefault();
        } else if (e.key === "x" && twActiveIdx >= 0) {
          const s = filteredStories[twActiveIdx];
          if (s && s.ex !== "other") {
            setSelectedStories((prev) => {
              const next = new Set(prev);
              if (next.has(s.id)) {
                next.delete(s.id);
              } else {
                next.add(s.id);
              }
              return next;
            });
          }
        } else if (e.key === "Enter" && twActiveIdx >= 0) {
          const s = filteredStories[twActiveIdx];
          if (s && s.ex !== "other") {
            if (!expandedTable.has(s.id)) void ensureStoryBody(s);
            setExpandedTable((prev) => {
              const next = new Set(prev);
              if (next.has(s.id)) {
                next.delete(s.id);
              } else {
                next.add(s.id);
              }
              return next;
            });
          }
        }
      }
    }

    document.addEventListener("keydown", handleKeyDown);
    return () => document.removeEventListener("keydown", handleKeyDown);
  }, [isActive, hasModalOpen, wireView, twActiveIdx, filteredStories, expandedTable, ensureStoryBody]);

  const toggleSelect = (id: number | string, checked: boolean) => {
    setSelectedStories((prev) => {
      const next = new Set(prev);
      if (checked) {
        next.add(id);
      } else {
        next.delete(id);
      }
      return next;
    });
  };

  const toggleSelectAll = (checked: boolean) => {
    setSelectedStories((prev) => {
      const next = new Set(prev);
      filteredStories.forEach((s) => {
        if (s.ex !== "other") {
          if (checked) {
            next.add(s.id);
          } else {
            next.delete(s.id);
          }
        }
      });
      return next;
    });
  };

  const toggleExpandCard = (s: WireStory) => {
    if (!expandedCards.has(s.id)) void ensureStoryBody(s);
    setExpandedCards((prev) => {
      const next = new Set(prev);
      if (next.has(s.id)) {
        next.delete(s.id);
      } else {
        next.add(s.id);
      }
      return next;
    });
  };

  const toggleExpandGrid = (s: WireStory) => {
    if (!expandedGrid.has(s.id)) void ensureStoryBody(s);
    setExpandedGrid((prev) => {
      const next = new Set(prev);
      if (next.has(s.id)) {
        next.delete(s.id);
      } else {
        next.add(s.id);
      }
      return next;
    });
  };

  const handleTableRowClick = (s: WireStory, idx: number) => {
    if (!expandedTable.has(s.id)) void ensureStoryBody(s);
    setTwActiveIdx(idx);
    setExpandedTable((prev) => {
      const next = new Set(prev);
      if (next.has(s.id)) {
        next.delete(s.id);
      } else {
        next.add(s.id);
      }
      return next;
    });
  };

  const getSelectedStoryObjects = () =>
    stories.filter((s) => selectedStories.has(s.id) && s.ex !== "other");

  const handleBulkWord = () => {
    const list = getSelectedStoryObjects();
    if (list.length > 0) {
      saveBlob(wordDoc(list), `unb-wire-bundle-${list.length}.doc`, "application/msword");
      onTrackDownload(`${list.length} stories (Word bundle)`);
      onFlash("bulkWord", "Saved");
    }
  };

  const handleBulkXml = () => {
    const list = getSelectedStoryObjects();
    if (list.length > 0) {
      saveBlob(xmlBundle(list, clientInfo.name), `unb-wire-bundle-${list.length}.xml`, "application/xml");
      onTrackDownload(`${list.length} stories (XML bundle)`);
      onFlash("bulkXml", "Saved");
    }
  };

  const handleBulkCsv = () => {
    const list = getSelectedStoryObjects();
    if (list.length > 0) {
      saveBlob(csvHeadlines(list), `unb-wire-headlines-${list.length}.csv`, "text/csv");
      onTrackDownload(`${list.length} stories (CSV headlines)`);
      onFlash("bulkCsv", "Saved");
    }
  };

  const hasActiveFilters = Boolean(
    searchQuery ||
      selectedCat !== "All" ||
      filterDate !== "all" ||
      filterMedia !== "all" ||
      filterExclusive ||
      filterLang !== "all" ||
      filterBreaking ||
      sortOrder !== "new"
  );

  return (
    <div id="wirePanel" hidden={!isActive}>
      <div className="omni">
        <span className="omni-icon">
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
        </span>
        <input
          type="text"
          id="omniInput"
          aria-label="Search the wire"
          ref={omniInputRef}
          value={searchQuery}
          placeholder="Search the wire — headline, keywords, tags, even image captions…"
          onChange={(e) => {
            onSearchQueryChange(e.target.value);
            onPageChange(1);
          }}
        />
        <select
          className="omni-scope"
          id="omniScope"
          aria-label="Search scope"
          value={omniScope}
          onChange={(e) => setOmniScope(e.target.value as OmniScope)}
        >
          <option value="all">Everywhere</option>
          <option value="headline">Headlines</option>
          <option value="tags">Tags</option>
          <option value="captions">Image captions</option>
        </select>
        <kbd>/</kbd>
      </div>

      {searchQuery ? (
        <div className="search-meta show flex items-center justify-between" id="searchMeta">
          <div>
            <b>{omniScope === "all" ? totalStories : filteredStories.length}</b> result
            {(omniScope === "all" ? totalStories : filteredStories.length) === 1 ? "" : "s"} for “
            <b>{searchQuery}</b>” in <b>{selectedCat === "All" ? "All Categories" : selectedCat}</b>
            {omniScope !== "all" ? ` (${omniScope} on this page)` : ""}
          </div>
          <button
            type="button"
            onClick={() => {
              onSearchQueryChange("");
              onPageChange(1);
            }}
            className="text-xs text-[#e5484d] hover:underline cursor-pointer font-medium ml-4"
          >
            Clear search ✕
          </button>
        </div>
      ) : null}

      <div className="cat-chips-row">
        <div className="cat-chips" id="catChips">
          {CATEGORIES.map((cat) => (
            <button
              key={cat}
              type="button"
              className={`cat-chip ${selectedCat === cat ? "active" : ""}`}
              data-cat={cat}
              onClick={() => {
                onSelectCat(cat);
                onPageChange(1);
              }}
            >
              {cat}
            </button>
          ))}
        </div>

        <div className="quick-pills">
          <button
            type="button"
            className={`quick-pill breaking-pill ${filterBreaking ? "active" : ""}`}
            aria-pressed={filterBreaking}
            onClick={() => onFilterBreakingChange(!filterBreaking)}
          >
            Breaking
          </button>
          <div className="lang-seg" role="group" aria-label="Filter by language">
            {(
              [
                { value: "all", label: "All" },
                { value: "en", label: "EN" },
                { value: "bn", label: "বাংলা" },
              ] as const
            ).map((opt) => (
              <button
                key={opt.value}
                type="button"
                className={`lang-btn ${filterLang === opt.value ? "active" : ""}`}
                aria-pressed={filterLang === opt.value}
                onClick={() => onFilterLangChange(opt.value)}
              >
                {opt.label}
              </button>
            ))}
          </div>
        </div>
      </div>

      {!clientInfo.tier && (
        <div className="mb-3 p-4 rounded-xl border border-[#f0c987] bg-[#fff8ec] text-[#8a5b12] flex flex-wrap items-center justify-between gap-3 text-sm">
          <div>
            <strong className="font-semibold">No active wire subscription.</strong> Your plan may
            have expired or is currently inactive. Contact UNB Syndication to restore live feed
            access.
          </div>
          <a
            href="mailto:subscription@unbnews.org"
            className="px-3 py-1.5 rounded-lg bg-[#16204a] text-white text-xs font-semibold hover:bg-[#202c65] transition-colors whitespace-nowrap"
          >
            Contact UNB sales
          </a>
        </div>
      )}

      {loadingFeed && (
        <div className="py-2.5 px-4 mb-3 rounded-xl bg-blue-50/70 border border-blue-100 flex items-center gap-2 text-xs text-[#16204a]">
          <div className="w-3.5 h-3.5 border-2 border-[#16204a] border-t-transparent rounded-full animate-spin shrink-0" />
          <span>Loading from full UNB Wire database…</span>
        </div>
      )}

      {feedError && !loadingFeed && (
        <div
          role="alert"
          className="mb-3 p-4 rounded-xl border border-red-200 bg-red-50 text-red-700 flex flex-wrap items-center justify-between gap-3 text-sm"
        >
          <span>{feedError}</span>
          <button
            type="button"
            onClick={onRetryFeed}
            className="px-3 py-1.5 rounded-lg bg-[#e5484d] text-white text-xs font-semibold hover:bg-[#d13438] transition-colors cursor-pointer"
          >
            Retry
          </button>
        </div>
      )}

      {pendingNewCount > 0 ? (
        <button className="new-pill show" id="newPill" type="button" onClick={onLoadNewStories}>
          ↑ {pendingNewCount} new {pendingNewCount === 1 ? "story" : "stories"} on the wire — tap
          to load
        </button>
      ) : null}

      <div className={`bulk-bar ${selectedStories.size > 0 ? "show" : ""}`} id="bulkBar">
        <span className="bulk-count" id="bulkCount">
          {selectedStories.size} selected
        </span>
        <button
          className="bulk-btn accent"
          id="bulkWord"
          type="button"
          onClick={handleBulkWord}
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
          {flashStates["bulkWord"] || "Word bundle"}
        </button>
        <button className="bulk-btn" id="bulkXml" type="button" onClick={handleBulkXml}>
          {flashStates["bulkXml"] || "XML bundle"}
        </button>
        <button className="bulk-btn" id="bulkCsv" type="button" onClick={handleBulkCsv}>
          {flashStates["bulkCsv"] || "CSV (headlines)"}
        </button>
        <button
          className="bulk-clear"
          id="bulkClear"
          type="button"
          onClick={() => setSelectedStories(new Set())}
        >
          Clear selection
        </button>
      </div>

      {wireView === "cards" && filteredStories.length > 0 ? (
        <WireCardsView
          stories={filteredStories}
          matchWhere={matchWhere}
          selectedStories={selectedStories}
          expandedCards={expandedCards}
          freshIds={freshIds}
          flashStates={flashStates}
          onToggleSelect={toggleSelect}
          onToggleExpand={toggleExpandCard}
          onSelectTag={onSearchQueryChange}
          onCopyStory={onCopyStory}
          onDownloadWord={onDownloadWord}
          onDownloadXml={onDownloadXml}
          onDownloadPhotoZip={onDownloadPhotoZip}
          onOpenLightbox={onOpenLightbox}
        />
      ) : null}

      {wireView === "grid" && filteredStories.length > 0 ? (
        <WireGridView
          stories={filteredStories}
          selectedStories={selectedStories}
          expandedGrid={expandedGrid}
          freshIds={freshIds}
          flashStates={flashStates}
          onToggleSelect={toggleSelect}
          onToggleExpand={toggleExpandGrid}
          onSelectTag={onSearchQueryChange}
          onCopyStory={onCopyStory}
          onDownloadWord={onDownloadWord}
          onDownloadXml={onDownloadXml}
          onDownloadPhotoZip={onDownloadPhotoZip}
          onOpenLightbox={onOpenLightbox}
        />
      ) : null}

      {wireView === "table" && filteredStories.length > 0 ? (
        <WireTableView
          stories={filteredStories}
          selectedStories={selectedStories}
          expandedTable={expandedTable}
          freshIds={freshIds}
          flashStates={flashStates}
          twDensity={twDensity}
          onDensityChange={setTwDensity}
          twSort={twSort}
          sortOrder={sortOrder}
          twActiveIdx={twActiveIdx}
          onToggleSortTime={() => {
            setTwSort(null);
            onSortOrderChange(sortOrder === "new" ? "old" : "new");
          }}
          onToggleSortCat={() => {
            setTwSort((s) => (s === "cat" ? null : "cat"));
          }}
          onToggleSelectAll={toggleSelectAll}
          onToggleSelect={toggleSelect}
          onRowClick={handleTableRowClick}
          onSelectTag={onSearchQueryChange}
          onCopyStory={onCopyStory}
          onDownloadWord={onDownloadWord}
          onDownloadXml={onDownloadXml}
          onDownloadPhotoZip={onDownloadPhotoZip}
        />
      ) : null}

      {filteredStories.length === 0 && !loadingFeed && !feedError && (
        <div className="py-16 text-center text-[#7c7f8c] border border-dashed border-[#eceae5] rounded-2xl bg-white mt-6">
          <svg
            className="w-10 h-10 mx-auto mb-3 text-gray-300"
            fill="none"
            viewBox="0 0 24 24"
            stroke="currentColor"
          >
            <path
              strokeLinecap="round"
              strokeLinejoin="round"
              strokeWidth={1.5}
              d="M19 20H5a2 2 0 01-2-2V6a2 2 0 012-2h10a2 2 0 012 2v1m2 13a2 2 0 01-2-2V7m2 13a2 2 0 002-2V9a2 2 0 00-2-2h-2m-4-3H9M7 16h6M7 8h6v4H7V8z"
            />
          </svg>
          <p className="text-sm font-medium text-[#16204a]">No stories found matching your criteria</p>
          <p className="text-xs text-[#7c7f8c] mt-1">
            Try searching for other keywords or clear category filters.
          </p>
          {hasActiveFilters && (
            <button
              type="button"
              onClick={onResetFilters}
              className="mt-4 px-4 py-2 rounded-xl bg-[#16204a] text-white text-xs font-semibold hover:bg-[#202c65] transition-all cursor-pointer shadow-sm"
            >
              Reset all filters
            </button>
          )}
        </div>
      )}

      {totalStories > 0 && (
        <div className="mt-8 pt-6 border-t border-[#eceae5] flex flex-col sm:flex-row items-center justify-between gap-4 text-xs text-[#7c7f8c]">
          <div className="flex items-center gap-3">
            <span>
              Showing <b>{Math.min((currentPage - 1) * perPage + 1, totalStories)}</b> to{" "}
              <b>{Math.min(currentPage * perPage, totalStories)}</b> of <b>{totalStories}</b>{" "}
              stories
            </span>

            <div className="flex items-center gap-1.5 ml-4">
              <span className="text-[11px] text-[#7c7f8c]">Per page:</span>
              <select
                aria-label="Stories per page"
                value={perPage}
                onChange={(e) => {
                  onPerPageChange(Number(e.target.value));
                  onPageChange(1);
                }}
                className="px-2 py-1 rounded-lg border border-[#eceae5] bg-white text-xs text-[#16204a] font-medium focus:outline-none cursor-pointer"
              >
                <option value={10}>10</option>
                <option value={20}>20</option>
                <option value={50}>50</option>
              </select>
            </div>
          </div>

          {totalPages > 1 && (
            <div className="flex items-center gap-1">
              <button
                type="button"
                disabled={currentPage <= 1 || loadingFeed}
                onClick={() => {
                  onPageChange(Math.max(1, currentPage - 1));
                  window.scrollTo({ top: 0, behavior: "smooth" });
                }}
                className="px-3 py-1.5 rounded-lg border border-[#eceae5] bg-white hover:bg-gray-50 text-xs font-semibold text-[#16204a] transition-all disabled:opacity-40 disabled:cursor-not-allowed cursor-pointer flex items-center gap-1"
              >
                ← Previous
              </button>

              {Array.from({ length: totalPages }, (_, i) => i + 1)
                .filter((p) => p === 1 || p === totalPages || Math.abs(p - currentPage) <= 2)
                .map((p, idx, arr) => {
                  const showEllipsisBefore = idx > 0 && p - arr[idx - 1] > 1;
                  return (
                    <React.Fragment key={p}>
                      {showEllipsisBefore && <span className="px-1 text-gray-400">…</span>}
                      <button
                        type="button"
                        onClick={() => {
                          onPageChange(p);
                          window.scrollTo({ top: 0, behavior: "smooth" });
                        }}
                        className={`min-w-[32px] h-8 px-2 rounded-lg text-xs font-semibold transition-all cursor-pointer ${
                          p === currentPage
                            ? "bg-[#16204a] text-white shadow-sm"
                            : "border border-[#eceae5] bg-white hover:bg-gray-50 text-[#16204a]"
                        }`}
                      >
                        {p}
                      </button>
                    </React.Fragment>
                  );
                })}

              <button
                type="button"
                disabled={currentPage >= totalPages || loadingFeed}
                onClick={() => {
                  onPageChange(Math.min(totalPages, currentPage + 1));
                  window.scrollTo({ top: 0, behavior: "smooth" });
                }}
                className="px-3 py-1.5 rounded-lg border border-[#eceae5] bg-white hover:bg-gray-50 text-xs font-semibold text-[#16204a] transition-all disabled:opacity-40 disabled:cursor-not-allowed cursor-pointer flex items-center gap-1"
              >
                Next →
              </button>
            </div>
          )}
        </div>
      )}
    </div>
  );
}
