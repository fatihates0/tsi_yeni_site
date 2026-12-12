import React, { useEffect, useRef, useState } from 'react';
import { Loader2, ChevronDown, ChevronUp, Activity } from 'lucide-react';
import { useApp } from '../context/AppContext';
import { api } from '../lib/api';

export default function ActiveProbeWidget() {
    const { user, notify } = useApp();
    const [probes, setProbes] = useState([]);
    const [collapsed, setCollapsed] = useState(false);
    const prevIdsRef = useRef(new Set());

    useEffect(() => {
        if (!user || user.role !== 'admin') {
            setProbes([]);
            prevIdsRef.current = new Set();
            return;
        }

        let cancelled = false;
        let timer;

        const poll = async () => {
            try {
                const res = await api.get('/admin/tracks/active-probes');
                if (cancelled) return;
                const list = res.data || [];
                const nextIds = new Set(list.map((p) => p.id));

                // Notify briefly when a background scan finishes while user is elsewhere in the app
                for (const prevId of prevIdsRef.current) {
                    if (!nextIds.has(prevId)) {
                        notify('Arka plan ses analizi tamamlandı.');
                        break;
                    }
                }
                prevIdsRef.current = nextIds;
                setProbes(list);

                timer = setTimeout(poll, list.length > 0 ? 2500 : 10000);
            } catch {
                if (!cancelled) {
                    timer = setTimeout(poll, 12000);
                }
            }
        };

        poll();

        return () => {
            cancelled = true;
            if (timer) clearTimeout(timer);
        };
    }, [user, notify]);

    if (!user || user.role !== 'admin' || probes.length === 0) {
        return null;
    }

    return (
        <div className="fixed bottom-4 right-4 z-[60] w-[320px] max-w-[calc(100vw-2rem)] bg-[#161e24] border border-[#2a343c] rounded-[16px] shadow-2xl overflow-hidden text-[#f9f8ff]">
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
                                        style={{ width: `${pct}%` }}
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
    );
}
