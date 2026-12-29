import React, { useCallback, useEffect, useMemo, useState } from 'react';
import { Link, useLocation, useParams } from 'react-router-dom';
import {
    AlertTriangle,
    ArrowRight,
    Clock,
    Download,
    FileUp,
    Loader2,
    SlidersHorizontal,
    Subtitles,
    Trash2,
    X,
} from 'lucide-react';
import { api } from '../lib/api';
import { posterThumbUrl } from '../lib/posterUrl';
import { useApp } from '../context/AppContext';

const DEFAULT_FPS_PRESETS = ['23.976', '24', '25', '29.97', '30', '50', '59.94', '60'];

const DELAY_PRESETS = [-1000, -500, -100, 0, 100, 500, 1000];

export default function SubtitleConverterPage() {
    const { state } = useLocation();
    const { uuid } = useParams();
    const { notify } = useApp();

    const [sessionSubtitle, setSessionSubtitle] = useState(state?.sourceSubtitle || null);
    const [loadingSource, setLoadingSource] = useState(Boolean(uuid));
    const [sourceError, setSourceError] = useState(null);

    const [uploadedFile, setUploadedFile] = useState(null);
    const [meta, setMeta] = useState(null);

    const [targetFormat, setTargetFormat] = useState('srt');
    const [sourceFps, setSourceFps] = useState('23.976');
    const [targetFps, setTargetFps] = useState('23.976');
    const [delayMs, setDelayMs] = useState(0);
    const [supResolution, setSupResolution] = useState('1920x1080');
    const [ocrLanguage, setOcrLanguage] = useState('tur');
    const [submitting, setSubmitting] = useState(false);

    const [jobs, setJobs] = useState([]);

    const fetchJobs = useCallback(async () => {
        try {
            const res = await api.get('/subtitle-converter');
            setJobs(res.jobs || []);
            if (res.meta) setMeta(res.meta);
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

        api.get(`/subtitle-converter/session/${uuid}`)
            .then((res) => {
                if (cancelled) return;
                setSessionSubtitle(res.subtitle);
                if (res.meta) setMeta(res.meta);
                const detectedFps = res.detected_fps || '23.976';
                setSourceFps(detectedFps);
                setTargetFps(detectedFps);
                const detectedFmt = res.detected_format || 'srt';
                setTargetFormat(detectedFmt);
            })
            .catch((err) => {
                if (!cancelled) {
                    setSourceError(err.message || 'Seçilen altyazı yüklenemedi.');
                }
            })
            .finally(() => {
                if (!cancelled) setLoadingSource(false);
            });

        return () => {
            cancelled = true;
        };
    }, [uuid]);

    useEffect(() => {
        const activeJobs = jobs.filter((j) => j.status === 'queued' || j.status === 'processing');
        if (activeJobs.length === 0) return;

        const timer = setInterval(async () => {
            try {
                const res = await api.get('/subtitle-converter');
                const nextJobs = res.jobs || [];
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

    const formats = useMemo(() => {
        const raw = meta?.formats || {};
        return Object.entries(raw).map(([key, val]) => ({ key, ...val }));
    }, [meta]);

    const fpsPresets = meta?.fps_presets || DEFAULT_FPS_PRESETS;
    const supResolutions = meta?.sup_resolutions || {
        '1920x1080': { label: '1080p (Full HD)' },
        '3840x2160': { label: '2160p (4K UHD)' },
        '1280x720': { label: '720p (HD)' },
    };
    const ocrLanguages = meta?.ocr_languages || {
        tur: 'Türkçe',
        eng: 'İngilizce',
    };

    const sourceFormat = useMemo(() => {
        if (uploadedFile) {
            const ext = uploadedFile.name.split('.').pop()?.toLowerCase() || '';
            if (ext === 'ssa') return 'ass';
            if (ext === 'dfxp' || ext === 'xml') return 'ttml';
            return ext;
        }
        if (sessionSubtitle) {
            const ext = (sessionSubtitle.extension || sessionSubtitle.file_name?.split('.').pop() || 'srt').toLowerCase();
            if (ext === 'ssa') return 'ass';
            if (ext === 'dfxp' || ext === 'xml') return 'ttml';
            return ext;
        }
        return '';
    }, [uploadedFile, sessionSubtitle]);

    const capabilities = meta?.capabilities;
    const supEncodeMissing = targetFormat === 'sup' && capabilities && !capabilities.sup_encode;
    const supDecodeMissing = sourceFormat === 'sup' && capabilities && !capabilities.sup_decode;

    const handleFileSelect = (e) => {
        const file = e.target.files?.[0];
        if (!file) return;
        setUploadedFile(file);
        setSessionSubtitle(null);
        let ext = file.name.split('.').pop()?.toLowerCase() || '';
        if (ext === 'ssa') ext = 'ass';
        if (ext === 'dfxp' || ext === 'xml') ext = 'ttml';
        if (['srt', 'vtt', 'ass', 'ttml', 'sup'].includes(ext)) {
            setTargetFormat(ext);
        }
    };

    const handleSubmit = async (e) => {
        e.preventDefault();
        if (!uploadedFile && !sessionSubtitle && !uuid) {
            notify('Lütfen bir altyazı dosyası yükleyin veya sistemden altyazı seçin.', 'error');
            return;
        }

        setSubmitting(true);
        try {
            let res;
            if (uploadedFile) {
                const fd = new FormData();
                fd.append('file', uploadedFile);
                fd.append('target_format', targetFormat);
                fd.append('source_fps', sourceFps);
                fd.append('target_fps', targetFps);
                fd.append('delay_ms', String(Number(delayMs) || 0));
                fd.append('sup_resolution', supResolution);
                fd.append('ocr_language', ocrLanguage);
                res = await api.post('/subtitle-converter', fd);
            } else {
                res = await api.post('/subtitle-converter', {
                    session_uuid: uuid || undefined,
                    track_subtitle_id: sessionSubtitle?.id || undefined,
                    target_format: targetFormat,
                    source_fps: sourceFps,
                    target_fps: targetFps,
                    delay_ms: Number(delayMs) || 0,
                    sup_resolution: supResolution,
                    ocr_language: ocrLanguage,
                });
            }

            if (res?.data) {
                setJobs((prev) => [res.data, ...prev.filter((j) => j.id !== res.data.id)]);
            }
            notify(res?.message || 'Altyazı dönüştürme işlemi başlatıldı.');
        } catch (err) {
            notify(err.message || 'Altyazı dönüştürme başlatılamadı.', 'error');
        } finally {
            setSubmitting(false);
        }
    };

    const hasFailedJobs = jobs.some((j) => j.status === 'failed');

    return (
        <div className="flex flex-col gap-5 w-full">
            {/* Header */}
            <div className="bg-[#161e24] border border-[#2a343c]/60 rounded-[20px] p-5 sm:p-6 flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                <div className="flex items-start gap-3.5">
                    <div className="size-11 rounded-[12px] bg-[#38bdf8]/15 border border-[#38bdf8]/30 flex items-center justify-center text-[#38bdf8] shrink-0">
                        <Subtitles className="size-5" />
                    </div>
                    <div>
                        <h1 className="text-[20px] sm:text-[22px] font-bold text-[#f9f8ff] tracking-tight">
                            Altyazı Dönüştürücü
                        </h1>
                        <p className="text-[13px] text-[#959ca3] mt-0.5">
                            SRT, WebVTT, ASS, TTML ve Blu-ray SUP (PGS) formatları arasında dönüştürme, FPS eşitleme ve gecikme (delay) ayarı.
                        </p>
                    </div>
                </div>
                <Link
                    to="/converter"
                    className="text-[12.5px] font-semibold text-[#38bdf8] hover:text-[#7dd3fc] transition-colors shrink-0"
                >
                    Ses Dönüştürücüye Geç →
                </Link>
            </div>

            <div className="grid grid-cols-1 lg:grid-cols-12 gap-5">
                {/* Left: Configuration Form */}
                <form
                    onSubmit={handleSubmit}
                    className="lg:col-span-7 bg-[#161e24] border border-[#2a343c]/60 rounded-[20px] p-5 sm:p-6 flex flex-col gap-5"
                >
                    {/* Source Selection */}
                    <div>
                        <div className="flex items-center justify-between mb-2.5">
                            <span className="text-[13px] font-semibold text-[#f9f8ff]">1. Kaynak Altyazı</span>
                            {(sessionSubtitle || uploadedFile) && (
                                <label className="text-[12px] text-[#38bdf8] hover:underline cursor-pointer">
                                    Farklı dosya yükle
                                    <input
                                        type="file"
                                        accept=".srt,.vtt,.ass,.ssa,.ttml,.dfxp,.sup"
                                        onChange={handleFileSelect}
                                        className="hidden"
                                    />
                                </label>
                            )}
                        </div>

                        {loadingSource ? (
                            <div className="bg-[#1f2830] border border-[#2a343c] rounded-[14px] p-4 flex items-center gap-3 text-[#959ca3] text-[13px]">
                                <Loader2 className="size-4 animate-spin text-[#38bdf8]" />
                                Altyazı bilgileri yükleniyor...
                            </div>
                        ) : sourceError ? (
                            <div className="bg-red-500/10 border border-red-500/30 rounded-[14px] p-4 text-[13px] text-red-300">
                                {sourceError}
                            </div>
                        ) : sessionSubtitle && !uploadedFile ? (
                            <div className="bg-[#1f2830] border border-[#2a343c] rounded-[14px] p-3.5 flex items-center gap-3.5">
                                {sessionSubtitle.audio_track?.media_item?.poster_url && (
                                    <img
                                        src={posterThumbUrl(sessionSubtitle.audio_track.media_item.poster_url)}
                                        alt=""
                                        className="w-11 h-16 object-cover rounded-[8px] shrink-0"
                                    />
                                )}
                                <div className="min-w-0 flex-1">
                                    <div className="text-[13px] font-semibold text-[#f9f8ff] truncate">
                                        {sessionSubtitle.audio_track?.media_item?.title || 'Sistem Altyazısı'}
                                    </div>
                                    <div className="text-[12px] font-mono text-[#38bdf8] truncate mt-0.5">
                                        {sessionSubtitle.file_name}
                                    </div>
                                    <div className="flex items-center gap-2 mt-1 text-[11px] text-[#959ca3]">
                                        <span className="uppercase px-1.5 py-0.5 rounded bg-[#2a343c] text-[#d5dbe0] font-semibold">
                                            {sourceFormat || 'SRT'}
                                        </span>
                                        {sessionSubtitle.file_size_text && <span>{sessionSubtitle.file_size_text}</span>}
                                    </div>
                                </div>
                            </div>
                        ) : (
                            <label className="flex flex-col items-center justify-center gap-2 bg-[#1f2830] hover:bg-[#232d36] border border-dashed border-[#38bdf8]/40 rounded-[14px] p-6 cursor-pointer transition-colors text-center">
                                <FileUp className="size-6 text-[#38bdf8]" />
                                <div className="text-[13px] font-medium text-[#f9f8ff]">
                                    {uploadedFile ? uploadedFile.name : 'Altyazı dosyası seçin veya sürükleyin'}
                                </div>
                                <div className="text-[11.5px] text-[#959ca3]">
                                    Desteklenenler: .srt, .vtt, .ass, .ttml, .sup (Maks. 50 MB)
                                </div>
                                <input
                                    type="file"
                                    accept=".srt,.vtt,.ass,.ssa,.ttml,.dfxp,.sup"
                                    onChange={handleFileSelect}
                                    className="hidden"
                                />
                            </label>
                        )}
                    </div>

                    {/* Target Format */}
                    <div>
                        <span className="block text-[13px] font-semibold text-[#f9f8ff] mb-2.5">
                            2. Hedef Format
                        </span>
                        <div className="grid grid-cols-2 sm:grid-cols-5 gap-2">
                            {(formats.length > 0 ? formats : [
                                { key: 'srt', label: 'SRT' },
                                { key: 'vtt', label: 'WebVTT' },
                                { key: 'ass', label: 'ASS' },
                                { key: 'ttml', label: 'TTML' },
                                { key: 'sup', label: 'SUP (PGS)' },
                            ]).map((fmt) => {
                                const active = targetFormat === fmt.key;
                                return (
                                    <button
                                        key={fmt.key}
                                        type="button"
                                        onClick={() => setTargetFormat(fmt.key)}
                                        className={`px-3 py-2.5 rounded-[12px] border text-left transition-all ${
                                            active
                                                ? 'bg-[#38bdf8]/15 border-[#38bdf8] text-[#f9f8ff]'
                                                : 'bg-[#1f2830] border-[#2a343c] text-[#959ca3] hover:text-[#d5dbe0]'
                                        }`}
                                    >
                                        <div className="text-[13px] font-bold uppercase">{fmt.key}</div>
                                        <div className="text-[10.5px] opacity-80 truncate">{fmt.label}</div>
                                    </button>
                                );
                            })}
                        </div>
                    </div>

                    {/* FPS & Delay */}
                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <div className="bg-[#1f2830] border border-[#2a343c] rounded-[14px] p-4 flex flex-col gap-3">
                            <div className="flex items-center gap-2 text-[13px] font-semibold text-[#f9f8ff]">
                                <SlidersHorizontal className="size-4 text-[#38bdf8]" />
                                3. FPS Eşitleme
                            </div>
                            <div className="grid grid-cols-2 gap-2.5 items-center">
                                <div>
                                    <label className="block text-[11px] text-[#959ca3] mb-1">Kaynak FPS</label>
                                    <select
                                        value={sourceFps}
                                        onChange={(e) => setSourceFps(e.target.value)}
                                        className="w-full bg-[#161e24] border border-[#2a343c] rounded-[10px] px-2.5 py-2 text-[12.5px] text-[#f9f8ff]"
                                    >
                                        {fpsPresets.map((fps) => (
                                            <option key={fps} value={fps}>{fps} fps</option>
                                        ))}
                                    </select>
                                </div>
                                <div>
                                    <label className="block text-[11px] text-[#959ca3] mb-1">Hedef FPS</label>
                                    <select
                                        value={targetFps}
                                        onChange={(e) => setTargetFps(e.target.value)}
                                        className="w-full bg-[#161e24] border border-[#2a343c] rounded-[10px] px-2.5 py-2 text-[12.5px] text-[#f9f8ff]"
                                    >
                                        {fpsPresets.map((fps) => (
                                            <option key={fps} value={fps}>{fps} fps</option>
                                        ))}
                                    </select>
                                </div>
                            </div>
                        </div>

                        <div className="bg-[#1f2830] border border-[#2a343c] rounded-[14px] p-4 flex flex-col gap-3">
                            <div className="flex items-center gap-2 text-[13px] font-semibold text-[#f9f8ff]">
                                <Clock className="size-4 text-[#f5c518]" />
                                4. Gecikme / Delay (ms)
                            </div>
                            <input
                                type="number"
                                min={-300000}
                                max={300000}
                                step={50}
                                value={delayMs}
                                onChange={(e) => setDelayMs(Number(e.target.value) || 0)}
                                className="w-full bg-[#161e24] border border-[#2a343c] rounded-[10px] px-3 py-2 text-[13px] text-[#f9f8ff] font-mono"
                            />
                            <div className="flex flex-wrap gap-1.5">
                                {DELAY_PRESETS.map((preset) => (
                                    <button
                                        key={preset}
                                        type="button"
                                        onClick={() => setDelayMs(preset)}
                                        className={`px-2 py-1 rounded-[8px] text-[11px] font-mono transition-colors ${
                                            delayMs === preset
                                                ? 'bg-[#f5c518] text-[#0e1518] font-bold'
                                                : 'bg-[#161e24] text-[#959ca3] hover:text-[#f9f8ff]'
                                        }`}
                                    >
                                        {preset > 0 ? `+${preset}` : preset}
                                    </button>
                                ))}
                            </div>
                        </div>
                    </div>

                    {/* SUP / OCR Options */}
                    {(targetFormat === 'sup' || sourceFormat === 'sup') && (
                        <div className="bg-[#1f2830] border border-[#2a343c] rounded-[14px] p-4 grid grid-cols-1 sm:grid-cols-2 gap-4">
                            {targetFormat === 'sup' && (
                                <div>
                                    <label className="block text-[11.5px] font-semibold text-[#d5dbe0] mb-1.5">
                                        SUP Çözünürlüğü (PGS)
                                    </label>
                                    <select
                                        value={supResolution}
                                        onChange={(e) => setSupResolution(e.target.value)}
                                        className="w-full bg-[#161e24] border border-[#2a343c] rounded-[10px] px-3 py-2 text-[12.5px] text-[#f9f8ff]"
                                    >
                                        {Object.entries(supResolutions).map(([key, val]) => (
                                            <option key={key} value={key}>{val.label || key}</option>
                                        ))}
                                    </select>
                                </div>
                            )}

                            {sourceFormat === 'sup' && (
                                <div>
                                    <label className="block text-[11.5px] font-semibold text-[#d5dbe0] mb-1.5">
                                        OCR Kaynak Dili (.sup → Metin)
                                    </label>
                                    <select
                                        value={ocrLanguage}
                                        onChange={(e) => setOcrLanguage(e.target.value)}
                                        className="w-full bg-[#161e24] border border-[#2a343c] rounded-[10px] px-3 py-2 text-[12.5px] text-[#f9f8ff]"
                                    >
                                        {Object.entries(ocrLanguages).map(([code, label]) => (
                                            <option key={code} value={code}>{label} ({code})</option>
                                        ))}
                                    </select>
                                </div>
                            )}
                        </div>
                    )}

                    {(supEncodeMissing || supDecodeMissing) && (
                        <div className="bg-[#f5c518]/10 border border-[#f5c518]/30 rounded-[12px] p-3 flex items-start gap-2.5 text-[12px] text-[#f5c518]">
                            <AlertTriangle className="size-4 shrink-0 mt-0.5" />
                            <span>
                                {supEncodeMissing
                                    ? 'Sunucuda .sup üretimi için Subtitle Edit CLI veya ass2bdnxml + bdsup2sub++ henüz kurulu görünmüyor.'
                                    : 'Sunucuda .sup OCR okuma için pgsrip veya Subtitle Edit CLI + Tesseract henüz kurulu görünmüyor.'}
                            </span>
                        </div>
                    )}

                    <button
                        type="submit"
                        disabled={submitting || (!uploadedFile && !sessionSubtitle)}
                        className="w-full bg-[#38bdf8] hover:bg-[#7dd3fc] disabled:opacity-50 disabled:cursor-not-allowed text-[#0e1518] font-bold text-[14px] py-3 rounded-[12px] transition-colors flex items-center justify-center gap-2"
                    >
                        {submitting ? (
                            <>
                                <Loader2 className="size-4 animate-spin" />
                                Kuyruğa Ekleniyor...
                            </>
                        ) : (
                            <>
                                Altyazıyı Dönüştür
                                <ArrowRight className="size-4" />
                            </>
                        )}
                    </button>
                </form>

                {/* Right: Jobs Queue */}
                <div className="lg:col-span-5 bg-[#161e24] border border-[#2a343c]/60 rounded-[20px] p-5 sm:p-6 flex flex-col gap-4">
                    <div className="flex items-center justify-between">
                        <h2 className="text-[16px] font-bold text-[#f9f8ff]">Dönüştürme Geçmişi</h2>
                        {hasFailedJobs && (
                            <button
                                type="button"
                                onClick={async () => {
                                    await api.delete('/subtitle-converter/failed');
                                    setJobs((prev) => prev.filter((j) => j.status !== 'failed'));
                                }}
                                className="text-[11.5px] text-red-400 hover:text-red-300 font-semibold"
                            >
                                Hatalıları Temizle
                            </button>
                        )}
                    </div>

                    {jobs.length === 0 ? (
                        <div className="text-center py-10 text-[13px] text-[#959ca3]">
                            Henüz altyazı dönüştürme işleminiz yok.
                        </div>
                    ) : (
                        <div className="flex flex-col gap-3">
                            {jobs.map((job) => (
                                <div
                                    key={job.id}
                                    className="bg-[#1f2830] border border-[#2a343c] rounded-[14px] p-3.5 flex flex-col gap-2"
                                >
                                    <div className="flex items-start justify-between gap-2">
                                        <div className="min-w-0">
                                            <div className="text-[13px] font-semibold text-[#f9f8ff] truncate">
                                                {job.output_file}
                                            </div>
                                            <div className="text-[11px] text-[#959ca3] mt-0.5 flex flex-wrap items-center gap-1.5">
                                                <span className="uppercase font-bold text-[#38bdf8]">
                                                    {job.source_format} → {job.target_format}
                                                </span>
                                                <span>• {job.source_fps} → {job.target_fps} fps</span>
                                                {job.delay_ms !== 0 && (
                                                    <span>• {job.delay_ms > 0 ? `+${job.delay_ms}` : job.delay_ms} ms</span>
                                                )}
                                            </div>
                                        </div>

                                        {(job.status === 'queued' || job.status === 'processing') && (
                                            <button
                                                type="button"
                                                onClick={async () => {
                                                    try {
                                                        const res = await api.post(`/subtitle-converter/${job.uuid || job.id}/cancel`);
                                                        if (res?.data) {
                                                            setJobs((prev) => prev.map((j) => (j.id === job.id ? res.data : j)));
                                                        }
                                                        notify(res?.message || 'Dönüştürme işlemi iptal edildi.');
                                                    } catch (err) {
                                                        notify(err.message || 'İptal edilemedi.', 'error');
                                                    }
                                                }}
                                                className="bg-amber-500/15 hover:bg-amber-500/25 border border-amber-500/30 text-amber-300 px-2.5 py-1.5 rounded-[8px] text-[11.5px] font-semibold flex items-center gap-1 shrink-0 cursor-pointer transition-colors"
                                            >
                                                <X className="size-3.5" />
                                                İptal Et
                                            </button>
                                        )}

                                        {job.status === 'completed' && job.download_url && (
                                            <a
                                                href={job.download_url}
                                                download={job.output_file}
                                                className="bg-[#38bdf8] hover:bg-[#7dd3fc] text-[#0e1518] px-2.5 py-1.5 rounded-[8px] text-[11.5px] font-bold flex items-center gap-1 shrink-0"
                                            >
                                                <Download className="size-3.5" />
                                                İndir
                                            </a>
                                        )}

                                        {job.status === 'failed' && (
                                            <button
                                                type="button"
                                                onClick={async () => {
                                                    await api.delete(`/subtitle-converter/${job.uuid || job.id}`);
                                                    setJobs((prev) => prev.filter((j) => j.id !== job.id));
                                                }}
                                                className="text-red-400 hover:text-red-300 p-1"
                                                title="Sil"
                                            >
                                                <Trash2 className="size-4" />
                                            </button>
                                        )}
                                    </div>

                                    {(job.status === 'queued' || job.status === 'processing') && (
                                        <div className="flex flex-col gap-1">
                                            <div className="flex justify-between text-[11px] text-[#959ca3]">
                                                <span>{job.stage || 'İşleniyor...'}</span>
                                                <span>%{job.progress || 0}</span>
                                            </div>
                                            <div className="w-full h-1.5 bg-[#161e24] rounded-full overflow-hidden">
                                                <div
                                                    className="h-full bg-[#38bdf8] transition-all"
                                                    style={{ width: `${job.progress || 5}%` }}
                                                />
                                            </div>
                                        </div>
                                    )}

                                    {job.status === 'failed' && job.error_message && (
                                        <div className="text-[11.5px] text-red-300 bg-red-500/10 border border-red-500/20 rounded-[8px] px-2.5 py-1.5">
                                            {job.error_message}
                                        </div>
                                    )}
                                </div>
                            ))}
                        </div>
                    )}
                </div>
            </div>
        </div>
    );
}
