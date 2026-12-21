const SITE_NAME = 'TürkçeSesİndir';
const BRAND_TITLE = 'TSI — TürkçeSesİndir.com';
const DEFAULT_DESCRIPTION =
    'Filmler, diziler ve belgeseller için yüksek kaliteli Türkçe dublaj ses dosyaları, senkronize ses paketleri, altyazılar ve online ses dönüştürücü platformu.';

function isPrivacyMode() {
    if (typeof window === 'undefined') return false;
    return Boolean(window.__SITE_PRIVACY_MODE__);
}

function setMetaTag(attrName, attrValue, content) {
    if (typeof document === 'undefined') return;
    let el = document.head.querySelector(`meta[${attrName}="${attrValue}"]`);
    if (!content) {
        if (el) el.remove();
        return;
    }
    if (!el) {
        el = document.createElement('meta');
        el.setAttribute(attrName, attrValue);
        document.head.appendChild(el);
    }
    el.setAttribute('content', content);
}

function setCanonical(url) {
    if (typeof document === 'undefined') return;
    const links = document.head.querySelectorAll('link[rel="canonical"], link[rel="alternate"][hreflang="tr"]');
    if (!url) {
        links.forEach((node) => node.remove());
        return;
    }
    let canonical = document.head.querySelector('link[rel="canonical"]');
    if (!canonical) {
        canonical = document.createElement('link');
        canonical.setAttribute('rel', 'canonical');
        document.head.appendChild(canonical);
    }
    canonical.setAttribute('href', url);

    let alt = document.head.querySelector('link[rel="alternate"][hreflang="tr"]');
    if (!alt) {
        alt = document.createElement('link');
        alt.setAttribute('rel', 'alternate');
        alt.setAttribute('hreflang', 'tr');
        document.head.appendChild(alt);
    }
    alt.setAttribute('href', url);
}

function setJsonLd(schemas) {
    if (typeof document === 'undefined') return;
    document.head.querySelectorAll('script[data-seo-jsonld]').forEach((node) => node.remove());
    if (!Array.isArray(schemas) || schemas.length === 0) return;

    for (const schema of schemas) {
        const script = document.createElement('script');
        script.type = 'application/ld+json';
        script.setAttribute('data-seo-jsonld', 'client');
        script.textContent = JSON.stringify(schema);
        document.head.appendChild(script);
    }
}

export function applySeoMeta({
    title = BRAND_TITLE,
    description = DEFAULT_DESCRIPTION,
    robots = 'index, follow, max-image-preview:large, max-snippet:-1',
    canonical = null,
    ogType = 'website',
    ogImage = null,
    jsonLd = [],
} = {}) {
    if (typeof document === 'undefined') return;

    const origin = window.location.origin;
    const defaultImage = `${origin}/assets/figma/84c0ec94d6e945da.png`;
    const resolvedImage = ogImage
        ? (ogImage.startsWith('http://') || ogImage.startsWith('https://')
            ? ogImage
            : `${origin}/${ogImage.replace(/^\/+/, '')}`)
        : defaultImage;

    if (isPrivacyMode()) {
        const isHome = window.location.pathname === '/';
        document.title = BRAND_TITLE;
        setMetaTag('name', 'description', isHome ? DEFAULT_DESCRIPTION : '');
        setMetaTag('name', 'robots', 'noindex, nofollow, noarchive, nosnippet');
        setCanonical(isHome ? `${origin}/` : null);
        setMetaTag('property', 'og:type', 'website');
        setMetaTag('property', 'og:title', BRAND_TITLE);
        setMetaTag('property', 'og:description', isHome ? DEFAULT_DESCRIPTION : '');
        setMetaTag('property', 'og:url', isHome ? `${origin}/` : '');
        setMetaTag('property', 'og:image', defaultImage);
        setMetaTag('name', 'twitter:card', 'summary');
        setMetaTag('name', 'twitter:title', BRAND_TITLE);
        setMetaTag('name', 'twitter:description', isHome ? DEFAULT_DESCRIPTION : '');
        setMetaTag('name', 'twitter:image', defaultImage);
        setJsonLd([]);
        return;
    }

    document.title = title;
    setMetaTag('name', 'description', description);
    setMetaTag('name', 'robots', robots);
    setCanonical(canonical);
    setMetaTag('property', 'og:type', ogType);
    setMetaTag('property', 'og:title', title);
    setMetaTag('property', 'og:description', description);
    setMetaTag('property', 'og:url', canonical || window.location.href);
    setMetaTag('property', 'og:image', resolvedImage);
    setMetaTag('property', 'og:site_name', SITE_NAME);
    setMetaTag('property', 'og:locale', 'tr_TR');
    setMetaTag('name', 'twitter:card', 'summary_large_image');
    setMetaTag('name', 'twitter:title', title);
    setMetaTag('name', 'twitter:description', description);
    setMetaTag('name', 'twitter:image', resolvedImage);
    setJsonLd(jsonLd);
}

export function resolveStaticRouteSeo(pathname, search = '') {
    const origin = typeof window !== 'undefined' ? window.location.origin : '';
    const hasQuery = Boolean(search && search !== '?');

    if (pathname === '/') {
        return {
            title: 'TSI — TürkçeSesİndir.com | Türkçe Dublaj Ses Dosyası Arşivi',
            description: DEFAULT_DESCRIPTION,
            canonical: `${origin}/`,
        };
    }

    if (pathname === '/movies') {
        return {
            title: `Filmler — Türkçe Dublaj Ses Dosyaları | ${SITE_NAME}`,
            description: 'En yeni ve popüler filmler için senkronize Türkçe dublaj ses dosyaları, AC3, EAC3, DTS ve TrueHD ses paketleri.',
            robots: hasQuery ? 'noindex, follow' : 'index, follow, max-image-preview:large, max-snippet:-1',
            canonical: `${origin}/movies`,
        };
    }

    if (pathname === '/series') {
        return {
            title: `Diziler — Türkçe Dublaj Ses Dosyaları | ${SITE_NAME}`,
            description: 'Popüler yabancı dizilerin tüm sezon ve bölümleri için senkronize Türkçe dublaj ses dosyaları ve sezon paketleri.',
            robots: hasQuery ? 'noindex, follow' : 'index, follow, max-image-preview:large, max-snippet:-1',
            canonical: `${origin}/series`,
        };
    }

    if (pathname === '/documentaries') {
        return {
            title: `Belgeseller — Türkçe Dublaj Ses Dosyaları | ${SITE_NAME}`,
            description: 'Doğa, tarih, bilim ve teknoloji belgeselleri için yüksek kaliteli Türkçe dublaj ses dosyaları.',
            robots: hasQuery ? 'noindex, follow' : 'index, follow, max-image-preview:large, max-snippet:-1',
            canonical: `${origin}/documentaries`,
        };
    }

    if (pathname === '/coming-soon') {
        return {
            title: `Yakında Eklenecekler — ${SITE_NAME}`,
            description: 'TürkçeSesİndir arşivine yakında eklenecek film, dizi ve belgesel Türkçe ses dosyalarını takip edin.',
            canonical: `${origin}/coming-soon`,
        };
    }

    if (pathname === '/comments') {
        return {
            title: `Son Yorumlar — ${SITE_NAME}`,
            description: 'Topluluk üyelerinin film ve dizi ses dosyaları hakkındaki son yorumları ve değerlendirmeleri.',
            canonical: `${origin}/comments`,
        };
    }

    if (pathname === '/audio-requests') {
        return {
            title: `Ses İstekleri — ${SITE_NAME}`,
            description: 'Arşivde bulunmasını istediğiniz film veya dizi Türkçe dublaj ses dosyaları için istek oluşturun.',
            canonical: `${origin}/audio-requests`,
        };
    }

    if (pathname === '/vip') {
        return {
            title: `VIP Üyelik Planları — ${SITE_NAME}`,
            description: 'Yüksek hızlı indirme, gelişmiş ses kodekleri, yüksek kota ve reklamsız deneyim için TürkçeSesİndir VIP üyelik planları.',
            canonical: `${origin}/vip`,
        };
    }

    const actorMatch = pathname.match(/^\/actor\/([^/]+)$/);
    if (actorMatch) {
        const actorName = decodeURIComponent(actorMatch[1]);
        return {
            title: `${actorName} Filmleri ve Dizileri — Türkçe Ses Dosyaları | ${SITE_NAME}`,
            description: `${actorName} oyuncusunun yer aldığı filmler ve diziler için yüksek kaliteli Türkçe dublaj ses dosyalarını keşfedin ve indirin.`,
            canonical: `${origin}/actor/${encodeURIComponent(actorName)}`,
            ogType: 'profile',
        };
    }

    const noIndexPrefixes = [
        '/login',
        '/register',
        '/forgot-password',
        '/reset-password',
        '/favorites',
        '/settings',
        '/notifications',
        '/support',
        '/limits',
        '/converter',
        '/admin',
    ];
    if (noIndexPrefixes.some((p) => pathname === p || pathname.startsWith(`${p}/`))) {
        return {
            title: BRAND_TITLE,
            description: DEFAULT_DESCRIPTION,
            robots: 'noindex, nofollow',
            canonical: null,
        };
    }

    return null;
}
