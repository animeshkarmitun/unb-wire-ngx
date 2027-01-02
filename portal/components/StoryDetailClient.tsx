"use client";

import Link from "next/link";
import { useEffect, useState } from "react";
import LocalTime from "./LocalTime";
import MediaThumb from "./portal/MediaThumb";
import { combinedAuthHeaders } from "../lib/auth";
import { LARAVEL_API_BASE } from "../lib/config";
import { downloadMedia } from "../lib/download";
import { saveBlob, storyPlain, wordDoc, xmlBundle } from "../lib/format";
import { storyLabels } from "../lib/labels";
import type { WireMedia, WireStory } from "../app/types";

interface StoryDetail {
  public_id: string;
  headline: string;
  sub_head?: string | null;
  brief?: string | null;
  body_html?: string | null;
  category?: string;
  language?: string;
  published_at?: string | null;
  is_breaking?: boolean;
  is_corrected?: boolean;
  corrected_at?: string | null;
  tags?: string[];
  caps?: string[];
  media?: WireMedia[];
}

function toWireStory(story: StoryDetail): WireStory {
  return {
    id: story.public_id,
    public_id: story.public_id,
    headline: story.headline,
    brief: story.brief ?? "",
    body_html: story.body_html ?? "",
    category: story.category ?? "General",
    language: story.language ?? "en",
    published_at: story.published_at ?? new Date().toISOString(),
    status: "published",
    is_breaking: Boolean(story.is_breaking),
    tags: story.tags ?? [],
    caps: story.caps ?? [],
  };
}

export default function StoryDetailClient({ id }: { id: string }) {
  const [story, setStory] = useState<StoryDetail | null>(null);
  const [state, setState] = useState<"loading" | "ready" | "auth_required" | "not_found">("loading");
  const [actionMsg, setActionMsg] = useState<string | null>(null);

  const flashMsg = (msg: string) => {
    setActionMsg(msg);
    setTimeout(() => setActionMsg(null), 2200);
  };

  useEffect(() => {
    const controller = new AbortController();

    async function load() {
      const headers = combinedAuthHeaders();
      if (Object.keys(headers).length === 0) {
        setState("auth_required");
        return;
      }

      try {
        const res = await fetch(`${LARAVEL_API_BASE}/api/v1/portal/story/${encodeURIComponent(id)}`, {
          headers,
          cache: "no-store",
          signal: controller.signal,
        });

        if (controller.signal.aborted) return;

        if (res.status === 401 || res.status === 403) {
          setState("auth_required");
          return;
        }
        if (!res.ok) {
          setState("not_found");
          return;
        }

        const j = await res.json();
        const data = j.data ?? j;
        if (!data || !data.headline) {
          setState("not_found");
          return;
        }

        setStory(data);
        setState("ready");
      } catch (err: unknown) {
        if (!(err instanceof Error && err.name === "AbortError")) {
          setState("not_found");
        }
      }
    }

    load();
    return () => {
      controller.abort();
    };
  }, [id]);

  if (state === "loading") {
    return (
      <div className="min-h-[60vh] flex flex-col items-center justify-center gap-3">
        <div className="w-7 h-7 border-2 border-[#16204a] border-t-transparent rounded-full animate-spin" />
        <p className="text-xs text-[#646878] font-medium">Loading dispatch…</p>
      </div>
    );
  }

  if (state === "auth_required") {
    return (
      <div className="max-w-[760px] mx-auto px-6 py-16 text-center">
        <h1 className="font-serif text-2xl font-bold mb-3">Sign in required</h1>
        <p className="text-sm text-[#7c7f8c] mb-6">
          Subscriber credentials are required to view this dispatch. Sign in with your portal account or API key on the home page.
        </p>
        <Link href="/" className="inline-block px-4 py-2 rounded-lg bg-[#16204a] text-white text-xs font-semibold">
          Sign in on portal home
        </Link>
      </div>
    );
  }

  if (state !== "ready" || !story) {
    return (
      <div className="max-w-[760px] mx-auto px-6 py-16 text-center">
        <h1 className="font-serif text-2xl font-bold mb-3">Story not found</h1>
        <p className="text-sm text-[#7c7f8c] mb-6">
          This dispatch may have been retracted, archived, or is exclusive to another subscriber tier.
        </p>
        <Link href="/" className="inline-block px-4 py-2 rounded-lg bg-[#16204a] text-white text-xs font-semibold">
          Back to wire feed
        </Link>
      </div>
    );
  }

  const t = storyLabels(story.language);
  return (
    <div className="min-h-screen bg-[#faf9f6]">
      <header className="sticky top-1 z-20 bg-white/95 backdrop-blur border-b border-[#eceae5] px-6 lg:px-10 py-3 flex items-center gap-4">
        <Link href="/" className="flex items-center gap-2">
          <div className="w-8 h-8 rounded-lg bg-[#e5484d] text-white font-bold flex items-center justify-center font-serif">U</div>
          <div>
            <div className="font-serif font-bold text-base leading-none">UNB Wire</div>
            <div className="text-[10px] text-[#b0b2bc] uppercase tracking-wider font-semibold">Client Portal</div>
          </div>
        </Link>
        <div className="ml-auto flex items-center gap-4 text-xs font-semibold">
          <Link href="/notifications" className="text-[#4b4e5c] hover:text-[#16204a]">
            Notifications
          </Link>
          <Link href="/account" className="text-[#4b4e5c] hover:text-[#16204a]">
            My Account
          </Link>
          <Link href="/" className="text-[#4b4e5c] hover:text-[#16204a]">
            ← {t.back}
          </Link>
        </div>
      </header>

      <main className="max-w-[780px] mx-auto px-6 py-10">
        <div className="flex flex-wrap items-center gap-2 mb-3">
          <span className="text-[11px] font-bold uppercase tracking-wider px-2 py-0.5 rounded bg-[#fdecec] text-[#d13438]">
            {story.category}
          </span>
          <span className="text-xs text-[#646878]">
            {story.published_at ? <LocalTime value={story.published_at} locale={story.language === "bn" ? "bn-BD" : undefined} /> : t.published}
          </span>
          {story.is_breaking && (
            <span className="text-[11px] font-bold uppercase tracking-wider px-2 py-0.5 rounded bg-red-600 text-white animate-pulse">
              {t.breaking}
            </span>
          )}
          {story.is_corrected && (
            <span className="text-[11px] font-bold uppercase tracking-wider px-2 py-0.5 rounded bg-amber-100 text-amber-800">
              {t.corrected}
            </span>
          )}
        </div>

        <h1 className="font-serif text-3xl font-bold leading-snug text-[#1c1f2e]">{story.headline}</h1>
        {story.sub_head && <h2 className="text-base text-[#7c7f8c] mt-2 leading-relaxed">{story.sub_head}</h2>}

        <div className="flex flex-wrap items-center gap-2 mt-4">
          <button
            type="button"
            className="px-3 py-1.5 rounded-lg border border-[#e3e1da] bg-white text-xs font-semibold text-[#4b4e5c] hover:border-[#16204a] hover:text-[#16204a] cursor-pointer"
            onClick={() => {
              navigator.clipboard?.writeText(storyPlain(toWireStory(story))).catch(() => {});
              flashMsg(t.copied);
            }}
          >
            {t.copyText}
          </button>
          <button
            type="button"
            className="px-3 py-1.5 rounded-lg border border-[#e3e1da] bg-white text-xs font-semibold text-[#4b4e5c] hover:border-[#16204a] hover:text-[#16204a] cursor-pointer"
            onClick={() => {
              saveBlob(wordDoc([toWireStory(story)]), `unb-${story.public_id}.doc`, "application/msword");
              flashMsg("Word downloaded");
            }}
          >
            {t.downloadWord}
          </button>
          <button
            type="button"
            className="px-3 py-1.5 rounded-lg border border-[#e3e1da] bg-white text-xs font-semibold text-[#4b4e5c] hover:border-[#16204a] hover:text-[#16204a] cursor-pointer"
            onClick={() => {
              saveBlob(xmlBundle([toWireStory(story)]), `unb-${story.public_id}.xml`, "application/xml");
              flashMsg("XML downloaded");
            }}
          >
            {t.downloadXml}
          </button>
          {actionMsg && (
            <span className="text-xs font-semibold text-[#16a34a] ml-2">{actionMsg}</span>
          )}
        </div>

        {story.brief && (
          <div className="my-5 p-4 bg-white border border-[#eceae5] rounded-xl text-sm leading-relaxed text-[#4b4e5c] italic border-l-4 border-l-[#16204a]">
            {story.brief}
          </div>
        )}

        {story.body_html ? (
          <div
            className="prose prose-sm max-w-none text-[#2b2e3c] leading-relaxed space-y-4 text-[14.5px]"
            dangerouslySetInnerHTML={{ __html: story.body_html }}
          />
        ) : (
          <div className="prose prose-sm max-w-none text-[#2b2e3c] leading-relaxed space-y-4 text-[14.5px]">
            <p>{story.brief}</p>
          </div>
        )}

        {((story.media && story.media.length > 0) || (story.caps && story.caps.length > 0)) && (
          <div className="mt-8 p-4 bg-white border border-[#eceae5] rounded-xl">
            <div className="text-[11px] font-bold uppercase tracking-wider text-[#646878] mb-3">
              {t.attachedMedia} ({story.media?.length || story.caps?.length || 0})
            </div>
            <ul className="space-y-2.5 text-xs text-[#4b4e5c]">
              {story.media && story.media.length > 0
                ? story.media.map((m, idx) => (
                    <li key={m.public_id || idx} className="flex items-start justify-between gap-3">
                      <div className="flex items-start gap-2.5 min-w-0">
                        {Boolean(m.thumb_url || m.preview_url) && (
                          <div className="w-12 h-9 rounded-md overflow-hidden bg-[#16204a]/10 shrink-0">
                            <MediaThumb
                              src={m.thumb_url || m.preview_url}
                              alt={m.caption || "UNB Media"}
                              isVideo={m.kind === "video"}
                              iconClassName="w-4 h-4"
                            />
                          </div>
                        )}
                        <span className="text-[#646878] font-mono shrink-0">[{idx + 1}]</span>
                        <div className="min-w-0 leading-relaxed">
                          <span>{m.caption || "UNB Media"}</span>
                          {m.credit && <span className="text-[#646878]"> · {m.credit}</span>}
                        </div>
                      </div>
                      {m.public_id && (
                        <button
                          type="button"
                          onClick={async () => {
                            try {
                              await downloadMedia(m.public_id, "original");
                              flashMsg("Download started");
                            } catch {
                              flashMsg("Download failed");
                            }
                          }}
                          className="shrink-0 px-2.5 py-1 rounded-md border border-[#d9d7cf] bg-[#faf9f6] text-[11px] font-semibold text-[#16204a] hover:bg-[#16204a] hover:text-white transition-colors cursor-pointer"
                        >
                          {t.download}
                        </button>
                      )}
                    </li>
                  ))
                : (story.caps ?? []).map((c: string, idx: number) => (
                    <li key={idx} className="flex items-start gap-2">
                      <span className="text-[#b0b2bc] font-mono">[{idx + 1}]</span>
                      <span>{c}</span>
                    </li>
                  ))}
            </ul>
          </div>
        )}
      </main>
    </div>
  );
}
