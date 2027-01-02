"use client";

import React, { useState } from "react";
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

  return (
    <div id="photosPanel" hidden={!isActive}>
      <div className="ph-hero">
        <div
          className="ph-hero-img g6"
          id="phHeroImg"
          title="Click to view full size"
          onClick={() =>
            onOpenLightbox({
              open: true,
              items: [
                {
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
          <svg
            viewBox="0 0 24 24"
            fill="none"
            strokeWidth="1.2"
            strokeLinecap="round"
            strokeLinejoin="round"
          >
            <rect x="3" y="3" width="18" height="18" rx="2" />
            <circle cx="8.5" cy="8.5" r="1.5" />
            <path d="m21 15-5-5L5 21" />
          </svg>
        </div>

        <div className="ph-hero-body">
          <div className="ph-hero-cap">
            Fishermen unload the morning hilsa catch at Chandpur — the season peaks as river
            currents turn
          </div>
          <div className="ph-hero-meta">
            Photo: Mahmud Hossain / UNB · Chandpur · Today, 7:55 AM · 3000 × 2000
          </div>
          <div className="ph-attach" onClick={() => onGoStorySearch("hilsa")}>
            📰 Attached to: “Hilsa glut at Chandpur landing station” — grab story + photos together
          </div>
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
                await downloadMedia(5, heroRes);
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
                    <svg
                      viewBox="0 0 24 24"
                      fill="none"
                      strokeWidth="1.8"
                      strokeLinecap="round"
                      strokeLinejoin="round"
                    >
                      <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z" />
                      <circle cx="12" cy="12" r="3" />
                    </svg>
                    Browse
                  </button>
                  <button
                    className="gal-btn"
                    type="button"
                    data-gal-zip={gi}
                    onClick={async () => {
                      onFlash(`gal_${gi}`, "Downloading…");
                      try {
                        for (let idx = 0; idx < g.caps.length; idx++) {
                          await downloadMedia(gi * 10 + idx, "original");
                        }
                        onFlash(`gal_${gi}`, "Saved");
                      } catch {
                        onFlash(`gal_${gi}`, "Failed");
                      }
                    }}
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
                    {flashStates[`gal_${gi}`] || "ZIP"}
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

      <div className="ph-sec">
        <div className="ph-sec-title">
          Most downloaded this week{" "}
          <span className="sub">what other newsrooms are using</span>
        </div>
        <div className="trend-list" id="trendList">
          {TRENDING.map((t, i) => (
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
              value={phSearch}
              placeholder="Search captions, districts, photographers…"
              onChange={(e) => setPhSearch(e.target.value.toLowerCase())}
            />
          </div>
        </div>

        <div className="ml-grid" id="phStream">
          {PHOTO_STREAM.filter(
            (p) =>
              !phSearch ||
              (p.cap + " " + p.by + " " + p.loc + " " + p.kw).toLowerCase().includes(phSearch)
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
              </div>

              <div className="ml-body">
                <a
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
                </a>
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
