import React, { useEffect, useState } from 'react';
import { CalendarClock } from 'lucide-react';
import Pagination from '../components/Pagination';
import { usePageParam } from '../hooks/usePageParam';
import { api } from '../lib/api';
import { posterThumbUrl } from '../lib/posterUrl';

const PER_PAGE = 16;

const STAGE_STYLE = {
    'Sıraya Alındı': 'bg-slate-500/85 text-white',
    'Senkron Yapılıyor': 'bg-sky-500/90 text-white',
    'İşleniyor': 'bg-amber-500/90 text-[#0e1518]',
    'Yakında Yayında': 'bg-[#f5c518] text-[#0e1518]',
};

export default function ComingSoonPage() {
    const [items, setItems] = useState([]);
    const [loading, setLoading] = useState(true);
    const [page, setPage] = usePageParam();

    useEffect(() => {
        api.get('/media?status=coming_soon')
            .then((res) => setItems(res.data || []))
            .catch(() => {})
            .finally(() => setLoading(false));
    }, []);

    return (
        <div className="flex flex-col gap-[24px] w-full">
            <div className="flex items-center justify-between gap-3">
                <h1 className="font-bold text-[#f9f8ff] text-[20px] sm:text-[26px]">Yakında Eklenecek Ses Dosyaları</h1>
                {!loading && items.length > 0 && (
                    <span className="text-[12px] text-[#959ca3] whitespace-nowrap">
                        {items.length} içerik
                    </span>
                )}
            </div>

            {loading ? (
                <div className="py-16 text-center text-[13px] text-[#959ca3]">Yükleniyor...</div>
            ) : items.length === 0 ? (
                <div className="bg-[#161e24] border border-[#2a343c]/60 rounded-[20px] py-16 px-6 text-center flex flex-col items-center gap-2">
                    <CalendarClock className="size-8 text-[#959ca3]" />
                    <p className="text-[14px] text-[#f9f8ff] font-semibold">Yakında eklenecek içerik bulunmuyor.</p>
                </div>
            ) : (
                <>
                <div className="grid grid-cols-2 sm:grid-cols-3 md:grid-cols-4 lg:grid-cols-5 xl:grid-cols-6 2xl:grid-cols-8 gap-[18px] w-full">
                    {items.slice((page - 1) * PER_PAGE, page * PER_PAGE).map((item) => {
                        const stage = item.release_badge || 'Yakında';
                        const badgeCls = STAGE_STYLE[stage] || 'bg-[#f5c518] text-[#0e1518]';
                        return (
                            <div
                                key={item.id}
                                className="flex flex-col gap-2.5 group"
                            >
                                <div className="relative aspect-[2/3] w-full rounded-[16px] overflow-hidden bg-[#161e24] border border-[#2a343c]/60 group-hover:border-[#f5c518]/60 transition-colors">
                                    {item.poster_url ? (
                                        <img
                                            src={posterThumbUrl(item.poster_url)}
                                            alt={item.title}
                                            className="size-full object-cover group-hover:scale-[1.03] transition-transform duration-300"
                                        />
                                    ) : (
                                        <div className="size-full flex items-center justify-center text-[#6c757d]">
                                            <CalendarClock className="size-8" />
                                        </div>
                                    )}
                                    <span
                                        className={`absolute top-2.5 left-2.5 max-w-[calc(100%-20px)] truncate px-2.5 py-1 rounded-[8px] font-bold text-[10px] shadow ${badgeCls}`}
                                        title={stage}
                                    >
                                        {stage}
                                    </span>
                                    {item.imdb_rating && (
                                        <span className="absolute bottom-2.5 right-2.5 bg-[#0e1518]/85 backdrop-blur-sm text-[#f5c518] font-bold text-[11px] px-2 py-0.5 rounded-[7px]">
                                            ★ {Number(item.imdb_rating).toFixed(1)}
                                        </span>
                                    )}
                                </div>
                                <div className="flex flex-col gap-0.5 min-w-0 px-0.5">
                                    <p className="font-semibold text-[#f9f8ff] text-[14px] truncate" title={item.title}>
                                        {item.title}
                                    </p>
                                    <p className="text-[#959ca3] text-[11px] truncate">
                                        {[item.type === 'series' ? 'Dizi' : item.type === 'documentary' ? 'Belgesel' : 'Film', item.release_year].filter(Boolean).join(' • ')}
                                    </p>
                                </div>
                            </div>
                        );
                    })}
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
