"use client";

import React, { useCallback, useEffect, useRef, useState } from "react";
import {
  clearApiKey,
  clearPortalToken,
  combinedAuthHeaders,
  getApiKey,
  getPortalToken,
  setApiKey,
  setPortalToken,
} from "../lib/auth";
import { downloadMedia } from "../lib/download";
import { createEcho } from "../lib/echo";
import { GRADS, saveBlob, storyPlain, wordDoc, xmlBundle } from "../lib/format";
import { CLIENT_INFO } from "../lib/mockData";
import ForgotPasswordModal from "../components/ForgotPasswordModal";
import LoginModal from "../components/LoginModal";
import AssetDetailModal from "../components/portal/AssetDetailModal";
import LightboxModal from "../components/portal/LightboxModal";
import MediaLibraryTab from "../components/portal/MediaLibraryTab";
import PhotosTab from "../components/portal/PhotosTab";
import PortalAuthGate from "../components/portal/PortalAuthGate";
import PortalMasthead from "../components/portal/PortalMasthead";
import PortalSidebar from "../components/portal/PortalSidebar";
import WireFeedTab from "../components/portal/WireFeedTab";
import type {
  ClientContext,
  LightboxItem,
  LightboxState,
  MediaLibraryItem,
  PortalContextData,
  PortalLoginUserInfo,
  PortalTab,
  RecentDownload,
  SavedSearch,
  WireMedia,
  WireStory,
  WireViewMode,
} from "./types";

// COS-62: staff-only surfaces are reachable from the portal via env config —
// never hardcoded localhost defaults.
const ADMIN_URL =
  process.env.NEXT_PUBLIC_ADMIN_URL ??
  `${process.env.NEXT_PUBLIC_LARAVEL_URL ?? "http://localhost:8000"}/admin`;

const LARAVEL_BASE = process.env.NEXT_PUBLIC_LARAVEL_URL ?? "http://localhost:8000";

interface StoryPublishedEvent {
  public_id: string;
  category?: string;
  published_at?: string;
  is_breaking?: boolean;
  headline?: string;
  summary?: string;
}

interface FeedApiStory {
  public_id?: string;
  category?: string;
  language?: string;
  published_at?: string;
  status?: string;
  is_breaking?: boolean;
  has_video?: boolean;
  headline?: string;
  brief?: string;
  body_html?: string;
  tags?: string[];
  media?: WireMedia[];
}

interface FeedApiResponse {
  data?: FeedApiStory[];
  meta?: {
    current_page?: number;
    last_page?: number;
    total?: number;
  };
}

interface NotifApiResponse {
  unread_count?: number;
}

function isClientContext(info: PortalLoginUserInfo): info is ClientContext {
  return Boolean(info && "stories_quota" in info && "media_quota" in info);
}

export default function ClientPortal() {
  // ===== Master State =====
  const [clientInfo, setClientInfo] = useState<ClientContext | null>(null);
  const [savedSearches, setSavedSearches] = useState<SavedSearch[]>([]);
  const [recentDownloads, setRecentDownloads] = useState<RecentDownload[]>([]);
  const [ftpDeliveryEnabled, setFtpDeliveryEnabled] = useState<boolean>(false);
  const [authChecking, setAuthChecking] = useState<boolean>(true);
  const [unreadNotifCount, setUnreadNotifCount] = useState<number>(0);
  const [showLogin, setShowLogin] = useState<boolean>(false);
  const [showForgotPassword, setShowForgotPassword] = useState<boolean>(false);
  const [stories, setStories] = useState<WireStory[]>([]);
  const [pendingNew, setPendingNew] = useState<WireStory[]>([]);
  const [freshIds, setFreshIds] = useState<Set<number | string>>(new Set());
  const [wsStatus, setWsStatus] = useState<"connecting" | "connected" | "disconnected">(
    "connecting"
  );

  // Navigation & View State
  const [tab, setTab] = useState<PortalTab>("wire");
  const [wireView, setWireView] = useState<WireViewMode>("cards");
  const [railHidden, setRailHidden] = useState<boolean>(true);

  // Shared Wire Filters & Pagination
  const [searchQuery, setSearchQuery] = useState<string>("");
  const [selectedCat, setSelectedCat] = useState<string>("All");
  const [filterDate, setFilterDate] = useState<string>("all");
  const [filterMedia, setFilterMedia] = useState<string>("all");
  const [filterExclusive, setFilterExclusive] = useState<boolean>(false);
  const [sortOrder, setSortOrder] = useState<"new" | "old">("new");
  const [currentPage, setCurrentPage] = useState<number>(1);
  const [totalPages, setTotalPages] = useState<number>(1);
  const [totalStories, setTotalStories] = useState<number>(0);
  const [perPage, setPerPage] = useState<number>(20);
  const [loadingFeed, setLoadingFeed] = useState<boolean>(false);

  // Cross-tab Media Library search query (set from UNB Photos Collections cards)
  const [mlSearch, setMlSearch] = useState<string>("");

  // Session Quotas & Balances
  const [mediaQuotaUsedDelta, setMediaQuotaUsedDelta] = useState<number>(0);
  const [apCredits, setApCredits] = useState<number>(20);
  const activeQuotaSource = clientInfo || CLIENT_INFO;
  const mediaQuota = Math.max(
    0,
    (activeQuotaSource.media_quota ?? 0) -
      (activeQuotaSource.media_used ?? 0) -
      mediaQuotaUsedDelta
  );

  // Modals & Overlays
  const [activeAsset, setActiveAsset] = useState<MediaLibraryItem | null>(null);
  const [lightbox, setLightbox] = useState<LightboxState>({
    open: false,
    items: [],
    index: 0,
  });

  // Button Flash States
  const [flashStates, setFlashStates] = useState<Record<string, string>>({});

  // M15-SCALE-005: feed lists are brief-only — lazy-fetch the full body on first expand
  const storyBodyCache = useRef<Map<string, string>>(new Map());
  const ensureStoryBody = useCallback(async (s: WireStory) => {
    if (storyBodyCache.current.has(s.public_id)) return;
    storyBodyCache.current.set(s.public_id, "");
    try {
      const res = await fetch(`${LARAVEL_BASE}/api/v1/portal/story/${s.public_id}`, {
        headers: { ...combinedAuthHeaders() },
      });
      if (res.ok) {
        const j = (await res.json()) as { data?: { body_html?: string } };
        const body = j?.data?.body_html ?? "";
        storyBodyCache.current.set(s.public_id, body);
        setStories((prev) =>
          prev.map((st) => (st.public_id === s.public_id ? { ...st, body_html: body } : st))
        );
      }
    } catch {
      // keep the brief fallback
    }
  }, []);

  const flash = useCallback((btnKey: string, text: string) => {
    setFlashStates((prev) => ({ ...prev, [btnKey]: text }));
    setTimeout(() => {
      setFlashStates((prev) => {
        const next = { ...prev };
        delete next[btnKey];
        return next;
      });
    }, 1500);
  }, []);

  const consumeMediaQuota = useCallback((count: number) => {
    if (count > 0) {
      setMediaQuotaUsedDelta((d) => d + count);
    }
  }, []);

  const consumeApCredit = useCallback(() => {
    setApCredits((c) => Math.max(0, c - 1));
  }, []);

  const closeAssetModal = useCallback(() => setActiveAsset(null), []);
  const closeLightbox = useCallback(
    () => setLightbox((l) => ({ ...l, open: false })),
    []
  );
  const prevLightbox = useCallback(
    () =>
      setLightbox((l) => ({
        ...l,
        index: (l.index - 1 + l.items.length) % l.items.length,
      })),
    []
  );
  const nextLightbox = useCallback(
    () =>
      setLightbox((l) => ({
        ...l,
        index: (l.index + 1) % l.items.length,
      })),
    []
  );

  // ===== Auth Handlers =====
  const handleLoginSuccess = useCallback(
    async (key: string, info: PortalLoginUserInfo, authType: "portal" | "apikey") => {
      setMediaQuotaUsedDelta(0);
      if (authType === "portal") {
        setPortalToken(key);
        const portalUser = info && !isClientContext(info) ? info : null;
        setClientInfo({
          name: portalUser?.client?.name || "Media Partner",
          initials: portalUser?.client?.initials || "MP",
          tier: "Client",
          renews_at: "-",
          stories_quota: 0,
          stories_used: 0,
          media_quota: 0,
          media_used: 0,
          userName: portalUser?.name || "",
          userEmail: portalUser?.email || "",
        });

        try {
          const ctxRes = await fetch(`${LARAVEL_BASE}/api/v1/portal/context`, {
            headers: { Authorization: `Bearer ${key}` },
          });
          if (ctxRes.ok) {
            const ctxData = (await ctxRes.json()) as Partial<PortalContextData>;
            if (ctxData?.client) {
              setClientInfo(ctxData.client);
            }
            if (Array.isArray(ctxData?.saved_searches)) {
              setSavedSearches(ctxData.saved_searches);
            }
            setFtpDeliveryEnabled(Boolean(ctxData?.features?.ftp_delivery));
          }
        } catch {
          // keep fallback clientInfo
        }

        try {
          const notifRes = await fetch(
            `${LARAVEL_BASE}/api/v1/portal/notifications?filter=unread`,
            {
              headers: { Authorization: `Bearer ${key}` },
            }
          );
          if (notifRes.ok) {
            const notifData = (await notifRes.json()) as NotifApiResponse;
            if (typeof notifData?.unread_count === "number") {
              setUnreadNotifCount(notifData.unread_count);
            }
          }
        } catch {
          // ignore notification badge error
        }
      } else {
        setApiKey(key);
        if (isClientContext(info)) {
          setClientInfo(info);
        }
      }
      setShowLogin(false);
    },
    []
  );

  const handleLogout = useCallback(async () => {
    const portalToken = getPortalToken();
    if (portalToken) {
      try {
        await fetch(`${LARAVEL_BASE}/api/v1/portal/logout`, {
          method: "POST",
          headers: {
            Authorization: `Bearer ${portalToken}`,
            Accept: "application/json",
          },
        });
      } catch {
        // proceed with local logout
      }
    }
    clearPortalToken();
    clearApiKey();
    setClientInfo(null);
    setStories([]);
    setTotalStories(0);
    setTotalPages(1);
    setCurrentPage(1);
    setSavedSearches([]);
    setRecentDownloads([]);
    setPendingNew([]);
    setFreshIds(new Set());
    setUnreadNotifCount(0);
    setMediaQuotaUsedDelta(0);
    setFtpDeliveryEnabled(false);
    setShowLogin(false);
  }, []);

  // ===== Auth Hydration =====
  useEffect(() => {
    let active = true;
    const portalToken = getPortalToken();
    const apiKey = getApiKey();

    if (portalToken) {
      fetch(`${LARAVEL_BASE}/api/v1/portal/context`, {
        headers: { Authorization: `Bearer ${portalToken}` },
      })
        .then((res) => (res.ok ? (res.json() as Promise<Partial<PortalContextData>>) : null))
        .then((data) => {
          if (!active) return;
          if (data?.client) {
            setClientInfo(data.client);
            if (Array.isArray(data.saved_searches)) setSavedSearches(data.saved_searches);
            setFtpDeliveryEnabled(Boolean(data.features?.ftp_delivery));
          } else {
            clearPortalToken();
          }
        })
        .catch(() => {})
        .finally(() => {
          if (active) setAuthChecking(false);
        });

      fetch(`${LARAVEL_BASE}/api/v1/portal/notifications?filter=unread`, {
        headers: { Authorization: `Bearer ${portalToken}` },
      })
        .then((res) => (res.ok ? (res.json() as Promise<NotifApiResponse>) : null))
        .then((data) => {
          if (active && typeof data?.unread_count === "number") {
            setUnreadNotifCount(data.unread_count);
          }
        })
        .catch(() => {});
    } else if (apiKey) {
      fetch(`${LARAVEL_BASE}/api/v1/portal/context`, {
        headers: { "X-API-Key": apiKey },
      })
        .then((res) => (res.ok ? (res.json() as Promise<Partial<PortalContextData>>) : null))
        .then((data) => {
          if (!active) return;
          if (data?.client) {
            setClientInfo(data.client);
            if (Array.isArray(data.saved_searches)) setSavedSearches(data.saved_searches);
            setFtpDeliveryEnabled(Boolean(data.features?.ftp_delivery));
          } else {
            clearApiKey();
          }
        })
        .catch(() => {})
        .finally(() => {
          if (active) setAuthChecking(false);
        });
    } else {
      Promise.resolve().then(() => {
        if (active) setAuthChecking(false);
      });
    }

    return () => {
      active = false;
    };
  }, []);

  // ===== WebSocket New Live Stories =====
  useEffect(() => {
    const echo = createEcho();
    if (echo) {
      echo.connector.pusher.connection.bind("state_change", (states: { current?: string }) => {
        if (states.current === "connected") setWsStatus("connected");
        else if (states.current === "connecting") setWsStatus("connecting");
        else setWsStatus("disconnected");
      });

      echo.channel("wire.en").listen("StoryPublished", (e: StoryPublishedEvent) => {
        const story: WireStory = {
          id: e.public_id,
          public_id: e.public_id,
          mins: 0,
          category: e.category || "Bangladesh",
          language: "en",
          published_at: e.published_at || new Date().toISOString(),
          status: "published",
          is_breaking: Boolean(e.is_breaking),
          ex: null,
          has_video: false,
          headline: e.headline || "",
          brief: e.summary || "",
          body_html: `<p>${e.summary || ""}</p>`,
          tags: ["news", "unb"],
          caps: [],
        };
        setPendingNew((prev) => [story, ...prev]);
      });
    }
    return () => echo?.disconnect();
  }, []);

  // ===== Fetch live stories from Laravel backend (Hydration, Pagination & Full Search) =====
  useEffect(() => {
    if (!clientInfo) return;

    const params = new URLSearchParams();
    params.set("page", String(currentPage));
    params.set("limit", String(perPage));

    if (selectedCat && selectedCat !== "All") {
      params.set("category", selectedCat);
    }
    const q = searchQuery.trim();
    if (q) {
      params.set("search", q);
    }
    if (filterDate && filterDate !== "all") {
      params.set("since_minutes", filterDate);
    }
    if (filterMedia && filterMedia !== "all") {
      params.set("media", filterMedia);
    }
    if (sortOrder === "old") {
      params.set("sort", "old");
    }

    const controller = new AbortController();
    const timer = setTimeout(() => {
      setLoadingFeed(true);
      fetch(`${LARAVEL_BASE}/api/v1/portal/feed?${params.toString()}`, {
        headers: { ...combinedAuthHeaders() },
        signal: controller.signal,
      })
        .then((res) => (res.ok ? (res.json() as Promise<FeedApiResponse>) : null))
        .then((data) => {
          if (controller.signal.aborted) return;
          if (data && Array.isArray(data.data)) {
            const liveStories: WireStory[] = data.data.map((item, idx) => ({
              id: item.public_id || `live_${idx}`,
              public_id: item.public_id || `live_${idx}`,
              mins: 5,
              category: item.category || "Bangladesh",
              language: item.language || "en",
              published_at: item.published_at || new Date().toISOString(),
              status: item.status || "published",
              is_breaking: Boolean(item.is_breaking),
              ex: null,
              has_video: Boolean(item.has_video),
              headline: item.headline || "",
              brief: item.brief || "",
              body_html: item.body_html || `<p>${item.brief || ""}</p>`,
              tags: item.tags || ["news", "unb"],
              caps: (item.media || []).map((m) => m.caption || "UNB Photo"),
              media: Array.isArray(item.media) ? item.media : [],
            }));

            setStories(liveStories);

            if (data.meta) {
              setCurrentPage(data.meta.current_page || 1);
              setTotalPages(data.meta.last_page || 1);
              setTotalStories(data.meta.total ?? liveStories.length);
            } else {
              setTotalStories(liveStories.length);
              setTotalPages(1);
            }
          }
        })
        .catch((err: unknown) => {
          if (!(err instanceof Error && err.name === "AbortError")) {
            setStories([]);
          }
        })
        .finally(() => {
          if (!controller.signal.aborted) setLoadingFeed(false);
        });
    }, 250);

    return () => {
      clearTimeout(timer);
      controller.abort();
    };
  }, [clientInfo, currentPage, perPage, selectedCat, searchQuery, filterDate, filterMedia, sortOrder]);

  // ===== Shared Story & Navigation Helpers =====
  const trackDownload = useCallback((label: string) => {
    setRecentDownloads((prev) => [{ label, time: "Just now" }, ...prev].slice(0, 6));
  }, []);

  const copyStory = useCallback(
    (s: WireStory, key: string) => {
      const txt = storyPlain(s);
      if (navigator.clipboard?.writeText) {
        navigator.clipboard.writeText(txt).catch(() => {});
      }
      flash(key, "Copied");
    },
    [flash]
  );

  const downloadWordSingle = useCallback(
    (s: WireStory, key: string) => {
      saveBlob(wordDoc([s]), `unb-${s.id}.doc`, "application/msword");
      trackDownload(`${s.headline.slice(0, 34)}… (Word)`);
      flash(key, "Saved");
    },
    [trackDownload, flash]
  );

  const downloadXmlSingle = useCallback(
    (s: WireStory, key: string) => {
      saveBlob(xmlBundle([s]), `unb-${s.id}.xml`, "application/xml");
      trackDownload(`${s.headline.slice(0, 34)}… (XML)`);
      flash(key, "Saved");
    },
    [trackDownload, flash]
  );

  const downloadPhotoZip = useCallback(
    async (s: WireStory, key: string) => {
      flash(key, "Downloading…");
      try {
        const items = s.media ?? [];
        if (items.length === 0) {
          flash(key, "No photos");
          return;
        }
        for (const m of items) {
          if (m.public_id) {
            await downloadMedia(m.public_id, "original");
          }
        }
        trackDownload(`${s.headline.slice(0, 28)}… (Photos, ${items.length})`);
        flash(key, "Saved");
      } catch {
        flash(key, "Failed");
      }
    },
    [trackDownload, flash]
  );

  const openLightboxForStory = useCallback((s: WireStory, startIndex: number | "video") => {
    const items: LightboxItem[] = s.caps.map((c, i) => ({
      type: "photo",
      grad: GRADS[((typeof s.id === "number" ? s.id : 1) + i) % 8],
      cap: c,
      i,
    }));
    if (s.has_video) {
      items.push({
        type: "video",
        grad: GRADS[((typeof s.id === "number" ? s.id : 1) + 5) % 8],
        cap: "Video clip · 01:12 — UNB video",
      });
    }
    if (!items.length) return;
    const idx = startIndex === "video" ? items.length - 1 : startIndex;
    setLightbox({
      open: true,
      storyId: s.id,
      items,
      index: idx,
    });
  }, []);

  const goStorySearch = useCallback((kw: string) => {
    setTab("wire");
    setSearchQuery(kw);
    window.scrollTo({ top: 0, behavior: "smooth" });
  }, []);

  const goLibrarySearch = useCallback((kw: string) => {
    setTab("packs");
    setMlSearch(kw.toLowerCase());
  }, []);

  const handleLoadNewStories = useCallback(() => {
    const freshSet = new Set(pendingNew.map((s) => s.id));
    setStories((prev) => [...pendingNew, ...prev]);
    setFreshIds(freshSet);
    setPendingNew([]);
    window.scrollTo({ top: 0, behavior: "smooth" });
  }, [pendingNew]);

  const resetAllFilters = useCallback(() => {
    setFilterDate("all");
    setFilterMedia("all");
    setFilterExclusive(false);
    setSelectedCat("All");
    setSearchQuery("");
    setSortOrder("new");
    setCurrentPage(1);
  }, []);

  return (
    <>
      <PortalMasthead
        clientInfo={clientInfo}
        mediaQuota={mediaQuota}
        unreadNotifCount={unreadNotifCount}
        ftpDeliveryEnabled={ftpDeliveryEnabled}
        adminUrl={ADMIN_URL}
        onLogout={handleLogout}
      />

      {authChecking ? (
        <main className="min-h-[70vh] flex items-center justify-center">
          <div className="flex flex-col items-center gap-3">
            <div className="w-8 h-8 border-2 border-[#16204a] border-t-transparent rounded-full animate-spin" />
            <span className="text-xs text-[#7c7f8c] font-medium">Authenticating wire access…</span>
          </div>
        </main>
      ) : !clientInfo ? (
        <PortalAuthGate
          onLoginSuccess={handleLoginSuccess}
          onFtpDeliveryFlag={setFtpDeliveryEnabled}
          onOpenForgotPassword={() => setShowForgotPassword(true)}
        />
      ) : (
        <div className={`page ${railHidden ? "rail-hidden" : ""}`}>
          <PortalSidebar
            tab={tab}
            clientInfo={clientInfo}
            mediaQuota={mediaQuota}
            ftpDeliveryEnabled={ftpDeliveryEnabled}
            filterDate={filterDate}
            onFilterDateChange={setFilterDate}
            filterMedia={filterMedia}
            onFilterMediaChange={setFilterMedia}
            filterExclusive={filterExclusive}
            onFilterExclusiveChange={setFilterExclusive}
            onResetFilters={resetAllFilters}
            savedSearches={savedSearches}
            onSelectSavedSearch={setSearchQuery}
            recentDownloads={recentDownloads}
          />

          <main>
            <div className="feed-top">
              <button
                className={`rail-toggle ${!railHidden ? "active" : ""}`}
                id="railToggle"
                type="button"
                title={railHidden ? "Show account & filters" : "Hide account & filters"}
                onClick={() => setRailHidden((h) => !h)}
              >
                <svg
                  viewBox="0 0 24 24"
                  fill="none"
                  strokeWidth="1.8"
                  strokeLinecap="round"
                  strokeLinejoin="round"
                >
                  <rect x="3" y="3" width="18" height="18" rx="2" />
                  <line x1="9" y1="3" x2="9" y2="21" />
                </svg>
              </button>

              <div className="feed-tabs">
                <button
                  className={`feed-tab ${tab === "wire" ? "active" : ""}`}
                  type="button"
                  data-tab="wire"
                  onClick={() => setTab("wire")}
                >
                  News wire
                </button>
                <button
                  className={`feed-tab ${tab === "packs" ? "active" : ""}`}
                  type="button"
                  data-tab="packs"
                  onClick={() => setTab("packs")}
                >
                  Media library
                </button>
                <button
                  className={`feed-tab ${tab === "photos" ? "active" : ""}`}
                  type="button"
                  data-tab="photos"
                  onClick={() => setTab("photos")}
                >
                  UNB Photos
                </button>
              </div>

              <span
                className="live-note"
                id="liveNote"
                style={{ visibility: tab === "wire" ? "visible" : "hidden" }}
              >
                <span
                  className="live-dot"
                  style={{
                    backgroundColor:
                      wsStatus === "connected"
                        ? "#10b981"
                        : wsStatus === "connecting"
                        ? "#f59e0b"
                        : "#ef4444",
                  }}
                />
                {wsStatus === "connected"
                  ? "Live — connected"
                  : wsStatus === "connecting"
                  ? "Live — connecting..."
                  : "Live — disconnected"}
              </span>

              <span className="spacer" />

              <div
                className="view-switch"
                id="viewSwitch"
                style={{ display: tab === "wire" ? "flex" : "none" }}
              >
                <button
                  className={`view-btn ${wireView === "cards" ? "active" : ""}`}
                  type="button"
                  data-view="cards"
                  title="Card view — full context"
                  onClick={() => setWireView("cards")}
                >
                  <svg viewBox="0 0 24 24" fill="none" strokeWidth="2" strokeLinecap="round">
                    <rect x="3" y="3" width="18" height="7" rx="1.5" />
                    <rect x="3" y="14" width="18" height="7" rx="1.5" />
                  </svg>
                  Cards
                </button>
                <button
                  className={`view-btn ${wireView === "grid" ? "active" : ""}`}
                  type="button"
                  data-view="grid"
                  title="Grid view — visual scan"
                  onClick={() => setWireView("grid")}
                >
                  <svg viewBox="0 0 24 24" fill="none" strokeWidth="2" strokeLinecap="round">
                    <rect x="3" y="3" width="8" height="8" rx="1.5" />
                    <rect x="13" y="3" width="8" height="8" rx="1.5" />
                    <rect x="3" y="13" width="8" height="8" rx="1.5" />
                    <rect x="13" y="13" width="8" height="8" rx="1.5" />
                  </svg>
                  Grid
                </button>
                <button
                  className={`view-btn ${wireView === "table" ? "active" : ""}`}
                  type="button"
                  data-view="table"
                  title="Table view — dense terminal"
                  onClick={() => setWireView("table")}
                >
                  <svg viewBox="0 0 24 24" fill="none" strokeWidth="2" strokeLinecap="round">
                    <rect x="3" y="4" width="18" height="16" rx="2" />
                    <line x1="3" y1="10" x2="21" y2="10" />
                    <line x1="3" y1="15" x2="21" y2="15" />
                  </svg>
                  Table
                </button>
              </div>

              <div
                className="sort-wrap"
                id="sortWrap"
                style={{ display: tab === "wire" ? "flex" : "none" }}
              >
                Sort
                <select
                  className="select-input"
                  id="sortSel"
                  value={sortOrder}
                  onChange={(e) => setSortOrder(e.target.value as "new" | "old")}
                >
                  <option value="new">Latest first</option>
                  <option value="old">Oldest first</option>
                </select>
              </div>
            </div>

            <WireFeedTab
              isActive={tab === "wire"}
              hasModalOpen={lightbox.open || Boolean(activeAsset)}
              clientInfo={clientInfo}
              stories={stories}
              pendingNewCount={pendingNew.length}
              freshIds={freshIds}
              wireView={wireView}
              searchQuery={searchQuery}
              onSearchQueryChange={setSearchQuery}
              selectedCat={selectedCat}
              onSelectCat={setSelectedCat}
              filterDate={filterDate}
              filterMedia={filterMedia}
              filterExclusive={filterExclusive}
              sortOrder={sortOrder}
              onSortOrderChange={setSortOrder}
              currentPage={currentPage}
              totalPages={totalPages}
              totalStories={totalStories}
              perPage={perPage}
              onPageChange={setCurrentPage}
              onPerPageChange={setPerPage}
              loadingFeed={loadingFeed}
              flashStates={flashStates}
              onFlash={flash}
              onLoadNewStories={handleLoadNewStories}
              onResetFilters={resetAllFilters}
              ensureStoryBody={ensureStoryBody}
              onCopyStory={copyStory}
              onDownloadWord={downloadWordSingle}
              onDownloadXml={downloadXmlSingle}
              onDownloadPhotoZip={downloadPhotoZip}
              onOpenLightbox={openLightboxForStory}
            />

            <MediaLibraryTab
              isActive={tab === "packs"}
              stories={stories}
              mlSearch={mlSearch}
              onMlSearchChange={setMlSearch}
              flashStates={flashStates}
              onFlash={flash}
              onSelectAsset={setActiveAsset}
              onConsumeMediaQuota={consumeMediaQuota}
            />

            <PhotosTab
              isActive={tab === "photos"}
              mediaQuota={mediaQuota}
              flashStates={flashStates}
              onFlash={flash}
              onConsumeMediaQuota={consumeMediaQuota}
              onOpenLightbox={setLightbox}
              onGoStorySearch={goStorySearch}
              onGoLibrarySearch={goLibrarySearch}
            />
          </main>
        </div>
      )}

      <AssetDetailModal
        asset={activeAsset}
        suppressEscape={lightbox.open}
        mediaQuota={mediaQuota}
        apCredits={apCredits}
        flashStates={flashStates}
        onFlash={flash}
        onClose={closeAssetModal}
        onConsumeMediaQuota={consumeMediaQuota}
        onConsumeApCredit={consumeApCredit}
      />

      <LightboxModal
        lightbox={lightbox}
        flashStates={flashStates}
        onFlash={flash}
        onClose={closeLightbox}
        onPrev={prevLightbox}
        onNext={nextLightbox}
      />

      <LoginModal
        isOpen={showLogin}
        onClose={() => setShowLogin(false)}
        onSuccess={handleLoginSuccess}
      />

      <ForgotPasswordModal
        isOpen={showForgotPassword}
        onClose={() => setShowForgotPassword(false)}
        onBackToLogin={() => {
          setShowForgotPassword(false);
          setShowLogin(true);
        }}
      />
    </>
  );
}
