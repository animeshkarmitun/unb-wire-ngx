"use client";

import Link from "next/link";
import React from "react";
import { CLIENT_INFO } from "../../lib/mockData";
import type { ClientContext, PortalTab, RecentDownload, SavedSearch } from "../../app/types";

interface PortalSidebarProps {
  tab: PortalTab;
  clientInfo: ClientContext | null;
  mediaQuota: number;
  ftpDeliveryEnabled: boolean;
  filterDate: string;
  onFilterDateChange: (value: string) => void;
  filterMedia: string;
  onFilterMediaChange: (value: string) => void;
  filterExclusive: boolean;
  onFilterExclusiveChange: (checked: boolean) => void;
  onResetFilters: () => void;
  savedSearches: SavedSearch[];
  onSelectSavedSearch: (query: string) => void;
  recentDownloads: RecentDownload[];
  onCloseRail?: () => void;
}

export default function PortalSidebar({
  tab,
  clientInfo,
  mediaQuota,
  ftpDeliveryEnabled,
  filterDate,
  onFilterDateChange,
  filterMedia,
  onFilterMediaChange,
  filterExclusive,
  onFilterExclusiveChange,
  onResetFilters,
  savedSearches,
  onSelectSavedSearch,
  recentDownloads,
  onCloseRail,
}: PortalSidebarProps) {
  const info = clientInfo || CLIENT_INFO;
  const hasActivePlan = Boolean(info.tier);
  const storyLimit = Number(info.stories_quota || 0);
  const storyUsed = Number(info.stories_used || 0);
  const mediaLimit = Number(info.media_quota || 0);
  const mediaUsed = Math.max(0, mediaLimit - mediaQuota);
  const storyPct = storyLimit > 0 ? Math.min(100, (storyUsed / storyLimit) * 100) : 0;
  const mediaPct = mediaLimit > 0 ? Math.min(100, (mediaUsed / mediaLimit) * 100) : 0;

  return (
    <aside>
      {onCloseRail && (
        <button
          type="button"
          className="rail-close-mobile"
          aria-label="Close filters panel"
          onClick={onCloseRail}
        >
          Close panel ✕
        </button>
      )}
      <div className="rail-card">
        <span className="sub-tier">{hasActivePlan ? `★ ${info.tier}` : "No active plan"}</span>
        <div className="sub-name">{info.name}</div>
        <div className="sub-renew">
          {hasActivePlan
            ? `Renews ${info.renews_at || "—"}`
            : "Subscription expired or inactive — contact UNB sales"}
        </div>
        {clientInfo && (
          <>
            <div className="quota">
              <div className="quota-label">
                <span>Wire downloads</span>
                <b>{storyLimit > 0 ? `${storyUsed} / ${storyLimit}` : `${storyUsed} / —`}</b>
              </div>
              <div className="quota-bar">
                <span
                  className="quota-fill"
                  style={{
                    width: `${storyPct.toFixed(1)}%`,
                  }}
                />
              </div>
            </div>
            <div className="quota">
              <div className="quota-label">
                <span>Media downloads</span>
                <b id="mediaQuotaLabel">
                  {mediaLimit > 0 ? `${mediaUsed} / ${mediaLimit}` : `${mediaUsed} / —`}
                </b>
              </div>
              <div className="quota-bar">
                <span
                  className="quota-fill warm"
                  id="mediaQuotaFill"
                  style={{
                    width: `${mediaPct.toFixed(1)}%`,
                  }}
                />
              </div>
            </div>
          </>
        )}
        {ftpDeliveryEnabled && (
          <Link
            className="drop-item"
            href="/ftp"
            style={{ marginTop: "10px", paddingLeft: "0" }}
          >
            <svg
              viewBox="0 0 24 24"
              fill="none"
              strokeWidth="1.8"
              strokeLinecap="round"
              strokeLinejoin="round"
            >
              <circle cx="12" cy="12" r="3" />
              <path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 1 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 1 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 1 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 1 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z" />
            </svg>
            Delivery settings (FTP) →
          </Link>
        )}
      </div>

      <div className="rail-card" id="wireFiltersCard" hidden={tab !== "wire"}>
        <div className="rail-title">Filters</div>
        <div className="filter-group">
          <label className="filter-label" htmlFor="fDate">
            Published
          </label>
          <select
            className="select-input"
            id="fDate"
            value={filterDate}
            onChange={(e) => onFilterDateChange(e.target.value)}
          >
            <option value="all">Any time</option>
            <option value="60">Last hour</option>
            <option value="360">Last 6 hours</option>
            <option value="1440">Last 24 hours</option>
          </select>
        </div>
        <div className="filter-group">
          <label className="filter-label" htmlFor="fMedia">
            Media
          </label>
          <select
            className="select-input"
            id="fMedia"
            value={filterMedia}
            onChange={(e) => onFilterMediaChange(e.target.value)}
          >
            <option value="all">All stories</option>
            <option value="photo">With photos</option>
            <option value="video">With video</option>
            <option value="text">Text only</option>
          </select>
        </div>
        <div className="filter-group">
          <label className="check-line">
            <input
              type="checkbox"
              id="fExclusive"
              checked={filterExclusive}
              onChange={(e) => onFilterExclusiveChange(e.target.checked)}
            />
            Exclusive to {clientInfo?.name || "your desk"} only
          </label>
        </div>
        <button
          className="clear-filters"
          id="clearFilters"
          type="button"
          onClick={onResetFilters}
        >
          Clear all filters
        </button>
      </div>

      {savedSearches.length > 0 && (
        <div className="rail-card" id="savedSearchesCard" hidden={tab !== "wire"}>
          <div className="rail-title">Saved searches</div>
          {savedSearches.map((item) => (
            <button
              key={item.q}
              type="button"
              className="saved-item"
              data-q={item.q}
              onClick={() => onSelectSavedSearch(item.q)}
            >
              <span className="term">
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
                <span>{item.name}</span>
              </span>
            </button>
          ))}
        </div>
      )}

      <div className="rail-card" id="downloads">
        <div className="rail-title">My recent downloads</div>
        {recentDownloads.length === 0 ? (
          <p className="text-xs text-[#7c7f8c] py-1">No downloads yet in this session.</p>
        ) : (
          recentDownloads.map((d, i) => (
            <div className="dl-item" key={`${d.label}-${i}`}>
              <svg
                viewBox="0 0 24 24"
                fill="none"
                strokeWidth="1.8"
                strokeLinecap="round"
                strokeLinejoin="round"
              >
                <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z" />
                <polyline points="14 2 14 8 20 8" />
              </svg>
              <span className="dl-name">{d.label}</span>
              <span className="dl-time">{d.time}</span>
            </div>
          ))
        )}
      </div>
    </aside>
  );
}
