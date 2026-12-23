import React, { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { Link, useLocation } from 'react-router-dom';
import {
    AlertOctagon,
    AlertTriangle,
    ArrowRight,
    Bell,
    CheckCircle2,
    Info,
    Megaphone,
    X,
} from 'lucide-react';
import { api } from '../lib/api';
import { useApp } from '../context/AppContext';

const STORAGE_KEY = 'tsi_notice_state_v1';
const SESSION_DISMISS_KEY = 'tsi_notice_session_dismissed_v1';

export const NOTICE_STYLE_MAP = {
    info: {
        Icon: Info,
        barBg: 'bg-[#10202b]/95 border-sky-500/35 text-[#f9f8ff]',
        iconWrap: 'bg-sky-500/15 text-sky-400 border-sky-500/30',
        btn: 'bg-sky-500 hover:bg-sky-400 text-[#081016]',
        badge: 'text-sky-300',
    },
    success: {
        Icon: CheckCircle2,
        barBg: 'bg-[#0f231c]/95 border-emerald-500/35 text-[#f9f8ff]',
        iconWrap: 'bg-emerald-500/15 text-emerald-400 border-emerald-500/30',
        btn: 'bg-emerald-500 hover:bg-emerald-400 text-[#08130e]',
        badge: 'text-emerald-300',
    },
    warning: {
        Icon: AlertTriangle,
        barBg: 'bg-[#261d0f]/95 border-amber-500/40 text-[#f9f8ff]',
        iconWrap: 'bg-amber-500/15 text-amber-400 border-amber-500/30',
        btn: 'bg-amber-400 hover:bg-amber-300 text-[#140e04]',
        badge: 'text-amber-300',
    },
    danger: {
        Icon: AlertOctagon,
        barBg: 'bg-[#2a1216]/95 border-rose-500/45 text-[#f9f8ff]',
        iconWrap: 'bg-rose-500/15 text-rose-400 border-rose-500/30',
        btn: 'bg-rose-500 hover:bg-rose-400 text-white',
        badge: 'text-rose-300',
    },
    primary: {
        Icon: Megaphone,
        barBg: 'bg-[#1b1f24]/95 border-[#f5c518]/45 text-[#f9f8ff]',
        iconWrap: 'bg-[#f5c518]/15 text-[#f5c518] border-[#f5c518]/35',
        btn: 'bg-[#f5c518] hover:brightness-105 text-[#0e1518]',
        badge: 'text-[#f5c518]',
    },
    dark: {
        Icon: Bell,
        barBg: 'bg-[#161e24]/95 border-[#2a343c] text-[#f9f8ff]',
        iconWrap: 'bg-[#1f2830] text-[#c7cdd3] border-[#2a343c]',
        btn: 'bg-[#f9f8ff] hover:bg-white/90 text-[#0e1518]',
        badge: 'text-[#c7cdd3]',
    },
};

function todayKey() {
    const now = new Date();
    const y = now.getFullYear();
    const m = String(now.getMonth() + 1).padStart(2, '0');
    const d = String(now.getDate()).padStart(2, '0');
    return `${y}-${m}-${d}`;
}

function readLocalState() {
    try {
        const raw = localStorage.getItem(STORAGE_KEY);
        return raw ? JSON.parse(raw) : {};
    } catch {
        return {};
    }
}

function writeLocalState(next) {
    try {
        localStorage.setItem(STORAGE_KEY, JSON.stringify(next));
    } catch {
        // ignore storage quota errors
    }
}

function readSessionDismissed() {
    try {
        const raw = sessionStorage.getItem(SESSION_DISMISS_KEY);
        return raw ? JSON.parse(raw) : {};
    } catch {
        return {};
    }
}

function writeSessionDismissed(next) {
    try {
        sessionStorage.setItem(SESSION_DISMISS_KEY, JSON.stringify(next));
    } catch {
        // ignore
    }
}

function matchesPattern(pathname, pattern) {
    const clean = pattern.trim();
    if (!clean) return false;
    if (clean === '*') return true;
    const normalized = clean.startsWith('/') ? clean : `/${clean}`;
    if (normalized.endsWith('*')) {
        const prefix = normalized.slice(0, -1);
        return pathname.startsWith(prefix);
    }
    return pathname === normalized;
}

export function matchesNoticePath(notice, pathname) {
    const mode = notice.page_targeting || 'all';
    if (mode === 'all') return true;
    if (mode === 'home_only') return pathname === '/';

    const patterns = String(notice.page_patterns || '')
        .split(/[\n,]+/)
        .map((s) => s.trim())
        .filter(Boolean);

    if (patterns.length === 0) {
        return mode === 'exclude';
    }

    const matched = patterns.some((p) => matchesPattern(pathname, p));
    return mode === 'specific' ? matched : !matched;
}

function isNoticeHiddenLocally(notice, localState, sessionDismissed, skipDailyLimit = false) {
    if (sessionDismissed[notice.id]) {
        return true;
    }

    const entry = localState[notice.id];
    if (!entry) return false;

    const resetAt = notice.dismiss_reset_at ? new Date(notice.dismiss_reset_at).getTime() : 0;

    if (notice.is_dismissible && entry.dismissedAt && entry.dismissedAt > resetAt) {
        if (entry.dismissMode === 'permanent') {
            return true;
        }
        if (entry.dismissMode === 'until_tomorrow') {
            if (Date.now() - entry.dismissedAt < 24 * 60 * 60 * 1000) {
                return true;
            }
        }
    }

    if (!skipDailyLimit && notice.daily_limit && notice.daily_limit > 0) {
        const today = todayKey();
        const localCount = entry.daily?.date === today ? Number(entry.daily.count || 0) : 0;
        const serverCount = Number(notice.daily_views_used || 0);
        if (Math.max(localCount, serverCount) >= notice.daily_limit) {
            return true;
        }
    }

    return false;
}

function NoticeActionButton({ notice, styleMeta, onNavigate }) {
    if (!notice.action_text || !notice.action_url) return null;

    const isExternal = /^https?:\/\//i.test(notice.action_url);
    const cls = `inline-flex items-center gap-1.5 px-3.5 py-1.5 rounded-[10px] text-[12px] font-bold transition-all shrink-0 whitespace-nowrap cursor-pointer ${styleMeta.btn}`;

    if (isExternal || notice.action_new_tab) {
        return (
            <a
                href={notice.action_url}
                target={notice.action_new_tab ? '_blank' : undefined}
                rel={notice.action_new_tab ? 'noopener noreferrer' : undefined}
                onClick={onNavigate}
                className={cls}
            >
                <span>{notice.action_text}</span>
                <ArrowRight className="size-3.5" />
            </a>
        );
    }

    return (
        <Link to={notice.action_url} onClick={onNavigate} className={cls}>
            <span>{notice.action_text}</span>
            <ArrowRight className="size-3.5" />
        </Link>
    );
}

export function NoticeCard({ notice, variant = 'block_top', onDismiss }) {
    const meta = NOTICE_STYLE_MAP[notice.style] || NOTICE_STYLE_MAP.info;
    const Icon = meta.Icon;

    if (variant === 'popup') {
        return (
            <div
                className={`w-full max-w-[480px] rounded-[22px] border p-6 shadow-2xl backdrop-blur-xl ${meta.barBg}`}
                role="dialog"
                aria-modal="true"
                aria-labelledby={`notice-title-${notice.id}`}
            >
                <div className="flex items-start gap-3.5">
                    <div className={`size-11 rounded-[14px] border flex items-center justify-center shrink-0 ${meta.iconWrap}`}>
                        <Icon className="size-5" />
                    </div>
                    <div className="min-w-0 flex-1">
                        {notice.title && (
                            <h3 id={`notice-title-${notice.id}`} className="text-[16px] font-bold text-[#f9f8ff] leading-snug">
                                {notice.title}
                            </h3>
                        )}
                        <p className="mt-1.5 text-[13.5px] leading-relaxed text-[#d7dce1] whitespace-pre-line break-words">
                            {notice.content}
                        </p>
                    </div>
                    {notice.is_dismissible && onDismiss && (
                        <button
                            type="button"
                            onClick={() => onDismiss(notice)}
                            aria-label="Uyarıyı kapat"
                            className="size-8 rounded-[10px] bg-white/5 hover:bg-white/15 text-[#c7cdd3] hover:text-white flex items-center justify-center shrink-0 transition-colors cursor-pointer"
                        >
                            <X className="size-4" />
                        </button>
                    )}
                </div>

                {(notice.action_text && notice.action_url) || notice.is_dismissible ? (
                    <div className="mt-5 pt-4 border-t border-white/10 flex items-center justify-end gap-2.5 flex-wrap">
                        {notice.is_dismissible && onDismiss && (
                            <button
                                type="button"
                                onClick={() => onDismiss(notice)}
                                className="px-3.5 py-1.5 rounded-[10px] text-[12px] font-semibold bg-white/5 hover:bg-white/10 text-[#c7cdd3] transition-colors cursor-pointer"
                            >
                                {notice.dismiss_mode === 'until_tomorrow'
                                    ? 'Bugünlük Kapat'
                                    : notice.dismiss_mode === 'session'
                                        ? 'Kapat'
                                        : 'Bir Daha Gösterme'}
                            </button>
                        )}
                        <NoticeActionButton notice={notice} styleMeta={meta} />
                    </div>
                ) : null}
            </div>
        );
    }

    if (variant === 'floating') {
        return (
            <div className={`rounded-[16px] border p-4 shadow-2xl backdrop-blur-xl ${meta.barBg}`}>
                <div className="flex items-start gap-3">
                    <div className={`size-9 rounded-[11px] border flex items-center justify-center shrink-0 ${meta.iconWrap}`}>
                        <Icon className="size-4" />
                    </div>
                    <div className="min-w-0 flex-1">
                        {notice.title && (
                            <div className="text-[13.5px] font-bold text-[#f9f8ff] leading-snug">
                                {notice.title}
                            </div>
                        )}
                        <p className="mt-1 text-[12.5px] leading-relaxed text-[#d7dce1] whitespace-pre-line break-words">
                            {notice.content}
                        </p>
                        {notice.action_text && notice.action_url && (
                            <div className="mt-3">
                                <NoticeActionButton notice={notice} styleMeta={meta} />
                            </div>
                        )}
                    </div>
                    {notice.is_dismissible && onDismiss && (
                        <button
                            type="button"
                            onClick={() => onDismiss(notice)}
                            aria-label="Uyarıyı kapat"
                            className="size-7 rounded-[8px] bg-white/5 hover:bg-white/15 text-[#c7cdd3] hover:text-white flex items-center justify-center shrink-0 transition-colors cursor-pointer"
                        >
                            <X className="size-3.5" />
                        </button>
                    )}
                </div>
            </div>
        );
    }

    // block_top or fixed_bottom
    const isBottom = variant === 'fixed_bottom';

    return (
        <div
            className={`${
                isBottom
                    ? 'border-t shadow-[0_-10px_30px_rgba(0,0,0,0.45)] px-4 sm:px-6 py-3'
                    : 'rounded-[16px] border px-4 py-3.5 shadow-lg'
            } backdrop-blur-md ${meta.barBg}`}
        >
            <div className="max-w-[1440px] mx-auto flex items-center justify-between gap-3 flex-wrap sm:flex-nowrap">
                <div className="flex items-start sm:items-center gap-3 min-w-0 flex-1">
                    <div className={`size-9 rounded-[11px] border flex items-center justify-center shrink-0 ${meta.iconWrap}`}>
                        <Icon className="size-4" />
                    </div>
                    <div className="min-w-0 flex-1">
                        <div className="flex items-baseline gap-2 flex-wrap">
                            {notice.title && (
                                <span className="text-[13.5px] font-bold text-[#f9f8ff]">
                                    {notice.title}
                                </span>
                            )}
                            <span className="text-[13px] text-[#d7dce1] leading-snug whitespace-pre-line break-words">
                                {notice.content}
                            </span>
                        </div>
                    </div>
                </div>

                <div className="flex items-center gap-2 shrink-0 ml-auto">
                    <NoticeActionButton notice={notice} styleMeta={meta} />
                    {notice.is_dismissible && onDismiss && (
                        <button
                            type="button"
                            onClick={() => onDismiss(notice)}
                            aria-label="Uyarıyı kapat"
                            className="size-8 rounded-[10px] bg-white/5 hover:bg-white/15 text-[#c7cdd3] hover:text-white flex items-center justify-center transition-colors cursor-pointer"
                        >
                            <X className="size-4" />
                        </button>
                    )}
                </div>
            </div>
        </div>
    );
}

export function useSiteNotices() {
    const { user, authLoading } = useApp();
    const location = useLocation();
    const [notices, setNotices] = useState([]);
    const [readyIds, setReadyIds] = useState(() => new Set());
    const [autoHiddenIds, setAutoHiddenIds] = useState(() => new Set());
    const [localState, setLocalState] = useState(readLocalState);
    const [sessionDismissed, setSessionDismissed] = useState(readSessionDismissed);
    const recordedThisSessionRef = useRef(new Set());
    const timersRef = useRef([]);

    const fetchActiveNotices = useCallback(async () => {
        try {
            const res = await api.get('/notices/active');
            setNotices(Array.isArray(res.data) ? res.data : []);
        } catch {
            // ignore silently so notices never break the app
        }
    }, []);

    useEffect(() => {
        if (authLoading) return;
        fetchActiveNotices();
    }, [authLoading, user?.id, user?.vip_status, fetchActiveNotices]);

    const visibleNotices = useMemo(() => {
        return notices.filter((notice) => {
            if (autoHiddenIds.has(notice.id)) return false;
            if (!matchesNoticePath(notice, location.pathname)) return false;
            const alreadyShownThisLoad = recordedThisSessionRef.current.has(notice.id);
            if (isNoticeHiddenLocally(notice, localState, sessionDismissed, alreadyShownThisLoad)) return false;
            return true;
        });
    }, [notices, autoHiddenIds, location.pathname, localState, sessionDismissed]);

    // Handle delay_seconds and impression recording
    useEffect(() => {
        timersRef.current.forEach((t) => clearTimeout(t));
        timersRef.current = [];

        visibleNotices.forEach((notice) => {
            const delayMs = Math.max(0, Number(notice.delay_seconds || 0)) * 1000;

            const markReadyAndRecord = () => {
                setReadyIds((prev) => {
                    if (prev.has(notice.id)) return prev;
                    const next = new Set(prev);
                    next.add(notice.id);
                    return next;
                });

                if (!recordedThisSessionRef.current.has(notice.id)) {
                    recordedThisSessionRef.current.add(notice.id);

                    const today = todayKey();
                    setLocalState((prev) => {
                        const existing = prev[notice.id] || {};
                        const prevCount = existing.daily?.date === today ? Number(existing.daily.count || 0) : 0;
                        const next = {
                            ...prev,
                            [notice.id]: {
                                ...existing,
                                daily: { date: today, count: prevCount + 1 },
                            },
                        };
                        writeLocalState(next);
                        return next;
                    });

                    api.post(`/notices/${notice.id}/view`).catch(() => {});
                }
            };

            if (delayMs === 0) {
                markReadyAndRecord();
            } else if (!readyIds.has(notice.id)) {
                const t = setTimeout(markReadyAndRecord, delayMs);
                timersRef.current.push(t);
            }
        });

        return () => {
            timersRef.current.forEach((t) => clearTimeout(t));
            timersRef.current = [];
        };
    }, [visibleNotices, readyIds]);

    // Handle auto_hide_seconds once a notice is ready
    useEffect(() => {
        const activeTimers = [];
        visibleNotices.forEach((notice) => {
            if (!readyIds.has(notice.id)) return;
            const autoHideMs = Math.max(0, Number(notice.auto_hide_seconds || 0)) * 1000;
            if (notice.is_dismissible && autoHideMs > 0) {
                const hideTimer = setTimeout(() => {
                    setAutoHiddenIds((prev) => {
                        const next = new Set(prev);
                        next.add(notice.id);
                        return next;
                    });
                }, autoHideMs);
                activeTimers.push(hideTimer);
            }
        });

        return () => {
            activeTimers.forEach((t) => clearTimeout(t));
        };
    }, [visibleNotices, readyIds]);

    const dismissNotice = useCallback(async (notice) => {
        if (!notice.is_dismissible) return;

        if (notice.dismiss_mode === 'session') {
            setSessionDismissed((prev) => {
                const next = { ...prev, [notice.id]: true };
                writeSessionDismissed(next);
                return next;
            });
        } else {
            setLocalState((prev) => {
                const existing = prev[notice.id] || {};
                const next = {
                    ...prev,
                    [notice.id]: {
                        ...existing,
                        dismissedAt: Date.now(),
                        dismissMode: notice.dismiss_mode || 'permanent',
                    },
                };
                writeLocalState(next);
                return next;
            });
        }

        try {
            await api.post(`/notices/${notice.id}/dismiss`);
        } catch {
            // ignore
        }
    }, []);

    const readyNotices = useMemo(
        () => visibleNotices.filter((n) => readyIds.has(n.id)),
        [visibleNotices, readyIds],
    );

    const blockTopNotices = useMemo(
        () => readyNotices.filter((n) => n.display_type === 'block_top'),
        [readyNotices],
    );

    const fixedBottomNotices = useMemo(
        () => readyNotices.filter((n) => n.display_type === 'fixed_bottom'),
        [readyNotices],
    );

    const floatingNotices = useMemo(
        () => readyNotices.filter((n) => n.display_type === 'floating'),
        [readyNotices],
    );

    const activePopup = useMemo(
        () => readyNotices.find((n) => n.display_type === 'popup') || null,
        [readyNotices],
    );

    // Close dismissible popup on Escape key
    useEffect(() => {
        if (!activePopup || !activePopup.is_dismissible) return;
        const onKeyDown = (e) => {
            if (e.key === 'Escape') {
                dismissNotice(activePopup);
            }
        };
        window.addEventListener('keydown', onKeyDown);
        return () => window.removeEventListener('keydown', onKeyDown);
    }, [activePopup, dismissNotice]);

    return {
        blockTopNotices,
        fixedBottomNotices,
        floatingNotices,
        activePopup,
        dismissNotice,
    };
}

export function SiteNoticeOverlays({ fixedBottomNotices, floatingNotices, activePopup, onDismiss }) {
    return (
        <>
            {/* Fixed Bottom Bar(s) */}
            {fixedBottomNotices.length > 0 && (
                <div className="fixed bottom-0 left-0 lg:left-[260px] right-0 z-40 flex flex-col">
                    {fixedBottomNotices.map((notice) => (
                        <NoticeCard
                            key={notice.id}
                            notice={notice}
                            variant="fixed_bottom"
                            onDismiss={onDismiss}
                        />
                    ))}
                </div>
            )}

            {/* Floating Corner Card(s) */}
            {floatingNotices.length > 0 && (
                <div
                    className={`fixed right-5 z-40 flex flex-col gap-2.5 w-[calc(100vw-2.5rem)] max-w-[380px] ${
                        fixedBottomNotices.length > 0 ? 'bottom-20' : 'bottom-5'
                    }`}
                >
                    {floatingNotices.map((notice) => (
                        <NoticeCard
                            key={notice.id}
                            notice={notice}
                            variant="floating"
                            onDismiss={onDismiss}
                        />
                    ))}
                </div>
            )}

            {/* Popup Modal */}
            {activePopup && (
                <div
                    className="fixed inset-0 z-50 bg-black/75 backdrop-blur-sm flex items-center justify-center p-4"
                    onClick={(e) => {
                        if (e.target === e.currentTarget && activePopup.is_dismissible) {
                            onDismiss(activePopup);
                        }
                    }}
                >
                    <NoticeCard
                        notice={activePopup}
                        variant="popup"
                        onDismiss={onDismiss}
                    />
                </div>
            )}
        </>
    );
}
