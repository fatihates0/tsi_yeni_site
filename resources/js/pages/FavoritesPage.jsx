import React, { useEffect, useRef, useState } from 'react';
import AudioPackCard from '../components/AudioPackCard';
import Pagination from '../components/Pagination';
import { usePageParam } from '../hooks/usePageParam';
import { api } from '../lib/api';

const PER_PAGE = 16;

export default function FavoritesPage() {
    const [items, setItems] = useState([]);
    const [counts, setCounts] = useState({ all: 0, movie: 0, series: 0 });
    const [filter, setFilter] = useState('all');
    const [loading, setLoading] = useState(true);
    const [page, setPage] = usePageParam();
    const prevFilterRef = useRef(filter);

    useEffect(() => {
        if (prevFilterRef.current !== filter) {
            prevFilterRef.current = filter;
            setPage(1, { replace: true });
        }
    }, [filter, setPage]);

    useEffect(() => {
        setLoading(true);
        api.get(`/favorites?filter=${filter}`)
            .then((res) => {
                setItems(res.data || []);
                if (res.counts) setCounts(res.counts);
            })
            .finally(() => setLoading(false));
    }, [filter]);

    const tabs = [
        { id: 'all', label: `Tümü (${counts.all})` },
        { id: 'movie', label: `Filmler (${counts.movie})` },
        { id: 'series', label: `Diziler (${counts.series})` },
        { id: 'hires', label: 'DTS-HD / EAC3' },
    ];

    return (
        <div className="flex flex-col gap-[22px] w-full">
            <div className="flex gap-[16px] items-center flex-wrap">
                <h1 className="font-bold text-[#f9f8ff] text-[20px] sm:text-[26px]">Favori Ses Dosyalarım</h1>
                <div className="bg-[#1f2830] px-[12px] py-[4px] rounded-[12px]">
                    <span className="font-semibold text-[#f5c518] text-[13px]">{counts.all} kayıtlı dosya</span>
                </div>
            </div>

            <div className="flex gap-[10px] items-center flex-wrap">
                {tabs.map((tab) => {
                    const active = filter === tab.id;
                    return (
                        <button
                            key={tab.id}
                            onClick={() => setFilter(tab.id)}
                            className={`px-[20px] py-[8px] rounded-[20px] text-[13px] cursor-pointer transition-colors ${
                                active
                                    ? 'bg-[#f9f8ff] text-[#0e1518] font-semibold'
                                    : 'bg-[#1f2830] text-[#f9f8ff] font-medium hover:bg-[#263038]'
                            }`}
                        >
                            {tab.label}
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
            ) : items.length === 0 ? (
                <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-10 text-center text-[#959ca3]">
                    Bu filtrede kayıtlı favori ses dosyası bulunmuyor.
                </div>
            ) : (
                <>
                    <div className="grid grid-cols-2 sm:grid-cols-3 md:grid-cols-4 lg:grid-cols-5 xl:grid-cols-6 2xl:grid-cols-8 gap-3 sm:gap-[20px] w-full">
                        {items.slice((page - 1) * PER_PAGE, page * PER_PAGE).map((item) => (
                            <AudioPackCard key={item.id} item={item} />
                        ))}
                    </div>
                    <Pagination
                        page={page}
                        totalPages={Math.max(1, Math.ceil(items.length / PER_PAGE))}
                        onPageChange={setPage}
                    />
                </>
            )}
        </div>
    );
}
