"use client";

import React, { useState } from "react";

interface MediaThumbProps {
  src?: string | null;
  alt: string;
  isVideo?: boolean;
  className?: string;
  iconClassName?: string;
}

export default function MediaThumb({
  src,
  alt,
  isVideo = false,
  className = "w-full h-full object-cover",
  iconClassName = "big",
}: MediaThumbProps) {
  const [failedSrc, setFailedSrc] = useState<string | null>(null);

  if (src && failedSrc !== src) {
    return (
      /* eslint-disable-next-line @next/next/no-img-element */
      <img
        src={src}
        alt={alt}
        loading="lazy"
        className={className}
        onError={() => setFailedSrc(src)}
      />
    );
  }

  if (isVideo) {
    return (
      <svg
        className={iconClassName}
        viewBox="0 0 24 24"
        fill="rgba(255,255,255,0.9)"
        stroke="none"
        aria-hidden="true"
      >
        <polygon points="7 4 20 12 7 20 7 4" />
      </svg>
    );
  }

  return (
    <svg
      className={iconClassName}
      viewBox="0 0 24 24"
      fill="none"
      strokeWidth="1.4"
      strokeLinecap="round"
      strokeLinejoin="round"
      aria-hidden="true"
    >
      <rect x="3" y="3" width="18" height="18" rx="2" />
      <circle cx="8.5" cy="8.5" r="1.5" />
      <polyline points="21 15 16 10 5 21" />
    </svg>
  );
}
