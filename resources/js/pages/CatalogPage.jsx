import React, { useEffect, useState } from 'react';
import { ChevronLeft, ChevronRight } from 'lucide-react';
import AudioPackCard from '../components/AudioPackCard';
import { useMediaCache } from '../context/MediaCacheContext';
import { api } from '../lib/api';

const FILTER_LABELS = { codec: 'Codec', channels: 'Kanal', source: 'Kaynak', fps: 'FPS' };

const GENRES = ['Tümü', 'Aksiyon', 'Macera', 'Komedi', 'Suç', 'Drama', 'Fantastik', 'Korku'];

function getGridColumns() {
    if (typeof window === 'undefined') return 6;
    const w = window.innerWidth;
    if (w >= 1536) return 8;
    if (w >= 1280) return 6;
    if (w >= 1024) return 5;
    if (w >= 768) return 4;
    if (w >= 640) return 3;
    return 2;
}

export default function CatalogPage({ type }) {
    const { catalogs, trackFilters, initialLoading, queryCache, setCachedQuery } = useMediaCache();
    const [filteredItems, setFilteredItems] = useState([]);
    const [activeGenre, setActiveGenre] = useState('Tümü');
    const [filterLoading, setFilterLoading] = useState(false);
    const [cols, setCols] = useState(getGridColumns);
    const [page, setPage] = useState(1);
    const [search, setSearch] = useState('');
    const [filters, setFilters] = useState({});
    const [loadError, setLoadError] = useState('');

    const filterOptions = trackFilters[type] || {};
    const hasActiveFilter =
        activeGenre !== 'Tümü' ||
        search.trim() !== '' ||
        Object.values(filters).some(Boolean);
    const catalogCacheKey = `catalog:${type}:${activeGenre}:${search.trim()}:${JSON.stringify(filters)}`;
    const cachedCatalog = queryCache[catalogCacheKey];

    const isSeries = type === 'series';
    const isDocumentary = type === 'documentary';
    const title = isDocumentary
        ? 'Türkçe Belgesel Ses Dosyaları'
        : isSeries
        ? 'Türkçe Dizi Ses Dosyaları'
        : 'Türkçe Film Ses Dosyaları';
    const subtitle = isDocumentary
        ? 'Türkçe dublajlı ve senkronlu belgesel arşivleri'
        : isSeries
        ? 'Sezon ve bölüm bazlı senkronlu Türkçe dublaj arşivleri'
        : 'BluRay, Remux ve WEB-DL sürümleriyle tam senkronlu film dublajları';
    const unitLabel = isDocumentary ? 'belgesel' : isSeries ? 'dizi' : 'film';

    useEffect(() => {
        const onResize = () => setCols(getGridColumns());
        window.addEventListener('resize', onResize);
        return () => window.removeEventListener('resize', onResize);
    }, []);

    useEffect(() => {
        setPage(1);
    }, [type, activeGenre, search, filters]);

    useEffect(() => {
        setFilters({});
        setActiveGenre('Tümü');
        setSearch('');
        setLoadError('');
    }, [type]);

    useEffect(() => {
        if (!hasActiveFilter) {
            setFilterLoading(false);
            setLoadError('');
            return;
        }

        let mounted = true;
        if (cachedCatalog) {
            setFilteredItems(cachedCatalog.data);
            setFilterLoading(false);
            if (Date.now() - cachedCatalog.updatedAt < 60_000) {
                return () => {
                    mounted = false;
                };
            }
        } else {
            setFilterLoading(true);
        }

        const params = new URLSearchParams({
            status: 'published',
            type,
            sort: 'latest',
        });
        if (activeGenre !== 'Tümü') params.set('genre', activeGenre);

        if (search.trim()) params.set('search', search.trim());
        Object.entries(filters).forEach(([key, value]) => { if (value) params.set(key, value); });
        setLoadError('');
        const timer = setTimeout(() => {
            api.get('/media?' + params.toString())
                .then((res) => {
                    if (!mounted) return;
                    const data = res.data || [];
                    setFilteredItems(data);
                    setCachedQuery(catalogCacheKey, data);
                })
                .catch((error) => { if (mounted) setLoadError(error.message); })
                .finally(() => { if (mounted) setFilterLoading(false); });
        }, 250);

        return () => {
            mounted = false;
            clearTimeout(timer);
        };
    }, [type, activeGenre, search, filters, hasActiveFilter, catalogCacheKey, cachedCatalog, setCachedQuery]);

    const items = hasActiveFilter ? (cachedCatalog ? cachedCatalog.data : filteredItems) : (catalogs[type] || []);
    const loading = hasActiveFilter ? filterLoading : Boolean(initialLoading[type]);

    const pageSize = cols * 3;
    const totalPages = Math.max(1, Math.ceil(items.length / pageSize));
    const currentPage = Math.min(page, totalPages);
    const pagedItems = items.slice((currentPage - 1) * pageSize, currentPage * pageSize);

    const goToPage = (next) => {
        const clamped = Math.max(1, Math.min(totalPages, next));
        setPage(clamped);
        window.scrollTo({ top: 0, behavior: 'smooth' });
    };

    return (
        <div className="flex flex-col gap-4 sm:gap-[22px] w-full">
            <div className="flex flex-wrap items-center justify-between gap-3 sm:gap-4">
                <div className="flex flex-col gap-1 w-full">
                    <div className="flex items-center justify-between sm:justify-start gap-2.5 flex-wrap">
                        <h1 className="font-bold text-[#f9f8ff] text-[20px] sm:text-[26px] leading-tight">{title}</h1>
                        <div className="bg-[#1f2830] border border-[#2a343c]/60 px-2.5 py-1 sm:px-[12px] sm:py-[4px] rounded-[10px] sm:rounded-[12px] shrink-0">
                            <span className="font-semibold text-[#f5c518] text-[12px] sm:text-[13px] whitespace-nowrap">
                                {items.length} {unitLabel}
                            </span>
                        </div>
                    </div>
                    <p className="text-[12px] sm:text-[13px] text-[#959ca3]">{subtitle}</p>
                </div>
            </div>

            <div className="grid grid-cols-2 sm:flex sm:flex-wrap gap-2.5 sm:gap-3 w-full">
                <input
                    type="search"
                    aria-label="Yapım ara"
                    placeholder="Türkçe ad, orijinal ad veya IMDb ID"
                    value={search}
                    onChange={(event) => setSearch(event.target.value)}
                    className="col-span-2 sm:min-w-60 sm:flex-1 w-full bg-[#1f2830] border border-[#2a343c] px-3.5 py-2.5 sm:py-2 rounded-[12px] text-[13px] text-[#f9f8ff] placeholder-[#959ca3] outline-none focus:border-[#f5c518]/50 transition-colors"
                />
                {Object.entries(FILTER_LABELS).map(([key, label]) => (
                    <select key={key} aria-label={label} value={filters[key] || ''}
                        disabled={!filterOptions[key]?.length}
                        onChange={(event) => setFilters((previous) => ({ ...previous, [key]: event.target.value }))}
                        className="w-full sm:w-auto bg-[#1f2830] border border-[#2a343c] px-2.5 sm:px-3 py-2.5 sm:py-2 rounded-[12px] text-[12px] sm:text-[13px] text-[#f9f8ff] disabled:opacity-50 truncate outline-none focus:border-[#f5c518]/50">
                        <option value="">Tüm {label} seçenekleri</option>
                        {(filterOptions[key] || []).map((value) => <option key={value} value={value}>{value}</option>)}
                    </select>
                ))}
            </div>

            {/* Genre Filter Bar */}
            <div className="flex gap-2 sm:gap-[10px] items-center w-full overflow-x-auto no-scrollbar pb-0.5">
                {GENRES.map((genre) => {
                    const active = activeGenre === genre;
                    return (
                        <button
                            key={genre}
                            onClick={() => setActiveGenre(genre)}
                            className={`px-3.5 py-1.5 sm:px-[20px] sm:py-[8px] rounded-[20px] text-[12px] sm:text-[13px] whitespace-nowrap shrink-0 cursor-pointer transition-colors ${
                                active
                                    ? 'bg-[#f9f8ff] text-[#0e1518] font-semibold'
                                    : 'bg-[#1f2830] text-[#f9f8ff] font-medium hover:bg-[#263038]'
                            }`}
                        >
                            {genre}
                        </button>
                    );
                })}
            </div>

            {loading ? (
                <div className="grid grid-cols-2 sm:grid-cols-3 md:grid-cols-4 lg:grid-cols-5 xl:grid-cols-6 2xl:grid-cols-8 gap-3 sm:gap-[20px] w-full">
                    {Array.from({ length: 6 }).map((_, i) => (
                        <div key={i} className="aspect-[188/300] w-full rounded-[16px] bg-[#161e24] animate-pulse" />
                    ))}
                </div>
            ) : loadError ? (
                <p role="alert" className="text-[13px] text-red-300">{loadError}</p>
            ) : items.length === 0 ? (
                <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-6 sm:p-10 text-center">
                    <p className="text-[#f9f8ff] font-semibold text-[15px] sm:text-[16px]">
                        Bu kategoride eşleşen {unitLabel} ses dosyası bulunamadı.
                    </p>
                    <button
                        onClick={() => { setActiveGenre('Tümü'); setSearch(''); setFilters({}); }}
                        className="mt-4 bg-[#f5c518] text-[#0e1518] font-bold text-[13px] px-5 py-2.5 rounded-[12px] cursor-pointer"
                    >
                        Tümünü Göster
                    </button>
                </div>
            ) : (
                <>
                    <div className="grid grid-cols-2 sm:grid-cols-3 md:grid-cols-4 lg:grid-cols-5 xl:grid-cols-6 2xl:grid-cols-8 gap-3 sm:gap-[20px] w-full">
                        {pagedItems.map((item) => (
                            <AudioPackCard key={item.id} item={item} />
                        ))}
                    </div>

                    {totalPages > 1 && (
                        <div className="flex items-center justify-center gap-2 pt-2 flex-wrap">
                            <button
                                onClick={() => goToPage(currentPage - 1)}
                                disabled={currentPage <= 1}
                                className="flex items-center gap-1 bg-[#1f2830] hover:bg-[#263038] disabled:opacity-40 disabled:pointer-events-none text-[#f9f8ff] text-[13px] font-medium px-3.5 py-2 rounded-[12px] cursor-pointer transition-colors"
                            >
                                <ChevronLeft className="size-4" />
                                Önceki
                            </button>

                            {Array.from({ length: totalPages }, (_, i) => i + 1).map((p) => (
                                <button
                                    key={p}
                                    onClick={() => goToPage(p)}
                                    className={`min-w-[38px] h-[38px] px-2 rounded-[12px] text-[13px] font-semibold cursor-pointer transition-colors ${
                                        p === currentPage
                                            ? 'bg-[#f5c518] text-[#0e1518]'
                                            : 'bg-[#1f2830] text-[#f9f8ff] hover:bg-[#263038]'
                                    }`}
                                >
                                    {p}
                                </button>
                            ))}

                            <button
                                onClick={() => goToPage(currentPage + 1)}
                                disabled={currentPage >= totalPages}
                                className="flex items-center gap-1 bg-[#1f2830] hover:bg-[#263038] disabled:opacity-40 disabled:pointer-events-none text-[#f9f8ff] text-[13px] font-medium px-3.5 py-2 rounded-[12px] cursor-pointer transition-colors"
                            >
                                Sonraki
                                <ChevronRight className="size-4" />
                            </button>
                        </div>
                    )}
                </>
            )}
        </div>
    );
}
