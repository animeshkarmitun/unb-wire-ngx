"use client";

import React, { useEffect, useState } from "react";
import { downloadMedia } from "../../lib/download";
import type { MediaLibraryItem } from "../../app/types";

interface AssetDetailModalProps {
  asset: MediaLibraryItem | null;
  suppressEscape: boolean;
  mediaQuota: number;
  apCredits: number;
  flashStates: Record<string, string>;
  onFlash: (btnKey: string, text: string) => void;
  onClose: () => void;
  onConsumeMediaQuota: (count: number) => void;
  onConsumeApCredit: () => void;
}

export default function AssetDetailModal({
  asset,
  suppressEscape,
  mediaQuota,
  apCredits,
  flashStates,
  onFlash,
  onClose,
  onConsumeMediaQuota,
  onConsumeApCredit,
}: AssetDetailModalProps) {
  const [assetRes, setAssetRes] = useState<"web" | "print">("web");

  useEffect(() => {
    if (!asset || suppressEscape) return;
    function handleKeyDown(e: KeyboardEvent) {
      if (e.key === "Escape") {
        onClose();
      }
    }
    document.addEventListener("keydown", handleKeyDown);
    return () => document.removeEventListener("keydown", handleKeyDown);
  }, [asset, suppressEscape, onClose]);

  if (!asset) return null;

  return (
    <div
      className="am-overlay open"
      id="amOverlay"
      onClick={(e) => {
        if ((e.target as HTMLElement).id === "amOverlay") {
          onClose();
        }
      }}
    >
      <div className="am-modal">
        <div className="am-grid">
          <div className={`am-img ${asset.grad}`} id="amImg">
            {asset.type === "video" ? (
              <svg
                className="big"
                viewBox="0 0 24 24"
                fill="rgba(255,255,255,0.9)"
                stroke="none"
              >
                <polygon points="7 4 20 12 7 20 7 4" />
              </svg>
            ) : (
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
            )}
          </div>

          <div className="am-info">
            <div
              style={{
                display: "flex",
                justifyContent: "space-between",
                alignItems: "flex-start",
                gap: "12px",
              }}
            >
              <div className="am-title" id="amCap">
                {asset.cap}
              </div>
              <button
                className="am-close"
                id="amClose"
                type="button"
                title="Close (Esc)"
                onClick={onClose}
              >
                ✕
              </button>
            </div>

            <div className="am-credit-row">
              <span className="am-credit" id="amCredit">
                {asset.credit}
              </span>
              <button
                className="credit-copy"
                id="amCopyCredit"
                type="button"
                onClick={() => {
                  navigator.clipboard
                    ?.writeText(`${asset.credit} — ${asset.by}`)
                    .catch(() => {});
                  onFlash("copyCredit", "✓ Copied");
                }}
              >
                {flashStates["copyCredit"] || "Copy credit line"}
              </button>
            </div>

            <div className="am-kv" id="amKv">
              <span className="k">Photographer</span>
              <span className="v">{asset.by}</span>
              <span className="k">Source</span>
              <span className="v">
                {asset.src === "ap" ? "Associated Press (via UNB)" : "UNB staff"}
              </span>
              <span className="k">Date</span>
              <span className="v">{asset.date}</span>
              <span className="k">Location</span>
              <span className="v">{asset.loc}</span>
              <span className="k">Size</span>
              <span className="v">{asset.dim}</span>
              <span className="k">Category</span>
              <span className="v">{asset.cat}</span>
            </div>

            <div className="am-terms" id="amTerms">
              {asset.src === "ap" ? (
                <b>
                  AP license: Editorial use only · Credit line mandatory · Single publication · No
                  archival beyond 30 days · Not for advertising
                </b>
              ) : (
                <b>
                  UNB license: Editorial use · Credit line required · Unlimited archival while
                  subscription is active
                </b>
              )}
            </div>

            <div className="am-dl-box" id="amDlBox">
              {asset.ent === "lock" ? (
                <div className="am-lockbox">
                  🔒 <b>Part of the AP World photo pack</b> — not in your current subscription. Ask
                  UNB to enable it, or buy it as an add-on.
                  <button
                    className="mbtn amber"
                    id="amUpgrade"
                    type="button"
                    onClick={(e) => {
                      (e.target as HTMLElement).textContent = "✓ Request sent to UNB sales";
                    }}
                  >
                    Request AP World pack
                  </button>
                </div>
              ) : asset.ent === "emb" ? (
                <div className="am-lockbox blue">
                  ⏱ <b>Embargoed by AP</b> — available in <b>2h 14m</b> (today 6:00 PM Dhaka time).
                  It will appear in your library automatically.
                  <button
                    className="mbtn navy"
                    id="amNotify"
                    type="button"
                    onClick={(e) => {
                      (e.target as HTMLElement).textContent = "✓ You will be emailed";
                    }}
                  >
                    Notify me when available
                  </button>
                </div>
              ) : (
                <>
                  {asset.ent === "ex" && (
                    <div className="quota-note" style={{ color: "#b7791f" }}>
                      <b>★ Exclusive to Daily Star</b> — exclusive window ends tomorrow 6:00 PM,
                      then it opens to other clients.
                    </div>
                  )}
                  <div className="res-seg">
                    <button
                      type="button"
                      className={`res-opt ${assetRes === "web" ? "active" : ""}`}
                      onClick={() => setAssetRes("web")}
                    >
                      Web · 1200 px
                    </button>
                    <button
                      type="button"
                      className={`res-opt ${assetRes === "print" ? "active" : ""}`}
                      onClick={() => setAssetRes("print")}
                    >
                      Print · original
                    </button>
                  </div>

                  <div className="quota-note">
                    {asset.ent === "addon"
                      ? `ℹ Will use 1 of ${apCredits} remaining AP add-on credits this month`
                      : `ℹ Will use 1 of ${mediaQuota} remaining media downloads this month`}
                  </div>

                  <button
                    className="mbtn navy am-dl"
                    id="amDownload"
                    type="button"
                    onClick={async () => {
                      try {
                        await downloadMedia(asset.id, assetRes);
                        onFlash(
                          "amDl",
                          `✓ Downloaded (${assetRes === "web" ? "1200 px" : "original"})`
                        );
                        if (asset.ent === "addon") {
                          onConsumeApCredit();
                        } else {
                          onConsumeMediaQuota(1);
                        }
                      } catch {
                        onFlash("amDl", "Failed");
                      }
                    }}
                  >
                    {flashStates["amDl"] || `Download ${asset.type}`}
                  </button>
                </>
              )}
            </div>
          </div>
        </div>
      </div>
    </div>
  );
}
