/**
 * Rewrites supported remote CDN poster URLs (IMDb/Amazon, TMDB) to lightweight
 * thumbnail variants for small admin list avatars without altering stored URLs.
 */
export function getAdminThumbnailUrl(url) {
    if (!url || typeof url !== 'string') return url;

    if (url.includes('m.media-amazon.com/images/')) {
        return url.replace(/\._V1_[^/]*\.([a-z0-9]+)(\?.*)?$/i, '._V1_UX120_.$1$2');
    }

    if (url.includes('image.tmdb.org/t/p/')) {
        return url.replace(/\/t\/p\/(?:original|w\d+)\//i, '/t/p/w185/');
    }

    return url;
}
