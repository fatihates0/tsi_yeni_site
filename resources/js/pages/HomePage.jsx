import React, { useEffect, useRef, useState } from 'react';
import { Link } from 'react-router-dom';
import { ChevronLeft, ChevronRight } from 'lucide-react';
import AudioPackCard from '../components/AudioPackCard';
import { posterThumbUrl } from '../lib/posterUrl';
import TrailerModal from '../components/TrailerModal';
import { useApp } from '../context/AppContext';
import { useMediaCache } from '../context/MediaCacheContext';
import { api } from '../lib/api';

export default function HomePage() {
    const { categoryFilter, notify } = useApp();
    const {
        genres,
        featuredList,
        carouselVersion,
        homeItemsLimit,
        homeItems,
        initialLoading,
        queryCache,
        setCachedQuery,
        updateFeaturedItem,
    } = useMediaCache();
    const [filteredItems, setFilteredItems] = useState([]);
    const [heroIdx, setHeroIdx] = useState(0);
    const [activeGenre, setActiveGenre] = useState('Karışık');
    const [filterLoading, setFilterLoading] = useState(false);
    const [trailerMedia, setTrailerMedia] = useState(null);
    const [dragOffset, setDragOffset] = useState(0);
    const [isHeroHovered, setIsHeroHovered] = useState(false);
    const dragStartXRef = useRef(null);
    const didDragRef = useRef(false);

    const isAutoplayPaused = isHeroHovered || dragOffset !== 0 || Boolean(trailerMedia);

    const renderCountdownRing = (extraClass = '') => {
        if (featuredList.length < 2) return null;
        return (
            <div
                aria-hidden="true"
                className={`size-[40px] shrink-0 rounded-full bg-[#141a1fbf] backdrop-blur-sm border border-[#ffffff2e] flex items-center justify-center ${extraClass}`}
            >
                <svg className="size-[30px] -rotate-90" viewBox="0 0 24 24">
                    <circle
                        cx="12"
                        cy="12"
                        r="10"
                        fill="none"
                        stroke="rgba(255,255,255,0.22)"
                        strokeWidth="2.5"
                    />
                    <circle
                        key={`cd-${heroIdx}-${featuredList.length}`}
                        cx="12"
                        cy="12"
                        r="10"
                        fill="none"
                        stroke="#f5c518"
                        strokeWidth="2.5"
                        strokeLinecap="round"
                        className="hero-countdown-ring"
                        style={{ animationPlayState: isAutoplayPaused ? 'paused' : 'running' }}
                        onAnimationEnd={() => setHeroIdx((i) => (i + 1) % featuredList.length)}
                    />
                </svg>
            </div>
        );
    };

    const handleCarouselPointerDown = (e) => {
        if (featuredList.length < 2 || e.button !== 0) return;
        dragStartXRef.current = e.clientX;
        didDragRef.current = false;
    };

    const handleCarouselPointerMove = (e) => {
        if (dragStartXRef.current === null) return;
        const dx = e.clientX - dragStartXRef.current;
        if (Math.abs(dx) > 10) didDragRef.current = true;
        setDragOffset(Math.max(-90, Math.min(90, dx)));
    };

    const handleCarouselPointerEnd = (e) => {
        if (dragStartXRef.current === null) return;
        const dx = e.clientX - dragStartXRef.current;
        dragStartXRef.current = null;
        setDragOffset(0);
        if (dx <= -50) {
            setHeroIdx((i) => (i + 1) % featuredList.length);
        } else if (dx >= 50) {
            setHeroIdx((i) => (i - 1 + featuredList.length) % featuredList.length);
        }
    };

    const handleCarouselClickCapture = (e) => {
        if (didDragRef.current) {
            e.preventDefault();
            e.stopPropagation();
            didDragRef.current = false;
        }
    };

    const dragProps = {
        onPointerDown: handleCarouselPointerDown,
        onPointerMove: handleCarouselPointerMove,
        onPointerUp: handleCarouselPointerEnd,
        onPointerLeave: (e) => {
            setIsHeroHovered(false);
            handleCarouselPointerEnd(e);
        },
        onPointerEnter: () => setIsHeroHovered(true),
        onPointerCancel: handleCarouselPointerEnd,
        onClickCapture: handleCarouselClickCapture,
    };
    const dragStyle = dragOffset !== 0
        ? { transform: `translateX(${dragOffset * 0.35}px)`, transition: 'none' }
        : { transition: 'transform 220ms cubic-bezier(0.22, 1, 0.36, 1)' };

    const openHeroTrailer = async (item) => {
        if (!item) return;
        setTrailerMedia(item);
        if (!item.trailer_url && item.slug) {
            try {
                const res = await api.get(`/media/${item.slug}`);
                if (res.data?.trailer_url) {
                    setTrailerMedia(res.data);
                    updateFeaturedItem(item.id, (m) => ({ ...m, trailer_url: res.data.trailer_url }));
                }
            } catch {
                // Keep fallback preview modal open
            }
        }
    };

    const isDefaultHome = categoryFilter === 'all' && activeGenre === 'Karışık';
    const homeCacheKey = `home:${categoryFilter}:${activeGenre}:${homeItemsLimit}`;
    const cachedHome = queryCache[homeCacheKey];

    useEffect(() => {
        if (isDefaultHome) {
            setFilterLoading(false);
            return;
        }

        let mounted = true;
        if (cachedHome) {
            setFilteredItems(cachedHome.data);
            setFilterLoading(false);
            if (Date.now() - cachedHome.updatedAt < 60_000) {
                return () => {
                    mounted = false;
                };
            }
        } else {
            setFilterLoading(true);
        }

        const params = new URLSearchParams({
            status: 'published',
            limit: String(homeItemsLimit),
        });
        if (categoryFilter !== 'all') params.set('type', categoryFilter);
        if (activeGenre === 'Karışık') {
            params.set('sort', 'latest');
        } else if (activeGenre) {
            params.set('genre', activeGenre);
        }

        api.get(`/media?${params.toString()}`)
            .then((res) => {
                if (!mounted) return;
                const data = res.data || [];
                setFilteredItems(data);
                setCachedQuery(homeCacheKey, data);
            })
            .finally(() => mounted && setFilterLoading(false));

        return () => {
            mounted = false;
        };
    }, [categoryFilter, activeGenre, homeItemsLimit, isDefaultHome, homeCacheKey, cachedHome, setCachedQuery]);

    const items = isDefaultHome ? homeItems : (cachedHome ? cachedHome.data : filteredItems);
    const loading = isDefaultHome ? initialLoading.home : filterLoading;

    const hero = featuredList[heroIdx] || featuredList[0] || items[0];
    const nextHero = featuredList.length > 1 ? featuredList[(heroIdx + 1) % featuredList.length] : null;
    const thirdHero = featuredList.length > 2 ? featuredList[(heroIdx + 2) % featuredList.length] : null;
    const badge = hero?.best_track_badge;
    const heroSources = badge
        ? (badge.audio_sources?.length
            ? badge.audio_sources
            : (badge.audio_source_image_url || (badge.audio_source && badge.audio_source !== '-'))
                ? [{
                    audio_source: badge.audio_source,
                    audio_source_image_url: badge.audio_source_image_url,
                    audio_source_bg_color: badge.audio_source_bg_color,
                }]
                : [])
        : [];
    const validHeroSources = heroSources
        .filter((src) => src.audio_source_image_url || (src.audio_source && String(src.audio_source).trim() !== '' && String(src.audio_source).trim() !== '-'))
        .map((src) => ({
            label: src.audio_source ? String(src.audio_source).trim() : '',
            imageUrl: src.audio_source_image_url || null,
            bgColor: src.audio_source_bg_color || null,
        }));
    const heroPills = hero
        ? [
            hero.release_year ? String(hero.release_year).trim() : null,
            validHeroSources.length > 0 ? { sources: validHeroSources } : null,
            hero.imdb_rating !== null && hero.imdb_rating !== undefined && Number(hero.imdb_rating) > 0
                ? `IMDb ★ ${Number(hero.imdb_rating).toFixed(1)}`
                : null,
            hero.highest_bitrate ? String(hero.highest_bitrate).trim() : null,
            hero.highest_channels ? String(hero.highest_channels).trim() : null,
        ].filter(Boolean)
        : [];

    const renderHeroPills = (pillClassName) => heroPills.map((pill, idx) => {
        const sources = typeof pill === 'object' ? pill.sources : null;
        return (
            <span
                key={idx}
                style={sources?.length === 1 && sources[0].bgColor ? { backgroundColor: sources[0].bgColor } : undefined}
                className={`${pillClassName} inline-flex items-center`}
            >
                {sources ? sources.map((src, sIdx) => (
                    <React.Fragment key={sIdx}>
                        {sIdx > 0 && <span className="text-[#f9f8ff]/70 ml-0.5 mr-1.5">,</span>}
                        {src.imageUrl ? (
                            <img
                                src={src.imageUrl}
                                alt={src.label || ''}
                                className="h-3.5 sm:h-4 w-auto max-w-[56px] object-contain"
                            />
                        ) : (
                            <span>{src.label}</span>
                        )}
                    </React.Fragment>
                )) : pill}
            </span>
        );
    });

    const handleToggleFavorite = async (item) => {
        if (!item) return;
        try {
            const res = await api.post(`/favorites/${item.id}/toggle`);
            updateFeaturedItem(item.id, (f) => ({ ...f, is_favorited: res.favorited }));
            notify(res.message);
        } catch (err) {
            notify(err.message, 'error');
        }
    };

    return (
        <div className="flex flex-col gap-4 lg:gap-5 w-full">
            {/* Hero Carousel */}
            {hero && carouselVersion === 'v2' && (
                <div
                    {...dragProps}
                    className="relative h-[260px] sm:h-[300px] md:h-[clamp(220px,33vh,330px)] xl:h-[clamp(240px,35vh,370px)] 2xl:h-[clamp(270px,38vh,420px)] w-full select-none cursor-grab active:cursor-grabbing"
                >
                    {/* Slide 3 (Peek) — Figma 36:237 */}
                    {thirdHero && (
                        <button
                            key={`v2-third-${thirdHero.id}`}
                            type="button"
                            onClick={() => setHeroIdx((heroIdx + 2) % featuredList.length)}
                            title={`Sonraki: ${thirdHero.title}`}
                            className="hero-peek-enter hidden lg:block absolute right-0 top-[40px] bottom-[40px] w-[188px] rounded-[18px] overflow-hidden cursor-pointer group z-0 transition-transform duration-300 hover:-translate-x-1"
                        >
                            <img
                                src={posterThumbUrl(thirdHero.poster_url || thirdHero.backdrop_url)}
                                alt={thirdHero.title}
                                draggable={false}
                                className="absolute inset-0 size-full object-cover group-hover:scale-105 transition-transform duration-300"
                            />
                            <div className="absolute inset-0 bg-[#0a0f1459]" />
                        </button>
                    )}

                    {/* Slide 2 (Peek) — Figma 36:238 */}
                    {nextHero && (
                        <button
                            key={`v2-next-${nextHero.id}`}
                            type="button"
                            onClick={() => setHeroIdx((heroIdx + 1) % featuredList.length)}
                            title={`Sonraki: ${nextHero.title}`}
                            className={`hero-peek-enter hidden lg:block absolute top-[20px] bottom-[20px] w-[188px] rounded-[20px] overflow-hidden cursor-pointer group z-10 shadow-[-10px_0px_24px_0px_#00000073] transition-transform duration-300 hover:-translate-x-1 ${
                                thirdHero ? 'right-[104px]' : 'right-0'
                            }`}
                        >
                            <img
                                src={posterThumbUrl(nextHero.poster_url || nextHero.backdrop_url)}
                                alt={nextHero.title}
                                draggable={false}
                                className="absolute inset-0 size-full object-cover group-hover:scale-105 transition-transform duration-300"
                            />
                            <div className="absolute inset-0 bg-[#0a0f142e]" />
                        </button>
                    )}

                    {/* Slide 1 (Active) — Figma 36:239 */}
                    <div
                        style={dragStyle}
                        className={`relative h-full rounded-[24px] overflow-hidden bg-[#161e24] z-20 shadow-[8px_0px_28px_0px_#00000080] ${
                            thirdHero
                                ? 'lg:mr-[208px]'
                                : nextHero
                                    ? 'lg:mr-[104px]'
                                    : ''
                        }`}
                    >
                        <img
                            key={`v2-bg-${hero.id}`}
                            src={hero.backdrop_url || hero.poster_url}
                            alt={hero.title}
                            draggable={false}
                            style={{ objectPosition: `50% ${hero.backdrop_position_y ?? 20}%` }}
                            className="hero-backdrop-enter absolute inset-0 size-full object-cover"
                        />
                        <div className="absolute inset-0 bg-gradient-to-b from-[#0a0f141f] via-[#0a0f140d] via-[52%] to-[#0a0f14b8]" />

                        {/* Audio Metadata Pills — same fields as v1 */}
                        {heroPills.length > 0 && (
                            <div
                                key={`v2-pills-${hero.id}`}
                                className="hero-content-enter absolute left-4 right-4 top-4 sm:left-[24px] sm:right-[24px] sm:top-[22px] flex flex-wrap items-center gap-1.5 sm:gap-[8px]"
                            >
                                {renderHeroPills('bg-[#141a1f5c] backdrop-blur-md border border-[#ffffff29] px-2.5 py-1 sm:px-[12px] sm:py-[5px] rounded-full font-medium text-[#f9f8ff] text-[11px] sm:text-[12px] whitespace-nowrap')}
                            </div>
                        )}

                        {/* Trailer & Title — Figma 36:251 */}
                        <div
                            key={`v2-info-${hero.id}`}
                            className="hero-content-enter absolute left-4 right-[68px] bottom-4 sm:left-[24px] sm:right-[80px] sm:bottom-[24px] flex items-center gap-3 sm:gap-[16px]"
                        >
                            <button
                                type="button"
                                onClick={() => openHeroTrailer(hero)}
                                aria-label="Fragmanı oynat"
                                className="bg-[#ffffff47] hover:bg-[#f5c518] transition-colors flex items-center justify-center rounded-[24px] size-[40px] sm:size-[46px] shrink-0 cursor-pointer"
                            >
                                <img src="/assets/figma/03fd9800e96132f4.svg" alt="" className="size-[16px] sm:size-[18px]" />
                            </button>
                            <Link
                                to={hero.type === 'series' ? `/series/${hero.slug}` : `/movie/${hero.slug}`}
                                className="flex flex-col gap-[2px] text-[#f9f8ff] min-w-0 group"
                            >
                                <span className="font-semibold text-[15px] sm:text-[18px] leading-tight truncate group-hover:text-[#f5c518] transition-colors">
                                    {hero.title}
                                </span>
                                <span className="text-[12px] sm:text-[13px] text-[#f9f8ff]/90 whitespace-nowrap">
                                    Fragmanı oynat{hero.runtime_minutes ? `  •  ${Math.floor(hero.runtime_minutes / 60)}:${String(hero.runtime_minutes % 60).padStart(2, '0')}` : ''}
                                </span>
                            </Link>
                        </div>

                        {/* Favorite Button — Figma 36:258 */}
                        <button
                            type="button"
                            onClick={() => handleToggleFavorite(hero)}
                            title="Favorilere Ekle"
                            aria-label="Favorilere Ekle"
                            className={`absolute right-4 bottom-4 sm:right-[24px] sm:bottom-[24px] border flex items-center justify-center rounded-[21px] size-[38px] sm:size-[42px] cursor-pointer transition-colors ${
                                hero.is_favorited
                                    ? 'bg-[#f5c518]/25 border-[#f5c518]'
                                    : 'bg-[#0f141a6b] border-[#ffffff8c] hover:bg-[#1f2830]/90'
                            }`}
                        >
                            <img src="/assets/figma/b4f420afae896a4a.svg" alt="Favori" className="size-[18px]" />
                        </button>
                    </div>

                    {/* Carousel Pagination — Figma 36:261 */}
                    {featuredList.length > 1 && (
                        <>
                            <div className="hidden lg:flex items-center gap-[7px] absolute right-[2px] top-[4px] z-30">
                                {featuredList.map((item, idx) => {
                                    const isActive = idx === heroIdx % Math.max(1, featuredList.length);
                                    return (
                                        <button
                                            key={item.id}
                                            type="button"
                                            onClick={() => setHeroIdx(idx)}
                                            aria-label={`Slayt ${idx + 1}`}
                                            className={`rounded-full cursor-pointer transition-all duration-300 ${
                                                isActive
                                                    ? 'size-[7px] bg-[#f9f8ff] scale-110'
                                                    : 'size-[5px] bg-[#ffffff50] hover:bg-[#ffffff90]'
                                            }`}
                                        />
                                    );
                                })}
                            </div>
                            {renderCountdownRing('absolute right-[6px] bottom-[6px] z-30')}
                        </>
                    )}
                </div>
            )}

            {hero && carouselVersion === 'v1' && (
                <div
                    {...dragProps}
                    className="flex gap-[20px] items-stretch w-full select-none cursor-grab active:cursor-grabbing"
                >
                    <div
                        style={dragStyle}
                        className="relative h-[260px] sm:h-[300px] md:h-[clamp(220px,33vh,330px)] xl:h-[clamp(240px,35vh,370px)] 2xl:h-[clamp(270px,38vh,420px)] flex-1 rounded-[22px] overflow-hidden bg-[#161e24] border border-[#2a343c]/50"
                    >
                        <img
                            key={`v1-bg-${hero.id}`}
                            src={hero.backdrop_url || hero.poster_url}
                            alt={hero.title}
                            draggable={false}
                            style={{ objectPosition: `50% ${hero.backdrop_position_y ?? 20}%` }}
                            className="hero-backdrop-enter absolute inset-0 size-full object-cover"
                        />
                        <div className="absolute inset-0 bg-gradient-to-b from-[#0d141a1a] via-[#0d141a4d] to-[#0d141ae0]" />

                        {/* Audio Metadata Pills */}
                        {heroPills.length > 0 && (
                            <div
                                key={`v1-pills-${hero.id}`}
                                className="hero-content-enter absolute left-[24px] top-[22px] flex flex-wrap items-center gap-[8px]"
                            >
                                {renderHeroPills('bg-[#ffffff33] backdrop-blur-md px-[12px] py-[5px] rounded-[14px] font-medium text-[#f9f8ff] text-[12px] whitespace-nowrap')}
                            </div>
                        )}

                        {/* Bottom Bar: Trailer & Title + Hero Actions */}
                        <div
                            key={`v1-info-${hero.id}`}
                            className="hero-content-enter absolute left-[24px] right-[24px] bottom-[24px] flex flex-wrap items-center justify-between gap-4"
                        >
                            <button
                                onClick={() => openHeroTrailer(hero)}
                                className="flex gap-[16px] items-center text-left group cursor-pointer"
                            >
                                <div className="bg-[#ffffff47] group-hover:bg-[#f5c518] transition-colors flex items-center justify-center rounded-[24px] size-[46px] shrink-0">
                                    <img src="/assets/figma/03fd9800e96132f4.svg" alt="" className="size-[18px]" />
                                </div>
                                <div className="flex flex-col gap-[2px] text-[#f9f8ff]">
                                    <span className="font-semibold text-[18px] leading-tight group-hover:text-[#f5c518] transition-colors">
                                        {hero.title}
                                    </span>
                                    <span className="text-[13px] text-[#d1d5db]">
                                        Fragmanı oynat
                                    </span>
                                </div>
                            </button>

                            <div className="flex gap-[10px] items-center">
                                <Link
                                    to={hero.type === 'series' ? `/series/${hero.slug}` : `/movie/${hero.slug}`}
                                    className="bg-[#f5c518] hover:brightness-105 flex gap-[8px] items-center px-[18px] py-[10px] rounded-[20px] transition-all"
                                >
                                    <span className="font-bold text-[#0e1518] text-[13px] whitespace-nowrap">
                                        Detayı Gör
                                    </span>
                                </Link>
                                <button
                                    onClick={() => handleToggleFavorite(hero)}
                                    title="Favorilere Ekle"
                                    className={`border flex items-center justify-center rounded-[22px] size-[40px] cursor-pointer transition-colors ${hero.is_favorited
                                        ? 'bg-[#f5c518]/20 border-[#f5c518]'
                                        : 'bg-[#141a1fbf] border-[#ffffff4d] hover:bg-[#1f2830]'
                                        }`}
                                >
                                    <img src="/assets/figma/b4f420afae896a4a.svg" alt="Favori" className="size-[18px]" />
                                </button>
                                {renderCountdownRing()}
                            </div>
                        </div>
                    </div>

                    {/* Hero Next Peek */}
                    {nextHero && (
                        <button
                            key={`v1-next-${nextHero.id}`}
                            onClick={() => setHeroIdx((i) => (i + 1) % featuredList.length)}
                            className="hero-peek-enter hidden xl:block relative h-[clamp(240px,35vh,370px)] 2xl:h-[clamp(270px,38vh,420px)] w-[220px] 2xl:w-[260px] rounded-[20px] overflow-hidden shrink-0 group cursor-pointer border border-[#2a343c]/50"
                            title={`Sonraki: ${nextHero.title}`}
                        >
                            <img
                                src={posterThumbUrl(nextHero.poster_url)}
                                alt={nextHero.title}
                                draggable={false}
                                className="size-full object-cover group-hover:scale-105 transition-transform duration-300"
                            />
                            <div className="absolute inset-0 bg-gradient-to-t from-[#0d141ae6] via-transparent to-transparent" />
                            <div className="absolute bottom-4 left-4 right-4 text-left">
                                <p className="text-[11px] font-semibold text-[#f5c518]">SIRADAKİ</p>
                                <p className="text-[14px] font-semibold text-[#f9f8ff] truncate">{nextHero.title}</p>
                            </div>
                        </button>
                    )}
                </div>
            )}

            {/* Genre Filter Bar */}
            <div className="flex gap-2 sm:gap-[10px] items-center w-full">
                <div className="flex gap-2 sm:gap-[10px] items-center flex-1 min-w-0 overflow-x-auto no-scrollbar">
                    {genres.map((genre) => {
                        const active = activeGenre === genre;
                        return (
                            <button
                                key={genre}
                                onClick={() => setActiveGenre(genre)}
                                className={`px-3.5 py-1.5 sm:px-[20px] sm:py-[8px] rounded-[20px] text-[12px] sm:text-[13px] whitespace-nowrap shrink-0 cursor-pointer transition-colors ${active
                                    ? 'bg-[#f9f8ff] text-[#0e1518] font-semibold'
                                    : 'bg-[#1f2830] text-[#f9f8ff] font-medium hover:bg-[#263038]'
                                    }`}
                            >
                                {genre}
                            </button>
                        );
                    })}
                </div>
                <div className="flex gap-1.5 sm:gap-[10px] shrink-0">
                    <button
                        onClick={() => featuredList.length && setHeroIdx((i) => (i - 1 + featuredList.length) % featuredList.length)}
                        className="bg-[#1f2830] hover:bg-[#263038] flex items-center justify-center rounded-[12px] size-[36px] sm:size-[40px] cursor-pointer"
                    >
                        <ChevronLeft className="size-4 text-[#f9f8ff]" />
                    </button>
                    <button
                        onClick={() => featuredList.length && setHeroIdx((i) => (i + 1) % featuredList.length)}
                        className="bg-[#1f2830] hover:bg-[#263038] flex items-center justify-center rounded-[12px] size-[36px] sm:size-[40px] cursor-pointer"
                    >
                        <ChevronRight className="size-4 text-[#f9f8ff]" />
                    </button>
                </div>
            </div>

            {/* Audio Packs Row / Grid */}
            {loading ? (
                <div className="grid grid-cols-2 sm:grid-cols-3 md:grid-cols-4 lg:grid-cols-5 xl:grid-cols-6 2xl:grid-cols-8 gap-3 sm:gap-[20px] w-full">
                    {Array.from({ length: 6 }).map((_, i) => (
                        <div key={i} className="aspect-[188/300] w-full rounded-[16px] bg-[#161e24] animate-pulse" />
                    ))}
                </div>
            ) : items.length === 0 ? (
                <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-6 sm:p-10 text-center">
                    <p className="text-[#f9f8ff] font-semibold text-[15px] sm:text-[16px]">Aradığınız kriterlere uygun ses dosyası bulunamadı.</p>
                    <button
                        onClick={() => setActiveGenre('Karışık')}
                        className="mt-4 bg-[#f5c518] text-[#0e1518] font-bold text-[13px] px-5 py-2.5 rounded-[12px] cursor-pointer"
                    >
                        Tüm Dosyaları Göster
                    </button>
                </div>
            ) : (
                <div className="grid grid-cols-2 sm:grid-cols-3 md:grid-cols-4 lg:grid-cols-5 xl:grid-cols-6 2xl:grid-cols-8 gap-3 sm:gap-[20px] w-full">
                    {items.map((item) => (
                        <AudioPackCard key={item.id} item={item} />
                    ))}
                </div>
            )}

            {/* Trailer Preview Modal */}
            {trailerMedia && (
                <TrailerModal media={trailerMedia} onClose={() => setTrailerMedia(null)} />
            )}
        </div>
    );
}
