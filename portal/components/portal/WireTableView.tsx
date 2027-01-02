"use client";

import Link from "next/link";
import React from "react";
import { formatDualTime, htmlToParagraphs, TW_CAT_DOT, timeAgo } from "../../lib/format";
import type { WireStory } from "../../app/types";

interface WireTableViewProps {
  stories: WireStory[];
  selectedStories: Set<number | string>;
  expandedTable: Set<number | string>;
  freshIds: Set<number | string>;
  flashStates: Record<string, string>;
  twDensity: "cozy" | "compact";
  onDensityChange: (density: "cozy" | "compact") => void;
  twSort: "time" | "cat" | null;
  sortOrder: "new" | "old";
  twActiveIdx: number;
  onToggleSortTime: () => void;
  onToggleSortCat: () => void;
  onToggleSelectAll: (checked: boolean) => void;
  onToggleSelect: (id: number | string, checked: boolean) => void;
  onRowClick: (s: WireStory, idx: number) => void;
  onSelectTag: (tag: string) => void;
  onCopyStory: (s: WireStory, key: string) => void;
  onDownloadWord: (s: WireStory, key: string) => void;
  onDownloadXml: (s: WireStory, key: string) => void;
  onDownloadPhotoZip: (s: WireStory, key: string) => void;
}

export default function WireTableView({
  stories,
  selectedStories,
  expandedTable,
  freshIds,
  flashStates,
  twDensity,
  onDensityChange,
  twSort,
  sortOrder,
  twActiveIdx,
  onToggleSortTime,
  onToggleSortCat,
  onToggleSelectAll,
  onToggleSelect,
  onRowClick,
  onSelectTag,
  onCopyStory,
  onDownloadWord,
  onDownloadXml,
  onDownloadPhotoZip,
}: WireTableViewProps) {
  const selectable = stories.filter((s) => s.ex !== "other");
  const allChecked =
    selectable.length > 0 && selectable.every((s) => selectedStories.has(s.id));

  return (
    <div id="feedTable">
      <div className={`tw-wrap ${twDensity === "compact" ? "tw-compact" : ""}`}>
        <div className="tw-toolbar">
          <span>
            <b>{stories.length}</b> stories · click a row to preview inline
          </span>
          <span className="kbd-hint">j / k move · x select · Enter preview</span>
          <div className="tw-density">
            <button
              type="button"
              className={twDensity === "cozy" ? "active" : ""}
              onClick={() => onDensityChange("cozy")}
            >
              Comfortable
            </button>
            <button
              type="button"
              className={twDensity === "compact" ? "active" : ""}
              onClick={() => onDensityChange("compact")}
            >
              Compact
            </button>
          </div>
        </div>

        <div className="tw-scroll">
          <table className="tw">
            <thead>
              <tr>
                <th className="tw-check">
                  <input
                    type="checkbox"
                    id="twCheckAll"
                    title="Select all visible"
                    checked={allChecked}
                    onChange={(e) => onToggleSelectAll(e.target.checked)}
                  />
                </th>
                <th className="sortable" onClick={onToggleSortTime}>
                  Time {twSort === null ? (sortOrder === "new" ? "↓" : "↑") : ""}
                </th>
                <th className="sortable" onClick={onToggleSortCat}>
                  Category {twSort === "cat" ? "↓" : ""}
                </th>
                <th>Headline</th>
                <th>Media</th>
                <th title="Exclusive to you">★</th>
                <th style={{ textAlign: "right" }}>Actions</th>
              </tr>
            </thead>
            <tbody>
              {stories.map((s, idx) => {
                const isLocked = s.ex === "other";
                const dot = TW_CAT_DOT[s.category] || "#7c7f8c";
                const isSelected = selectedStories.has(s.id);
                const isExpanded = expandedTable.has(s.id);
                const isRowActive = twActiveIdx === idx;
                const isFresh = freshIds.has(s.id);
                const copyDone = Boolean(flashStates[`copy_${s.id}`]);
                const wordDone = Boolean(flashStates[`word_${s.id}`]);
                const xmlDone = Boolean(flashStates[`xml_${s.id}`]);

                return (
                  <React.Fragment key={s.id}>
                    <tr
                      className={`tw-row${isSelected ? " selected" : ""}${
                        s.is_breaking ? " breaking" : ""
                      }${isLocked ? " tw-locked" : ""}${isRowActive ? " tw-active" : ""}${
                        isFresh ? " fresh" : ""
                      }`}
                      onClick={() => {
                        if (!isLocked) onRowClick(s, idx);
                      }}
                    >
                      <td className="tw-check" onClick={(e) => e.stopPropagation()}>
                        <input
                          type="checkbox"
                          aria-label={`Select story: ${s.headline}`}
                          checked={isSelected}
                          disabled={isLocked}
                          onChange={(e) => onToggleSelect(s.id, e.target.checked)}
                        />
                      </td>
                      <td className="tw-time" title={formatDualTime(s.published_at)}>
                        {typeof s.mins === "number" ? timeAgo(s.mins) : timeAgo(s.published_at)}
                      </td>
                      <td>
                        <span className="tw-cat">
                          <i style={{ background: dot }} />
                          {s.category}
                        </span>
                      </td>
                      <td className="tw-head-cell">
                        {s.is_breaking && (
                          <span className="st-badge breaking" style={{ marginRight: "6px" }}>
                            Breaking
                          </span>
                        )}
                        {s.is_corrected && (
                          <span className="st-badge corrected" style={{ marginRight: "6px" }}>
                            Corrected
                          </span>
                        )}
                        {s.headline}
                        {s.from_archive ? (
                          <span className="ml-2 text-[10px] font-bold uppercase px-1.5 py-0.5 rounded bg-[#eceaf5] text-[#5b5fc7]">
                            Archive
                          </span>
                        ) : null}
                        {isLocked && <span className="tw-lock-ic"> 🔒</span>}
                      </td>
                      <td>
                        <span className="tw-media">
                          {s.caps.length > 0 && (
                            <span>
                              <svg
                                viewBox="0 0 24 24"
                                fill="none"
                                strokeWidth="1.8"
                                strokeLinecap="round"
                                strokeLinejoin="round"
                              >
                                <rect x="3" y="3" width="18" height="18" rx="2" />
                                <circle cx="8.5" cy="8.5" r="1.5" />
                                <path d="m21 15-5-5L5 21" />
                              </svg>
                              {s.caps.length}
                            </span>
                          )}
                          {s.has_video && (
                            <span>
                              <svg
                                viewBox="0 0 24 24"
                                fill="none"
                                strokeWidth="1.8"
                                strokeLinecap="round"
                                strokeLinejoin="round"
                              >
                                <polygon points="23 7 16 12 23 17 23 7" />
                                <rect x="1" y="5" width="15" height="14" rx="2" />
                              </svg>
                              1
                            </span>
                          )}
                        </span>
                      </td>
                      <td className="tw-ex">{s.ex === "you" ? "★" : ""}</td>
                      <td className="tw-acts" onClick={(e) => e.stopPropagation()}>
                        {isLocked ? (
                          <a
                            className="st-btn lock-cta-inline"
                            href={`mailto:subscription@unbnews.org?subject=${encodeURIComponent(
                              `Access request: ${s.headline}`
                            )}`}
                          >
                            Request access
                          </a>
                        ) : (
                          <>
                            <button
                              className={`tw-act${copyDone ? " done" : ""}`}
                              type="button"
                              aria-label={flashStates[`copy_${s.id}`] || "Copy text"}
                              title={flashStates[`copy_${s.id}`] || "Copy text"}
                              onClick={() => onCopyStory(s, `copy_${s.id}`)}
                            >
                              <svg
                                viewBox="0 0 24 24"
                                fill="none"
                                strokeWidth="1.8"
                                strokeLinecap="round"
                                strokeLinejoin="round"
                              >
                                <rect x="9" y="9" width="13" height="13" rx="2" />
                                <path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1" />
                              </svg>
                            </button>
                            <button
                              className={`tw-act${wordDone ? " done" : ""}`}
                              type="button"
                              aria-label={flashStates[`word_${s.id}`] || "Download Word"}
                              title={flashStates[`word_${s.id}`] || "Download Word"}
                              onClick={() => onDownloadWord(s, `word_${s.id}`)}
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
                            </button>
                            <button
                              className={`tw-act${xmlDone ? " done" : ""}`}
                              type="button"
                              aria-label={flashStates[`xml_${s.id}`] || "Download XML"}
                              title={flashStates[`xml_${s.id}`] || "Download XML"}
                              onClick={() => onDownloadXml(s, `xml_${s.id}`)}
                            >
                              <svg
                                viewBox="0 0 24 24"
                                fill="none"
                                strokeWidth="1.8"
                                strokeLinecap="round"
                                strokeLinejoin="round"
                              >
                                <polyline points="16 18 22 12 16 6" />
                                <polyline points="8 6 2 12 8 18" />
                              </svg>
                            </button>
                          </>
                        )}
                      </td>
                    </tr>

                    {isExpanded && !isLocked && (
                      <tr className="tw-detail">
                        <td colSpan={7}>
                          <div className="tw-detail-box">
                            <div className="tw-detail-body">
                              {htmlToParagraphs(s.body_html || s.brief).map((p, pIdx) => (
                                <p key={pIdx} className="tw-detail-brief">
                                  {p}
                                </p>
                              ))}
                            </div>
                            <div
                              className="st-tags"
                              style={{ display: "flex", gap: "6px", flexWrap: "wrap" }}
                            >
                              {s.tags.map((tag) => (
                                <button
                                  key={tag}
                                  type="button"
                                  className="st-tag"
                                  onClick={() => onSelectTag(tag)}
                                >
                                  #{tag}
                                </button>
                              ))}
                            </div>
                            <div className="st-actions">
                              <button
                                className="st-btn"
                                type="button"
                                onClick={() => onCopyStory(s, `copy_${s.id}`)}
                              >
                                <svg
                                  viewBox="0 0 24 24"
                                  fill="none"
                                  strokeWidth="1.8"
                                  strokeLinecap="round"
                                  strokeLinejoin="round"
                                >
                                  <rect x="9" y="9" width="13" height="13" rx="2" />
                                  <path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1" />
                                </svg>
                                {flashStates[`copy_${s.id}`] || "Copy text"}
                              </button>
                              <button
                                className="st-btn"
                                type="button"
                                onClick={() => onDownloadWord(s, `word_${s.id}`)}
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
                                {flashStates[`word_${s.id}`] || "Word"}
                              </button>
                              <button
                                className="st-btn"
                                type="button"
                                onClick={() => onDownloadXml(s, `xml_${s.id}`)}
                              >
                                <svg
                                  viewBox="0 0 24 24"
                                  fill="none"
                                  strokeWidth="1.8"
                                  strokeLinecap="round"
                                  strokeLinejoin="round"
                                >
                                  <polyline points="16 18 22 12 16 6" />
                                  <polyline points="8 6 2 12 8 18" />
                                </svg>
                                {flashStates[`xml_${s.id}`] || "XML"}
                              </button>
                              {s.caps.length > 0 && (
                                <button
                                  className="st-btn"
                                  type="button"
                                  onClick={() => onDownloadPhotoZip(s, `zip_${s.id}`)}
                                >
                                  <svg
                                    viewBox="0 0 24 24"
                                    fill="none"
                                    strokeWidth="1.8"
                                    strokeLinecap="round"
                                    strokeLinejoin="round"
                                  >
                                    <rect x="3" y="3" width="18" height="18" rx="2" />
                                    <circle cx="8.5" cy="8.5" r="1.5" />
                                    <path d="m21 15-5-5L5 21" />
                                  </svg>
                                  {flashStates[`zip_${s.id}`] || `Photos (${s.caps.length}) ZIP`}
                                </button>
                              )}
                              {s.public_id && (
                                <Link
                                  className="st-btn"
                                  href={`/story/${encodeURIComponent(s.public_id)}`}
                                  style={{ marginLeft: "auto" }}
                                >
                                  Open full story →
                                </Link>
                              )}
                            </div>
                          </div>
                        </td>
                      </tr>
                    )}
                  </React.Fragment>
                );
              })}
            </tbody>
          </table>
        </div>
      </div>
    </div>
  );
}
