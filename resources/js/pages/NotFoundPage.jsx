import React from 'react';
import { Link } from 'react-router-dom';
import { ArrowLeft, SearchX } from 'lucide-react';

export default function NotFoundPage() {
    return (
        <div className="min-h-[70vh] flex items-center justify-center p-6">
            <div className="bg-[#161e24] border border-[#2a343c] rounded-[24px] p-8 max-w-md w-full text-center flex flex-col items-center gap-4 shadow-2xl">
                <div className="size-14 rounded-2xl bg-[#f5c518]/10 border border-[#f5c518]/30 flex items-center justify-center text-[#f5c518]">
                    <SearchX className="size-7" />
                </div>
                <span className="bg-[#f5c518]/15 text-[#f5c518] font-bold text-[12px] px-3 py-1 rounded-[10px] tracking-wide">
                    SAYFA BULUNAMADI (404)
                </span>
                <h2 className="font-bold text-[22px] text-[#f9f8ff]">Sayfa Bulunamadı</h2>
                <p className="text-[13px] text-[#959ca3] leading-relaxed">
                    Aradığınız sayfa mevcut değil, taşınmış veya erişime kapalı olabilir.
                </p>
                <div className="flex gap-3 justify-center pt-2 w-full">
                    <Link
                        to="/"
                        className="inline-flex items-center justify-center gap-2 bg-[#f5c518] hover:brightness-105 text-[#0e1518] font-bold text-[13px] px-5 py-2.5 rounded-[12px] transition-all"
                    >
                        <ArrowLeft className="size-4" />
                        Ana Sayfaya Dön
                    </Link>
                </div>
            </div>
        </div>
    );
}
