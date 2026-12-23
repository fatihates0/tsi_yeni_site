/**
 * Rewrites IMDb/Amazon poster URLs (`..._V1_...`) to a width-capped variant
 * so small cards don't trigger browser bilinear downscale aliasing.
 * Leaves non-IMDb/manual URLs untouched.
 */
export function posterThumbUrl(url, width = 500) {
    if (!url || typeof url !== 'string') return url;
    if (!/^https?:\/\/[^/]*\bmedia-(?:amazon|imdb)\.com\//i.test(url)) {
        return url;
    }
    return url.replace(/\._V1_[^/]*\.([a-z0-9]+)(\?.*)?$/i, `._V1_UX${width}_.$1$2`);
}
