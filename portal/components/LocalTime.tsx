"use client";

import { useSyncExternalStore } from "react";

const emptySubscribe = () => () => {};

export default function LocalTime({
  value,
  fallback = "",
  locale,
}: {
  value: string | null | undefined;
  fallback?: string;
  locale?: string;
}) {
  const isClient = useSyncExternalStore(emptySubscribe, () => true, () => false);

  let text = fallback;
  if (isClient && value) {
    const d = new Date(value);
    const tz = Intl.DateTimeFormat().resolvedOptions().timeZone || "UTC";
    const loc = locale ?? "en-US";
    const local = d.toLocaleString(loc, { timeZone: tz, hour12: true });
    const dhaka = d.toLocaleTimeString(loc, { timeZone: "Asia/Dhaka", hour: "numeric", minute: "2-digit", hour12: true });
    text = `${local} · Dhaka ${dhaka}`;
  }

  return (
    <span suppressHydrationWarning data-testid="local-time">
      {text}
    </span>
  );
}
