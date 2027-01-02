import { portalAuthHeaders } from "./auth";
import { LARAVEL_API_BASE } from "./config";

export interface PortalApiError {
  status: number;
  body: {
    message?: string;
    ok?: boolean;
    errors?: Record<string, string[]>;
  } | null;
}

export function getApiErrorMessage(err: unknown, fallback: string): string {
  if (err && typeof err === "object" && "body" in err) {
    const body = (err as PortalApiError).body;
    if (body?.errors) {
      const joined = Object.values(body.errors).flat().join(", ");
      if (joined) return joined;
    }
    if (body?.message) return body.message;
  }
  if (err instanceof Error && err.message) {
    return err.message;
  }
  return fallback;
}

export async function portalFetch<T = unknown>(
  path: string,
  options: RequestInit = {}
): Promise<T> {
  const res = await fetch(`${LARAVEL_API_BASE}${path}`, {
    ...options,
    headers: {
      Accept: "application/json",
      "Content-Type": "application/json",
      ...portalAuthHeaders(),
      ...(options.headers || {}),
    },
  });

  if (res.status === 401) {
    if (typeof window !== "undefined") {
      sessionStorage.removeItem("unb_portal_token");
      window.location.replace(`${window.location.origin}/`);
    }
    throw new Error("Unauthenticated");
  }

  if (!res.ok) {
    const body = await res.json().catch(() => null);
    throw { status: res.status, body } as PortalApiError;
  }

  if (res.status === 204) return undefined as T;

  return res.json();
}
