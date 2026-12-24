import React, { useEffect } from 'react';
import { X } from 'lucide-react';

function getYoutubeId(url) {
    if (!url) return null;
    const match = String(url).match(/(?:youtu\.be\/|youtube(?:-nocookie)?\.com\/(?:watch\?v=|embed\/|shorts\/))([A-Za-z0-9_-]{6,20})/);
    return match ? match[1] : null;
}

export default function TrailerModal({ media, onClose }) {
    useEffect(() => {
        if (!media) return;
        const onKeyDown = (e) => {
            if (e.key === 'Escape') onClose();
        };
        window.addEventListener('keydown', onKeyDown);
        return () => window.removeEventListener('keydown', onKeyDown);
    }, [media, onClose]);

    if (!media) return null;

    const youtubeId = getYoutubeId(media.trailer_url);
    const hasDirectVideo = !youtubeId && Boolean(media.trailer_url);

    return (
        <div
            className="fixed inset-0 z-50 flex items-center justify-center bg-black/80 backdrop-blur-sm p-4"
            onClick={onClose}
        >
            <div
                className="bg-[#161e24] border border-[#2a343c] rounded-[22px] w-full max-w-3xl overflow-hidden shadow-2xl"
                onClick={(e) => e.stopPropagation()}
            >
                <div className="flex items-center justify-between px-6 py-4 border-b border-[#2a343c]">
                    <div className="min-w-0">
                        <h3 className="font-bold text-[16px] text-[#f9f8ff] truncate">
                            {media.title} — Fragman
                        </h3>
                        <p className="text-[12px] text-[#959ca3]">
                            {[media.primary_format, media.fps].filter(Boolean).join(' • ')}
                        </p>
                    </div>
                    <button
                        type="button"
                        onClick={onClose}
                        aria-label="Kapat"
                        className="text-[#959ca3] hover:text-[#f9f8ff] cursor-pointer ml-4"
                    >
                        <X className="size-5" />
                    </button>
                </div>

                {youtubeId ? (
                    <div className="relative aspect-video bg-black w-full">
                        <iframe
                            src={`https://www.youtube-nocookie.com/embed/${youtubeId}?autoplay=1&rel=0`}
                            title={`${media.title} fragmanı`}
                            className="absolute inset-0 size-full border-0"
                            allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture; web-share"
                            allowFullScreen
                        />
                    </div>
                ) : hasDirectVideo ? (
                    <div className="relative aspect-video bg-black w-full">
                        <video
                            src={media.trailer_url}
                            controls
                            autoPlay
                            className="size-full object-contain"
                        />
                    </div>
                ) : (
                    <div className="relative h-72 bg-[#0e1518] flex items-center justify-center">
                        <img
                            src={media.backdrop_url || media.poster_url}
                            alt={media.title}
                            className="size-full object-cover opacity-40"
                        />
                        <div className="absolute inset-0 flex flex-col items-center justify-center gap-3 p-6 text-center">
                            <div className="size-16 rounded-full bg-[#f5c518] flex items-center justify-center shadow-lg">
                                <img src="/assets/images/03fd9800e96132f4.svg" alt="" className="size-6 invert" />
                            </div>
                            <p className="text-[#f9f8ff] font-semibold text-[15px]">
                                Bu içerik için fragman videosu bulunamadı
                            </p>
                            <p className="text-[#959ca3] text-[12px] max-w-md">{media.description}</p>
                        </div>
                    </div>
                )}
            </div>
        </div>
    );
}
