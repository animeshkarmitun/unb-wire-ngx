"use client";

import Link from "next/link";
import React, { useEffect, useState } from "react";
import { combinedAuthHeaders } from "../../lib/auth";
import { LARAVEL_API_BASE } from "../../lib/config";
import { downloadMedia } from "../../lib/download";
import { GRADS } from "../../lib/format";
import {
  COLLECTIONS,
  GALLERIES,
  PHOTO_STREAM,
  STORY_TITLES,
  TRENDING,
} from "../../lib/mockData";
import type { LightboxState } from "../../app/types";
import MediaThumb from "./MediaThumb";

interface PhotosTabProps {
  isActive: boolean;
  mediaQuota: number;
  flashStates: Record<string, string>;
  onFlash: (btnKey: string, text: string) => void;
  onConsumeMediaQuota: (count: number) => void;
  onOpenLightbox: (state: LightboxState) => void;
  onGoStorySearch: (kw: string) => void;
  onGoLibrarySearch: (kw: string) => void;
}

interface LivePhotoItem {
  public_id: string;
  cap: string;
  credit: string;
  by: string;
  date: string | null;
  loc: string;
  dim: string;
  download_count: number;
  thumb_url: string | null;
  preview_url: string | null;
  story_public_id: string | null;
  story_headline: string | null;
}

interface PortalMediaResponse {
  data?: LivePhotoItem[];
}

export default function PhotosTab({
  isActive,
  mediaQuota,
  flashStates,
  onFlash,
  onConsumeMediaQuota,
  onOpenLightbox,
  onGoStorySearch,
  onGoLibrarySearch,
}: PhotosTabProps) {
  const [heroRes, setHeroRes] = useState<"web" | "print">("web");
  const [phSearch, setPhSearch] = useState<string>("");
  const [collectionAlerts, setCollectionAlerts] = useState<Set<string>>(new Set());
  const [livePhotos, setLivePhotos] = useState<LivePhotoItem[]>([]);
  const [livePopular, setLivePopular] = useState<LivePhotoItem[]>([]);

  useEffect(() => {
    if (!isActive) return;
    const headers = combinedAuthHeaders();
    if (Object.keys(headers).length === 0) return;

    const controller = new AbortController();
    fetch(`${LARAVEL_API_BASE}/api/v1/portal/media?source=unb&kind=photo&limit=24`, {
      headers,
      signal: controller.signal,
    })
      .then((res) => (res.ok ? (res.json() as Promise<PortalMediaResponse>) : null))
      .then((json) => {
        if (!controller.signal.aborted && Array.isArray(json?.data)) {
          setLivePhotos(json.data);
        }
      })
      .catch(() => {});

    fetch(
      `${LARAVEL_API_BASE}/api/v1/portal/media?source=unb&kind=photo&sort=popular&limit=5`,
      {
        headers,
        signal: controller.signal,
      }
    )
      .then((res) => (res.ok ? (res.json() as Promise<PortalMediaResponse>) : null))
      .then((json) => {
        if (!controller.signal.aborted && Array.isArray(json?.data)) {
          setLivePopular(json.data);
        }
      })
      .catch(() => {});

    return () => {
      controller.abort();
    };
  }, [isActive]);

  const hasLive = livePhotos.length > 0;
  const hero = hasLive ? livePhotos[0] : null;
  const heroMetaText = hero
    ? [
        hero.credit || hero.by,
        hero.loc,
        hero.date ? new Date(hero.date).toLocaleDateString() : "",
        hero.dim,
      ]
        .filter(Boolean)
        .join(" · ")
    : "Photo: Mahmud Hossain / UNB · Chandpur · Today, 7:55 AM · 3000 × 2000";

  const filteredLivePhotos = livePhotos.filter((p) => {
    const q = phSearch.trim().toLowerCase();
    if (!q) return true;
    return `${p.cap} ${p.by} ${p.loc} ${p.credit}`.toLowerCase().includes(q);
  });

  const popularList = livePopular.length > 0 ? livePopular : null;

  return (
    <div id="photosPanel" hidden={!isActive}>
      {!hasLive && (
        <div className="mb-3 px-3.5 py-2 rounded-xl border border-[#eceae5] bg-[#fcfbf8] text-[12px] text-[#646878] flex items-center gap-2">
          <span className="font-semibold text-[#16204a]">Editorial showcase</span>
          <span>· Sample preview layout while live photo collections are connected.</span>
        </div>
      )}

      <div className="ph-hero">
        <div
          className="ph-hero-img g6"
          id="phHeroImg"
          title="Click to view full size"
          onClick={() =>
            onOpenLightbox({
              open: true,
              items: [
                hero
                  ? {
                      type: "photo",
                      grad: "g6",
                      cap: `${hero.cap} · ${hero.credit}`,
                      publicId: hero.public_id,
                      thumb_url: hero.thumb_url,
                      preview_url: hero.preview_url,
                    }
                  : {
                      type: "photo",
                      grad: "g6",
                      cap: "Fishermen unload the morning hilsa catch at Chandpur — the season peaks as river currents turn · Photo: Mahmud Hossain / UNB",
                    },
              ],
              index: 0,
            })
          }
        >
          <span className="ph-hero-tag">★ Photo of the day</span>
          <MediaThumb
            src={hero?.preview_url || hero?.thumb_url}
            alt={hero?.cap || "Photo of the day"}
            iconClassName="w-12 h-12"
          />
        </div>

        <div className="ph-hero-body">
          <div className="ph-hero-cap">
            {hero
              ? hero.cap
              : "Fishermen unload the morning hilsa catch at Chandpur — the season peaks as river currents turn"}
          </div>
          <div className="ph-hero-meta">{heroMetaText}</div>

          {hero ? (
            hero.story_public_id && (
              <Link
                href={`/story/${encodeURIComponent(hero.story_public_id)}`}
                className="ph-attach"
                style={{ display: "block" }}
              >
                📰 Attached to: “{hero.story_headline || "View story"}” — open story
              </Link>
            )
          ) : (
            <div className="ph-attach" onClick={() => onGoStorySearch("hilsa")}>
              📰 Attached to: “Hilsa glut at Chandpur landing station” — grab story + photos together
            </div>
          )}

          <div className="res-seg" id="phHeroRes">
            <button
              type="button"
              className={`res-opt ${heroRes === "web" ? "active" : ""}`}
              onClick={() => setHeroRes("web")}
            >
              Web · 1200 px
            </button>
            <button
              type="button"
              className={`res-opt ${heroRes === "print" ? "active" : ""}`}
              onClick={() => setHeroRes("print")}
            >
              Print · original
            </button>
          </div>
          <div className="quota-note" id="phHeroQuota">
            ℹ Will use 1 of <b>{mediaQuota}</b> remaining media downloads this month
          </div>
          <button
            className="mbtn navy am-dl"
            id="phHeroDl"
            type="button"
            onClick={async () => {
              try {
                await downloadMedia(hero ? hero.public_id : 5, heroRes);
                onFlash("heroDl", `✓ Downloaded (${heroRes === "web" ? "1200 px" : "original"})`);
                onConsumeMediaQuota(1);
              } catch {
                onFlash("heroDl", "Failed");
              }
            }}
          >
            {flashStates["heroDl"] || "Download photo"}
          </button>
          <div className="ph-lic">✓ UNB license — unlimited archival, print + web included</div>
        </div>
      </div>

      {!hasLive && (
        <>
          <div className="ph-sec">
            <div className="ph-sec-title">
              Photo stories{" "}
              <span className="sub">
                multi-frame narratives — browse, download all, or embed on your site
              </span>
            </div>
            <div className="gal-row" id="galRow">
              {GALLERIES.map((g, gi) => (
                <div key={g.id} className="gal-card">
                  <div
                    className={`gal-thumb ${g.grad}`}
                    title="Browse gallery"
                    onClick={() =>
                      onOpenLightbox({
                        open: true,
                        items: g.caps.map((c, idx) => ({
                          type: "photo",
                          grad: GRADS[(gi * 2 + idx) % 8],
                          cap: c,
                        })),
                        index: 0,
                      })
                    }
                  >
                    <svg
                      viewBox="0 0 24 24"
                      fill="none"
                      strokeWidth="1.4"
                      strokeLinecap="round"
                      strokeLinejoin="round"
                    >
                      <rect x="3" y="3" width="18" height="18" rx="2" />
                      <circle cx="8.5" cy="8.5" r="1.5" />
                      <path d="m21 15-5-5L5 21" />
                    </svg>
                    <span className="n">{g.n} frames</span>
                  </div>
                  <div className="gal-body">
                    <div className="gal-title">{g.title}</div>
                    <span className="gal-story" onClick={() => onGoStorySearch(g.story)}>
                      📰 {g.storyTitle}
                    </span>
                    <div className="gal-acts">
                      <button
                        className="gal-btn"
                        type="button"
                        data-gal-browse={gi}
                        onClick={() =>
                          onOpenLightbox({
                            open: true,
                            items: g.caps.map((c, idx) => ({
                              type: "photo",
                              grad: GRADS[(gi * 2 + idx) % 8],
                              cap: c,
                            })),
                            index: 0,
                          })
                        }
                      >
                        Browse
                      </button>
                      <button
                        className="gal-btn"
                        type="button"
                        data-gal-embed={gi}
                        onClick={() => {
                          const code = `<iframe src="https://photos.unbnews.org/embed/${g.id}" width="100%" height="520" frameborder="0" title="UNB Photos — ${g.title}"></iframe>`;
                          navigator.clipboard?.writeText(code).catch(() => {});
                          onFlash(`embed_${gi}`, "Copied");
                        }}
                      >
                        {flashStates[`embed_${gi}`] || "Embed"}
                      </button>
                    </div>
                  </div>
                </div>
              ))}
            </div>
          </div>

          <div className="ph-sec">
            <div className="ph-sec-title">
              Collections{" "}
              <span className="sub">
                curated by the photo desk · 🔔 = notify me on new additions
              </span>
            </div>
            <div className="coll-row" id="collRow">
              {COLLECTIONS.map((c) => {
                const isBellOn = collectionAlerts.has(c.id);
                return (
                  <div
                    key={c.id}
                    className={`coll-card ${c.grad}`}
                    onClick={() => onGoLibrarySearch(c.kw)}
                  >
                    <button
                      className={`coll-bell ${isBellOn ? "on" : ""}`}
                      type="button"
                      aria-label={
                        isBellOn
                          ? `Disable notifications for ${c.name}`
                          : `Notify me on new additions to ${c.name}`
                      }
                      title={
                        isBellOn
                          ? "Notifications on — you will be emailed"
                          : "Notify me on new additions"
                      }
                      onClick={(e) => {
                        e.stopPropagation();
                        setCollectionAlerts((prev) => {
                          const next = new Set(prev);
                          if (next.has(c.id)) {
                            next.delete(c.id);
                          } else {
                            next.add(c.id);
                          }
                          return next;
                        });
                      }}
                    >
                      <svg
                        viewBox="0 0 24 24"
                        fill="none"
                        strokeWidth="1.8"
                        strokeLinecap="round"
                        strokeLinejoin="round"
                      >
                        <path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9" />
                        <path d="M13.73 21a2 2 0 0 1-3.46 0" />
                      </svg>
                    </button>
                    <div className="coll-name">{c.name}</div>
                    <div className="coll-n">{c.n} photos</div>
                  </div>
                );
              })}
            </div>
          </div>
        </>
      )}

      <div className="ph-sec">
        <div className="ph-sec-title">
          Most downloaded{" "}
          <span className="sub">what other newsrooms are using</span>
        </div>
        <div className="trend-list" id="trendList">
          {popularList
            ? popularList.map((t, i) => (
                <div
                  key={t.public_id}
                  className="trend-item"
                  onClick={() =>
                    onOpenLightbox({
                      open: true,
                      items: [
                        {
                          type: "photo",
                          grad: GRADS[i % 8],
                          cap: `${t.cap} · ${t.credit}`,
                          publicId: t.public_id,
                          thumb_url: t.thumb_url,
                          preview_url: t.preview_url,
                        },
                      ],
                      index: 0,
                    })
                  }
                >
                  <span className="trend-rank">{i + 1}</span>
                  <span className="trend-cap">{t.cap}</span>
                  <span className="trend-dl">↓ {t.download_count} downloads</span>
                </div>
              ))
            : TRENDING.map((t, i) => (
                <div
                  key={i}
                  className="trend-item"
                  onClick={() =>
                    onOpenLightbox({
                      open: true,
                      items: [
                        {
                          type: "photo",
                          grad: GRADS[i % 8],
                          cap: `${t.cap} · Photo: UNB`,
                        },
                      ],
                      index: 0,
                    })
                  }
                >
                  <span className="trend-rank">{i + 1}</span>
                  <span className="trend-cap">{t.cap}</span>
                  <span className="trend-dl">↓ {t.dl} downloads</span>
                </div>
              ))}
        </div>
      </div>

      <div className="ph-sec">
        <div className="ph-sec-title">
          Latest from UNB photographers{" "}
          <span className="sub">every photo links back to its story</span>
        </div>
        <div className="ph-stream-top">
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
              id="phSearch"
              aria-label="Search UNB photos"
              value={phSearch}
              placeholder="Search captions, districts, photographers…"
              onChange={(e) => setPhSearch(e.target.value)}
            />
          </div>
        </div>

        <div className="ml-grid" id="phStream">
          {hasLive
            ? filteredLivePhotos.map((p, idx) => (
                <div key={p.public_id} className="ml-card">
                  <div
                    className={`ml-thumb ${GRADS[idx % 8]}`}
                    style={{ cursor: "zoom-in" }}
                    onClick={() =>
                      onOpenLightbox({
                        open: true,
                        items: [
                          {
                            type: "photo",
                            grad: GRADS[idx % 8],
                            cap: `${p.cap} · ${p.credit}`,
                            publicId: p.public_id,
                            thumb_url: p.thumb_url,
                            preview_url: p.preview_url,
                          },
                        ],
                        index: 0,
                      })
                    }
                  >
                    <span className="ml-src">UNB</span>
                    <MediaThumb src={p.thumb_url || p.preview_url} alt={p.cap} />
                  </div>

                  <div className="ml-body">
                    <button
                      type="button"
                      className="ml-cap"
                      onClick={() =>
                        onOpenLightbox({
                          open: true,
                          items: [
                            {
                              type: "photo",
                              grad: GRADS[idx % 8],
                              cap: `${p.cap} · ${p.credit}`,
                              publicId: p.public_id,
                              thumb_url: p.thumb_url,
                              preview_url: p.preview_url,
                            },
                          ],
                          index: 0,
                        })
                      }
                    >
                      {p.cap}
                    </button>
                    <div className="ml-meta">
                      {[p.by, p.loc, p.date ? new Date(p.date).toLocaleDateString() : ""]
                        .filter(Boolean)
                        .join(" · ")}
                    </div>
                    {p.story_public_id && (
                      <Link
                        href={`/story/${encodeURIComponent(p.story_public_id)}`}
                        className="ml-story"
                        onClick={(e) => e.stopPropagation()}
                      >
                        📰 {p.story_headline || "Open attached story"}
                      </Link>
                    )}
                    <span className="ml-ent inc">✓ Included</span>
                  </div>
                </div>
              ))
            : PHOTO_STREAM.filter(
                (p) =>
                  !phSearch.trim() ||
                  (p.cap + " " + p.by + " " + p.loc + " " + p.kw)
                    .toLowerCase()
                    .includes(phSearch.trim().toLowerCase())
              ).map((p) => (
                <div key={p.id} className="ml-card">
                  <div
                    className={`ml-thumb ${p.grad}`}
                    style={{ cursor: "zoom-in" }}
                    onClick={() =>
                      onOpenLightbox({
                        open: true,
                        items: [
                          {
                            type: "photo",
                            grad: p.grad,
                            cap: `${p.cap} · Photo: ${p.by} / UNB`,
                          },
                        ],
                        index: 0,
                      })
                    }
                  >
                    <span className="ml-src">UNB</span>
                    <MediaThumb src={null} alt={p.cap} />
                  </div>

                  <div className="ml-body">
                    <button
                      type="button"
                      className="ml-cap"
                      onClick={() =>
                        onOpenLightbox({
                          open: true,
                          items: [
                            {
                              type: "photo",
                              grad: p.grad,
                              cap: `${p.cap} · Photo: ${p.by} / UNB`,
                            },
                          ],
                          index: 0,
                        })
                      }
                    >
                      {p.cap}
                    </button>
                    <div className="ml-meta">
                      {p.by} · {p.loc} · {p.date}
                    </div>
                    {p.story && (
                      <span
                        className="ml-story"
                        title="Open the attached story"
                        onClick={(e) => {
                          e.stopPropagation();
                          if (p.story) onGoStorySearch(p.story);
                        }}
                      >
                        📰 {STORY_TITLES[p.story]}
                      </span>
                    )}
                    <span className="ml-ent inc">✓ Included</span>
                  </div>
                </div>
              ))}
        </div>
      </div>
    </div>
  );
}
