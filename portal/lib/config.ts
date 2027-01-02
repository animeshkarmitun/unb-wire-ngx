export const LARAVEL_API_BASE =
  process.env.NEXT_PUBLIC_LARAVEL_URL ?? "http://localhost:8000";

export const ADMIN_URL =
  process.env.NEXT_PUBLIC_ADMIN_URL ?? `${LARAVEL_API_BASE}/admin`;
