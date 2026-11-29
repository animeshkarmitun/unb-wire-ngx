import { getApiKey, getPortalToken, combinedAuthHeaders } from './auth';

const LARAVEL = process.env.NEXT_PUBLIC_LARAVEL_URL ?? 'http://localhost:8000';

export async function downloadMedia(assetId: string | number, variant = 'original'): Promise<void> {
    const hasAuth = Boolean(getApiKey() || getPortalToken());
    if (!hasAuth) {
        throw new Error('Authentication required to download media.');
    }
    const res = await fetch(`${LARAVEL}/api/v1/media/${assetId}/download?variant=${variant}`, {
        headers: { ...combinedAuthHeaders() },
    });
    if (!res.ok) throw new Error('Download failed');
    const { url } = await res.json();
    window.open(url, '_blank');
}
