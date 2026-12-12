import React from 'react';
import { Link } from 'react-router-dom';

export default function AudioPackCard({ item }) {
    const detailPath = item.type === 'series' ? `/series/${item.slug}` : `/movie/${item.slug}`;

    return (
        <Link
            to={detailPath}
            className="group relative flex flex-col gap-[10px] w-full cursor-pointer transition-transform duration-200 hover:-translate-y-1"
        >
            <div className="relative aspect-[2/3] w-full rounded-[16px] overflow-hidden bg-[#161e24] border border-[#2a343c]/60">
                <img
                    src={item.poster_url || '/assets/figma/84c0ec94d6e945da.png'}
                    alt={item.title}
                    className="size-full object-cover object-center transition-transform duration-300 group-hover:scale-105"
                />
                <div className="absolute inset-0 bg-gradient-to-t from-[#0d141a]/60 via-transparent to-transparent opacity-0 group-hover:opacity-100 transition-opacity" />
                {item.primary_format && (
                    <div className="absolute top-[10px] right-[10px] bg-[#0d141ac7] backdrop-blur-sm border border-[#ffffff2e] px-[10px] py-[4px] rounded-[10px]">
                        <span className="font-semibold text-[11px] text-[#f5c518] whitespace-nowrap">
                            {item.primary_format}
                        </span>
                    </div>
                )}
            </div>
            <div className="flex flex-col gap-[3px] w-full overflow-hidden">
                <p className="font-semibold text-[14px] text-[#f9f8ff] truncate group-hover:text-[#f5c518] transition-colors">
                    {item.title}
                </p>
                <div className="flex items-center gap-[6px]">
                    <span className="text-[12px] text-[#959ca3]">{item.release_year} •</span>
                    <img src="/assets/figma/5638eab4da1dce8d.svg" alt="" className="size-[12px]" />
                    <span className="font-semibold text-[12px] text-[#f5c518]">
                        {Number(item.imdb_rating).toFixed(1)}
                    </span>
                </div>
            </div>
        </Link>
    );
}
