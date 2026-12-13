import React, { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import AudioPackCard from '../components/AudioPackCard';
import { api } from '../lib/api';

const PERIODS = [
    { id: 'today', label: 'Bugün' },
    { id: 'week', label: 'Bu Hafta' },
    { id: 'month', label: 'Bu Ay' },
];

export default function TrendingPage() {
    const [items, setItems] = useState([]);
    const [period, setPeriod] = useState('today');

    useEffect(() => {
        api.get(`/media?status=published&trending=1&period=${period}`).then((res) => {
            setItems(res.data || []);
        });
    }, [period]);

    const top3 = items.slice(0, 3);
    const rest = items.slice(3);

    return (
        <div className="flex flex-col gap-[24px] w-full">
            <div className="flex gap-[16px] items-center justify-between flex-wrap">
                <h1 className="font-bold text-[#f9f8ff] text-[26px]">En Çok İndirilen Sesler</h1>
                <div className="flex gap-[10px] items-center">
                    {PERIODS.map((p) => {
                        const active = period === p.id;
                        return (
                            <button
                                key={p.id}
                                onClick={() => setPeriod(p.id)}
                                className={`px-[20px] py-[8px] rounded-[20px] text-[13px] cursor-pointer transition-colors ${
                                    active
                                        ? 'bg-[#f9f8ff] text-[#0e1518] font-semibold'
                                        : 'bg-[#1f2830] text-[#f9f8ff] font-medium hover:bg-[#263038]'
                                }`}
                            >
                                {p.label}
                            </button>
                        );
                    })}
                </div>
            </div>

            {/* Top 3 Downloaded */}
            <div className="grid grid-cols-1 md:grid-cols-3 gap-[20px] w-full">
                {top3.map((item, idx) => (
                    <Link
                        key={item.id}
                        to={item.type === 'series' ? `/series/${item.slug}` : `/movie/${item.slug}`}
                        className="relative h-[220px] rounded-[20px] overflow-hidden group border border-[#2a343c]/60"
                    >
                        <img
                            src={item.backdrop_url || item.poster_url}
                            alt={item.title}
                            className="absolute inset-0 size-full object-cover group-hover:scale-105 transition-transform duration-300"
                        />
                        <div className="absolute inset-0 bg-gradient-to-b from-[#0d141a26] to-[#0d141ae6]" />
                        <div className="absolute left-[16px] top-[16px] bg-[#f5c518] px-[12px] py-[4px] rounded-[10px]">
                            <span className="font-bold text-[#0e1518] text-[14px]">#{idx + 1}</span>
                        </div>
                        <div className="absolute left-[16px] right-[16px] bottom-[16px] flex flex-col gap-[2px]">
                            <p className="font-bold text-[#f9f8ff] text-[17px] truncate group-hover:text-[#f5c518] transition-colors">
                                {item.title}
                            </p>
                            <p className="font-medium text-[#d1d5db] text-[12px]">
                                {item.primary_format} • {item.file_size_text} • {(item.download_count / 1000).toFixed(1)}K indirme
                            </p>
                        </div>
                    </Link>
                ))}
            </div>

            <h3 className="font-semibold text-[#f9f8ff] text-[18px]">Bu Hafta Yükselen Ses Paketleri</h3>

            <div className="grid grid-cols-2 sm:grid-cols-3 md:grid-cols-4 lg:grid-cols-5 xl:grid-cols-6 2xl:grid-cols-8 gap-[20px] w-full">
                {(rest.length > 0 ? rest : items).map((item) => (
                    <AudioPackCard key={item.id} item={item} />
                ))}
            </div>
        </div>
    );
}
