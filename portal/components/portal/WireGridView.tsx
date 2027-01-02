"use client";

import Link from "next/link";
import React from "react";
import { CAT_CLASS, formatDualTime, GRADS, htmlToParagraphs, timeAgo } from "../../lib/format";
import type { WireStory } from "../../app/types";
import MediaThumb from "./MediaThumb";

interface WireGridViewProps {
  stories: WireStory[];
  selectedStories: Set<number | string>;
  expandedGrid: Set<number | string>;
  freshIds: Set<number | string>;
  flashStates: Record<string, string>;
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
  flashStates,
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
          const copyDone = Boolean(flashStates[`copy_${s.id}`]);
          const wordDone = Boolean(flashStates[`word_${s.id}`]);
          const xmlDone = Boolean(flashStates[`xml_${s.id}`]);
          const zipDone = Boolean(flashStates[`zip_${s.id}`]);

          return (
            <div
              key={s.id}
              className={`wg-card${isSelected ? " selected" : ""}${
                s.is_breaking ? " breaking" : ""
              }${isFresh ? " fresh" : ""}${isOpen ? " open" : ""}${isLocked ? " locked" : ""}`}
              data-id={s.id}
            >
              <label className="wg-check">
                <input
                  type="checkbox"
                  aria-label={`Select story: ${s.headline}`}
                  checked={isSelected}
                  disabled={isLocked}
                  onChange={(e) => onToggleSelect(s.id, e.target.checked)}
                />
              </label>

              {!isLocked && (s.caps.length > 0 || s.has_video || (s.media && s.media.length > 0)) && (
                <button
                  type="button"
                  className={`wg-thumb ${GRADS[(typeof s.id === "number" ? s.id : 1) % 8]}`}
                  title={s.media?.[0]?.caption || s.caps[0] || "Video clip"}
                  onClick={() => onOpenLightbox(s, s.caps.length > 0 || (s.media && s.media.length > 0) ? 0 : "video")}
                >
                  <MediaThumb
                    src={s.media?.[0]?.thumb_url || s.media?.[0]?.preview_url}
                    alt={s.media?.[0]?.caption || s.caps[0] || s.headline}
                    isVideo={s.media?.[0]?.kind === "video" || (s.has_video && !s.caps.length && !(s.media && s.media.length))}
                    iconClassName="w-6 h-6"
                  />
                  <span className="wg-count">
                    {s.media && s.media.length > 0
                      ? `${s.media.length} ${s.media.length > 1 ? "items" : s.media[0].kind === "video" ? "video" : "photo"}`
                      : s.caps.length > 0
                      ? `${s.caps.length} photo${s.caps.length > 1 ? "s" : ""}`
                      : "video"}
                  </span>
                </button>
              )}

              <div className="wg-meta">
                {s.is_breaking && <span className="st-badge breaking">Breaking</span>}
                {s.is_corrected && <span className="st-badge corrected">Corrected</span>}
                <span className={`st-cat${catClass}`}>{s.category}</span>
                <span className="st-time" title={formatDualTime(s.published_at)}>
                  {typeof s.mins === "number" ? timeAgo(s.mins) : timeAgo(s.published_at)}
                </span>
                {s.ex === "you" && <span className="st-badge you">★ Exclusive</span>}
                {s.has_video && !isLocked && <span className="st-badge vid">▶ Video</span>}
              </div>

              <button
                type="button"
                className="wg-head"
                disabled={isLocked}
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
              </button>
              <div className="wg-brief">{s.brief}</div>

              {isLocked ? (
                <div className="wg-lock">
                  <b>Exclusive to another subscriber.</b> Full text, photos and video of this story
                  are not in your package.
                  <br />
                  <a
                    className="st-btn"
                    style={{ marginTop: "7px" }}
                    href={`mailto:subscription@unbnews.org?subject=${encodeURIComponent(
                      `Access request: ${s.headline}`
                    )}`}
                  >
                    Request access
                  </a>
                </div>
              ) : (
                <>
                  <div className="wg-foot">
                    <div className="st-tags">
                      {tags.map((tag) => (
                        <button
                          key={tag}
                          type="button"
                          className="st-tag"
                          onClick={() => onSelectTag(tag)}
                        >
                          #{tag}
                        </button>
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
                    {s.caps.length > 0 && (
                      <button
                        className={`tw-act${zipDone ? " done" : ""}`}
                        type="button"
                        aria-label={flashStates[`zip_${s.id}`] || `Download photos (${s.caps.length})`}
                        title={flashStates[`zip_${s.id}`] || `Photos (${s.caps.length}) ZIP`}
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
                    {htmlToParagraphs(s.body_html || s.brief).map((p, pIdx) => (
                      <p key={pIdx}>{p}</p>
                    ))}
                    <div style={{ display: "flex", alignItems: "center", justifyContent: "space-between", gap: "12px", marginTop: "8px" }}>
                      <p className="st-signoff" style={{ marginBottom: 0 }}>END/UNB/{s.id}</p>
                      {s.public_id && (
                        <Link
                          className="st-btn"
                          href={`/story/${encodeURIComponent(s.public_id)}`}
                        >
                          Open full story →
                        </Link>
                      )}
                    </div>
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
