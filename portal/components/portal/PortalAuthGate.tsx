"use client";

import React, { useState } from "react";
import type { PortalLoginUserInfo } from "../../app/types";
import { LARAVEL_API_BASE } from "../../lib/config";

interface PortalAuthGateProps {
  onLoginSuccess: (
    key: string,
    info: PortalLoginUserInfo,
    authType: "portal" | "apikey"
  ) => Promise<void>;
  onFtpDeliveryFlag: (enabled: boolean) => void;
  onOpenForgotPassword: () => void;
}

export default function PortalAuthGate({
  onLoginSuccess,
  onFtpDeliveryFlag,
  onOpenForgotPassword,
}: PortalAuthGateProps) {
  const [gateMode, setGateMode] = useState<"email" | "apikey">("email");
  const [gateEmail, setGateEmail] = useState("");
  const [gatePassword, setGatePassword] = useState("");
  const [gateApiKey, setGateApiKey] = useState("");
  const [showPassword, setShowPassword] = useState(false);
  const [showApiKey, setShowApiKey] = useState(false);
  const [gateError, setGateError] = useState("");
  const [gateLoading, setGateLoading] = useState(false);

  const handleGateEmailLogin = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!gateEmail.trim() || !gatePassword.trim()) {
      setGateError("Please enter both your email address and password.");
      return;
    }

    setGateLoading(true);
    setGateError("");

    try {
      const res = await fetch(`${LARAVEL_API_BASE}/api/v1/portal/login`, {
        method: "POST",
        headers: {
          "Content-Type": "application/json",
          Accept: "application/json",
        },
        body: JSON.stringify({ email: gateEmail, password: gatePassword }),
      });

      if (!res.ok) {
        const data = (await res.json()) as { message?: string };
        throw new Error(data.message || "Invalid credentials");
      }

      const data = (await res.json()) as {
        token: string;
        client_user: PortalLoginUserInfo;
      };
      await onLoginSuccess(data.token, data.client_user, "portal");
    } catch (err: unknown) {
      setGateError(err instanceof Error ? err.message : "Failed to login");
    } finally {
      setGateLoading(false);
    }
  };

  const handleGateApiKeyLogin = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!gateApiKey.trim()) {
      setGateError("Please enter your client API key.");
      return;
    }

    setGateLoading(true);
    setGateError("");

    try {
      const res = await fetch(`${LARAVEL_API_BASE}/api/v1/portal/context`, {
        headers: {
          "X-API-Key": gateApiKey,
          Accept: "application/json",
        },
      });

      if (!res.ok) {
        throw new Error("Invalid API key");
      }

      const data = (await res.json()) as {
        client?: PortalLoginUserInfo;
        features?: { ftp_delivery?: boolean };
      };
      if (data && data.client) {
        onFtpDeliveryFlag(Boolean(data.features?.ftp_delivery));
        await onLoginSuccess(gateApiKey, data.client, "apikey");
      } else {
        throw new Error("Invalid response from server");
      }
    } catch (err: unknown) {
      setGateError(err instanceof Error ? err.message : "Failed to login");
    } finally {
      setGateLoading(false);
    }
  };

  return (
    <main className="min-h-[75vh] flex items-center justify-center px-4 py-12">
      <div className="max-w-[460px] w-full bg-white rounded-2xl border border-[#eceae5] p-8 md:p-10 shadow-lg text-left">
        <div className="flex items-center gap-3 mb-5">
          <div className="w-12 h-12 rounded-xl bg-[#16204a] text-white flex items-center justify-center font-serif text-2xl font-bold shadow-md shrink-0">
            U
          </div>
          <div>
            <div className="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full bg-[#fef1f1] text-[#e5484d] text-[10px] font-bold uppercase tracking-wider mb-1 border border-[#fcd8d8]">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.2" className="w-3 h-3">
                <rect x="3" y="11" width="18" height="11" rx="2" ry="2" />
                <path d="M7 11V7a5 5 0 0 1 10 0v4" />
              </svg>
              Restricted Media Portal
            </div>
            <h2 className="font-serif text-xl font-bold text-[#16204a]">Sign In to UNB Wire</h2>
          </div>
        </div>

        <p className="text-xs text-[#7c7f8c] mb-5 leading-relaxed">
          Authorized newsroom access for live dispatches, photo archives, and video packages.
        </p>

        <div className="flex border-b border-gray-200 mb-5 text-xs font-semibold">
          <button
            type="button"
            onClick={() => {
              setGateMode("email");
              setGateError("");
            }}
            className={`pb-2.5 px-3 border-b-2 transition-all cursor-pointer ${
              gateMode === "email"
                ? "border-[#16204a] text-[#16204a]"
                : "border-transparent text-[#7c7f8c] hover:text-[#16204a]"
            }`}
          >
            Email &amp; Password
          </button>
          <button
            type="button"
            onClick={() => {
              setGateMode("apikey");
              setGateError("");
            }}
            className={`pb-2.5 px-3 border-b-2 transition-all cursor-pointer ${
              gateMode === "apikey"
                ? "border-[#16204a] text-[#16204a]"
                : "border-transparent text-[#7c7f8c] hover:text-[#16204a]"
            }`}
          >
            API Key
          </button>
        </div>

        {gateError && (
          <div className="p-3 mb-4 rounded-xl bg-red-50 border border-red-200 text-xs text-red-600 font-medium flex items-center gap-2">
            <svg className="w-4 h-4 shrink-0 text-red-500" viewBox="0 0 20 20" fill="currentColor">
              <path
                fillRule="evenodd"
                d="M18 10a8 8 0 11-16 0 8 8 0 0116 0zm-7 4a1 1 0 11-2 0 1 1 0 012 0zm-1-9a1 1 0 00-1 1v4a1 1 0 102 0V6a1 1 0 00-1-1z"
                clipRule="evenodd"
              />
            </svg>
            <span>{gateError}</span>
          </div>
        )}

        {gateMode === "email" ? (
          <form onSubmit={handleGateEmailLogin} className="space-y-4">
            <div>
              <label className="block text-xs font-semibold uppercase tracking-wider text-[#7c7f8c] mb-1.5">
                Email Address
              </label>
              <input
                type="email"
                className="w-full px-3.5 py-2.5 rounded-xl border border-gray-200 text-sm focus:outline-none focus:ring-2 focus:ring-[#16204a]/20 focus:border-[#16204a] transition-all bg-white text-gray-900 placeholder:text-gray-400"
                value={gateEmail}
                onChange={(e) => setGateEmail(e.target.value)}
                placeholder="newsdesk@client.com"
                disabled={gateLoading}
                autoFocus
              />
            </div>

            <div>
              <div className="flex items-center justify-between mb-1.5">
                <label className="block text-xs font-semibold uppercase tracking-wider text-[#7c7f8c]">
                  Password
                </label>
                <button
                  type="button"
                  onClick={onOpenForgotPassword}
                  className="text-xs text-[#16204a] hover:underline cursor-pointer"
                >
                  Forgot password?
                </button>
              </div>
              <div className="relative">
                <input
                  type={showPassword ? "text" : "password"}
                  className="w-full px-3.5 py-2.5 pr-14 rounded-xl border border-gray-200 text-sm focus:outline-none focus:ring-2 focus:ring-[#16204a]/20 focus:border-[#16204a] transition-all bg-white text-gray-900 placeholder:text-gray-400"
                  value={gatePassword}
                  onChange={(e) => setGatePassword(e.target.value)}
                  placeholder="••••••••"
                  disabled={gateLoading}
                />
                <button
                  type="button"
                  onClick={() => setShowPassword((v) => !v)}
                  className="absolute right-3 top-1/2 -translate-y-1/2 text-xs font-semibold text-[#646878] hover:text-[#16204a] cursor-pointer"
                  aria-label={showPassword ? "Hide password" : "Show password"}
                >
                  {showPassword ? "Hide" : "Show"}
                </button>
              </div>
            </div>

            <button
              type="submit"
              disabled={gateLoading}
              className="w-full py-3 px-4 rounded-xl bg-[#16204a] hover:bg-[#202c65] text-white text-sm font-semibold transition-all shadow hover:shadow-md cursor-pointer disabled:opacity-50 flex items-center justify-center gap-2 mt-2"
            >
              {gateLoading ? (
                <>
                  <div className="w-4 h-4 border-2 border-white border-t-transparent rounded-full animate-spin" />
                  <span>Signing in…</span>
                </>
              ) : (
                "Sign In to Wire Feed"
              )}
            </button>
          </form>
        ) : (
          <form onSubmit={handleGateApiKeyLogin} className="space-y-4">
            <div>
              <label className="block text-xs font-semibold uppercase tracking-wider text-[#7c7f8c] mb-1.5">
                Client API Key
              </label>
              <div className="relative">
                <input
                  type={showApiKey ? "text" : "password"}
                  className="w-full px-3.5 py-2.5 pr-14 rounded-xl border border-gray-200 text-sm focus:outline-none focus:ring-2 focus:ring-[#16204a]/20 focus:border-[#16204a] transition-all bg-white text-gray-900 placeholder:text-gray-400 font-mono"
                  value={gateApiKey}
                  onChange={(e) => setGateApiKey(e.target.value)}
                  placeholder="unb_live_..."
                  disabled={gateLoading}
                  autoFocus
                />
                <button
                  type="button"
                  onClick={() => setShowApiKey((v) => !v)}
                  className="absolute right-3 top-1/2 -translate-y-1/2 text-xs font-semibold text-[#646878] hover:text-[#16204a] cursor-pointer"
                  aria-label={showApiKey ? "Hide API key" : "Show API key"}
                >
                  {showApiKey ? "Hide" : "Show"}
                </button>
              </div>
              <p className="text-[11px] text-[#7c7f8c] mt-1.5">
                Use your organization&apos;s secret API token issued by UNB Syndication.
              </p>
            </div>

            <button
              type="submit"
              disabled={gateLoading}
              className="w-full py-3 px-4 rounded-xl bg-[#16204a] hover:bg-[#202c65] text-white text-sm font-semibold transition-all shadow hover:shadow-md cursor-pointer disabled:opacity-50 flex items-center justify-center gap-2 mt-2"
            >
              {gateLoading ? (
                <>
                  <div className="w-4 h-4 border-2 border-white border-t-transparent rounded-full animate-spin" />
                  <span>Validating…</span>
                </>
              ) : (
                "Authenticate API Key"
              )}
            </button>
          </form>
        )}

        <div className="mt-8 pt-6 border-t border-[#eceae5] flex items-center justify-between text-xs text-[#7c7f8c]">
          <span>Need wire subscription?</span>
          <a href="mailto:subscription@unbnews.org" className="font-semibold text-[#16204a] hover:underline">
            Contact UNB Syndication →
          </a>
        </div>
      </div>
    </main>
  );
}
