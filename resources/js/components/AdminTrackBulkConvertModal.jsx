import React, { useEffect, useMemo, useState } from 'react';
import { ArrowRightLeft, AlertTriangle, CheckCircle2, ChevronDown, ChevronUp, Loader2, X } from 'lucide-react';
import { api } from '../lib/api';
import { useEscapeKey } from '../hooks/useEscapeKey';

export default function AdminTrackBulkConvertModal({ trackIds, onClose, onCompleted, notify }) {
    const [loading, setLoading] = useState(true);
    const [submitting, setSubmitting] = useState(false);
    const [error, setError] = useState('');
    const [groups, setGroups] = useState([]);
    const [skipped, setSkipped] = useState([]);
    const [selections, setSelections] = useState({});
    const [expandedGroup, setExpandedGroup] = useState({});

    useEscapeKey(!submitting, onClose);

    useEffect(() => {
        let cancelled = false;
        setLoading(true);
        setError('');

        api.post('/admin/tracks/bulk-convert-options', { track_ids: trackIds })
            .then((res) => {
                if (cancelled) return;
                const loadedGroups = res.groups || [];
                setGroups(loadedGroups);
                setSkipped(res.skipped || []);

                const initial = {};
                loadedGroups.forEach((g) => {
                    const firstCodec = g.rules?.codecs?.[0];
                    const origSr = g.rules?.source?.sample_rate_hz;
                    const matchedSr = firstCodec?.sample_rates?.find((s) => s.hz === origSr) || firstCodec?.sample_rates?.[0];
                    const origFps = g.rules?.fps_options?.find((f) => f.is_original) || g.rules?.fps_options?.[0];

                    initial[g.group_key] = {
                        skip: false,
                        target_codec: firstCodec?.codec || '',
                        bitrate: String(firstCodec?.bitrates?.[firstCodec.bitrates.length - 1] ?? ''),
                        channels: String(firstCodec?.channels?.[firstCodec.channels.length - 1]?.value ?? ''),
                        sample_rate_hz: String(matchedSr?.hz ?? ''),
                        fps_sync: origFps?.value || '',
                        delay_ms: '0',
                    };
                });
                setSelections(initial);
            })
            .catch((err) => {
                if (!cancelled) setError(err.message || 'Toplu dönüştürme seçenekleri yüklenemedi.');
            })
            .finally(() => {
                if (!cancelled) setLoading(false);
            });

        return () => {
            cancelled = true;
        };
    }, [trackIds]);

    const updateSelection = (groupKey, patch) => {
        setSelections((prev) => ({
            ...prev,
            [groupKey]: {
                ...prev[groupKey],
                ...patch,
            },
        }));
    };

    const handleCodecChange = (group, nextCodec) => {
        const current = selections[group.group_key] || {};
        const cfg = group.rules?.codecs?.find((c) => c.codec === nextCodec);
        if (!cfg) return;

        const nextPatch = { target_codec: nextCodec };
        if (!cfg.bitrates?.some((b) => String(b) === String(current.bitrate))) {
            nextPatch.bitrate = String(cfg.bitrates?.[cfg.bitrates.length - 1] ?? '');
        }
        if (!cfg.channels?.some((ch) => ch.value === current.channels)) {
            nextPatch.channels = String(cfg.channels?.[cfg.channels.length - 1]?.value ?? '');
        }
        if (!cfg.sample_rates?.some((sr) => String(sr.hz) === String(current.sample_rate_hz))) {
            const origSr = group.rules?.source?.sample_rate_hz;
            const matchedSr = cfg.sample_rates?.find((s) => s.hz === origSr) || cfg.sample_rates?.[0];
            nextPatch.sample_rate_hz = String(matchedSr?.hz ?? '');
        }
        updateSelection(group.group_key, nextPatch);
    };

    const activeTrackCount = useMemo(
        () => groups.reduce((sum, g) => sum + (selections[g.group_key]?.skip ? 0 : g.track_ids.length), 0),
        [groups, selections]
    );

    const handleSubmit = async (e) => {
        e.preventDefault();
        if (submitting || activeTrackCount === 0) return;

        const items = groups
            .filter((g) => !selections[g.group_key]?.skip)
            .map((g) => {
                const sel = selections[g.group_key];
                return {
                    track_ids: g.track_ids,
                    target_codec: sel.target_codec,
                    bitrate: Number(sel.bitrate),
                    channels: sel.channels,
                    sample_rate_hz: sel.sample_rate_hz ? Number(sel.sample_rate_hz) : null,
                    fps_sync: sel.fps_sync,
                    delay_ms: Number(sel.delay_ms || 0),
                };
            });

        setSubmitting(true);
        setError('');
        try {
            const res = await api.post('/admin/tracks/bulk-convert', { items });
            notify?.(res.message || `${res.queued} ses dosyası dönüştürme kuyruğuna eklendi.`);
            onCompleted?.();
            onClose();
        } catch (err) {
            setError(err.message || 'Toplu dönüştürme başlatılamadı.');
        } finally {
            setSubmitting(false);
        }
    };

    const formatBitrateRange = (g) => {
        if (g.min_bitrate == null && g.max_bitrate == null) return null;
        if (g.min_bitrate === g.max_bitrate) return `${g.min_bitrate} kbps`;
        return `${g.min_bitrate}–${g.max_bitrate} kbps`;
    };

    return (
        <div
            className="fixed inset-0 z-[70] bg-black/75 backdrop-blur-xs flex items-center justify-center p-4"
            onClick={(e) => {
                if (e.target === e.currentTarget && !submitting) onClose();
            }}
        >
            <div className="w-full max-w-2xl max-h-[90vh] flex flex-col rounded-[16px] border border-[#2a343c] bg-[#141b20] shadow-2xl overflow-hidden">
                <div className="flex items-center justify-between px-5 py-4 border-b border-[#2a343c] bg-[#192229] shrink-0">
                    <div className="flex items-center gap-2.5 min-w-0">
                        <div className="size-8 rounded-[10px] bg-[#a855f7]/20 text-[#c084fc] flex items-center justify-center shrink-0">
                            <ArrowRightLeft className="size-4" />
                        </div>
                        <div className="min-w-0">
                            <h3 className="text-[14px] font-bold text-[#f9f8ff] truncate">Toplu Ses Dönüştür ve Değiştir</h3>
                            <p className="text-[11px] text-[#959ca3] truncate">{trackIds.length} ses seçildi • Özelliklerine göre gruplanır</p>
                        </div>
                    </div>
                    <button
                        type="button"
                        onClick={onClose}
                        disabled={submitting}
                        className="p-1.5 rounded-[8px] text-[#959ca3] hover:text-[#f9f8ff] hover:bg-[#263038] cursor-pointer"
                    >
                        <X className="size-4" />
                    </button>
                </div>

                <div className="p-5 space-y-4 overflow-y-auto">
                    <div className="flex items-start gap-2.5 rounded-[10px] border border-[#f59e0b]/30 bg-[#f59e0b]/10 px-3 py-2.5 text-[11.5px] text-[#fcd34d]">
                        <AlertTriangle className="size-4 shrink-0 mt-0.5 text-[#f59e0b]" />
                        <span>
                            Her ses dosyası dönüştürüldüğünde <strong>kaynak dosya silinir</strong>, yerine yeni ses dosyası konur ve bağlı altyazılar güncellenir.
                        </span>
                    </div>

                    {skipped.length > 0 && (
                        <div className="rounded-[10px] border border-[#38bdf8]/30 bg-[#38bdf8]/10 px-3 py-2.5 text-[11.5px] text-[#bae6fd] space-y-1">
                            <p className="font-semibold">Atlanan dosyalar ({skipped.length}):</p>
                            <ul className="list-disc pl-4 space-y-0.5 text-[11px]">
                                {skipped.map((s) => (
                                    <li key={s.id}>{s.title} — {s.reason}</li>
                                ))}
                            </ul>
                        </div>
                    )}

                    {error && (
                        <div className="rounded-[10px] border border-[#ef4444]/30 bg-[#ef4444]/10 px-3 py-2 text-[11.5px] text-[#fca5a5]">
                            {error}
                        </div>
                    )}

                    {loading ? (
                        <div className="py-10 flex flex-col items-center justify-center gap-2 text-[#959ca3] text-[12px]">
                            <Loader2 className="size-5 animate-spin text-[#f5c518]" />
                            <span>Seçilen sesler analiz ediliyor ve gruplanıyor...</span>
                        </div>
                    ) : groups.length === 0 ? (
                        <div className="rounded-[10px] border border-[#2a343c] bg-[#0e1518] p-5 text-center text-[12px] text-[#959ca3]">
                            Seçilen sesler arasında dönüştürülebilecek uygun dosya bulunamadı.
                        </div>
                    ) : (
                        <form onSubmit={handleSubmit} className="space-y-4">
                            {groups.map((g, idx) => {
                                const sel = selections[g.group_key] || {};
                                const selectedCodecObj = g.rules?.codecs?.find((c) => c.codec === sel.target_codec) || null;
                                const isExpanded = Boolean(expandedGroup[g.group_key]);
                                const brRange = formatBitrateRange(g);

                                return (
                                    <div
                                        key={g.group_key}
                                        className={`rounded-[12px] border p-4 space-y-3 transition-opacity ${
                                            sel.skip
                                                ? 'border-[#2a343c]/60 bg-[#0e1518]/50 opacity-55'
                                                : 'border-[#2a343c] bg-[#0e1518]'
                                        }`}
                                    >
                                        <div className="flex flex-wrap items-center justify-between gap-2">
                                            <div className="flex flex-wrap items-center gap-2 min-w-0">
                                                <span className="px-2 py-0.5 rounded-[6px] bg-[#f5c518]/15 text-[#f5c518] text-[11px] font-bold">
                                                    {groups.length > 1 ? `Grup ${idx + 1} • ` : ''}{g.tracks.length} Dosya
                                                </span>
                                                <span className="text-[12px] font-semibold text-[#f9f8ff]">
                                                    {g.channel_label} {g.codec}
                                                </span>
                                                <span className="text-[11px] text-[#959ca3]">
                                                    {[brRange, g.sample_rate_label, `${g.fps_label} FPS`].filter(Boolean).join(' • ')}
                                                </span>
                                            </div>
                                            <div className="flex items-center gap-1.5">
                                                <button
                                                    type="button"
                                                    onClick={() => setExpandedGroup((p) => ({ ...p, [g.group_key]: !p[g.group_key] }))}
                                                    className="px-2 py-1 rounded-[7px] bg-[#1f2830] text-[#959ca3] hover:text-[#f9f8ff] text-[11px] inline-flex items-center gap-1 cursor-pointer"
                                                >
                                                    <span>Dosyalar</span>
                                                    {isExpanded ? <ChevronUp className="size-3" /> : <ChevronDown className="size-3" />}
                                                </button>
                                                {groups.length > 1 && (
                                                    <button
                                                        type="button"
                                                        onClick={() => updateSelection(g.group_key, { skip: !sel.skip })}
                                                        className={`px-2.5 py-1 rounded-[7px] text-[11px] font-semibold cursor-pointer ${
                                                            sel.skip
                                                                ? 'bg-[#f5c518]/20 text-[#f5c518]'
                                                                : 'bg-[#1f2830] text-[#959ca3] hover:text-[#f9f8ff]'
                                                        }`}
                                                    >
                                                        {sel.skip ? 'Dahil Et' : 'Bu Grubu Atla'}
                                                    </button>
                                                )}
                                            </div>
                                        </div>

                                        {isExpanded && (
                                            <div className="rounded-[8px] border border-[#2a343c]/80 bg-[#141b20] px-3 py-2 max-h-28 overflow-y-auto space-y-1">
                                                {g.tracks.map((t) => (
                                                    <div key={t.id} className="text-[11px] text-[#d5dbe0] flex items-center justify-between gap-2">
                                                        <span className="truncate font-mono">
                                                            {t.episode_code ? `[${t.episode_code}] ` : ''}{t.file_name || t.title}
                                                        </span>
                                                        <span className="text-[#959ca3] shrink-0">{t.bitrate}</span>
                                                    </div>
                                                ))}
                                            </div>
                                        )}

                                        {!sel.skip && (
                                            <div className="space-y-3 pt-1">
                                                <div>
                                                    <label className="block text-[11px] font-semibold text-[#d1d5db] mb-1.5">Hedef Format</label>
                                                    <div className="grid grid-cols-3 sm:grid-cols-6 gap-1.5">
                                                        {(g.rules?.codecs || []).map((c) => (
                                                            <button
                                                                key={c.codec}
                                                                type="button"
                                                                onClick={() => handleCodecChange(g, c.codec)}
                                                                className={`px-2 py-1.5 rounded-[8px] border text-[11.5px] font-semibold transition-colors cursor-pointer ${
                                                                    sel.target_codec === c.codec
                                                                        ? 'border-[#f5c518] bg-[#f5c518]/15 text-[#f5c518]'
                                                                        : 'border-[#2a343c] bg-[#141b20] text-[#d5dbe0] hover:border-[#4b5563]'
                                                                }`}
                                                            >
                                                                {c.label}
                                                            </button>
                                                        ))}
                                                    </div>
                                                </div>

                                                <div>
                                                    <label className="block text-[11px] font-semibold text-[#d1d5db] mb-1.5">Bitrate (kbps)</label>
                                                    <div className="flex flex-wrap gap-1.5">
                                                        {(selectedCodecObj?.bitrates || []).map((br) => (
                                                            <button
                                                                key={br}
                                                                type="button"
                                                                onClick={() => updateSelection(g.group_key, { bitrate: String(br) })}
                                                                className={`px-2.5 py-1 rounded-[8px] border text-[11.5px] font-semibold transition-colors cursor-pointer ${
                                                                    String(sel.bitrate) === String(br)
                                                                        ? 'border-[#f5c518] bg-[#f5c518]/15 text-[#f5c518]'
                                                                        : 'border-[#2a343c] bg-[#141b20] text-[#d5dbe0] hover:border-[#4b5563]'
                                                                }`}
                                                            >
                                                                {br}
                                                            </button>
                                                        ))}
                                                    </div>
                                                </div>

                                                <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                                    <div>
                                                        <label className="block text-[11px] font-semibold text-[#d1d5db] mb-1.5">Kanal Düzeni</label>
                                                        <div className="flex flex-wrap gap-1.5">
                                                            {(selectedCodecObj?.channels || []).map((ch) => (
                                                                <button
                                                                    key={ch.value}
                                                                    type="button"
                                                                    onClick={() => updateSelection(g.group_key, { channels: ch.value })}
                                                                    className={`px-2.5 py-1 rounded-[8px] border text-[11px] font-semibold transition-colors cursor-pointer ${
                                                                        sel.channels === ch.value
                                                                            ? 'border-[#f5c518] bg-[#f5c518]/15 text-[#f5c518]'
                                                                            : 'border-[#2a343c] bg-[#141b20] text-[#d5dbe0] hover:border-[#4b5563]'
                                                                    }`}
                                                                >
                                                                    {ch.label}
                                                                </button>
                                                            ))}
                                                        </div>
                                                    </div>

                                                    <div>
                                                        <label className="block text-[11px] font-semibold text-[#d1d5db] mb-1.5">Örnekleme Hızı</label>
                                                        <div className="flex flex-wrap gap-1.5">
                                                            {(selectedCodecObj?.sample_rates || []).map((sr) => (
                                                                <button
                                                                    key={sr.hz}
                                                                    type="button"
                                                                    onClick={() => updateSelection(g.group_key, { sample_rate_hz: String(sr.hz) })}
                                                                    className={`px-2.5 py-1 rounded-[8px] border text-[11px] font-semibold transition-colors cursor-pointer ${
                                                                        String(sel.sample_rate_hz) === String(sr.hz)
                                                                            ? 'border-[#f5c518] bg-[#f5c518]/15 text-[#f5c518]'
                                                                            : 'border-[#2a343c] bg-[#141b20] text-[#d5dbe0] hover:border-[#4b5563]'
                                                                    }`}
                                                                >
                                                                    {sr.label}
                                                                </button>
                                                            ))}
                                                        </div>
                                                    </div>
                                                </div>

                                                <div>
                                                    <label className="block text-[11px] font-semibold text-[#d1d5db] mb-1.5">FPS Senkronizasyonu</label>
                                                    <div className="flex flex-wrap gap-1.5">
                                                        {(g.rules?.fps_options || []).map((f) => (
                                                            <button
                                                                key={f.value}
                                                                type="button"
                                                                onClick={() => updateSelection(g.group_key, { fps_sync: f.value })}
                                                                className={`px-2.5 py-1 rounded-[8px] border text-[11px] font-semibold transition-colors cursor-pointer ${
                                                                    sel.fps_sync === f.value
                                                                        ? 'border-[#f5c518] bg-[#f5c518]/15 text-[#f5c518]'
                                                                        : 'border-[#2a343c] bg-[#141b20] text-[#d5dbe0] hover:border-[#4b5563]'
                                                                }`}
                                                            >
                                                                {f.label}
                                                            </button>
                                                        ))}
                                                    </div>
                                                </div>

                                                <div>
                                                    <label className="block text-[11px] font-semibold text-[#d1d5db] mb-1.5">Ses Gecikmesi (ms)</label>
                                                    <div className="flex flex-wrap items-center gap-1.5">
                                                        {[-1000, -500, 0, 500, 1000].map((preset) => (
                                                            <button
                                                                key={preset}
                                                                type="button"
                                                                onClick={() => updateSelection(g.group_key, { delay_ms: String(preset) })}
                                                                className={`px-2 py-1 rounded-[8px] border text-[11px] font-semibold transition-colors cursor-pointer ${
                                                                    Number(sel.delay_ms || 0) === preset
                                                                        ? 'border-[#f5c518] bg-[#f5c518]/15 text-[#f5c518]'
                                                                        : 'border-[#2a343c] bg-[#141b20] text-[#959ca3] hover:text-[#d5dbe0] hover:border-[#4b5563]'
                                                                }`}
                                                            >
                                                                {preset > 0 ? `+${preset}` : preset} ms
                                                            </button>
                                                        ))}
                                                        <input
                                                            type="number"
                                                            min="-30000"
                                                            max="30000"
                                                            step="1"
                                                            value={sel.delay_ms ?? '0'}
                                                            onChange={(e) => updateSelection(g.group_key, { delay_ms: e.target.value })}
                                                            className="w-24 rounded-[8px] border border-[#2a343c] bg-[#141b20] px-2.5 py-1 text-[11.5px] text-[#f9f8ff] outline-none focus:border-[#f5c518]"
                                                        />
                                                    </div>
                                                </div>
                                            </div>
                                        )}
                                    </div>
                                );
                            })}

                            <div className="flex items-center justify-end gap-2 pt-2 border-t border-[#2a343c]">
                                <button
                                    type="button"
                                    onClick={onClose}
                                    disabled={submitting}
                                    className="px-3.5 py-2 rounded-[9px] bg-[#263038] text-[#d1d5db] hover:text-[#f9f8ff] text-[12px] font-semibold cursor-pointer"
                                >
                                    Vazgeç
                                </button>
                                <button
                                    type="submit"
                                    disabled={submitting || activeTrackCount === 0}
                                    className="px-4 py-2 rounded-[9px] bg-[#f5c518] text-[#0e1518] hover:brightness-105 text-[12px] font-bold inline-flex items-center gap-1.5 cursor-pointer disabled:opacity-60"
                                >
                                    {submitting ? <Loader2 className="size-3.5 animate-spin" /> : <CheckCircle2 className="size-3.5" />}
                                    {submitting ? 'Kuyruğa Ekleniyor...' : `Toplu Dönüştür (${activeTrackCount} Dosya)`}
                                </button>
                            </div>
                        </form>
                    )}
                </div>
            </div>
        </div>
    );
}
