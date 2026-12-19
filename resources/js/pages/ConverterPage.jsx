import React, { useCallback, useEffect, useMemo, useState } from 'react';
import { Link, useLocation, useParams } from 'react-router-dom';
import { ArrowRight, Clock, Download, Loader2 } from 'lucide-react';
import { api } from '../lib/api';
import { useApp } from '../context/AppContext';

export default function ConverterPage() {
    const { state } = useLocation();
    const { uuid } = useParams();
    const { notify } = useApp();

    const [sourceTrack, setSourceTrack] = useState(state?.sourceTrack || null);
    const [rules, setRules] = useState(null);
    const [loadingSource, setLoadingSource] = useState(Boolean(uuid));
    const [sourceError, setSourceError] = useState(null);

    const [targetCodec, setTargetCodec] = useState('');
    const [channels, setChannels] = useState('');
    const [bitrate, setBitrate] = useState(0);
    const [sampleRateHz, setSampleRateHz] = useState(48000);
    const [fpsSync, setFpsSync] = useState('');
    const [delayMs, setDelayMs] = useState(0);
    const [submitting, setSubmitting] = useState(false);

    const [jobs, setJobs] = useState([]);
    const [activeQueueCount, setActiveQueueCount] = useState(0);
    const [vipSummary, setVipSummary] = useState(null);

    const isAdmin = vipSummary?.status === 'admin';
    const allowedChannels = vipSummary?.limits?.allowed_channels;
    const minBitrate = vipSummary?.limits?.min_bitrate_kbps;
    const maxBitrate = vipSummary?.limits?.max_bitrate_kbps;

    const isCodecAllowed = useCallback((codecObj) => {
        if (isAdmin) return true;
        return codecObj?.vip_allowed !== false;
    }, [isAdmin]);

    const isChannelAllowed = useCallback((channelVal) => {
        if (isAdmin || !Array.isArray(allowedChannels)) return true;
        return allowedChannels.includes(channelVal);
    }, [isAdmin, allowedChannels]);

    const isBitrateAllowed = useCallback((br) => {
        if (isAdmin) return true;
        if (minBitrate !== null && minBitrate !== undefined && Number(br) < Number(minBitrate)) return false;
        if (maxBitrate !== null && maxBitrate !== undefined && Number(br) > Number(maxBitrate)) return false;
        return true;
    }, [isAdmin, minBitrate, maxBitrate]);

    const applyCodecDefaults = useCallback((codecObj, preferredSampleRateHz = null) => {
        if (!codecObj) return;
        setTargetCodec(codecObj.codec);
        const allowedBitrates = (codecObj.bitrates || []).filter(isBitrateAllowed);
        const brPool = allowedBitrates.length > 0 ? allowedBitrates : (codecObj.bitrates || []);
        const defaultBr = brPool[brPool.length - 1];
        const allowedChs = (codecObj.channels || []).filter((ch) => isChannelAllowed(ch.value));
        const chPool = allowedChs.length > 0 ? allowedChs : (codecObj.channels || []);
        const defaultCh = chPool[chPool.length - 1]?.value || '2.0';
        const srList = codecObj.sample_rates || [];
        const matchedSr = preferredSampleRateHz && srList.find((s) => s.hz === preferredSampleRateHz);
        setBitrate(defaultBr);
        setChannels(defaultCh);
        setSampleRateHz(matchedSr ? matchedSr.hz : (srList[srList.length - 1]?.hz || 48000));
    }, [isBitrateAllowed, isChannelAllowed]);

    const fetchJobs = useCallback(async () => {
        try {
            const res = await api.get('/converter');
            setJobs(res.jobs || []);
            setActiveQueueCount(res.active_queue_count ?? 0);
            if ('vip_summary' in res) setVipSummary(res.vip_summary || null);
        } catch {
            // ignore transient polling errors
        }
    }, []);

    useEffect(() => {
        fetchJobs();
    }, [fetchJobs]);

    useEffect(() => {
        if (!uuid) {
            setLoadingSource(false);
            return;
        }

        let cancelled = false;
        setLoadingSource(true);
        setSourceError(null);

        api.get(`/converter/session/${uuid}`)
            .then((res) => {
                if (cancelled) return;
                setSourceTrack(res.track);
                setRules(res.rules);
                if (res.rules?.codecs?.length) {
                    const firstAllowed = res.rules.codecs.find((c) => c.vip_allowed !== false) || res.rules.codecs[0];
                    applyCodecDefaults(firstAllowed, res.rules?.source?.sample_rate_hz);
                }
                const origFps = res.rules?.source?.fps_label || '23.976';
                setFpsSync(origFps);
            })
            .catch((err) => {
                if (!cancelled) {
                    setSourceError(err.message || 'Seçilen ses dosyası yüklenemedi.');
                }
            })
            .finally(() => {
                if (!cancelled) setLoadingSource(false);
            });

        return () => {
            cancelled = true;
        };
    }, [uuid, applyCodecDefaults]);

    // Poll active queued/processing jobs
    useEffect(() => {
        const activeJobs = jobs.filter((j) => j.status === 'queued' || j.status === 'processing');
        if (activeJobs.length === 0) return;

        const timer = setInterval(async () => {
            try {
                const res = await api.get('/converter');
                const nextJobs = res.jobs || [];
                setActiveQueueCount(res.active_queue_count ?? 0);
                if ('vip_summary' in res) setVipSummary(res.vip_summary || null);
                setJobs((prev) => {
                    for (const nj of nextJobs) {
                        const old = prev.find((p) => p.id === nj.id);
                        if (old && old.status !== 'completed' && nj.status === 'completed') {
                            notify(`${nj.output_file} dönüştürmesi tamamlandı!`);
                        } else if (old && old.status !== 'failed' && nj.status === 'failed') {
                            notify(nj.error_message || `${nj.output_file} dönüştürülemedi.`, 'error');
                        }
                    }
                    return nextJobs;
                });
            } catch {
                // ignore
            }
        }, 2500);

        return () => clearInterval(timer);
    }, [jobs, notify]);

    const currentCodecConfig = useMemo(() => {
        if (!rules?.codecs?.length) return null;
        return rules.codecs.find((c) => c.codec === targetCodec) || rules.codecs[0];
    }, [rules, targetCodec]);

    const handleSelectCodec = (codecObj) => {
        if (!isCodecAllowed(codecObj)) return;
        setTargetCodec(codecObj.codec);
        if (!codecObj.bitrates.includes(bitrate) || !isBitrateAllowed(bitrate)) {
            const allowedBitrates = (codecObj.bitrates || []).filter(isBitrateAllowed);
            const brPool = allowedBitrates.length > 0 ? allowedBitrates : (codecObj.bitrates || []);
            setBitrate(brPool[brPool.length - 1]);
        }
        if (!codecObj.channels.some((ch) => ch.value === channels) || !isChannelAllowed(channels)) {
            const allowedChs = (codecObj.channels || []).filter((ch) => isChannelAllowed(ch.value));
            const chPool = allowedChs.length > 0 ? allowedChs : (codecObj.channels || []);
            setChannels(chPool[chPool.length - 1]?.value || '2.0');
        }
        const srList = codecObj.sample_rates || [];
        if (srList.length > 0 && !srList.some((s) => s.hz === sampleRateHz)) {
            setSampleRateHz(srList[srList.length - 1].hz);
        }
    };

    const handleConvert = async () => {
        if (!uuid || !currentCodecConfig) return;
        setSubmitting(true);
        try {
            const res = await api.post('/converter', {
                session_uuid: uuid,
                target_codec: currentCodecConfig.codec,
                channels,
                bitrate: Number(bitrate),
                sample_rate_hz: Number(sampleRateHz),
                fps_sync: fpsSync,
                delay_ms: Number(delayMs) || 0,
            });
            setJobs((prev) => [res.data, ...prev]);
            setActiveQueueCount(res.active_queue_count ?? 1);
            notify(res.message || 'Dönüştürme işlemi kuyruğa eklendi.');
        } catch (err) {
            notify(err.message || 'Dönüştürme başlatılamadı.', 'error');
        } finally {
            setSubmitting(false);
        }
    };

    const sourceFpsLabel = rules?.source?.fps_label || '';
    const isFpsChanged = sourceFpsLabel && fpsSync && fpsSync !== sourceFpsLabel;

    const formatExpiry = (iso) => {
        if (!iso) return null;
        const diffMs = new Date(iso).getTime() - Date.now();
        if (diffMs <= 0) return 'Süresi doldu';
        const days = Math.floor(diffMs / 86400000);
        const hours = Math.floor((diffMs % 86400000) / 3600000);
        if (days > 0) return `${days} gün ${hours} saat kaldı`;
        return `${Math.max(1, hours)} saat kaldı`;
    };

    const formatResetDate = (iso) => {
        if (!iso) return null;
        const d = new Date(new Date(iso).getTime() + 1000);
        return d.toLocaleDateString('tr-TR', { day: 'numeric', month: 'long', year: 'numeric' });
    };

    const dailyConvert = vipSummary?.usage?.convert?.daily || null;
    const weeklyConvert = vipSummary?.usage?.convert?.weekly || null;
    const monthlyConvert = vipSummary?.usage?.convert?.monthly || null;
    const concurrentConvert = vipSummary?.usage?.convert?.concurrent || null;
    const resetDateLabel = formatResetDate(monthlyConvert?.resets_at);

    const quotaBadges = useMemo(() => {
        if (!vipSummary) return [];
        if (isAdmin) {
            return [{ key: 'admin', text: 'Sınırsız Dönüştürme (Yönetici)', exhausted: false }];
        }
        const items = [];
        if (dailyConvert && dailyConvert.effective_limit !== null && dailyConvert.effective_limit !== undefined) {
            items.push({
                key: 'daily',
                text: `Günlük: ${dailyConvert.remaining} / ${dailyConvert.effective_limit}`,
                exhausted: dailyConvert.remaining === 0,
            });
        }
        if (weeklyConvert && weeklyConvert.effective_limit !== null && weeklyConvert.effective_limit !== undefined) {
            items.push({
                key: 'weekly',
                text: `Haftalık: ${weeklyConvert.remaining} / ${weeklyConvert.effective_limit}`,
                exhausted: weeklyConvert.remaining === 0,
            });
        }
        if (monthlyConvert && monthlyConvert.effective_limit !== null && monthlyConvert.effective_limit !== undefined) {
            items.push({
                key: 'monthly',
                text: `Aylık: ${monthlyConvert.remaining} / ${monthlyConvert.effective_limit}${resetDateLabel ? ` • Yenileme: ${resetDateLabel}` : ''}`,
                exhausted: monthlyConvert.remaining === 0,
            });
        }
        if (concurrentConvert && concurrentConvert.limit !== null && concurrentConvert.limit !== undefined) {
            items.push({
                key: 'concurrent',
                text: `Eşzamanlı: ${concurrentConvert.active ?? 0} / ${concurrentConvert.limit}`,
                exhausted: concurrentConvert.remaining === 0,
            });
        }
        if (items.length === 0) {
            items.push({ key: 'unlimited', text: 'Sınırsız Dönüştürme', exhausted: false });
        }
        return items;
    }, [vipSummary, isAdmin, dailyConvert, weeklyConvert, monthlyConvert, concurrentConvert, resetDateLabel]);

    const isQuotaExhausted = !isAdmin && quotaBadges.some((b) => b.exhausted);
    const hasDisallowedSelection =
        !currentCodecConfig ||
        !isCodecAllowed(currentCodecConfig) ||
        !isChannelAllowed(channels) ||
        !isBitrateAllowed(bitrate);

    return (
        <div className="flex flex-col gap-[20px] w-full">
            <div className="flex flex-wrap gap-[14px] items-center justify-between">
                <div className="flex flex-wrap gap-[10px] items-center">
                    <h1 className="font-bold text-[#f9f8ff] text-[20px] sm:text-[26px]">Ses Format Dönüştürücü</h1>
                    {quotaBadges.map((b) => (
                        <div
                            key={b.key}
                            className={`bg-[#1f2830] px-[12px] py-[5px] rounded-[12px] border ${
                                b.exhausted ? 'border-[#ef4444]/40' : 'border-[#2a343c]'
                            }`}
                        >
                            <span
                                className={`font-semibold text-[12px] ${
                                    b.exhausted ? 'text-[#f87171]' : 'text-[#f5c518]'
                                }`}
                            >
                                {b.text}
                            </span>
                        </div>
                    ))}
                </div>
                {activeQueueCount > 0 && (
                    <div className="bg-[#1f2830] border border-[#f5c518]/30 px-[12px] py-[6px] rounded-[12px] flex items-center gap-2 text-[12px] text-[#f5c518] font-semibold">
                        <Loader2 className="size-3.5 animate-spin" />
                        <span>Kuyrukta {activeQueueCount} aktif işlem var</span>
                    </div>
                )}
            </div>

            {/* Empty / Loading / Error states when no session selected */}
            {!uuid && (
                <div className="bg-[#161e24] border border-[#2a343c]/60 rounded-[18px] p-10 text-center flex flex-col items-center gap-4">
                    <p className="text-[#f9f8ff] font-semibold text-[16px]">
                        Dönüştürmek için bir ses dosyası seçilmedi.
                    </p>
                    <p className="text-[#959ca3] text-[13px] max-w-md">
                        Film veya dizi detay sayfasında dönüştürmek istediğiniz ses dosyasının yanındaki{' '}
                        <strong className="text-[#f5c518]">Format Dönüştür</strong> butonuna tıklayın.
                    </p>
                    <Link
                        to="/"
                        className="bg-[#f5c518] hover:brightness-105 text-[#0e1518] font-bold text-[13px] px-5 py-2.5 rounded-[12px]"
                    >
                        İçeriklere Git
                    </Link>
                </div>
            )}

            {uuid && loadingSource && (
                <div className="bg-[#161e24] border border-[#2a343c]/50 rounded-[18px] p-8 flex items-center justify-center gap-3 text-[#959ca3]">
                    <Loader2 className="size-5 animate-spin text-[#f5c518]" />
                    <span>Ses dosyası özellikleri yükleniyor...</span>
                </div>
            )}

            {uuid && !loadingSource && sourceError && (
                <div className="bg-[#161e24] border border-red-500/40 rounded-[18px] p-6 text-red-300 text-[13px]">
                    {sourceError}
                </div>
            )}

            {/* Selected source & settings */}
            {uuid && !loadingSource && sourceTrack && rules && (
                <>
                    {/* Source Audio Card */}
                    <div className="bg-[#161e24] border border-[#2a343c]/50 flex flex-col sm:flex-row gap-4 sm:gap-[18px] items-stretch sm:items-center p-4 sm:px-[20px] sm:py-[18px] rounded-[18px] w-full">
                        <div className="flex items-start sm:items-center gap-3.5 sm:gap-[18px] flex-1 min-w-0">
                            {sourceTrack.media_item?.poster_url && (
                                <img
                                    src={sourceTrack.media_item.poster_url}
                                    alt=""
                                    className="h-[80px] w-[56px] rounded-[10px] object-cover shrink-0"
                                />
                            )}
                            <div className="flex-1 min-w-0 flex flex-col gap-[5px]">
                            <span className="font-medium text-[#959ca3] text-[11px]">
                                SEÇİLİ KAYNAK SES DOSYASI (ORİJİNAL DOSYA DEĞİŞTİRİLMEZ)
                            </span>
                            <div className="flex flex-wrap items-center gap-2">
                                {sourceTrack.episode_code && (
                                    <span className="bg-[#f5c518]/20 border border-[#f5c518]/40 text-[#f5c518] font-bold text-[12px] px-2.5 py-0.5 rounded-[8px] shrink-0">
                                        {sourceTrack.episode_code}
                                    </span>
                                )}
                                {sourceTrack.audio_source_ref?.image_url && (
                                    sourceTrack.audio_source_ref.bg_color ? (
                                        <span
                                            style={{ backgroundColor: sourceTrack.audio_source_ref.bg_color }}
                                            className="inline-flex items-center px-1.5 py-0.5 rounded-[6px] shrink-0"
                                        >
                                            <img
                                                src={sourceTrack.audio_source_ref.image_url}
                                                alt={sourceTrack.audio_source || ''}
                                                className="h-3.5 w-auto max-w-[56px] object-contain"
                                            />
                                        </span>
                                    ) : (
                                        <img
                                            src={sourceTrack.audio_source_ref.image_url}
                                            alt={sourceTrack.audio_source || ''}
                                            className="h-4 w-auto max-w-[56px] object-contain shrink-0"
                                        />
                                    )
                                )}
                                <p className="font-semibold text-[#f9f8ff] text-[16px] leading-snug">
                                    {sourceTrack.media_item?.title
                                        ? `${sourceTrack.media_item.title}${sourceTrack.media_item?.release_year && sourceTrack.media_item?.type !== 'series' ? ` (${sourceTrack.media_item.release_year})` : ''} — `
                                        : ''}
                                    {!sourceTrack.audio_source_ref?.image_url && sourceTrack.audio_source
                                        ? `${sourceTrack.audio_source} - `
                                        : ''}
                                    {sourceTrack.codec
                                        ? `${sourceTrack.codec}${sourceTrack.bitrate ? ` (${sourceTrack.bitrate})` : ''}`
                                        : sourceTrack.title}
                                </p>
                            </div>
                            {(sourceTrack.file_path || sourceTrack.file_name) && (
                                <p className="text-[12px] text-[#d1d5db] font-mono break-all">
                                    {(sourceTrack.file_path || sourceTrack.file_name).split('/').pop()}
                                </p>
                            )}
                            <p className="text-[#f5c518] text-[12px]">
                                {sourceTrack.season_number && sourceTrack.episode_number
                                    ? `Sezon ${sourceTrack.season_number}, Bölüm ${sourceTrack.episode_number} • `
                                    : ''}
                                {sourceTrack.channels} • {sourceTrack.bitrate} • {sourceTrack.sample_rate || '48 kHz'} •{' '}
                                {sourceTrack.fps}
                                {sourceTrack.duration_text ? ` • ${sourceTrack.duration_text}` : ''} •{' '}
                                {sourceTrack.file_size_text}
                            </p>
                            </div>
                        </div>
                        {sourceTrack.media_item?.slug && (
                            <Link
                                to={`/${sourceTrack.media_item.type === 'series' ? 'series' : 'movie'}/${sourceTrack.media_item.slug}`}
                                className="bg-[#1f2830] hover:bg-[#263038] px-[16px] py-[10px] rounded-[12px] font-semibold text-[#f9f8ff] text-[13px] shrink-0 text-center w-full sm:w-auto transition-colors"
                            >
                                İçeriğe Dön
                            </Link>
                        )}
                    </div>

                    {/* Settings Grid */}
                    <div className="grid grid-cols-1 xl:grid-cols-2 gap-[20px] w-full">
                        {/* Left: Format, Channels, Bitrate, Locked Sample Rate */}
                        <div className="bg-[#161e24] border border-[#2a343c]/50 flex flex-col gap-[16px] p-4 sm:p-[22px] rounded-[18px]">
                            <div className="flex flex-col gap-[8px]">
                                <p className="font-semibold text-[#f9f8ff] text-[14px]">Hedef Ses Formatı</p>
                                <div className="flex flex-wrap gap-[8px]">
                                    {rules.codecs.map((c) => {
                                        const allowed = isCodecAllowed(c);
                                        return (
                                            <button
                                                key={c.codec}
                                                type="button"
                                                disabled={!allowed}
                                                title={!allowed ? 'Mevcut VIP paketinizde bu format desteklenmiyor' : undefined}
                                                onClick={() => handleSelectCodec(c)}
                                                className={`px-[20px] py-[8px] rounded-[20px] text-[13px] transition-colors ${
                                                    !allowed
                                                        ? 'bg-[#182026] text-[#6c757d] border border-[#2a343c] opacity-50 cursor-not-allowed'
                                                        : currentCodecConfig?.codec === c.codec
                                                            ? 'bg-[#f9f8ff] text-[#0e1518] font-semibold cursor-pointer'
                                                            : 'bg-[#1f2830] text-[#f9f8ff] font-medium hover:bg-[#263038] cursor-pointer'
                                                }`}
                                            >
                                                {c.label}{!allowed ? ' (VIP)' : ''}
                                            </button>
                                        );
                                    })}
                                </div>
                                <p className="text-[11px] text-[#959ca3]">
                                    Yalnızca kaynak sesin teknik olarak desteklediği hedef formatlar listelenir.
                                </p>
                            </div>

                            <div className="flex flex-col gap-[8px]">
                                <p className="font-semibold text-[#f9f8ff] text-[14px]">Kanal Sayısı</p>
                                <div className="flex flex-wrap gap-[8px]">
                                    {(currentCodecConfig?.channels || []).map((ch) => {
                                        const allowed = isChannelAllowed(ch.value);
                                        return (
                                            <button
                                                key={ch.value}
                                                type="button"
                                                disabled={!allowed}
                                                title={!allowed ? 'Mevcut VIP paketinizde bu kanal desteklenmiyor' : undefined}
                                                onClick={() => setChannels(ch.value)}
                                                className={`px-[18px] py-[8px] rounded-[20px] text-[13px] transition-colors ${
                                                    !allowed
                                                        ? 'bg-[#182026] text-[#6c757d] border border-[#2a343c] opacity-50 cursor-not-allowed'
                                                        : channels === ch.value
                                                            ? 'bg-[#f9f8ff] text-[#0e1518] font-semibold cursor-pointer'
                                                            : 'bg-[#1f2830] text-[#f9f8ff] font-medium hover:bg-[#263038] cursor-pointer'
                                                }`}
                                            >
                                                {ch.label}{!allowed ? ' (VIP)' : ''}
                                            </button>
                                        );
                                    })}
                                </div>
                            </div>

                            <div className="flex flex-col gap-[8px]">
                                <p className="font-semibold text-[#f9f8ff] text-[14px]">Bitrate</p>
                                <div className="flex flex-wrap gap-[8px]">
                                    {(currentCodecConfig?.bitrates || []).map((br) => {
                                        const allowed = isBitrateAllowed(br);
                                        return (
                                            <button
                                                key={br}
                                                type="button"
                                                disabled={!allowed}
                                                title={!allowed ? 'Mevcut VIP paketinizin bitrate sınırı dışında' : undefined}
                                                onClick={() => setBitrate(br)}
                                                className={`px-[16px] py-[8px] rounded-[20px] text-[13px] transition-colors ${
                                                    !allowed
                                                        ? 'bg-[#182026] text-[#6c757d] border border-[#2a343c] opacity-50 cursor-not-allowed'
                                                        : bitrate === br
                                                            ? 'bg-[#f9f8ff] text-[#0e1518] font-semibold cursor-pointer'
                                                            : 'bg-[#1f2830] text-[#f9f8ff] font-medium hover:bg-[#263038] cursor-pointer'
                                                }`}
                                            >
                                                {br} kbps
                                            </button>
                                        );
                                    })}
                                </div>
                            </div>

                            <div className="flex flex-col gap-[8px]">
                                <p className="font-semibold text-[#f9f8ff] text-[14px]">Örnekleme Frekansı (kHz)</p>
                                <div className="flex flex-wrap gap-[8px]">
                                    {(currentCodecConfig?.sample_rates || []).map((sr) => (
                                        <button
                                            key={sr.hz}
                                            type="button"
                                            onClick={() => setSampleRateHz(sr.hz)}
                                            className={`px-[16px] py-[8px] rounded-[20px] text-[13px] cursor-pointer transition-colors ${sampleRateHz === sr.hz
                                                    ? 'bg-[#f9f8ff] text-[#0e1518] font-semibold'
                                                    : 'bg-[#1f2830] text-[#f9f8ff] font-medium hover:bg-[#263038]'
                                                }`}
                                        >
                                            {sr.label}
                                            {rules?.source?.sample_rate_hz === sr.hz ? ' (Orijinal)' : ''}
                                        </button>
                                    ))}
                                </div>
                            </div>
                        </div>

                        {/* Right: FPS Sync & Delay */}
                        <div className="bg-[#161e24] border border-[#2a343c]/50 flex flex-col gap-[16px] p-[22px] rounded-[18px]">
                            <div className="flex flex-col gap-[8px]">
                                <p className="font-semibold text-[#f9f8ff] text-[14px]">FPS Senkronizasyonu</p>
                                <div className="flex flex-wrap gap-[8px]">
                                    {(rules.fps_options || []).map((opt) => (
                                        <button
                                            key={opt.value}
                                            type="button"
                                            onClick={() => setFpsSync(opt.value)}
                                            className={`px-[18px] py-[8px] rounded-[20px] text-[13px] cursor-pointer transition-colors ${fpsSync === opt.value
                                                    ? 'bg-[#f9f8ff] text-[#0e1518] font-semibold'
                                                    : 'bg-[#1f2830] text-[#f9f8ff] font-medium hover:bg-[#263038]'
                                                }`}
                                        >
                                            {opt.label}
                                        </button>
                                    ))}
                                </div>
                                {isFpsChanged && (
                                    <div className="mt-1 inline-flex items-center gap-1.5 text-[12px] text-[#f5c518] font-medium">
                                        <span>{sourceFpsLabel} FPS</span>
                                        <ArrowRight className="size-3.5" />
                                        <span>{fpsSync} FPS</span>
                                        <span className="text-[#959ca3]">senkron dönüşümü uygulanacak</span>
                                    </div>
                                )}
                            </div>

                            <div className="flex flex-col gap-[8px]">
                                <p className="font-semibold text-[#f9f8ff] text-[14px]">Ses Gecikmesi (Delay)</p>
                                <div className="bg-[#1f2830] flex flex-wrap items-center justify-between gap-3 px-[16px] py-[12px] rounded-[12px] text-[13px]">
                                    <span className="font-medium text-[#959ca3] min-w-0">
                                        Pozitif (+) geciktirir, negatif (-) öne alır
                                    </span>
                                    <div className="flex items-center gap-2 shrink-0">
                                        <input
                                            type="number"
                                            step={50}
                                            min={-30000}
                                            max={30000}
                                            value={delayMs}
                                            onChange={(e) => setDelayMs(Number(e.target.value))}
                                            className="w-24 bg-[#161e24] border border-[#2a343c] rounded-[8px] px-2.5 py-1.5 text-right text-[#f5c518] font-semibold outline-none"
                                        />
                                        <span className="font-semibold text-[#f5c518] whitespace-nowrap">ms</span>
                                    </div>
                                </div>
                            </div>

                            <div className="mt-auto bg-[#1f2830]/70 border border-[#2a343c]/70 rounded-[14px] p-4 flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                                <div className="flex flex-col gap-0.5 text-[12px] text-[#959ca3] min-w-0">
                                    <span className="text-[#f9f8ff] font-semibold text-[13px]">
                                        Özet: {currentCodecConfig?.label} • {channels} • {bitrate} kbps •{' '}
                                        {(currentCodecConfig?.sample_rates || []).find((s) => s.hz === sampleRateHz)?.label || rules.sample_rate_label}
                                    </span>
                                    <span>
                                        {sourceTrack.episode_code ? `${sourceTrack.episode_code} • ` : ''}
                                        FPS: {sourceFpsLabel} → {fpsSync} • Gecikme: {delayMs} ms
                                    </span>
                                </div>
                                <button
                                    type="button"
                                    disabled={submitting || hasDisallowedSelection || isQuotaExhausted}
                                    onClick={handleConvert}
                                    className="bg-[#f5c518] hover:brightness-105 disabled:opacity-50 disabled:cursor-not-allowed px-[24px] py-[12px] rounded-[14px] font-bold text-[#0e1518] text-[14px] whitespace-nowrap cursor-pointer shrink-0 transition-all"
                                >
                                    {submitting ? 'Kuyruğa Ekleniyor...' : isQuotaExhausted ? 'Kota Doldu' : 'Dönüştürmeyi Başlat'}
                                </button>
                            </div>
                        </div>
                    </div>
                </>
            )}

            {/* Queue & Converted Files List */}
            {jobs.length > 0 && (
                <div className="flex flex-col gap-[12px] w-full pt-2">
                    <h2 className="font-semibold text-[#f9f8ff] text-[16px]">Dönüştürme Kuyruğu & Dosyalarım</h2>
                    <div className="flex flex-col gap-[10px]">
                        {jobs.map((job) => (
                            <div
                                key={job.id}
                                className="bg-[#161e24] border border-[#2a343c]/60 flex flex-col gap-[10px] px-[20px] py-[14px] rounded-[16px] w-full"
                            >
                                <div className="flex flex-wrap sm:flex-nowrap gap-[14px] items-center justify-between">
                                    <div className="min-w-0 flex-1 flex flex-col gap-0.5">
                                        <p className="font-semibold text-[#f9f8ff] text-[13px] truncate flex items-center gap-2">
                                            <span className="truncate">{job.output_file}</span>
                                            {job.queue_name === 'admin_convert' && (
                                                <span className="shrink-0 text-[10px] font-bold px-2 py-0.5 rounded-[6px] bg-[#f5c518]/20 text-[#f5c518]">
                                                    Öncelikli
                                                </span>
                                            )}
                                        </p>
                                        <p className="text-[11px] text-[#959ca3]">
                                            {job.target_codec} • {job.channels} • {job.bitrate} • {job.sample_rate} •{' '}
                                            {job.source_fps ? `${job.source_fps} → ` : ''}
                                            {job.fps_sync} FPS
                                            {job.delay_ms !== 0 ? ` • ${job.delay_ms} ms` : ''}
                                            {job.estimated_size && job.estimated_size !== '—' ? ` • ${job.estimated_size}` : ''}
                                        </p>
                                    </div>

                                    {job.status === 'completed' && job.download_url && (
                                        <div className="flex items-center gap-3 shrink-0">
                                            {job.expires_at && (
                                                <span className="inline-flex items-center gap-1 text-[11px] text-[#959ca3]">
                                                    <Clock className="size-3" />
                                                    {formatExpiry(job.expires_at)}
                                                </span>
                                            )}
                                            <a
                                                href={job.download_url}
                                                className="inline-flex items-center gap-1.5 bg-[#f5c518] hover:brightness-105 text-[#0e1518] font-bold text-[12px] px-4 py-1.5 rounded-[10px] whitespace-nowrap"
                                            >
                                                <Download className="size-3.5" />
                                                <span>İndir</span>
                                            </a>
                                        </div>
                                    )}

                                    {(job.status === 'queued' || job.status === 'processing') && (
                                        <div className="flex items-center gap-3 shrink-0">
                                            <span className="text-[11px] font-semibold text-[#f5c518]">
                                                {job.status === 'queued'
                                                    ? `Sıra #${job.queue_position || 1}`
                                                    : `%${job.progress}`}
                                            </span>
                                            <span className="text-[11px] text-[#959ca3] hidden sm:inline">
                                                {job.stage}
                                            </span>
                                        </div>
                                    )}

                                    {job.status === 'failed' && (
                                        <span className="text-[11px] font-semibold text-red-400 shrink-0">
                                            Başarısız
                                        </span>
                                    )}
                                </div>

                                {(job.status === 'queued' || job.status === 'processing') && (
                                    <div className="bg-[#263038] h-[6px] rounded-[3px] w-full overflow-hidden">
                                        <div
                                            className="bg-[#f5c518] h-full rounded-[3px] transition-all duration-500"
                                            style={{ width: `${Math.max(job.status === 'queued' ? 4 : 6, job.progress)}%` }}
                                        />
                                    </div>
                                )}

                                {job.status === 'failed' && job.error_message && (
                                    <p className="text-[11px] text-red-300/90">{job.error_message}</p>
                                )}
                            </div>
                        ))}
                    </div>
                </div>
            )}
        </div>
    );
}
