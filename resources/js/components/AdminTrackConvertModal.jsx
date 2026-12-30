import React, { useEffect, useMemo, useState } from 'react';
import { ArrowRightLeft, AlertTriangle, CheckCircle2, Loader2, X } from 'lucide-react';
import { api } from '../lib/api';
import { useEscapeKey } from '../hooks/useEscapeKey';

export default function AdminTrackConvertModal({ track, onClose, onCompleted, notify }) {
    const [loading, setLoading] = useState(true);
    const [submitting, setSubmitting] = useState(false);
    const [cancelling, setCancelling] = useState(false);
    const [error, setError] = useState('');
    const [rules, setRules] = useState(null);
    const [activeJob, setActiveJob] = useState(null);

    const [targetCodec, setTargetCodec] = useState('');
    const [bitrate, setBitrate] = useState('');
    const [channels, setChannels] = useState('');
    const [sampleRateHz, setSampleRateHz] = useState('');
    const [fpsSync, setFpsSync] = useState('');
    const [delayMs, setDelayMs] = useState('0');

    useEscapeKey(!submitting && !cancelling, onClose);

    useEffect(() => {
        let cancelled = false;
        setLoading(true);
        setError('');

        api.get(`/admin/tracks/${track.id}/convert-options`)
            .then((res) => {
                if (cancelled) return;
                const r = res.rules;
                setRules(r);
                if (res.active_job) {
                    setActiveJob(res.active_job);
                }

                const firstCodec = r?.codecs?.[0];
                if (firstCodec) {
                    setTargetCodec(firstCodec.codec);
                    setBitrate(String(firstCodec.bitrates?.[firstCodec.bitrates.length - 1] ?? ''));
                    setChannels(String(firstCodec.channels?.[firstCodec.channels.length - 1]?.value ?? ''));
                    const origSr = r.source?.sample_rate_hz;
                    const matchedSr = firstCodec.sample_rates?.find((s) => s.hz === origSr) || firstCodec.sample_rates?.[0];
                    setSampleRateHz(String(matchedSr?.hz ?? ''));
                }
                const origFps = r?.fps_options?.find((f) => f.is_original) || r?.fps_options?.[0];
                if (origFps) {
                    setFpsSync(origFps.value);
                }
            })
            .catch((err) => {
                if (!cancelled) setError(err.message || 'Dönüştürme seçenekleri yüklenemedi.');
            })
            .finally(() => {
                if (!cancelled) setLoading(false);
            });

        return () => {
            cancelled = true;
        };
    }, [track.id]);

    const selectedCodecObj = useMemo(
        () => rules?.codecs?.find((c) => c.codec === targetCodec) || null,
        [rules, targetCodec]
    );

    const handleCodecChange = (nextCodec) => {
        setTargetCodec(nextCodec);
        const cfg = rules?.codecs?.find((c) => c.codec === nextCodec);
        if (!cfg) return;

        if (!cfg.bitrates?.some((b) => String(b) === String(bitrate))) {
            setBitrate(String(cfg.bitrates?.[cfg.bitrates.length - 1] ?? ''));
        }
        if (!cfg.channels?.some((ch) => ch.value === channels)) {
            setChannels(String(cfg.channels?.[cfg.channels.length - 1]?.value ?? ''));
        }
        if (!cfg.sample_rates?.some((sr) => String(sr.hz) === String(sampleRateHz))) {
            const origSr = rules?.source?.sample_rate_hz;
            const matchedSr = cfg.sample_rates?.find((s) => s.hz === origSr) || cfg.sample_rates?.[0];
            setSampleRateHz(String(matchedSr?.hz ?? ''));
        }
    };

    useEffect(() => {
        if (!activeJob?.uuid) return;
        if (activeJob.status === 'completed' || activeJob.status === 'failed') return;

        const timer = setInterval(async () => {
            try {
                const res = await api.get(`/admin/convert-jobs/${activeJob.uuid}`);
                const job = res.data;
                if (!job) return;
                setActiveJob(job);

                if (job.status === 'completed') {
                    clearInterval(timer);
                    notify?.('Ses dönüştürüldü ve kaynak dosya güncellendi.');
                    onCompleted?.();
                    onClose();
                } else if (job.status === 'failed') {
                    clearInterval(timer);
                    setError(job.error_message || 'Dönüştürme başarısız oldu.');
                }
            } catch {
                // Keep polling silently on transient network hiccups
            }
        }, 1500);

        return () => clearInterval(timer);
    }, [activeJob?.uuid, activeJob?.status, notify, onCompleted, onClose]);

    const handleSubmit = async (e) => {
        e.preventDefault();
        if (!selectedCodecObj || submitting) return;

        setSubmitting(true);
        setError('');
        try {
            const res = await api.post(`/admin/tracks/${track.id}/convert`, {
                target_codec: targetCodec,
                bitrate: Number(bitrate),
                channels,
                sample_rate_hz: sampleRateHz ? Number(sampleRateHz) : null,
                fps_sync: fpsSync,
                delay_ms: Number(delayMs || 0),
            });
            setActiveJob(res.data);
        } catch (err) {
            setError(err.message || 'Dönüştürme başlatılamadı.');
        } finally {
            setSubmitting(false);
        }
    };

    const handleCancel = async () => {
        if (!activeJob?.uuid || cancelling) return;

        setCancelling(true);
        setError('');
        try {
            const res = await api.post(`/admin/convert-jobs/${activeJob.uuid}/cancel`);
            setActiveJob(res.data || null);
            notify?.('Dönüştürme işlemi iptal edildi.');
            onCompleted?.();
        } catch (err) {
            setError(err.message || 'Dönüştürme iptal edilemedi.');
        } finally {
            setCancelling(false);
        }
    };

    const isJobRunning = activeJob && (activeJob.status === 'queued' || activeJob.status === 'processing');

    return (
        <div
            className="fixed inset-0 z-[70] bg-black/75 backdrop-blur-xs flex items-center justify-center p-4"
            onClick={(e) => {
                if (e.target === e.currentTarget && !submitting && !cancelling) onClose();
            }}
        >
            <div className="w-full max-w-xl max-h-[90vh] flex flex-col rounded-[16px] border border-[#2a343c] bg-[#141b20] shadow-2xl overflow-hidden">
                <div className="flex items-center justify-between px-5 py-4 border-b border-[#2a343c] bg-[#192229]">
                    <div className="flex items-center gap-2.5 min-w-0">
                        <div className="size-8 rounded-[10px] bg-[#f5c518]/15 text-[#f5c518] flex items-center justify-center shrink-0">
                            <ArrowRightLeft className="size-4" />
                        </div>
                        <div className="min-w-0">
                            <h3 className="text-[14px] font-bold text-[#f9f8ff] truncate">Sesi Dönüştür ve Değiştir</h3>
                            <p className="text-[11px] text-[#959ca3] truncate">{track.file_name || track.title}</p>
                        </div>
                    </div>
                    <button
                        type="button"
                        onClick={onClose}
                        disabled={submitting || cancelling}
                        className="p-1.5 rounded-[8px] text-[#959ca3] hover:text-[#f9f8ff] hover:bg-[#263038] cursor-pointer disabled:opacity-50 disabled:cursor-not-allowed"
                    >
                        <X className="size-4" />
                    </button>
                </div>

                <div className="p-5 space-y-4 overflow-y-auto">
                    {loading ? (
                        <div className="py-10 flex flex-col items-center justify-center gap-2 text-[#959ca3] text-[12px]">
                            <Loader2 className="size-5 animate-spin text-[#f5c518]" />
                            <span>Desteklenen formatlar yükleniyor...</span>
                        </div>
                    ) : error && !rules ? (
                        <div className="rounded-[10px] border border-[#ef4444]/30 bg-[#ef4444]/10 px-3.5 py-3 text-[12px] text-[#fca5a5]">
                            {error}
                        </div>
                    ) : isJobRunning ? (
                        <div className="rounded-[12px] border border-[#2a343c] bg-[#0e1518] p-4 space-y-3">
                            <div className="flex items-center justify-between text-[12px]">
                                <span className="font-semibold text-[#f9f8ff] flex items-center gap-2">
                                    <Loader2 className="size-4 animate-spin text-[#f5c518]" />
                                    {activeJob.stage || 'Dönüştürülüyor...'}
                                </span>
                                <span className="font-mono text-[#f5c518] font-bold">%{activeJob.progress ?? 0}</span>
                            </div>
                            <div className="h-2 rounded-full bg-[#1f2830] overflow-hidden">
                                <div
                                    className="h-full bg-[#f5c518] transition-all duration-300"
                                    style={{ width: `${Math.min(100, Math.max(2, activeJob.progress ?? 0))}%` }}
                                />
                            </div>
                            <div className="flex items-center justify-between gap-3 pt-0.5">
                                <p className="text-[11px] text-[#959ca3]">
                                    Hedef: <span className="text-[#d5dbe0]">{activeJob.target_codec} · {activeJob.bitrate} · {activeJob.channels}</span>
                                </p>
                                <button
                                    type="button"
                                    onClick={handleCancel}
                                    disabled={cancelling}
                                    className="px-3 py-1.5 rounded-[8px] border border-[#ef4444]/40 bg-[#ef4444]/10 hover:bg-[#ef4444]/20 text-[11px] font-semibold text-[#fca5a5] flex items-center gap-1.5 shrink-0 cursor-pointer disabled:opacity-50 disabled:cursor-not-allowed"
                                >
                                    {cancelling && <Loader2 className="size-3.5 animate-spin" />}
                                    {cancelling ? 'İptal Ediliyor...' : 'İptal Et'}
                                </button>
                            </div>
                        </div>
                    ) : (
                        <form onSubmit={handleSubmit} className="space-y-3.5">
                            {rules?.source && (
                                <div className="rounded-[10px] border border-[#2a343c] bg-[#0e1518] px-3 py-2 text-[11px] text-[#959ca3] flex flex-wrap items-center gap-x-3 gap-y-1">
                                    <span>Kaynak: <strong className="text-[#f9f8ff]">{rules.source.codec}</strong></span>
                                    {rules.source.bitrate_kbps && <span>{rules.source.bitrate_kbps} kbps</span>}
                                    <span>{track.channels}</span>
                                    <span>{rules.source.sample_rate_label}</span>
                                    <span>{rules.source.fps_label} FPS</span>
                                </div>
                            )}

                            {error && (
                                <div className="rounded-[10px] border border-[#ef4444]/30 bg-[#ef4444]/10 px-3 py-2 text-[11.5px] text-[#fca5a5]">
                                    {error}
                                </div>
                            )}

                            {(!rules?.codecs || rules.codecs.length === 0) ? (
                                <div className="rounded-[10px] border border-[#2a343c] bg-[#0e1518] p-4 text-center text-[12px] text-[#959ca3]">
                                    Bu ses dosyası için uyumlu hedef format bulunamadı.
                                </div>
                            ) : (
                                <>
                                    <div>
                                        <label className="block text-[11px] font-semibold text-[#d1d5db] mb-1.5">Hedef Format</label>
                                        <div className="grid grid-cols-3 gap-1.5">
                                            {rules.codecs.map((c) => (
                                                <button
                                                    key={c.codec}
                                                    type="button"
                                                    onClick={() => handleCodecChange(c.codec)}
                                                    className={`px-2.5 py-2 rounded-[9px] border text-[12px] font-semibold transition-colors cursor-pointer ${targetCodec === c.codec
                                                            ? 'border-[#f5c518] bg-[#f5c518]/15 text-[#f5c518]'
                                                            : 'border-[#2a343c] bg-[#0e1518] text-[#d5dbe0] hover:border-[#4b5563]'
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
                                                    onClick={() => setBitrate(String(br))}
                                                    className={`px-2.5 py-1.5 rounded-[8px] border text-[11.5px] font-semibold transition-colors cursor-pointer ${String(bitrate) === String(br)
                                                            ? 'border-[#f5c518] bg-[#f5c518]/15 text-[#f5c518]'
                                                            : 'border-[#2a343c] bg-[#0e1518] text-[#d5dbe0] hover:border-[#4b5563]'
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
                                                        onClick={() => setChannels(ch.value)}
                                                        className={`px-2.5 py-1.5 rounded-[8px] border text-[11.5px] font-semibold transition-colors cursor-pointer ${channels === ch.value
                                                                ? 'border-[#f5c518] bg-[#f5c518]/15 text-[#f5c518]'
                                                                : 'border-[#2a343c] bg-[#0e1518] text-[#d5dbe0] hover:border-[#4b5563]'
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
                                                        onClick={() => setSampleRateHz(String(sr.hz))}
                                                        className={`px-2.5 py-1.5 rounded-[8px] border text-[11.5px] font-semibold transition-colors cursor-pointer ${String(sampleRateHz) === String(sr.hz)
                                                                ? 'border-[#f5c518] bg-[#f5c518]/15 text-[#f5c518]'
                                                                : 'border-[#2a343c] bg-[#0e1518] text-[#d5dbe0] hover:border-[#4b5563]'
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
                                            {(rules?.fps_options || []).map((f) => (
                                                <button
                                                    key={f.value}
                                                    type="button"
                                                    onClick={() => setFpsSync(f.value)}
                                                    className={`px-2.5 py-1.5 rounded-[8px] border text-[11.5px] font-semibold transition-colors cursor-pointer ${fpsSync === f.value
                                                            ? 'border-[#f5c518] bg-[#f5c518]/15 text-[#f5c518]'
                                                            : 'border-[#2a343c] bg-[#0e1518] text-[#d5dbe0] hover:border-[#4b5563]'
                                                        }`}
                                                >
                                                    {f.label}
                                                </button>
                                            ))}
                                        </div>
                                    </div>

                                    <div>
                                        <div className="flex items-center justify-between mb-1.5">
                                            <label className="text-[11px] font-semibold text-[#d1d5db]">Ses Gecikmesi (ms)</label>
                                            <span className="text-[10.5px] text-[#959ca3]">-30000 / +30000</span>
                                        </div>
                                        <div className="flex flex-wrap items-center gap-1.5">
                                            {[-1000, -500, 0, 500, 1000].map((preset) => (
                                                <button
                                                    key={preset}
                                                    type="button"
                                                    onClick={() => setDelayMs(String(preset))}
                                                    className={`px-2.5 py-1.5 rounded-[8px] border text-[11px] font-semibold transition-colors cursor-pointer ${Number(delayMs || 0) === preset
                                                            ? 'border-[#f5c518] bg-[#f5c518]/15 text-[#f5c518]'
                                                            : 'border-[#2a343c] bg-[#0e1518] text-[#959ca3] hover:text-[#d5dbe0] hover:border-[#4b5563]'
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
                                                value={delayMs}
                                                onChange={(e) => setDelayMs(e.target.value)}
                                                className="w-24 rounded-[8px] border border-[#2a343c] bg-[#0e1518] px-2.5 py-1.5 text-[12px] text-[#f9f8ff] outline-none focus:border-[#f5c518]"
                                            />
                                        </div>
                                    </div>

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
                                            disabled={submitting}
                                            className="px-4 py-2 rounded-[9px] bg-[#f5c518] text-[#0e1518] hover:brightness-105 text-[12px] font-bold inline-flex items-center gap-1.5 cursor-pointer disabled:opacity-60"
                                        >
                                            {submitting ? <Loader2 className="size-3.5 animate-spin" /> : <CheckCircle2 className="size-3.5" />}
                                            {submitting ? 'Başlatılıyor...' : 'Dönüştür ve Değiştir'}
                                        </button>
                                    </div>
                                </>
                            )}
                        </form>
                    )}
                </div>
            </div>
        </div>
    );
}
