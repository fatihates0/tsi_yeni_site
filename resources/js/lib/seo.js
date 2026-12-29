export const DEFAULT_SEO_SETTINGS = {
    site_name: 'TürkçeSesİndir',
    brand_title: 'TSI — TürkçeSesİndir.com',
    default_description:
        'Filmler, diziler ve belgeseller için yüksek kaliteli Türkçe dublaj ses dosyaları, senkronize ses paketleri, altyazılar ve online ses dönüştürücü platformu.',
    default_keywords:
        'türkçe ses dosyası, türkçe dublaj indir, film ses dosyası, dizi ses dosyası, senkronize ses, ac3, eac3, dts, truehd, altyazı',
    titles: {
        home: 'TSI — TürkçeSesİndir.com | Türkçe Dublaj Ses Dosyası Arşivi',
        movies: 'Filmler — Türkçe Dublaj Ses Dosyaları | {site_name}',
        series: 'Diziler — Türkçe Dublaj Ses Dosyaları | {site_name}',
        documentaries: 'Belgeseller — Türkçe Dublaj Ses Dosyaları | {site_name}',
        coming_soon: 'Yakında Eklenecekler — {site_name}',
        statistics: 'Arşiv İstatistikleri — {site_name}',
        comments: 'Son Yorumlar — {site_name}',
        audio_requests: 'Ses İstekleri — {site_name}',
        vip: 'VIP Üyelik Planları — {site_name}',
        media_detail: '{title}{year} Türkçe Dublaj Ses Dosyası İndir — {site_name}',
        actor: '{actor} Filmleri ve Dizileri — Türkçe Ses Dosyaları | {site_name}',
        not_found: 'Sayfa Bulunamadı (404) — {site_name}',
    },
};

export function getSeoSettings() {
    const raw = typeof window !== 'undefined' ? window.__SEO_SETTINGS__ : null;
    if (!raw || typeof raw !== 'object') {
        return DEFAULT_SEO_SETTINGS;
    }

    const pick = (val, fallback) => (typeof val === 'string' && val.trim() !== '' ? val.trim() : fallback);
    const rawTitles = raw.titles && typeof raw.titles === 'object' ? raw.titles : {};
    const titles = {};
    for (const [key, defaultTitle] of Object.entries(DEFAULT_SEO_SETTINGS.titles)) {
        titles[key] = pick(rawTitles[key], defaultTitle);
    }

    return {
        site_name: pick(raw.site_name, DEFAULT_SEO_SETTINGS.site_name),
        brand_title: pick(raw.brand_title, DEFAULT_SEO_SETTINGS.brand_title),
        default_description: pick(raw.default_description, DEFAULT_SEO_SETTINGS.default_description),
        default_keywords: pick(raw.default_keywords, DEFAULT_SEO_SETTINGS.default_keywords),
        titles,
    };
}

export function formatSeoTitle(key, vars = {}, customSettings = null) {
    const seo = customSettings || getSeoSettings();
    const template = seo.titles?.[key] || DEFAULT_SEO_SETTINGS.titles[key] || seo.brand_title;
    const replacements = {
        '{site_name}': seo.site_name,
        '{brand_title}': seo.brand_title,
        ...Object.fromEntries(Object.entries(vars).map(([k, v]) => [`{${k}}`, v ?? ''])),
    };

    let result = template;
    for (const [token, value] of Object.entries(replacements)) {
        result = result.split(token).join(String(value));
    }
    return result;
}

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
    title,
    description,
    robots = 'index, follow, max-image-preview:large, max-snippet:-1',
    canonical = null,
    ogType = 'website',
    ogImage = null,
    jsonLd = [],
} = {}) {
    if (typeof document === 'undefined') return;

    const seo = getSeoSettings();
    const resolvedTitle = title || seo.brand_title;
    const resolvedDescription = description ?? seo.default_description;
    const origin = window.location.origin;
    const defaultImage = `${origin}/assets/images/84c0ec94d6e945da.png`;
    const resolvedImage = ogImage
        ? (ogImage.startsWith('http://') || ogImage.startsWith('https://')
            ? ogImage
            : `${origin}/${ogImage.replace(/^\/+/, '')}`)
        : defaultImage;

    if (isPrivacyMode()) {
        const isHome = window.location.pathname === '/';
        const isAuthenticated = Boolean(window.__INITIAL_AUTH__?.user);
        const privacyTitle = isAuthenticated ? resolvedTitle : seo.brand_title;
        document.title = privacyTitle;
        setMetaTag('name', 'description', isHome ? seo.default_description : '');
        setMetaTag('name', 'robots', 'noindex, nofollow, noarchive, nosnippet');
        setCanonical(isHome ? `${origin}/` : null);
        setMetaTag('property', 'og:type', 'website');
        setMetaTag('property', 'og:title', privacyTitle);
        setMetaTag('property', 'og:description', isHome ? seo.default_description : '');
        setMetaTag('property', 'og:url', isHome ? `${origin}/` : '');
        setMetaTag('property', 'og:image', defaultImage);
        setMetaTag('name', 'twitter:card', 'summary');
        setMetaTag('name', 'twitter:title', privacyTitle);
        setMetaTag('name', 'twitter:description', isHome ? seo.default_description : '');
        setMetaTag('name', 'twitter:image', defaultImage);
        setJsonLd([]);
        return;
    }

    document.title = resolvedTitle;
    setMetaTag('name', 'description', resolvedDescription);
    setMetaTag('name', 'robots', robots);
    setCanonical(canonical);
    setMetaTag('property', 'og:type', ogType);
    setMetaTag('property', 'og:title', resolvedTitle);
    setMetaTag('property', 'og:description', resolvedDescription);
    setMetaTag('property', 'og:url', canonical || window.location.href);
    setMetaTag('property', 'og:image', resolvedImage);
    setMetaTag('property', 'og:site_name', seo.site_name);
    setMetaTag('property', 'og:locale', 'tr_TR');
    setMetaTag('name', 'twitter:card', 'summary_large_image');
    setMetaTag('name', 'twitter:title', resolvedTitle);
    setMetaTag('name', 'twitter:description', resolvedDescription);
    setMetaTag('name', 'twitter:image', resolvedImage);
    setJsonLd(jsonLd);
}

export function resolveStaticRouteSeo(pathname, search = '') {
    const origin = typeof window !== 'undefined' ? window.location.origin : '';
    const hasQuery = Boolean(search && search !== '?');
    const seo = getSeoSettings();

    if (pathname === '/') {
        return {
            title: formatSeoTitle('home', {}, seo),
            description: seo.default_description,
            canonical: `${origin}/`,
        };
    }

    if (pathname === '/movies') {
        return {
            title: formatSeoTitle('movies', {}, seo),
            description: 'En yeni ve popüler filmler için senkronize Türkçe dublaj ses dosyaları, AC3, EAC3, DTS ve TrueHD ses paketleri.',
            robots: hasQuery ? 'noindex, follow' : 'index, follow, max-image-preview:large, max-snippet:-1',
            canonical: `${origin}/movies`,
        };
    }

    if (pathname === '/series') {
        return {
            title: formatSeoTitle('series', {}, seo),
            description: 'Popüler yabancı dizilerin tüm sezon ve bölümleri için senkronize Türkçe dublaj ses dosyaları ve sezon paketleri.',
            robots: hasQuery ? 'noindex, follow' : 'index, follow, max-image-preview:large, max-snippet:-1',
            canonical: `${origin}/series`,
        };
    }

    if (pathname === '/documentaries') {
        return {
            title: formatSeoTitle('documentaries', {}, seo),
            description: 'Doğa, tarih, bilim ve teknoloji belgeselleri için yüksek kaliteli Türkçe dublaj ses dosyaları.',
            robots: hasQuery ? 'noindex, follow' : 'index, follow, max-image-preview:large, max-snippet:-1',
            canonical: `${origin}/documentaries`,
        };
    }

    if (pathname === '/coming-soon') {
        return {
            title: formatSeoTitle('coming_soon', {}, seo),
            description: 'TürkçeSesİndir arşivine yakında eklenecek film, dizi ve belgesel Türkçe ses dosyalarını takip edin.',
            canonical: `${origin}/coming-soon`,
        };
    }

    if (pathname === '/statistics') {
        return {
            title: formatSeoTitle('statistics', {}, seo),
            description: 'Platformdaki toplam film, dizi, belgesel, Türkçe ses dosyası, uzantı, kodek, altyazı ve forced altyazı istatistikleri.',
            canonical: `${origin}/statistics`,
        };
    }

    if (pathname === '/comments') {
        return {
            title: formatSeoTitle('comments', {}, seo),
            description: 'Topluluk üyelerinin film ve dizi ses dosyaları hakkındaki son yorumları ve değerlendirmeleri.',
            canonical: `${origin}/comments`,
        };
    }

    if (pathname === '/audio-requests') {
        return {
            title: formatSeoTitle('audio_requests', {}, seo),
            description: 'Arşivde bulunmasını istediğiniz film veya dizi Türkçe dublaj ses dosyaları için istek oluşturun.',
            canonical: `${origin}/audio-requests`,
        };
    }

    if (pathname === '/vip') {
        return {
            title: formatSeoTitle('vip', {}, seo),
            description: 'Yüksek hızlı indirme, gelişmiş ses kodekleri, yüksek kota ve reklamsız deneyim için TürkçeSesİndir VIP üyelik planları.',
            canonical: `${origin}/vip`,
        };
    }

    const actorMatch = pathname.match(/^\/actor\/([^/]+)$/);
    if (actorMatch) {
        const actorName = decodeURIComponent(actorMatch[1]);
        return {
            title: formatSeoTitle('actor', { actor: actorName }, seo),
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
        '/profil',
        '/notifications',
        '/support',
        '/limits',
        '/converter',
        '/admin',
    ];
    if (noIndexPrefixes.some((p) => pathname === p || pathname.startsWith(`${p}/`))) {
        return {
            title: seo.brand_title,
            description: seo.default_description,
            robots: 'noindex, nofollow',
            canonical: null,
        };
    }

    return null;
}
