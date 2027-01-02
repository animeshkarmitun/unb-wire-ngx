import { getApiKey, getPortalToken, combinedAuthHeaders } from './auth';
import { LARAVEL_API_BASE } from './config';

export async function downloadMedia(assetId: string | number, variant = 'original'): Promise<void> {
    const hasAuth = Boolean(getApiKey() || getPortalToken());
    if (!hasAuth) {
        throw new Error('Authentication required to download media.');
    }
    const res = await fetch(`${LARAVEL_API_BASE}/api/v1/media/${assetId}/download?variant=${variant}`, {
        headers: { ...combinedAuthHeaders() },
    });
    if (!res.ok) throw new Error('Download failed');
    const { url } = await res.json();
    window.open(url, '_blank');
}
