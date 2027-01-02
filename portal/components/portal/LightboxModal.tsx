"use client";

import React, { useEffect } from "react";
import { downloadMedia } from "../../lib/download";
import type { LightboxState } from "../../app/types";

interface LightboxModalProps {
  lightbox: LightboxState;
  flashStates: Record<string, string>;
  onFlash: (btnKey: string, text: string) => void;
  onClose: () => void;
  onPrev: () => void;
  onNext: () => void;
}

export default function LightboxModal({
  lightbox,
  flashStates,
  onFlash,
  onClose,
  onPrev,
  onNext,
}: LightboxModalProps) {
  useEffect(() => {
    if (!lightbox.open) return;
    function handleKeyDown(e: KeyboardEvent) {
      if (e.key === "Escape") {
        onClose();
      } else if (e.key === "ArrowLeft") {
        onPrev();
      } else if (e.key === "ArrowRight") {
        onNext();
      }
    }
    document.addEventListener("keydown", handleKeyDown);
    return () => document.removeEventListener("keydown", handleKeyDown);
  }, [lightbox.open, onClose, onPrev, onNext]);

  if (!lightbox.open || lightbox.items.length === 0) return null;

  const currentItem = lightbox.items[lightbox.index];

  return (
    <div
      className="lb open"
      id="lightbox"
      onClick={(e) => {
        if ((e.target as HTMLElement).id === "lightbox") {
          onClose();
        }
      }}
    >
      <button
        className="lb-close"
        id="lbClose"
        type="button"
        title="Close (Esc)"
        onClick={onClose}
      >
        ✕
      </button>
      <button
        className="lb-nav prev"
        id="lbPrev"
        type="button"
        title="Previous"
        onClick={onPrev}
      >
        ‹
      </button>
      <div className="lb-stage">
        <div className={`lb-img ${currentItem.grad}`} id="lbImg">
          {currentItem.type === "video" ? (
            <svg viewBox="0 0 24 24" fill="rgba(255,255,255,0.9)" stroke="none">
              <polygon points="7 4 20 12 7 20 7 4" />
            </svg>
          ) : (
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
          )}
        </div>
        <div className="lb-cap" id="lbCap">
          {currentItem.cap}
        </div>
        <div className="lb-foot">
          <span className="lb-count" id="lbCount">
            {lightbox.index + 1} / {lightbox.items.length}
          </span>
          <button
            className="lb-dl"
            id="lbDl"
            type="button"
            onClick={async () => {
              try {
                await downloadMedia(currentItem.i || lightbox.index, "original");
                onFlash("lbDl", "Saved");
              } catch {
                onFlash("lbDl", "Failed");
              }
            }}
          >
            {flashStates["lbDl"] ||
              (currentItem.type === "video" ? "Download video" : "Download photo")}
          </button>
        </div>
      </div>
      <button
        className="lb-nav next"
        id="lbNext"
        type="button"
        title="Next"
        onClick={onNext}
      >
        ›
      </button>
    </div>
  );
}
