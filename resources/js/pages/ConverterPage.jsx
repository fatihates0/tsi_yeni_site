import React, { useEffect, useMemo, useState } from 'react';
import { useLocation } from 'react-router-dom';
import { X } from 'lucide-react';
import { api } from '../lib/api';
import { useApp } from '../context/AppContext';

const CODECS = ['EAC3', 'AC3', 'DTS', 'AAC', 'FLAC', 'MP3'];
const CHANNELS = ['5.1 Surround', '7.1', '2.0 Stereo', 'Mono'];
const BITRATES = ['640 kbps', '448 kbps', '320 kbps'];
const SAMPLE_RATES = ['48 kHz', '44.1 kHz'];
const FPS_OPTIONS = ['Orijinal 23.976', '24.000 FPS', '25.000 PAL'];

export default function ConverterPage() {
    const { state } = useLocation();
    const { notify } = useApp();

    const [sources, setSources] = useState([]);
    const [jobs, setJobs] = useState([]);
    const [sourceModalOpen, setSourceModalOpen] = useState(false);

    const [selectedSource, setSelectedSource] = useState(
        state?.sourceTrack || {
            id: null,
            title: 'How to Train Your Dragon (2025) — Türkçe Dublaj Master',
            file_name: 'httyd_tr_master.eac3',
            codec: 'EAC3',
            channels: '5.1',
            bitrate: '640 kbps',
            sample_rate: '48 kHz',
            fps: '23.976 FPS',
            file_size_text: '485 MB',
            media_item: { poster_url: '/assets/figma/84c0ec94d6e945da.png', title: 'How to Train Your Dragon (2025)' },
        }
    );

    const [targetCodec, setTargetCodec] = useState('AC3');
    const [channels, setChannels] = useState('5.1 Surround');
    const [bitrate, setBitrate] = useState('448 kbps');
    const [sampleRate, setSampleRate] = useState('48 kHz');
    const [fpsSync, setFpsSync] = useState('Orijinal 23.976');
    const [delayMs, setDelayMs] = useState(0);
    const [loudnorm, setLoudnorm] = useState(true);
    const [centerBoost, setCenterBoost] = useState(2.0);
    const [submitting, setSubmitting] = useState(false);

    useEffect(() => {
        api.get('/converter').then((res) => {
            setJobs(res.jobs || []);
            setSources(res.sources || []);
        });
    }, []);

    // Poll active processing job
    useEffect(() => {
        const processingJob = jobs.find((j) => j.status === 'processing');
        if (!processingJob) return;

        const timer = setInterval(async () => {
            try {
                const res = await api.get(`/converter/${processingJob.id}`);
                setJobs((prev) => prev.map((j) => (j.id === processingJob.id ? res.data : j)));
                if (res.data.status === 'completed') {
                    notify(`${res.data.output_file} dönüştürmesi tamamlandı!`);
                }
            } catch {
                // ignore
            }
        }, 2500);

        return () => clearInterval(timer);
    }, [jobs, notify]);

    const commandPreview = useMemo(() => {
        const codecLibMap = {
            EAC3: 'eac3',
            AC3: 'ac3',
            DTS: 'dca',
            AAC: 'aac',
            FLAC: 'flac',
            MP3: 'libmp3lame',
        };
        const extMap = { EAC3: 'eac3', AC3: 'ac3', DTS: 'dts', AAC: 'aac', FLAC: 'flac', MP3: 'mp3' };
        const acMap = { '5.1 Surround': 6, '7.1': 8, '2.0 Stereo': 2, Mono: 1 };
        const br = bitrate.replace(/[^0-9]/g, '') + 'k';
        const ar = sampleRate.includes('44.1') ? '44100' : '48000';
        const filters = [];
        if (fpsSync === '24.000 FPS') filters.push('atempo=1.001');
        if (fpsSync === '25.000 PAL') filters.push('atempo=1.042709');
        if (delayMs !== 0) filters.push(`adelay=${Math.abs(delayMs)}|${Math.abs(delayMs)}`);
        if (loudnorm) filters.push('loudnorm');
        if (centerBoost > 0) filters.push('pan=5.1|FC=c2*1.25');
        const af = filters.length ? ` -af "${filters.join(',')}"` : '';
        const base = (selectedSource.file_name || 'audio_tr.eac3').replace(/\.[^/.]+$/, '');
        return `ffmpeg -i ${selectedSource.file_name} -c:a ${codecLibMap[targetCodec]} -b:a ${br} -ac ${acMap[channels]} -ar ${ar}${af} ${base}_${br}.${extMap[targetCodec]}`;
    }, [selectedSource, targetCodec, channels, bitrate, sampleRate, fpsSync, delayMs, loudnorm, centerBoost]);

    const estimatedSize = useMemo(() => {
        const map = { EAC3: '~485 MB', AC3: '~340 MB', DTS: '~680 MB', AAC: '~190 MB', FLAC: '~1.15 GB', MP3: '~165 MB' };
        return map[targetCodec] || '~340 MB';
    }, [targetCodec]);

    const handleConvert = async () => {
        setSubmitting(true);
        try {
            const res = await api.post('/converter', {
                audio_track_id: selectedSource.id || null,
                source_title: selectedSource.title || selectedSource.media_item?.title || 'Türkçe Dublaj Master',
                source_file: selectedSource.file_name || 'httyd_tr_master.eac3',
                target_codec: targetCodec,
                channels,
                bitrate,
                sample_rate: sampleRate,
                fps_sync: fpsSync,
                delay_ms: Number(delayMs),
                loudnorm,
                center_boost_db: Number(centerBoost),
            });
            setJobs((prev) => [res.data, ...prev]);
            notify(res.message);
        } catch (err) {
            notify(err.message, 'error');
        } finally {
            setSubmitting(false);
        }
    };

    const activeJob = jobs[0];

    return (
        <div className="flex flex-col gap-[20px] w-full">
            {/* Page Title + Badge */}
            <div className="flex flex-wrap gap-[14px] items-center">
                <h1 className="font-bold text-[#f9f8ff] text-[26px]">Ses Format Dönüştürücü</h1>
                <div className="bg-[#1f2830] px-[12px] py-[5px] rounded-[12px]">
                    <span className="font-semibold text-[#f5c518] text-[12px]">
                        FFmpeg Motoru v7.1  •  Sunucu Taraflı İşleme
                    </span>
                </div>
            </div>

            {/* Source Audio Card */}
            <div className="bg-[#161e24] border border-[#2a343c]/50 flex flex-wrap sm:flex-nowrap gap-[18px] items-center px-[20px] py-[18px] rounded-[18px] w-full">
                <img
                    src={selectedSource.media_item?.poster_url || '/assets/figma/84c0ec94d6e945da.png'}
                    alt=""
                    className="h-[68px] w-[110px] rounded-[12px] object-cover shrink-0"
                />
                <div className="flex-1 min-w-0 flex flex-col gap-[4px]">
                    <span className="font-medium text-[#959ca3] text-[11px]">
                        KAYNAK SES DOSYASI (TSI ARŞİVİNDEN SEÇİLİ)
                    </span>
                    <p className="font-semibold text-[#f9f8ff] text-[16px] truncate">
                        {selectedSource.media_item?.title
                            ? `${selectedSource.media_item.title} — ${selectedSource.title}`
                            : selectedSource.title}
                    </p>
                    <p className="text-[#f5c518] text-[12px]">
                        Giriş: {selectedSource.codec} {selectedSource.channels} • {selectedSource.bitrate} •{' '}
                        {selectedSource.sample_rate} • {selectedSource.fps} • {selectedSource.file_size_text}
                    </p>
                </div>
                <button
                    onClick={() => setSourceModalOpen(true)}
                    className="bg-[#1f2830] hover:bg-[#263038] px-[16px] py-[10px] rounded-[12px] font-semibold text-[#f9f8ff] text-[13px] cursor-pointer shrink-0 transition-colors"
                >
                    Arşivden Dosya Değiştir
                </button>
            </div>

            {/* Converter Grid */}
            <div className="grid grid-cols-1 xl:grid-cols-2 gap-[20px] w-full">
                {/* Left: Format & Codec Settings */}
                <div className="bg-[#161e24] border border-[#2a343c]/50 flex flex-col gap-[16px] p-[22px] rounded-[18px]">
                    <div className="flex flex-col gap-[8px]">
                        <p className="font-semibold text-[#f9f8ff] text-[14px]">Hedef Ses Formatı (Codec)</p>
                        <div className="flex flex-wrap gap-[8px]">
                            {CODECS.map((c) => (
                                <button
                                    key={c}
                                    onClick={() => setTargetCodec(c)}
                                    className={`px-[20px] py-[8px] rounded-[20px] text-[13px] cursor-pointer transition-colors ${
                                        targetCodec === c
                                            ? 'bg-[#f9f8ff] text-[#0e1518] font-semibold'
                                            : 'bg-[#1f2830] text-[#f9f8ff] font-medium hover:bg-[#263038]'
                                    }`}
                                >
                                    {c}
                                </button>
                            ))}
                        </div>
                    </div>

                    <div className="flex flex-col gap-[8px]">
                        <p className="font-semibold text-[#f9f8ff] text-[14px]">Kanal Düzeni (Channels)</p>
                        <div className="flex flex-wrap gap-[8px]">
                            {CHANNELS.map((ch) => (
                                <button
                                    key={ch}
                                    onClick={() => setChannels(ch)}
                                    className={`px-[20px] py-[8px] rounded-[20px] text-[13px] cursor-pointer transition-colors ${
                                        channels === ch
                                            ? 'bg-[#f9f8ff] text-[#0e1518] font-semibold'
                                            : 'bg-[#1f2830] text-[#f9f8ff] font-medium hover:bg-[#263038]'
                                    }`}
                                >
                                    {ch}
                                </button>
                            ))}
                        </div>
                    </div>

                    <div className="flex flex-col gap-[8px]">
                        <p className="font-semibold text-[#f9f8ff] text-[14px]">Bitrate & Örnekleme Hızı</p>
                        <div className="flex flex-wrap gap-[8px]">
                            {BITRATES.map((br) => (
                                <button
                                    key={br}
                                    onClick={() => setBitrate(br)}
                                    className={`px-[18px] py-[8px] rounded-[20px] text-[13px] cursor-pointer transition-colors ${
                                        bitrate === br
                                            ? 'bg-[#f9f8ff] text-[#0e1518] font-semibold'
                                            : 'bg-[#1f2830] text-[#f9f8ff] font-medium hover:bg-[#263038]'
                                    }`}
                                >
                                    {br}
                                </button>
                            ))}
                            {SAMPLE_RATES.map((sr) => (
                                <button
                                    key={sr}
                                    onClick={() => setSampleRate(sr)}
                                    className={`px-[18px] py-[8px] rounded-[20px] text-[13px] cursor-pointer transition-colors ${
                                        sampleRate === sr
                                            ? 'bg-[#f9f8ff] text-[#0e1518] font-semibold'
                                            : 'bg-[#1f2830] text-[#f9f8ff] font-medium hover:bg-[#263038]'
                                    }`}
                                >
                                    {sr}
                                </button>
                            ))}
                        </div>
                    </div>
                </div>

                {/* Right: Sync & Audio Filters */}
                <div className="bg-[#161e24] border border-[#2a343c]/50 flex flex-col gap-[16px] p-[22px] rounded-[18px]">
                    <div className="flex flex-col gap-[8px]">
                        <p className="font-semibold text-[#f9f8ff] text-[14px]">FPS Senkron Dönüşümü (atempo)</p>
                        <div className="flex flex-wrap gap-[8px]">
                            {FPS_OPTIONS.map((fps) => (
                                <button
                                    key={fps}
                                    onClick={() => setFpsSync(fps)}
                                    className={`px-[20px] py-[8px] rounded-[20px] text-[13px] cursor-pointer transition-colors ${
                                        fpsSync === fps
                                            ? 'bg-[#f9f8ff] text-[#0e1518] font-semibold'
                                            : 'bg-[#1f2830] text-[#f9f8ff] font-medium hover:bg-[#263038]'
                                    }`}
                                >
                                    {fps}
                                </button>
                            ))}
                        </div>
                    </div>

                    <p className="font-semibold text-[#f9f8ff] text-[14px]">Gelişmiş FFmpeg Filtreleri</p>

                    <div className="bg-[#1f2830] flex items-center justify-between gap-4 px-[16px] py-[12px] rounded-[12px] text-[13px]">
                        <span className="font-medium text-[#f9f8ff]">Ses Gecikmesi (Delay / Offset)</span>
                        <div className="flex items-center gap-2">
                            <input
                                type="number"
                                step={50}
                                value={delayMs}
                                onChange={(e) => setDelayMs(Number(e.target.value))}
                                className="w-20 bg-[#161e24] border border-[#2a343c] rounded-[8px] px-2 py-1 text-right text-[#f5c518] font-semibold outline-none"
                            />
                            <span className="font-semibold text-[#f5c518] whitespace-nowrap">
                                ms {delayMs === 0 ? '(Senkronlu)' : ''}
                            </span>
                        </div>
                    </div>

                    <button
                        onClick={() => setLoudnorm((v) => !v)}
                        className="bg-[#1f2830] hover:bg-[#263038] flex items-center justify-between px-[16px] py-[12px] rounded-[12px] text-[13px] cursor-pointer transition-colors"
                    >
                        <span className="font-medium text-[#f9f8ff]">Ses Seviyesi Normalizasyonu (loudnorm)</span>
                        <span className={`font-semibold ${loudnorm ? 'text-[#f5c518]' : 'text-[#959ca3]'}`}>
                            {loudnorm ? 'Etkin (-14 LUFS)' : 'Devre Dışı'}
                        </span>
                    </button>

                    <div className="bg-[#1f2830] flex items-center justify-between gap-4 px-[16px] py-[12px] rounded-[12px] text-[13px]">
                        <span className="font-medium text-[#f9f8ff]">Diyalog Netleştirme (Center Boost)</span>
                        <div className="flex items-center gap-2">
                            <input
                                type="range"
                                min={0}
                                max={6}
                                step={0.5}
                                value={centerBoost}
                                onChange={(e) => setCenterBoost(Number(e.target.value))}
                                className="accent-[#f5c518] w-24"
                            />
                            <span className="font-semibold text-[#f5c518] whitespace-nowrap">
                                +{centerBoost.toFixed(1)} dB
                            </span>
                        </div>
                    </div>
                </div>
            </div>

            {/* FFmpeg Command & Action Bar */}
            <div className="bg-[#161e24] border border-[#2a343c] flex flex-wrap md:flex-nowrap gap-[18px] items-center px-[20px] py-[16px] rounded-[18px] w-full">
                <div className="flex-1 min-w-0 flex flex-col gap-[4px]">
                    <span className="font-semibold text-[#959ca3] text-[11px]">
                        FFMPEG KOMUT ÖNİZLEMESİ  •  TAHMİNİ ÇIKTI: {estimatedSize} (.{targetCodec})
                    </span>
                    <code className="font-medium text-[#f9f8ff] text-[13px] break-all">
                        {commandPreview}
                    </code>
                </div>
                <button
                    disabled={submitting}
                    onClick={handleConvert}
                    className="bg-[#f5c518] hover:brightness-105 disabled:opacity-60 px-[24px] py-[13px] rounded-[14px] font-bold text-[#0e1518] text-[14px] whitespace-nowrap cursor-pointer shrink-0 transition-all"
                >
                    {submitting ? 'Başlatılıyor...' : 'Dönüştür & İndir'}
                </button>
            </div>

            {/* Active FFmpeg Job */}
            {activeJob && (
                <div className="bg-[#161e24] border border-[#2a343c]/60 flex flex-wrap sm:flex-nowrap gap-[16px] items-center px-[20px] py-[14px] rounded-[16px] w-full">
                    <p className="flex-1 min-w-0 font-medium text-[#f9f8ff] text-[13px]">
                        {activeJob.status === 'completed' ? 'Tamamlandı: ' : 'Aktif İşlem: '}
                        {activeJob.source_file} → {activeJob.target_codec} {activeJob.channels} ({activeJob.bitrate}) • %
                        {activeJob.progress} tamamlandı
                    </p>
                    {activeJob.status === 'completed' ? (
                        <a
                            href={`/api/converter/${activeJob.id}/download`}
                            className="bg-[#f5c518] text-[#0e1518] font-bold text-[12px] px-4 py-1.5 rounded-[10px] whitespace-nowrap"
                        >
                            Çıktıyı İndir
                        </a>
                    ) : (
                        <div className="bg-[#263038] h-[6px] rounded-[3px] w-[220px] overflow-hidden shrink-0">
                            <div
                                className="bg-[#f5c518] h-full rounded-[3px] transition-all duration-500"
                                style={{ width: `${activeJob.progress}%` }}
                            />
                        </div>
                    )}
                </div>
            )}

            {/* Archive Source Picker Modal */}
            {sourceModalOpen && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/75 backdrop-blur-sm p-4">
                    <div className="bg-[#161e24] border border-[#2a343c] rounded-[22px] p-6 w-full max-w-2xl max-h-[80vh] flex flex-col gap-4">
                        <div className="flex items-center justify-between">
                            <h3 className="font-bold text-[18px] text-[#f9f8ff]">TSI Arşivinden Kaynak Ses Seç</h3>
                            <button
                                onClick={() => setSourceModalOpen(false)}
                                className="text-[#959ca3] hover:text-[#f9f8ff] cursor-pointer"
                            >
                                <X className="size-5" />
                            </button>
                        </div>
                        <div className="overflow-y-auto flex flex-col gap-2 pr-1">
                            {sources.map((src) => (
                                <button
                                    key={src.id}
                                    onClick={() => {
                                        setSelectedSource(src);
                                        setSourceModalOpen(false);
                                    }}
                                    className="bg-[#1f2830] hover:bg-[#263038] flex items-center justify-between gap-3 p-3 rounded-[12px] text-left cursor-pointer transition-colors"
                                >
                                    <div className="min-w-0">
                                        <p className="font-semibold text-[13px] text-[#f9f8ff] truncate">
                                            {src.media_item?.title} — {src.title}
                                        </p>
                                        <p className="text-[11px] text-[#959ca3]">
                                            {src.file_name} • {src.codec} • {src.bitrate} • {src.fps}
                                        </p>
                                    </div>
                                    <span className="bg-[#f5c518] text-[#0e1518] font-bold text-[11px] px-3 py-1 rounded-[8px] shrink-0">
                                        Seç
                                    </span>
                                </button>
                            ))}
                        </div>
                    </div>
                </div>
            )}
        </div>
    );
}
