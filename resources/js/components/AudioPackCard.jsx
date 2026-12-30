import React from 'react';
import { Link } from 'react-router-dom';
import { posterThumbUrl } from '../lib/posterUrl';

export default function AudioPackCard({ item }) {
    const detailPath = item.type === 'series' ? `/series/${item.slug}` : `/movie/${item.slug}`;
    const createdAtMs = item.created_at ? Date.parse(item.created_at) : NaN;
    const ageMs = Number.isFinite(createdAtMs) ? Date.now() - createdAtMs : Infinity;
    const isNewInLast24h = ageMs >= -60_000 && ageMs <= 24 * 60 * 60 * 1000;

    return (
        <Link
            to={detailPath}
            className="group relative flex flex-col gap-[10px] w-full cursor-pointer transition-transform duration-200 hover:-translate-y-1"
        >
            <div
                className={`relative aspect-[2/3] w-full rounded-[16px] overflow-hidden bg-[#161e24] border ${
                    isNewInLast24h ? 'new-media-card-frame' : 'border-[#2a343c]/60'
                }`}
            >
                <img
                    src={posterThumbUrl(item.poster_url) || '/assets/images/84c0ec94d6e945da.png'}
                    alt={item.title}
                    className="size-full object-cover object-center transition-transform duration-300 group-hover:scale-105"
                />
                <div className="absolute inset-0 bg-gradient-to-t from-[#0d141a]/60 via-transparent to-transparent opacity-0 group-hover:opacity-100 transition-opacity" />
                {isNewInLast24h && <div className="new-media-shine" aria-hidden="true" />}
                {item.has_new_episode && (
                    <div className="absolute bottom-[10px] left-[10px] bg-[#f5c518] border border-[#ffffff2e] px-[7px] py-[4px] rounded-[9px] shadow-md flex items-center justify-center">
                        <span className="font-bold text-[10px] leading-none text-[#0d141a] whitespace-nowrap tracking-wide">
                            Yeni Bölüm
                        </span>
                    </div>
                )}
                {item.best_track_badge && (() => {
                    const sources = item.best_track_badge.audio_sources?.length
                        ? item.best_track_badge.audio_sources
                        : (item.best_track_badge.audio_source_image_url || item.best_track_badge.audio_source)
                            ? [{
                                audio_source: item.best_track_badge.audio_source,
                                audio_source_image_url: item.best_track_badge.audio_source_image_url,
                                audio_source_bg_color: item.best_track_badge.audio_source_bg_color,
                            }]
                            : [];

                    return (
                        <>
                            {sources.length > 0 && (
                                <div className="absolute top-[10px] left-[10px] flex flex-col items-start gap-[5px] max-w-[calc(100%-90px)]">
                                    {sources.map((src, idx) => (
                                        src.audio_source_image_url ? (
                                            <div
                                                key={`${src.audio_source || 'src'}-${idx}`}
                                                style={src.audio_source_bg_color ? { backgroundColor: src.audio_source_bg_color } : undefined}
                                                className="bg-[#0d141ac7] backdrop-blur-sm border border-[#ffffff2e] px-[8px] py-[4px] rounded-[9px] flex items-center"
                                            >
                                                <img
                                                    src={src.audio_source_image_url}
                                                    alt={src.audio_source || ''}
                                                    className="h-3.5 w-auto max-w-[56px] object-contain"
                                                />
                                            </div>
                                        ) : (
                                            <div
                                                key={`${src.audio_source || 'src'}-${idx}`}
                                                style={src.audio_source_bg_color ? { backgroundColor: src.audio_source_bg_color } : undefined}
                                                className="bg-[#0d141ac7] backdrop-blur-sm border border-[#ffffff2e] px-[7px] py-[4px] rounded-[9px] flex items-center justify-center"
                                            >
                                                <span className="font-semibold text-[10px] leading-none text-[#f9f8ff] whitespace-nowrap">
                                                    {src.audio_source}
                                                </span>
                                            </div>
                                        )
                                    ))}
                                </div>
                            )}
                            <div className="absolute top-[10px] right-[10px] flex flex-col items-end gap-[5px] max-w-[calc(100%-20px)]">
                                <div className="bg-[#0d141ac7] backdrop-blur-sm border border-[#ffffff2e] px-[7px] py-[4px] rounded-[9px] flex items-center justify-center">
                                    <span className="font-semibold text-[10px] leading-none text-[#f5c518] whitespace-nowrap">
                                        {item.best_track_badge.codec}
                                    </span>
                                </div>
                            
                                {item.best_track_badge.channels && item.best_track_badge.channels !== '-' && (
                                    <div className="bg-[#0d141ac7] backdrop-blur-sm border border-[#ffffff2e] px-[7px] py-[4px] rounded-[9px] flex items-center justify-center">
                                        <span className="font-semibold text-[10px] leading-none text-[#d1d5db] whitespace-nowrap">
                                            {item.best_track_badge.channels}
                                        </span>
                                    </div>
                                )}
                            </div>
                        </>
                    );
                })()}
            </div>
            <div className="flex flex-col gap-[3px] w-full overflow-hidden">
                <p className="font-semibold text-[14px] text-[#f9f8ff] truncate group-hover:text-[#f5c518] transition-colors">
                    {item.title}
                </p>
                <div className="flex items-center gap-[6px]">
                    <span className="text-[12px] text-[#959ca3]">{item.release_year} •</span>
                    <img src="/assets/images/5638eab4da1dce8d.svg" alt="" className="size-[12px]" />
                    <span className="font-semibold text-[12px] text-[#f5c518]">
                        {Number(item.imdb_rating).toFixed(1)}
                    </span>
                </div>
            </div>
        </Link>
    );
}
