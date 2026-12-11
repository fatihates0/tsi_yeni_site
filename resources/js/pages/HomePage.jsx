import React, { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { ChevronLeft, ChevronRight, X } from 'lucide-react';
import AudioPackCard from '../components/AudioPackCard';
import { useApp } from '../context/AppContext';
import { api } from '../lib/api';

const GENRES = ['Popüler', 'Macera', 'Aksiyon', 'Komedi', 'Suç', 'Drama', 'Fantastik', 'Korku'];

export default function HomePage() {
    const { searchQuery, categoryFilter, notify, refreshRecentDownloads } = useApp();
    const [items, setItems] = useState([]);
    const [featuredList, setFeaturedList] = useState([]);
    const [heroIdx, setHeroIdx] = useState(0);
    const [activeGenre, setActiveGenre] = useState('Aksiyon');
    const [loading, setLoading] = useState(true);
    const [trailerOpen, setTrailerOpen] = useState(false);

    useEffect(() => {
        let mounted = true;
        setLoading(true);
        const params = new URLSearchParams({ status: 'published' });
        if (categoryFilter !== 'all') params.set('type', categoryFilter);
        if (searchQuery.trim()) params.set('search', searchQuery.trim());
        if (activeGenre && activeGenre !== 'Popüler') params.set('genre', activeGenre);

        api.get(`/media?${params.toString()}`)
            .then((res) => {
                if (!mounted) return;
                setItems(res.data || []);
            })
            .finally(() => mounted && setLoading(false));

        return () => {
            mounted = false;
        };
    }, [searchQuery, categoryFilter, activeGenre]);

    useEffect(() => {
        api.get('/media?status=published&featured=1').then((res) => {
            setFeaturedList(res.data || []);
        });
    }, []);

    const hero = featuredList[heroIdx] || featuredList[0] || items[0];
    const nextHero = featuredList.length > 1 ? featuredList[(heroIdx + 1) % featuredList.length] : null;

    const handleToggleFavorite = async (item) => {
        if (!item) return;
        try {
            const res = await api.post(`/favorites/${item.id}/toggle`);
            setFeaturedList((prev) =>
                prev.map((f) => (f.id === item.id ? { ...f, is_favorited: res.favorited } : f))
            );
            notify(res.message);
        } catch (err) {
            notify(err.message, 'error');
        }
    };

    const handleQuickDownload = async (item) => {
        if (!item) return;
        try {
            const detail = await api.get(`/media/${item.slug}`);
            const firstTrack = detail.data?.tracks?.[0];
            if (!firstTrack) {
                notify('Bu paket için henüz ses dosyası eklenmemiş.', 'error');
                return;
            }
            const res = await api.post(`/tracks/${firstTrack.id}/download`);
            notify(res.message);
            refreshRecentDownloads();
        } catch (err) {
            notify(err.message, 'error');
        }
    };

    return (
        <div className="flex flex-col gap-[24px] w-full">
            {/* Hero Carousel */}
            {hero && (
                <div className="flex gap-[20px] items-start w-full">
                    <div className="relative h-[360px] xl:h-[400px] flex-1 rounded-[22px] overflow-hidden bg-[#161e24] border border-[#2a343c]/50">
                        <img
                            src={hero.backdrop_url || hero.poster_url}
                            alt={hero.title}
                            className="absolute inset-0 size-full object-cover"
                        />
                        <div className="absolute inset-0 bg-gradient-to-b from-[#0d141a1a] via-[#0d141a4d] to-[#0d141ae0]" />

                        {/* Audio Metadata Pills */}
                        <div className="absolute left-[24px] top-[22px] flex flex-wrap gap-[8px]">
                            {['Türkçe Dublaj', hero.primary_format, hero.file_size_text, hero.release_year, hero.fps].map(
                                (pill, idx) => (
                                    <span
                                        key={idx}
                                        className="bg-[#ffffff33] backdrop-blur-md px-[12px] py-[5px] rounded-[14px] font-medium text-[#f9f8ff] text-[12px] whitespace-nowrap"
                                    >
                                        {pill}
                                    </span>
                                )
                            )}
                        </div>

                        {/* Bottom Bar: Trailer & Title + Hero Actions */}
                        <div className="absolute left-[24px] right-[24px] bottom-[24px] flex flex-wrap items-center justify-between gap-4">
                            <button
                                onClick={() => setTrailerOpen(true)}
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
                                        Fragmanı oynat • {hero.trailer_duration || '2:30'}
                                    </span>
                                </div>
                            </button>

                            <div className="flex gap-[10px] items-center">
                                <button
                                    onClick={() => handleQuickDownload(hero)}
                                    className="bg-[#f5c518] hover:brightness-105 flex gap-[8px] items-center px-[18px] py-[10px] rounded-[20px] cursor-pointer transition-all"
                                >
                                    <img src="/assets/figma/ab9e73bd5d0fe5ee.svg" alt="" className="size-[16px]" />
                                    <span className="font-bold text-[#0e1518] text-[13px] whitespace-nowrap">
                                        Türkçe Ses İndir
                                    </span>
                                </button>
                                <Link
                                    to={hero.type === 'series' ? `/series/${hero.slug}` : `/movie/${hero.slug}`}
                                    className="bg-[#141a1fbf] hover:bg-[#1f2830] border border-[#ffffff4d] px-[14px] py-[9px] rounded-[20px] text-[12px] font-semibold text-[#f9f8ff] whitespace-nowrap transition-colors"
                                >
                                    Detay
                                </Link>
                                <button
                                    onClick={() => handleToggleFavorite(hero)}
                                    title="Favorilere Ekle"
                                    className={`border flex items-center justify-center rounded-[22px] size-[40px] cursor-pointer transition-colors ${
                                        hero.is_favorited
                                            ? 'bg-[#f5c518]/20 border-[#f5c518]'
                                            : 'bg-[#141a1fbf] border-[#ffffff4d] hover:bg-[#1f2830]'
                                    }`}
                                >
                                    <img src="/assets/figma/b4f420afae896a4a.svg" alt="Favori" className="size-[18px]" />
                                </button>
                            </div>
                        </div>
                    </div>

                    {/* Hero Next Peek */}
                    {nextHero && (
                        <button
                            onClick={() => setHeroIdx((i) => (i + 1) % featuredList.length)}
                            className="hidden xl:block relative h-[360px] xl:h-[400px] w-[220px] 2xl:w-[260px] rounded-[20px] overflow-hidden shrink-0 group cursor-pointer border border-[#2a343c]/50"
                            title={`Sonraki: ${nextHero.title}`}
                        >
                            <img
                                src={nextHero.poster_url}
                                alt={nextHero.title}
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
            <div className="flex gap-[10px] items-center w-full overflow-x-auto pb-1">
                <div className="flex gap-[10px] items-center flex-1">
                    {GENRES.map((genre) => {
                        const active = activeGenre === genre;
                        return (
                            <button
                                key={genre}
                                onClick={() => setActiveGenre(genre)}
                                className={`px-[20px] py-[8px] rounded-[20px] text-[13px] whitespace-nowrap cursor-pointer transition-colors ${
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
                <div className="flex gap-[10px] shrink-0">
                    <button
                        onClick={() => featuredList.length && setHeroIdx((i) => (i - 1 + featuredList.length) % featuredList.length)}
                        className="bg-[#1f2830] hover:bg-[#263038] flex items-center justify-center rounded-[12px] size-[40px] cursor-pointer"
                    >
                        <ChevronLeft className="size-4 text-[#f9f8ff]" />
                    </button>
                    <button
                        onClick={() => featuredList.length && setHeroIdx((i) => (i + 1) % featuredList.length)}
                        className="bg-[#1f2830] hover:bg-[#263038] flex items-center justify-center rounded-[12px] size-[40px] cursor-pointer"
                    >
                        <ChevronRight className="size-4 text-[#f9f8ff]" />
                    </button>
                </div>
            </div>

            {/* Audio Packs Row / Grid */}
            {loading ? (
                <div className="grid grid-cols-2 sm:grid-cols-3 md:grid-cols-4 lg:grid-cols-5 xl:grid-cols-6 gap-[20px] w-full">
                    {Array.from({ length: 6 }).map((_, i) => (
                        <div key={i} className="aspect-[188/300] w-full rounded-[16px] bg-[#161e24] animate-pulse" />
                    ))}
                </div>
            ) : items.length === 0 ? (
                <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-10 text-center">
                    <p className="text-[#f9f8ff] font-semibold text-[16px]">Aradığınız kriterlere uygun ses paketi bulunamadı.</p>
                    <button
                        onClick={() => setActiveGenre('Popüler')}
                        className="mt-4 bg-[#f5c518] text-[#0e1518] font-bold text-[13px] px-5 py-2.5 rounded-[12px] cursor-pointer"
                    >
                        Tüm Paketleri Göster
                    </button>
                </div>
            ) : (
                <div className="grid grid-cols-2 sm:grid-cols-3 md:grid-cols-4 lg:grid-cols-5 xl:grid-cols-6 gap-[20px] w-full">
                    {items.map((item) => (
                        <AudioPackCard key={item.id} item={item} />
                    ))}
                </div>
            )}

            {/* Trailer Preview Modal */}
            {trailerOpen && hero && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/80 backdrop-blur-sm p-4">
                    <div className="bg-[#161e24] border border-[#2a343c] rounded-[22px] w-full max-w-2xl overflow-hidden">
                        <div className="flex items-center justify-between px-6 py-4 border-b border-[#2a343c]">
                            <div>
                                <h3 className="font-bold text-[16px] text-[#f9f8ff]">{hero.title} — Türkçe Dublaj Önizleme</h3>
                                <p className="text-[12px] text-[#959ca3]">{hero.primary_format} • {hero.fps}</p>
                            </div>
                            <button
                                onClick={() => setTrailerOpen(false)}
                                className="text-[#959ca3] hover:text-[#f9f8ff] cursor-pointer"
                            >
                                <X className="size-5" />
                            </button>
                        </div>
                        <div className="relative h-72 bg-[#0e1518] flex items-center justify-center">
                            <img src={hero.backdrop_url} alt={hero.title} className="size-full object-cover opacity-40" />
                            <div className="absolute inset-0 flex flex-col items-center justify-center gap-3 p-6 text-center">
                                <div className="size-16 rounded-full bg-[#f5c518] flex items-center justify-center shadow-lg">
                                    <img src="/assets/figma/03fd9800e96132f4.svg" alt="" className="size-6 invert" />
                                </div>
                                <p className="text-[#f9f8ff] font-semibold text-[15px]">
                                    Stüdyo Ses Önizlemesi Hazır ({hero.trailer_duration})
                                </p>
                                <p className="text-[#959ca3] text-[12px] max-w-md">{hero.description}</p>
                            </div>
                        </div>
                    </div>
                </div>
            )}
        </div>
    );
}
