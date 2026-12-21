import { useEffect } from 'react';
import { useLocation } from 'react-router-dom';
import { applySeoMeta, resolveStaticRouteSeo } from '../lib/seo';

export default function SeoManager() {
    const { pathname, search } = useLocation();

    useEffect(() => {
        // Media detail pages manage their own dynamic SEO once data is loaded.
        if (/^\/(movie|series)\/[^/]+$/.test(pathname)) {
            return;
        }

        const cfg = resolveStaticRouteSeo(pathname, search);
        if (cfg) {
            applySeoMeta(cfg);
        }
    }, [pathname, search]);

    return null;
}
