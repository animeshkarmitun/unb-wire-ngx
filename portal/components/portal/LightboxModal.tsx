"use client";

import React, { useEffect } from "react";
import { downloadMedia } from "../../lib/download";
import type { LightboxState } from "../../app/types";
import MediaThumb from "./MediaThumb";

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
      role="dialog"
      aria-modal="true"
      aria-label="Media preview"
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
        aria-label="Close media preview"
        title="Close (Esc)"
        onClick={onClose}
      >
        ✕
      </button>
      {lightbox.items.length > 1 && (
        <button
          className="lb-nav prev"
          id="lbPrev"
          type="button"
          aria-label="Previous item"
          title="Previous"
          onClick={onPrev}
        >
          ‹
        </button>
      )}
      <div className="lb-stage">
        <div className={`lb-img ${currentItem.grad}`} id="lbImg">
          <MediaThumb
            src={currentItem.preview_url || currentItem.thumb_url}
            alt={currentItem.cap}
            isVideo={currentItem.type === "video"}
            className="w-full h-full object-contain bg-[#0f1730]"
            iconClassName="w-12 h-12"
          />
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
              if (!currentItem.publicId) {
                onFlash("lbDl", "Unavailable");
                return;
              }
              try {
                await downloadMedia(currentItem.publicId, "original");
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
      {lightbox.items.length > 1 && (
        <button
          className="lb-nav next"
          id="lbNext"
          type="button"
          aria-label="Next item"
          title="Next"
          onClick={onNext}
        >
          ›
        </button>
      )}
    </div>
  );
}
