import React, { useEffect, useState } from 'react';
import { api } from '../lib/api';
import { useApp } from '../context/AppContext';

export default function ComingSoonPage() {
    const { notify } = useApp();
    const [items, setItems] = useState([]);
    const [reminded, setReminded] = useState({});

    useEffect(() => {
        api.get('/media?status=coming_soon').then((res) => {
            setItems(res.data || []);
        });
    }, []);

    const spotlight = items.find((i) => i.is_featured) || items[0];
    const upcomingCards = items.filter((i) => i.id !== spotlight?.id);

    const handleNotify = (item) => {
        setReminded((prev) => ({ ...prev, [item.id]: true }));
        notify(`${item.title} eklendiğinde size bildirim gönderilecek.`);
    };

    return (
        <div className="flex flex-col gap-[24px] w-full">
            <h1 className="font-bold text-[#f9f8ff] text-[26px]">Yakında Eklenecek Ses Dosyaları</h1>

            {spotlight && (
                <div className="relative h-[300px] rounded-[22px] overflow-hidden w-full bg-[#161e24] border border-[#2a343c]/50">
                    <img
                        src={spotlight.backdrop_url || spotlight.poster_url}
                        alt={spotlight.title}
                        className="absolute inset-0 size-full object-cover"
                    />
                    <div className="absolute inset-0 bg-gradient-to-r from-[#0d141aeb] via-[#0d141ab3] to-[#0d141a59]" />
                    <div className="relative z-10 flex flex-col gap-[12px] items-start p-[32px] justify-center h-full max-w-[640px]">
                        <span className="bg-[#f5c518] px-[12px] py-[5px] rounded-[12px] font-bold text-[#0e1518] text-[11px]">
                            {spotlight.release_badge || 'SENKRON HAZIRLANIYOR'}
                        </span>
                        <h2 className="font-bold text-[#f9f8ff] text-[28px] leading-tight">
                            {spotlight.title}
                        </h2>
                        <p className="text-[#d1d5db] text-[14px] leading-[21px]">
                            {spotlight.description}
                        </p>
                        <div className="flex gap-[12px] items-center pt-1">
                            <button
                                onClick={() => handleNotify(spotlight)}
                                className="bg-[#f9f8ff] hover:bg-[#f5c518] text-[#0e1518] font-semibold text-[13px] px-[20px] py-[10px] rounded-[14px] cursor-pointer transition-colors"
                            >
                                {reminded[spotlight.id] ? 'Bildirim Açıldı ✓' : 'Eklenince Bildir'}
                            </button>
                            <button
                                onClick={() => notify(`${spotlight.title} fragmanı yakında aktif edilecek.`)}
                                className="bg-[#ffffff2e] hover:bg-[#ffffff40] text-[#f9f8ff] font-medium text-[13px] px-[20px] py-[10px] rounded-[14px] cursor-pointer transition-colors"
                            >
                                Fragmanı İzle
                            </button>
                        </div>
                    </div>
                </div>
            )}

            <h3 className="font-semibold text-[#f9f8ff] text-[18px]">Yaklaşan Ses Paketleri</h3>

            <div className="grid grid-cols-1 md:grid-cols-3 gap-[20px] w-full">
                {upcomingCards.map((item) => (
                    <div
                        key={item.id}
                        className="bg-[#161e24] border border-[#2a343c]/60 rounded-[18px] overflow-hidden flex flex-col gap-[12px] pb-[16px] hover:border-[#f5c518]/40 transition-colors"
                    >
                        <div className="h-[175px] w-full overflow-hidden">
                            <img
                                src={item.poster_url}
                                alt={item.title}
                                className="size-full object-cover"
                            />
                        </div>
                        <div className="flex flex-col gap-[4px] px-[16px]">
                            <span className="font-semibold text-[#f5c518] text-[11px]">
                                {item.release_badge}
                            </span>
                            <p className="font-semibold text-[#f9f8ff] text-[16px] truncate">
                                {item.title}
                            </p>
                            <p className="text-[#959ca3] text-[12px]">
                                {item.primary_format} • {item.file_size_text}
                            </p>
                        </div>
                    </div>
                ))}
            </div>
        </div>
    );
}
