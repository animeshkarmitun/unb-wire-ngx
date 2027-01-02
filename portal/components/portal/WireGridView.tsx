"use client";

import React from "react";
import { CAT_CLASS, GRADS, timeAgo } from "../../lib/format";
import type { WireStory } from "../../app/types";

interface WireGridViewProps {
  stories: WireStory[];
  selectedStories: Set<number | string>;
  expandedGrid: Set<number | string>;
  freshIds: Set<number | string>;
  onToggleSelect: (id: number | string, checked: boolean) => void;
  onToggleExpand: (s: WireStory) => void;
  onSelectTag: (tag: string) => void;
  onCopyStory: (s: WireStory, key: string) => void;
  onDownloadWord: (s: WireStory, key: string) => void;
  onDownloadXml: (s: WireStory, key: string) => void;
  onDownloadPhotoZip: (s: WireStory, key: string) => void;
  onOpenLightbox: (s: WireStory, startIndex: number | "video") => void;
}

export default function WireGridView({
  stories,
  selectedStories,
  expandedGrid,
  freshIds,
  onToggleSelect,
  onToggleExpand,
  onSelectTag,
  onCopyStory,
  onDownloadWord,
  onDownloadXml,
  onDownloadPhotoZip,
  onOpenLightbox,
}: WireGridViewProps) {
  return (
    <div id="feedGrid">
      <div className="wire-grid">
        {stories.map((s) => {
          const isLocked = s.ex === "other";
          const catClass = CAT_CLASS[s.category] ? ` ${CAT_CLASS[s.category]}` : "";
          const isSelected = selectedStories.has(s.id);
          const isOpen = expandedGrid.has(s.id);
          const isFresh = freshIds.has(s.id);
          const tags = s.tags.slice(0, 2);

          return (
            <div
              key={s.id}
              className={`wg-card${isSelected ? " selected" : ""}${isFresh ? " fresh" : ""}${
                isOpen ? " open" : ""
              }${isLocked ? " locked" : ""}`}
              data-id={s.id}
            >
              <label className="wg-check">
                <input
                  type="checkbox"
                  checked={isSelected}
                  disabled={isLocked}
                  onChange={(e) => onToggleSelect(s.id, e.target.checked)}
                />
              </label>

              {!isLocked && (s.caps.length > 0 || s.has_video) && (
                <button
                  type="button"
                  className={`wg-thumb ${GRADS[(typeof s.id === "number" ? s.id : 1) % 8]}`}
                  title={s.caps[0] || "Video clip"}
                  onClick={() => onOpenLightbox(s, s.caps.length > 0 ? 0 : "video")}
                >
                  {s.has_video && !s.caps.length ? (
                    <svg viewBox="0 0 24 24" fill="rgba(255,255,255,0.9)" stroke="none">
                      <polygon points="7 4 20 12 7 20 7 4" />
                    </svg>
                  ) : (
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
                  )}
                  <span className="wg-count">
                    {s.caps.length > 0
                      ? `${s.caps.length} photo${s.caps.length > 1 ? "s" : ""}`
                      : "video"}
                  </span>
                </button>
              )}

              <div className="wg-meta">
                <span className={`st-cat${catClass}`}>{s.category}</span>
                <span className="st-time">
                  {typeof s.mins === "number" ? timeAgo(s.mins) : timeAgo(s.published_at)}
                </span>
                {s.ex === "you" && <span className="st-badge you">★ Exclusive</span>}
                {s.has_video && !isLocked && <span className="st-badge vid">▶ Video</span>}
              </div>

              <a
                className="wg-head"
                onClick={() => {
                  if (!isLocked) onToggleExpand(s);
                }}
              >
                {s.headline}
                {s.from_archive ? (
                  <span className="ml-2 text-[10px] font-bold uppercase px-1.5 py-0.5 rounded bg-[#eceaf5] text-[#5b5fc7]">
                    Archive
                  </span>
                ) : null}
              </a>
              <div className="wg-brief">{s.brief}</div>

              {isLocked ? (
                <div className="wg-lock">
                  <b>Exclusive to another subscriber.</b> Full text, photos and video of this story
                  are not in your package.
                  <br />
                  <button
                    className="st-btn"
                    type="button"
                    style={{ marginTop: "7px" }}
                    onClick={(e) => {
                      (e.target as HTMLButtonElement).textContent = "✓ Request sent";
                    }}
                  >
                    Add to package
                  </button>
                </div>
              ) : (
                <>
                  <div className="wg-foot">
                    <div className="st-tags">
                      {tags.map((tag) => (
                        <span key={tag} className="st-tag" onClick={() => onSelectTag(tag)}>
                          #{tag}
                        </span>
                      ))}
                      {s.tags.length > 2 && <span className="st-tag">+{s.tags.length - 2}</span>}
                    </div>
                    <span className="wg-media">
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
                  </div>

                  <div className="wg-acts">
                    <button
                      className="wg-read"
                      type="button"
                      onClick={() => onToggleExpand(s)}
                    >
                      {isOpen ? "Close" : "Read"}
                    </button>
                    <span className="wg-grow" />
                    <button
                      className="tw-act"
                      type="button"
                      title="Copy text"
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
                      className="tw-act"
                      type="button"
                      title="Download Word"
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
                      className="tw-act"
                      type="button"
                      title="Download XML"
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
                    {s.caps.length > 0 && (
                      <button
                        className="tw-act"
                        type="button"
                        title={`Photos (${s.caps.length}) ZIP`}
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
                      </button>
                    )}
                  </div>

                  <div className="wg-body">
                    {(s.body_html || s.brief)
                      .replace(/<[^>]+>/g, "\n\n")
                      .split("\n\n")
                      .filter(Boolean)
                      .map((p, pIdx) => (
                        <p key={pIdx}>{p}</p>
                      ))}
                    <p className="st-signoff">END/UNB/{s.id}</p>
                  </div>
                </>
              )}
            </div>
          );
        })}
      </div>
    </div>
  );
}
