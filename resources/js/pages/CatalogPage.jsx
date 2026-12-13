import React, { useEffect, useState } from 'react';
import AudioPackCard from '../components/AudioPackCard';
import { useApp } from '../context/AppContext';
import { api } from '../lib/api';

const GENRES = ['Tümü', 'Aksiyon', 'Macera', 'Komedi', 'Suç', 'Drama', 'Fantastik', 'Korku'];

export default function CatalogPage({ type }) {
    const { searchQuery } = useApp();
    const [items, setItems] = useState([]);
    const [activeGenre, setActiveGenre] = useState('Tümü');
    const [loading, setLoading] = useState(true);

    const isSeries = type === 'series';
    const isDocumentary = type === 'documentary';
    const title = isDocumentary
        ? 'Türkçe Belgesel Ses Paketleri'
        : isSeries
        ? 'Türkçe Dizi Ses Paketleri'
        : 'Türkçe Film Ses Paketleri';
    const subtitle = isDocumentary
        ? 'Türkçe dublajlı ve senkronlu belgesel arşivleri'
        : isSeries
        ? 'Sezon ve bölüm bazlı senkronlu Türkçe dublaj arşivleri'
        : 'BluRay, Remux ve WEB-DL sürümleriyle tam senkronlu film dublajları';
    const unitLabel = isDocumentary ? 'belgesel' : isSeries ? 'dizi' : 'film';

    useEffect(() => {
        let mounted = true;
        setLoading(true);
        const params = new URLSearchParams({
            status: 'published',
            type,
            sort: 'latest',
        });
        if (activeGenre !== 'Tümü') params.set('genre', activeGenre);
        if (searchQuery.trim()) params.set('search', searchQuery.trim());

        api.get(`/media?${params.toString()}`)
            .then((res) => {
                if (mounted) setItems(res.data || []);
            })
            .finally(() => mounted && setLoading(false));

        return () => {
            mounted = false;
        };
    }, [type, activeGenre, searchQuery]);

    return (
        <div className="flex flex-col gap-[22px] w-full">
            <div className="flex flex-wrap items-center justify-between gap-4">
                <div className="flex flex-col gap-1">
                    <div className="flex items-center gap-3 flex-wrap">
                        <h1 className="font-bold text-[#f9f8ff] text-[26px]">{title}</h1>
                        <div className="bg-[#1f2830] px-[12px] py-[4px] rounded-[12px]">
                            <span className="font-semibold text-[#f5c518] text-[13px]">
                                {items.length} {unitLabel}
                            </span>
                        </div>
                    </div>
                    <p className="text-[13px] text-[#959ca3]">{subtitle}</p>
                </div>
            </div>

            {/* Genre Filter Bar */}
            <div className="flex gap-[10px] items-center w-full overflow-x-auto pb-1">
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

            {loading ? (
                <div className="grid grid-cols-2 sm:grid-cols-3 md:grid-cols-4 lg:grid-cols-5 xl:grid-cols-6 2xl:grid-cols-8 gap-[20px] w-full">
                    {Array.from({ length: 6 }).map((_, i) => (
                        <div key={i} className="aspect-[188/300] w-full rounded-[16px] bg-[#161e24] animate-pulse" />
                    ))}
                </div>
            ) : items.length === 0 ? (
                <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-10 text-center">
                    <p className="text-[#f9f8ff] font-semibold text-[16px]">
                        Bu kategoride eşleşen {unitLabel} ses paketi bulunamadı.
                    </p>
                    <button
                        onClick={() => setActiveGenre('Tümü')}
                        className="mt-4 bg-[#f5c518] text-[#0e1518] font-bold text-[13px] px-5 py-2.5 rounded-[12px] cursor-pointer"
                    >
                        Tümünü Göster
                    </button>
                </div>
            ) : (
                <div className="grid grid-cols-2 sm:grid-cols-3 md:grid-cols-4 lg:grid-cols-5 xl:grid-cols-6 2xl:grid-cols-8 gap-[20px] w-full">
                    {items.map((item) => (
                        <AudioPackCard key={item.id} item={item} />
                    ))}
                </div>
            )}
        </div>
    );
}
