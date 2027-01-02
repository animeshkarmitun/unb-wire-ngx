"use client";

import React from "react";
import { CAT_CLASS, GRADS, timeAgo } from "../../lib/format";
import type { WireStory } from "../../app/types";

interface WireCardsViewProps {
  stories: WireStory[];
  matchWhere: (s: WireStory) => string | null;
  selectedStories: Set<number | string>;
  expandedCards: Set<number | string>;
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

export default function WireCardsView({
  stories,
  matchWhere,
  selectedStories,
  expandedCards,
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
}: WireCardsViewProps) {
  return (
    <div id="feedList">
      {stories.map((s) => {
        const match = matchWhere(s);
        const isLocked = s.ex === "other";
        const catClass = CAT_CLASS[s.category] ? ` ${CAT_CLASS[s.category]}` : "";
        const isSelected = selectedStories.has(s.id);
        const isExpanded = expandedCards.has(s.id);
        const isFresh = freshIds.has(s.id);

        return (
          <div
            key={s.id}
            className={`story${isLocked ? " locked" : ""}${isFresh ? " fresh" : ""}${
              isSelected ? " selected" : ""
            }`}
            data-id={s.id}
          >
            <label className="st-check">
              <input
                type="checkbox"
                checked={isSelected}
                disabled={isLocked}
                onChange={(e) => onToggleSelect(s.id, e.target.checked)}
              />
            </label>

            <div className="st-main">
              <div className="st-meta">
                <span className={`st-cat${catClass}`}>{s.category}</span>
                <span className="st-time">
                  {typeof s.mins === "number" ? timeAgo(s.mins) : timeAgo(s.published_at)}
                </span>
                {s.ex === "you" && <span className="st-badge you">★ Exclusive to you</span>}
                {s.has_video && !isLocked && <span className="st-badge vid">▶ Video</span>}
              </div>

              <a
                className="st-head"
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
              <div className="st-brief">{s.brief}</div>

              {match === "tag" && (
                <div className="st-match">
                  Matched a <b>tag</b> on this story
                </div>
              )}
              {match && match !== "headline" && match !== "tag" && (
                <div className="st-match">
                  Matched an <b>image caption</b>: “{match}”
                </div>
              )}

              <div className="st-sub">
                <div className="st-tags">
                  {s.tags.map((tag) => (
                    <span key={tag} className="st-tag" onClick={() => onSelectTag(tag)}>
                      #{tag}
                    </span>
                  ))}
                </div>

                {s.caps.length > 0 && (
                  <span className="st-media-note">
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
                    {s.caps.length} photo{s.caps.length > 1 ? "s" : ""}
                  </span>
                )}
                {s.has_video && (
                  <span className="st-media-note">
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
                    1 video
                  </span>
                )}
              </div>

              {isLocked ? (
                <div className="lock-note">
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
                  <div className="lock-text">
                    <b>Exclusive to another subscriber.</b> Full text, photos and video of this
                    story are not in your package.
                  </div>
                  <button
                    className="lock-cta"
                    type="button"
                    onClick={(e) => {
                      (e.target as HTMLButtonElement).textContent = "✓ Request sent";
                    }}
                  >
                    Add to package
                  </button>
                </div>
              ) : (
                <>
                  <div className="st-actions">
                    <button
                      className="st-btn preview"
                      type="button"
                      onClick={() => onToggleExpand(s)}
                    >
                      {isExpanded ? "Preview ▴" : "Preview ▾"}
                    </button>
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
                      <a
                        className="st-btn"
                        href={`/story/${encodeURIComponent(s.public_id)}`}
                        style={{ marginLeft: "auto" }}
                      >
                        Open full story →
                      </a>
                    )}
                  </div>

                  <div className={`st-body ${isExpanded ? "open" : ""}`} id={`body-${s.id}`}>
                    {(s.body_html || s.brief)
                      .replace(/<[^>]+>/g, "\n\n")
                      .split("\n\n")
                      .filter(Boolean)
                      .map((p, pIdx) => (
                        <p key={pIdx}>{p}</p>
                      ))}
                    <p className="st-signoff">END/UNB/{s.id}</p>

                    {(s.caps.length > 0 || s.has_video) && (
                      <div className="st-photos">
                        {s.caps.map((c, i) => (
                          <button
                            key={i}
                            type="button"
                            className={`st-photo ${
                              GRADS[((typeof s.id === "number" ? s.id : 1) + i) % 8]
                            }`}
                            title={c}
                            onClick={() => onOpenLightbox(s, i)}
                          >
                            <svg
                              viewBox="0 0 24 24"
                              fill="none"
                              strokeWidth="1.5"
                              strokeLinecap="round"
                              strokeLinejoin="round"
                            >
                              <rect x="3" y="3" width="18" height="18" rx="2" />
                              <circle cx="8.5" cy="8.5" r="1.5" />
                              <path d="m21 15-5-5L5 21" />
                            </svg>
                          </button>
                        ))}
                        {s.has_video && (
                          <button
                            type="button"
                            className={`st-photo ${
                              GRADS[((typeof s.id === "number" ? s.id : 1) + 5) % 8]
                            }`}
                            title="Video clip"
                            onClick={() => onOpenLightbox(s, "video")}
                          >
                            <svg viewBox="0 0 24 24" fill="rgba(255,255,255,0.9)" stroke="none">
                              <polygon points="7 4 20 12 7 20 7 4" />
                            </svg>
                            <span className="st-photo-dur">01:12</span>
                          </button>
                        )}
                      </div>
                    )}

                    {s.caps.length > 0 && (
                      <div className="caps-box" style={{ marginTop: "12px" }}>
                        <div className="caps-title">Image captions in this story — searchable</div>
                        {s.caps.map((c, cIdx) => (
                          <div key={cIdx} className="cap-line">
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
                            <span>{c}</span>
                          </div>
                        ))}
                      </div>
                    )}
                  </div>
                </>
              )}
            </div>
          </div>
        );
      })}
    </div>
  );
}
