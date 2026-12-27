import React, { createContext, useCallback, useContext, useEffect, useRef, useState } from 'react';
import { useLocation } from 'react-router-dom';
import { api } from '../lib/api';
import { useApp } from './AppContext';

const MediaCacheContext = createContext(null);

const REFRESH_INTERVAL_MS = 60_000;
const CATALOG_TYPES = ['movie', 'series', 'documentary'];

export function MediaCacheProvider({ children }) {
    const [genres, setGenres] = useState(['Karışık']);
    const [featuredList, setFeaturedList] = useState([]);
    const [carouselVersion, setCarouselVersion] = useState('v1');
    const [homeItemsLimit, setHomeItemsLimit] = useState(16);
    const [socialChannels, setSocialChannels] = useState([]);
    const [torrentEnabled, setTorrentEnabled] = useState(true);
    const [homeItems, setHomeItems] = useState([]);
    const [catalogs, setCatalogs] = useState({
        movie: [],
        series: [],
        documentary: [],
    });
    const [trackFilters, setTrackFilters] = useState({
        movie: {},
        series: {},
        documentary: {},
    });
    const [queryCache, setQueryCache] = useState({});

    const [initialLoading, setInitialLoading] = useState({
        home: true,
        movie: true,
        series: true,
        documentary: true,
    });

    const { user, authLoading, siteVisibilityMode, setSiteVisibilityMode } = useApp();
    const isBlockedGuest = !authLoading && !user && siteVisibilityMode === 'private';
    const isBlockedGuestRef = useRef(isBlockedGuest);
    isBlockedGuestRef.current = isBlockedGuest;

    const location = useLocation();
    const isAdminRoute = location.pathname.startsWith('/admin');
    const isAdminRouteRef = useRef(isAdminRoute);
    isAdminRouteRef.current = isAdminRoute;

    const hasLoadedOnceRef = useRef({
        home: false,
        movie: false,
        series: false,
        documentary: false,
    });
    const lastRefreshAtRef = useRef(0);
    const isRefreshingRef = useRef(false);
    const dirtyOnAdminRef = useRef(false);

    const refreshAll = useCallback(async ({ silent = false } = {}) => {
        if (isAdminRouteRef.current) {
            dirtyOnAdminRef.current = true;
            return;
        }
        if (isBlockedGuestRef.current) {
            return;
        }
        if (isRefreshingRef.current) return;
        isRefreshingRef.current = true;
        dirtyOnAdminRef.current = false;

        try {
            const sitePromise = api
                .get('/settings/site')
                .then((res) => {
                    if (res.data?.site_visibility_mode) {
                        setSiteVisibilityMode(res.data.site_visibility_mode);
                    }
                    const version = res.data?.carousel_version;
                    if (version === 'v2' || version === 'v1') {
                        setCarouselVersion(version);
                    }
                    if (Array.isArray(res.data?.social_channels)) {
                        setSocialChannels(res.data.social_channels);
                    }
                    if (typeof res.data?.torrent_enabled === 'boolean') {
                        setTorrentEnabled(res.data.torrent_enabled);
                    }
                    const parsedLimit = Number(res.data?.home_items_limit);
                    return parsedLimit >= 1 && parsedLimit <= 100 ? parsedLimit : 16;
                })
                .catch(() => 16);

            const genresPromise = api
                .get('/media/genres')
                .then((res) => {
                    setGenres(['Karışık', ...(res.data || [])]);
                })
                .catch(() => {});

            const featuredPromise = api
                .get('/media?status=published&featured=1')
                .then((res) => {
                    setFeaturedList((res.data || []).slice(0, 10));
                })
                .catch(() => {});

            const catalogPromises = CATALOG_TYPES.map((type) =>
                api
                    .get(`/media?status=published&type=${encodeURIComponent(type)}&sort=latest`)
                    .then((res) => {
                        setCatalogs((prev) => ({ ...prev, [type]: res.data || [] }));
                        hasLoadedOnceRef.current[type] = true;
                        setInitialLoading((prev) => (prev[type] ? { ...prev, [type]: false } : prev));
                    })
                    .catch(() => {
                        if (!silent) {
                            setInitialLoading((prev) => (prev[type] ? { ...prev, [type]: false } : prev));
                        }
                    })
            );

            const filterPromises = CATALOG_TYPES.map((type) =>
                api
                    .get(`/media/track-filters?type=${encodeURIComponent(type)}`)
                    .then((res) => {
                        setTrackFilters((prev) => ({ ...prev, [type]: res.data || {} }));
                    })
                    .catch(() => {})
            );

            const resolvedLimit = await sitePromise;
            setHomeItemsLimit(resolvedLimit);

            const homePromise = api
                .get(`/media?status=published&limit=${resolvedLimit}&sort=latest`)
                .then((res) => {
                    setHomeItems(res.data || []);
                    hasLoadedOnceRef.current.home = true;
                    setInitialLoading((prev) => (prev.home ? { ...prev, home: false } : prev));
                })
                .catch(() => {
                    if (!silent) {
                        setInitialLoading((prev) => (prev.home ? { ...prev, home: false } : prev));
                    }
                });

            await Promise.allSettled([
                genresPromise,
                featuredPromise,
                homePromise,
                ...catalogPromises,
                ...filterPromises,
            ]);

            lastRefreshAtRef.current = Date.now();
        } finally {
            isRefreshingRef.current = false;
        }
    }, []);

    useEffect(() => {
        if (isAdminRoute || authLoading) return;

        if (isBlockedGuest) {
            return;
        }

        if (!hasLoadedOnceRef.current.home || dirtyOnAdminRef.current) {
            refreshAll({ silent: hasLoadedOnceRef.current.home });
        }

        const intervalId = setInterval(() => {
            if (typeof document !== 'undefined' && document.hidden) return;
            refreshAll({ silent: true });
        }, REFRESH_INTERVAL_MS);

        const handleVisibilityChange = () => {
            if (document.visibilityState === 'visible') {
                const elapsed = Date.now() - lastRefreshAtRef.current;
                if (elapsed >= REFRESH_INTERVAL_MS) {
                    refreshAll({ silent: true });
                }
            }
        };

        document.addEventListener('visibilitychange', handleVisibilityChange);

        return () => {
            clearInterval(intervalId);
            document.removeEventListener('visibilitychange', handleVisibilityChange);
        };
    }, [isAdminRoute, authLoading, isBlockedGuest, user?.id, refreshAll]);

    const setCachedQuery = useCallback((key, data) => {
        setQueryCache((prev) => ({
            ...prev,
            [key]: { data, updatedAt: Date.now() },
        }));
    }, []);

    const updateFeaturedItem = useCallback((id, updater) => {
        setFeaturedList((prev) =>
            prev.map((item) => (item.id === id ? updater(item) : item))
        );
    }, []);

    return (
        <MediaCacheContext.Provider
            value={{
                genres,
                featuredList,
                carouselVersion,
                homeItemsLimit,
                socialChannels,
                torrentEnabled,
                homeItems,
                catalogs,
                trackFilters,
                initialLoading,
                queryCache,
                setCachedQuery,
                updateFeaturedItem,
                refreshAll,
            }}
        >
            {children}
        </MediaCacheContext.Provider>
    );
}

export function useMediaCache() {
    return useContext(MediaCacheContext);
}
