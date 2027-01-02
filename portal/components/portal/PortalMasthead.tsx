"use client";

import Link from "next/link";
import React, { useEffect, useRef, useState } from "react";
import type { ClientContext } from "../../app/types";

interface PortalMastheadProps {
  clientInfo: ClientContext | null;
  mediaQuota: number;
  unreadNotifCount: number;
  ftpDeliveryEnabled: boolean;
  isApiKeySession?: boolean;
  wsStatus?: "connecting" | "connected" | "disconnected";
  adminUrl: string;
  onOpenDownloads?: () => void;
  onLogout: () => Promise<void>;
}

export default function PortalMasthead({
  clientInfo,
  mediaQuota,
  unreadNotifCount,
  ftpDeliveryEnabled,
  isApiKeySession = false,
  wsStatus,
  adminUrl,
  onOpenDownloads,
  onLogout,
}: PortalMastheadProps) {
  const [clockText, setClockText] = useState<string>("Dhaka");
  const [userDropOpen, setUserDropOpen] = useState<boolean>(false);
  const userWrapRef = useRef<HTMLDivElement>(null);

  useEffect(() => {
    function updateClock() {
      const now = new Date();
      const tz = Intl.DateTimeFormat().resolvedOptions().timeZone || "UTC";
      const dhakaT = new Intl.DateTimeFormat("en-US", {
        timeZone: "Asia/Dhaka",
        hour: "numeric",
        minute: "2-digit",
        hour12: true,
      }).format(now);
      const d = new Intl.DateTimeFormat("en-GB", {
        timeZone: tz,
        weekday: "short",
        day: "numeric",
        month: "short",
      }).format(now);
      const t = new Intl.DateTimeFormat("en-US", {
        timeZone: tz,
        hour: "numeric",
        minute: "2-digit",
        hour12: true,
      }).format(now);
      setClockText(`${d} ${t} | Dhaka ${dhakaT}`);
    }
    const initTimer = setTimeout(updateClock, 0);
    const timer = setInterval(updateClock, 30000);
    return () => {
      clearTimeout(initTimer);
      clearInterval(timer);
    };
  }, []);

  useEffect(() => {
    function handleDocClick(e: MouseEvent) {
      if (userWrapRef.current && !userWrapRef.current.contains(e.target as Node)) {
        setUserDropOpen(false);
      }
    }
    function handleKeyDown(e: KeyboardEvent) {
      if (e.key === "Escape") {
        setUserDropOpen(false);
      }
    }
    document.addEventListener("click", handleDocClick);
    document.addEventListener("keydown", handleKeyDown);
    return () => {
      document.removeEventListener("click", handleDocClick);
      document.removeEventListener("keydown", handleKeyDown);
    };
  }, []);

  const dotColor =
    wsStatus === "connected"
      ? "#10b981"
      : wsStatus === "connecting"
      ? "#f59e0b"
      : wsStatus === "disconnected"
      ? "#ef4444"
      : undefined;

  return (
    <header className="masthead">
      <div className="mast-inner">
        <Link className="mast-brand" href="/">
          <div className="brand-mark">U</div>
          <div className="mast-name">
            UNB Wire<span>Client Portal</span>
          </div>
        </Link>

        <div className="mast-right">
          <div className="mast-clock">
            <span
              className="live-dot"
              style={dotColor ? { backgroundColor: dotColor } : undefined}
            />
            <span id="clockTime">{clockText}</span>
          </div>

          {clientInfo && !isApiKeySession && (
            <Link
              href="/notifications"
              className="notif-chip"
              id="portalNotifBtn"
              aria-label={
                unreadNotifCount > 0
                  ? `Notifications (${unreadNotifCount} unread)`
                  : "Notifications"
              }
              title="Notifications"
              style={{
                display: "inline-flex",
                alignItems: "center",
                justifyContent: "center",
                position: "relative",
                width: "34px",
                height: "34px",
                borderRadius: "8px",
                border: "1px solid #eceae5",
                background: "#fff",
                color: "#16204a",
                textDecoration: "none",
              }}
            >
              <svg
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                strokeWidth="1.8"
                strokeLinecap="round"
                strokeLinejoin="round"
                style={{ width: "17px", height: "17px" }}
              >
                <path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9" />
                <path d="M13.73 21a2 2 0 0 1-3.46 0" />
              </svg>
              {unreadNotifCount > 0 && (
                <span
                  id="portalNotifBadge"
                  style={{
                    position: "absolute",
                    top: "-4px",
                    right: "-4px",
                    backgroundColor: "#e5484d",
                    color: "#fff",
                    fontSize: "10px",
                    fontWeight: "bold",
                    borderRadius: "9999px",
                    minWidth: "16px",
                    height: "16px",
                    display: "flex",
                    alignItems: "center",
                    justifyContent: "center",
                    padding: "0 3px",
                    lineHeight: 1,
                  }}
                >
                  {unreadNotifCount > 99 ? "99+" : unreadNotifCount}
                </span>
              )}
            </Link>
          )}

          <div className="user-wrap" ref={userWrapRef}>
            {clientInfo ? (
              <>
                <button
                  className="user-chip"
                  id="userBtn"
                  type="button"
                  aria-expanded={userDropOpen}
                  aria-haspopup="menu"
                  onClick={() => setUserDropOpen((o) => !o)}
                >
                  <span className="user-avatar">{clientInfo.initials}</span>
                  <span className="user-meta">
                    <span className="user-name">{clientInfo.userName || clientInfo.name}</span>
                    <span className="user-role">
                      <b>■</b> {clientInfo.tier ? `${clientInfo.tier} subscriber` : "No active plan"}
                    </span>
                  </span>
                  <svg
                    viewBox="0 0 24 24"
                    fill="none"
                    strokeWidth="2"
                    strokeLinecap="round"
                    strokeLinejoin="round"
                  >
                    <polyline points="6 9 12 15 18 9" />
                  </svg>
                </button>

                <div className={`drop ${userDropOpen ? "open" : ""}`} id="userDrop">
                  <div className="drop-account">
                    <div className="drop-tier">
                      {clientInfo.tier
                        ? `★ ${clientInfo.tier}${clientInfo.renews_at ? ` · renews ${clientInfo.renews_at}` : ""}`
                        : "No active subscription"}
                    </div>
                    <div className="drop-quota">
                      <span>Wire</span>
                      <div className="dq-bar">
                        <span
                          style={{
                            width: `${
                              clientInfo.stories_quota > 0
                                ? Math.min(100, (clientInfo.stories_used / clientInfo.stories_quota) * 100).toFixed(0)
                                : 0
                            }%`,
                          }}
                        />
                      </div>
                      <b>
                        {clientInfo.stories_quota > 0
                          ? `${clientInfo.stories_used}/${clientInfo.stories_quota}`
                          : `${clientInfo.stories_used}/—`}
                      </b>
                    </div>
                    <div className="drop-quota">
                      <span>Media</span>
                      <div className="dq-bar">
                        <span
                          className="warm"
                          id="dqMediaFill"
                          style={{
                            width: `${
                              clientInfo.media_quota > 0
                                ? Math.min(
                                    100,
                                    (Math.max(0, clientInfo.media_quota - mediaQuota) / clientInfo.media_quota) * 100
                                  ).toFixed(0)
                                : 0
                            }%`,
                          }}
                        />
                      </div>
                      <b id="dqMedia">
                        {clientInfo.media_quota > 0
                          ? `${Math.max(0, clientInfo.media_quota - mediaQuota)}/${clientInfo.media_quota}`
                          : `${Math.max(0, clientInfo.media_quota - mediaQuota)}/—`}
                      </b>
                    </div>
                  </div>
                  <div className="drop-sep" />
                  {!isApiKeySession && (
                    <>
                      <Link
                        className="drop-item"
                        href="/notifications"
                        onClick={() => setUserDropOpen(false)}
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
                        <span>Notifications</span>
                        {unreadNotifCount > 0 && (
                          <span
                            style={{
                              marginLeft: "auto",
                              backgroundColor: "#e5484d",
                              color: "#fff",
                              fontSize: "10px",
                              fontWeight: "bold",
                              borderRadius: "9999px",
                              padding: "1px 6px",
                            }}
                          >
                            {unreadNotifCount}
                          </span>
                        )}
                      </Link>
                      <Link
                        className="drop-item"
                        href="/account"
                        onClick={() => setUserDropOpen(false)}
                      >
                        <svg
                          viewBox="0 0 24 24"
                          fill="none"
                          strokeWidth="1.8"
                          strokeLinecap="round"
                          strokeLinejoin="round"
                        >
                          <path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2" />
                          <circle cx="12" cy="7" r="4" />
                        </svg>
                        My Account
                      </Link>
                      {ftpDeliveryEnabled && (
                        <Link
                          className="drop-item"
                          href="/ftp"
                          onClick={() => setUserDropOpen(false)}
                        >
                          <svg
                            viewBox="0 0 24 24"
                            fill="none"
                            strokeWidth="1.8"
                            strokeLinecap="round"
                            strokeLinejoin="round"
                          >
                            <rect x="2" y="4" width="20" height="16" rx="2" />
                            <path d="M2 9h20" />
                            <circle cx="6" cy="6.5" r=".5" fill="currentColor" />
                          </svg>
                          FTP delivery
                        </Link>
                      )}
                    </>
                  )}
                  <button
                    type="button"
                    className="drop-item"
                    style={{
                      width: "100%",
                      textAlign: "left",
                      background: "none",
                      border: "none",
                      color: "inherit",
                      fontFamily: "inherit",
                    }}
                    onClick={() => {
                      setUserDropOpen(false);
                      onOpenDownloads?.();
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
                    My downloads
                  </button>
                  <a className="drop-item" href={adminUrl}>
                    <svg
                      viewBox="0 0 24 24"
                      fill="none"
                      strokeWidth="1.8"
                      strokeLinecap="round"
                      strokeLinejoin="round"
                    >
                      <path d="M21 2l-2 2m-7.61 7.61a5.5 5.5 0 1 1-7.778 7.778 5.5 5.5 0 0 1 7.777-7.777zm0 0L15.5 7.5m0 0l3 3L22 7l-3-3m-3.5 3.5L19 4" />
                    </svg>
                    Staff admin console
                  </a>
                  <div className="drop-sep" />
                  <button
                    className="drop-item"
                    style={{
                      width: "100%",
                      textAlign: "left",
                      background: "none",
                      border: "none",
                      cursor: "pointer",
                      padding: "8px 12px",
                      display: "flex",
                      alignItems: "center",
                      gap: "8px",
                      fontSize: "13px",
                      color: "inherit",
                    }}
                    onClick={async () => {
                      await onLogout();
                      setUserDropOpen(false);
                    }}
                  >
                    <svg
                      viewBox="0 0 24 24"
                      fill="none"
                      strokeWidth="1.8"
                      strokeLinecap="round"
                      strokeLinejoin="round"
                      style={{ width: "16px", height: "16px" }}
                    >
                      <path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4" />
                      <polyline points="16 17 21 12 16 7" />
                      <line x1="21" y1="12" x2="9" y2="12" />
                    </svg>
                    Log out
                  </button>
                </div>
              </>
            ) : null}
          </div>
        </div>
      </div>
    </header>
  );
}
