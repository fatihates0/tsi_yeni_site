import React from 'react';
import { ChevronLeft, ChevronRight } from 'lucide-react';

export default function Pagination({
    page,
    totalPages,
    currentPage,
    lastPage,
    onPageChange,
    disabled = false,
    scrollToTop = true,
    compact = false,
    className = '',
}) {
    const resolvedPage = page ?? currentPage ?? 1;
    const resolvedTotalPages = totalPages ?? lastPage ?? 0;
    if (!resolvedTotalPages || resolvedTotalPages <= 1) return null;

    const current = Math.max(1, Math.min(resolvedTotalPages, resolvedPage));
    const go = (next) => {
        if (disabled) return;
        const clamped = Math.max(1, Math.min(resolvedTotalPages, next));
        if (clamped === current) return;
        onPageChange(clamped);
        if (scrollToTop) {
            window.scrollTo({ top: 0, behavior: 'smooth' });
        }
    };

    const pages = Array.from({ length: resolvedTotalPages }, (_, i) => i + 1).filter(
        (p) => p === 1 || p === resolvedTotalPages || Math.abs(p - current) <= 1
    );

    const tokens = [];
    pages.forEach((p, idx) => {
        if (idx > 0 && p - pages[idx - 1] > 1) {
            tokens.push(`dots-${p}`);
        }
        tokens.push(p);
    });

    const navBtnCls = compact
        ? 'flex items-center gap-1 bg-[#1f2830] hover:bg-[#263038] disabled:opacity-40 disabled:pointer-events-none text-[#f9f8ff] text-[12px] font-medium px-2.5 py-1.5 rounded-[10px] cursor-pointer transition-colors'
        : 'flex items-center gap-1 bg-[#1f2830] hover:bg-[#263038] disabled:opacity-40 disabled:pointer-events-none text-[#f9f8ff] text-[13px] font-medium px-3.5 py-2 rounded-[12px] cursor-pointer transition-colors';

    const pageBtnBaseCls = compact
        ? 'min-w-[32px] h-[32px] px-1.5 rounded-[10px] text-[12px] font-semibold cursor-pointer transition-colors disabled:opacity-40 disabled:pointer-events-none'
        : 'min-w-[38px] h-[38px] px-2 rounded-[12px] text-[13px] font-semibold cursor-pointer transition-colors disabled:opacity-40 disabled:pointer-events-none';

    return (
        <div className={`flex items-center justify-center gap-2 pt-3 flex-wrap ${className}`.trim()}>
            <button
                type="button"
                onClick={() => go(current - 1)}
                disabled={disabled || current <= 1}
                className={navBtnCls}
            >
                <ChevronLeft className={compact ? 'size-3.5' : 'size-4'} />
                Önceki
            </button>

            {tokens.map((t) =>
                typeof t === 'string' ? (
                    <span key={t} className="text-[#959ca3] text-[13px] px-1 select-none">
                        …
                    </span>
                ) : (
                    <button
                        key={t}
                        type="button"
                        disabled={disabled}
                        onClick={() => go(t)}
                        className={`${pageBtnBaseCls} ${
                            t === current
                                ? 'bg-[#f5c518] text-[#0e1518]'
                                : 'bg-[#1f2830] text-[#f9f8ff] hover:bg-[#263038]'
                        }`}
                    >
                        {t}
                    </button>
                )
            )}

            <button
                type="button"
                onClick={() => go(current + 1)}
                disabled={disabled || current >= resolvedTotalPages}
                className={navBtnCls}
            >
                Sonraki
                <ChevronRight className={compact ? 'size-3.5' : 'size-4'} />
            </button>
        </div>
    );
}
