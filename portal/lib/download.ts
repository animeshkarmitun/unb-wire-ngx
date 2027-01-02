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

export async function exportMediaZip(
    assetIds: Array<string | number>,
    variant = 'original'
): Promise<'downloaded' | 'queued'> {
    const hasAuth = Boolean(getApiKey() || getPortalToken());
    if (!hasAuth) {
        throw new Error('Authentication required to download media.');
    }
    if (assetIds.length === 0) {
        throw new Error('No media assets selected.');
    }
    const res = await fetch(`${LARAVEL_API_BASE}/api/v1/media/export`, {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            Accept: 'application/json',
            ...combinedAuthHeaders(),
        },
        body: JSON.stringify({ asset_ids: assetIds, variant }),
    });
    if (!res.ok) {
        throw new Error('ZIP export failed');
    }
    if (res.status === 202) {
        return 'queued';
    }
    const data = (await res.json()) as { download_url?: string; url?: string };
    const url = data.download_url || data.url;
    if (!url) {
        throw new Error('No download URL returned');
    }
    window.open(url, '_blank');
    return 'downloaded';
}
