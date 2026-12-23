import React, { useEffect, useRef, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { Loader2, ChevronDown, ChevronUp, Activity, Upload, Maximize2, X, Star } from 'lucide-react';
import { useApp } from '../context/AppContext';
import { usePermission } from '../hooks/usePermission';
import { useTrackUpload } from '../context/TrackUploadContext';
import { api } from '../lib/api';

export default function ActiveProbeWidget() {
    const { user, notify } = useApp();
    const { isAdmin, hasPermission, hasAnyPermission } = usePermission();
    const canPollProbes = isAdmin && hasAnyPermission(['media.tracks.manage', 'media.view']);
    const canPollRating = isAdmin && hasPermission('media.imdb.sync');
    const {
        uploading,
        minimized,
        setMinimized,
        targetMedia,
        progress,
        stats,
        statusText,
        cancelUpload,
    } = useTrackUpload();
    const navigate = useNavigate();

    const [probes, setProbes] = useState([]);
    const [collapsed, setCollapsed] = useState(false);
    const prevIdsRef = useRef(new Set());
    const [ratingJob, setRatingJob] = useState(null);
    const prevRatingStatusRef = useRef(null);

    useEffect(() => {
        if (!canPollProbes) {
            setProbes([]);
            prevIdsRef.current = new Set();
            return;
        }

        let cancelled = false;
        let timer;

        const poll = async () => {
            if (timer) clearTimeout(timer);
            if (typeof document !== 'undefined' && document.visibilityState !== 'visible') {
                timer = setTimeout(poll, 30000);
                return;
            }
            try {
                const res = await api.get('/admin/tracks/active-probes');
                if (cancelled) return;
                const list = res.data || [];
                const nextIds = new Set(list.map((p) => p.id));

                for (const prevId of prevIdsRef.current) {
                    if (!nextIds.has(prevId)) {
                        notify('Arka plan ses analizi tamamlandı.');
                        break;
                    }
                }
                prevIdsRef.current = nextIds;
                setProbes((prev) => (prev.length === 0 && list.length === 0 ? prev : list));

                timer = setTimeout(poll, list.length > 0 ? 3000 : 30000);
            } catch {
                if (!cancelled) {
                    timer = setTimeout(poll, 30000);
                }
            }
        };

        const handleTrigger = () => poll();
        const handleVisibility = () => {
            if (document.visibilityState === 'visible') poll();
        };
        window.addEventListener('tsi:probes-updated', handleTrigger);
        document.addEventListener('visibilitychange', handleVisibility);
        poll();

        return () => {
            cancelled = true;
            window.removeEventListener('tsi:probes-updated', handleTrigger);
            document.removeEventListener('visibilitychange', handleVisibility);
            if (timer) clearTimeout(timer);
        };
    }, [canPollProbes, notify]);

    useEffect(() => {
        if (!canPollRating) {
            setRatingJob(null);
            prevRatingStatusRef.current = null;
            return;
        }

        let cancelled = false;
        let timer;

        const pollRating = async () => {
            if (timer) clearTimeout(timer);
            if (typeof document !== 'undefined' && document.visibilityState !== 'visible') {
                timer = setTimeout(pollRating, 30000);
                return;
            }
            try {
                const res = await api.get('/admin/imdb/refresh-status');
                if (cancelled) return;
                const d = res.data || null;
                const active = d && (d.status === 'queued' || d.status === 'running');

                if (
                    (prevRatingStatusRef.current === 'queued' || prevRatingStatusRef.current === 'running')
                    && d?.status === 'done'
                ) {
                    notify(`IMDb puan güncellemesi tamamlandı: ${d.updated}/${d.total} içerik.`);
                } else if (
                    (prevRatingStatusRef.current === 'queued' || prevRatingStatusRef.current === 'running')
                    && d?.status === 'failed'
                ) {
                    notify('IMDb puan güncellemesi hata ile sonlandı.', 'error');
                }

                prevRatingStatusRef.current = d?.status || null;
                setRatingJob((prev) => (!prev && !active ? prev : (active ? d : null)));
                timer = setTimeout(pollRating, active ? 2500 : 30000);
            } catch {
                if (!cancelled) {
                    timer = setTimeout(pollRating, 30000);
                }
            }
        };

        const handleRatingTrigger = () => pollRating();
        const handleVisibility = () => {
            if (document.visibilityState === 'visible') pollRating();
        };
        window.addEventListener('tsi:rating-refresh-updated', handleRatingTrigger);
        document.addEventListener('visibilitychange', handleVisibility);
        pollRating();

        return () => {
            cancelled = true;
            window.removeEventListener('tsi:rating-refresh-updated', handleRatingTrigger);
            document.removeEventListener('visibilitychange', handleVisibility);
            if (timer) clearTimeout(timer);
        };
    }, [canPollRating, notify]);

    const showUpload = Boolean(isAdmin && hasPermission('media.tracks.manage') && uploading && minimized);
    const showProbes = Boolean(canPollProbes && probes.length > 0);
    const showRatingJob = Boolean(canPollRating && ratingJob);

    if (!showUpload && !showProbes && !showRatingJob) {
        return null;
    }

    return (
        <div className="fixed bottom-4 right-4 z-[60] w-[340px] max-w-[calc(100vw-2rem)] flex flex-col gap-2 text-[#f9f8ff]">
            {showUpload && (
                <div className="bg-[#161e24] border border-[#f5c518]/40 rounded-[16px] shadow-2xl overflow-hidden">
                    <div className="px-3.5 py-2.5 bg-[#1f2830] flex items-center justify-between gap-2 text-[12px] font-semibold">
                        <span className="flex items-center gap-2 text-[#f5c518] truncate">
                            <Upload className="size-3.5 shrink-0" />
                            <span className="truncate">{targetMedia?.title || 'Ses Yükleniyor'}</span>
                        </span>
                        <div className="flex items-center gap-1.5 shrink-0">
                            <span className="text-[#f5c518] font-bold">%{stats.percentLabel}</span>
                            <button
                                type="button"
                                title="Modalı Aç"
                                onClick={() => {
                                    setMinimized(false);
                                    navigate('/admin/media');
                                }}
                                className="p-1 rounded hover:bg-[#2a343c] text-[#d1d5db] hover:text-[#f9f8ff] cursor-pointer"
                            >
                                <Maximize2 className="size-3.5" />
                            </button>
                            <button
                                type="button"
                                title="Yüklemeyi İptal Et"
                                onClick={cancelUpload}
                                className="p-1 rounded hover:bg-[#ef4444]/20 text-[#f87171] cursor-pointer"
                            >
                                <X className="size-3.5" />
                            </button>
                        </div>
                    </div>
                    <div className="p-3 flex flex-col gap-1.5 text-[11px]">
                        <p className="text-[#d1d5db] truncate">{statusText || 'Yükleniyor...'}</p>
                        <div className="w-full h-1.5 rounded-full bg-[#0e1518] overflow-hidden">
                            <div
                                className="h-full bg-[#f5c518] transition-all duration-150"
                                style={{ width: `${Math.min(100, progress)}%` }}
                            />
                        </div>
                        <div className="flex items-center justify-between text-[10px] text-[#959ca3]">
                            <span>
                                {stats.totalMB > 0
                                    ? `${stats.loadedMB.toFixed(1)} / ${stats.totalMB.toFixed(1)} MB`
                                    : ''}
                            </span>
                            <span className="flex items-center gap-2">
                                {stats.speedText && <span className="text-[#f5c518] font-medium">{stats.speedText}</span>}
                                {stats.etaText && <span>~{stats.etaText}</span>}
                            </span>
                        </div>
                    </div>
                </div>
            )}

            {showRatingJob && (
                <div className="bg-[#161e24] border border-[#f5c518]/35 rounded-[16px] shadow-2xl overflow-hidden">
                    <div className="px-3.5 py-2.5 bg-[#1f2830] flex items-center justify-between gap-2 text-[12px] font-semibold">
                        <span className="flex items-center gap-2 text-[#f5c518] truncate">
                            <Star className="size-3.5 shrink-0" />
                            <span>IMDb Puan Güncelleme</span>
                        </span>
                        <span className="text-[#f5c518] font-bold shrink-0">
                            %{Math.max(0, Math.min(100, Number(ratingJob.percent ?? 0)))}
                        </span>
                    </div>
                    <div className="p-3 flex flex-col gap-1.5 text-[11px]">
                        <div className="w-full h-1.5 rounded-full bg-[#0e1518] overflow-hidden">
                            <div
                                className="h-full bg-[#f5c518] transition-all duration-300"
                                style={{ width: `${Math.max(2, Math.min(100, Number(ratingJob.percent ?? 0)))}%` }}
                            />
                        </div>
                        <div className="flex items-center justify-between gap-2 text-[10px] text-[#959ca3]">
                            <span className="flex items-center gap-1 truncate">
                                <Loader2 className="size-2.5 animate-spin text-[#f5c518] shrink-0" />
                                <span className="truncate">{ratingJob.current_title || 'Kuyrukta...'}</span>
                            </span>
                            <span className="shrink-0">
                                {ratingJob.processed ?? 0} / {ratingJob.total ?? 0}
                            </span>
                        </div>
                    </div>
                </div>
            )}

            {showProbes && (
                <div className="bg-[#161e24] border border-[#2a343c] rounded-[16px] shadow-2xl overflow-hidden">
                    <button
                        type="button"
                        onClick={() => setCollapsed((v) => !v)}
                        className="w-full px-4 py-2.5 bg-[#1f2830] flex items-center justify-between gap-2 text-[12px] font-semibold cursor-pointer"
                    >
                        <span className="flex items-center gap-2 text-[#38bdf8]">
                            <Activity className="size-4" />
                            Arka Planda Analiz ({probes.length})
                        </span>
                        {collapsed ? <ChevronUp className="size-4 text-[#959ca3]" /> : <ChevronDown className="size-4 text-[#959ca3]" />}
                    </button>

                    {!collapsed && (
                        <div className="p-3 flex flex-col gap-2.5 max-h-60 overflow-y-auto">
                            {probes.map((p) => {
                                const pct = Math.max(0, Math.min(100, Number(p.probe_progress ?? 0)));
                                return (
                                    <div key={p.id} className="bg-[#1f2830]/70 rounded-[10px] p-2.5 flex flex-col gap-1.5 text-[11px]">
                                        <div className="flex items-center justify-between gap-2">
                                            <span className="font-semibold text-[#f9f8ff] truncate">
                                                {p.media_item?.title ? `${p.media_item.title} • ` : ''}
                                                {p.title || p.file_name}
                                            </span>
                                            <span className="font-bold text-[#38bdf8] shrink-0">%{pct}</span>
                                        </div>
                                        <div className="w-full h-1.5 rounded-full bg-[#0e1518] overflow-hidden">
                                            <div
                                                className="h-full bg-[#38bdf8] transition-all duration-300"
                                                style={{ width: `${Math.max(2, pct)}%` }}
                                            />
                                        </div>
                                        <div className="flex items-center justify-between gap-2 text-[10px] text-[#959ca3]">
                                            <span className="flex items-center gap-1 truncate">
                                                <Loader2 className="size-2.5 animate-spin text-[#38bdf8] shrink-0" />
                                                <span className="truncate">{p.probe_stage || 'Tam paket analizi'}</span>
                                            </span>
                                            <span className="truncate max-w-[110px]">{p.file_name}</span>
                                        </div>
                                    </div>
                                );
                            })}
                        </div>
                    )}
                </div>
            )}
        </div>
    );
}
