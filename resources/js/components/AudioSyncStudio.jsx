import React, { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import {
    FileAudio,
    Headphones,
    Loader2,
    Pause,
    Play,
    RotateCcw,
    ShieldCheck,
    SlidersHorizontal,
    Volume2,
    VolumeX,
    ZoomIn,
    ZoomOut,
} from 'lucide-react';

const NATIVE_AUDIO_EXTS = new Set(['mp3', 'wav', 'ogg', 'opus', 'aac', 'm4a', 'flac', 'webm']);
const FFMPEG_CORE_BASE = 'https://cdn.jsdelivr.net/npm/@ffmpeg/core@0.12.10/dist/esm';
const MAX_PREVIEW_BYTES = 48 * 1024 * 1024; // 48 MB local slice cap (covers ~90s even for TrueHD/DTS-HD)
const DECODE_WINDOW_SEC = 100;
const PEAKS_PER_SEC = 25;

let ffmpegSingletonPromise = null;

async function getFfmpeg(onStatus) {
    if (!ffmpegSingletonPromise) {
        ffmpegSingletonPromise = (async () => {
            onStatus?.('Ses çözücü (FFmpeg WASM) yükleniyor...');
            const [{ FFmpeg }, { toBlobURL }] = await Promise.all([
                import('@ffmpeg/ffmpeg'),
                import('@ffmpeg/util'),
            ]);
            const ffmpeg = new FFmpeg();
            await ffmpeg.load({
                coreURL: await toBlobURL(`${FFMPEG_CORE_BASE}/ffmpeg-core.js`, 'text/javascript'),
                wasmURL: await toBlobURL(`${FFMPEG_CORE_BASE}/ffmpeg-core.wasm`, 'application/wasm'),
            });
            return ffmpeg;
        })().catch((err) => {
            ffmpegSingletonPromise = null;
            throw err;
        });
    }
    return ffmpegSingletonPromise;
}

function getFileExt(name) {
    const clean = String(name || '').split('?')[0].split('#')[0];
    const parts = clean.split('.');
    return parts.length > 1 ? parts.pop().toLowerCase() : 'bin';
}

function trimAudioBuffer(audioCtx, buffer, maxSec) {
    if (buffer.duration <= maxSec) return buffer;
    const frameCount = Math.floor(maxSec * buffer.sampleRate);
    const trimmed = audioCtx.createBuffer(buffer.numberOfChannels, frameCount, buffer.sampleRate);
    for (let ch = 0; ch < buffer.numberOfChannels; ch += 1) {
        trimmed.copyToChannel(buffer.getChannelData(ch).subarray(0, frameCount), ch);
    }
    return trimmed;
}

async function decodeWithFfmpeg(audioCtx, uint8Bytes, ext, maxSec, onStatus) {
    const ffmpeg = await getFfmpeg(onStatus);
    onStatus?.('Ses dalga formu için çözümleniyor...');

    const uid = `${Date.now()}_${Math.random().toString(36).slice(2, 7)}`;
    const inName = `in_${uid}.${ext || 'bin'}`;
    const outName = `out_${uid}.wav`;

    await ffmpeg.writeFile(inName, uint8Bytes);
    try {
        await ffmpeg.exec([
            '-y',
            '-i',
            inName,
            '-vn',
            '-t',
            String(maxSec),
            '-ac',
            '2',
            '-ar',
            '22050',
            '-f',
            'wav',
            outName,
        ]);
        const wavData = await ffmpeg.readFile(outName);
        const wavBuffer = wavData.buffer.slice(wavData.byteOffset, wavData.byteOffset + wavData.byteLength);
        return await audioCtx.decodeAudioData(wavBuffer);
    } finally {
        await ffmpeg.deleteFile(inName).catch(() => {});
        await ffmpeg.deleteFile(outName).catch(() => {});
    }
}

async function decodeToAudioBuffer(audioCtx, arrayBuffer, fileName, onStatus) {
    const ext = getFileExt(fileName);
    if (NATIVE_AUDIO_EXTS.has(ext) && arrayBuffer.byteLength < 35 * 1024 * 1024) {
        try {
            const decoded = await audioCtx.decodeAudioData(arrayBuffer.slice(0));
            return trimAudioBuffer(audioCtx, decoded, DECODE_WINDOW_SEC);
        } catch {
            // Fall through to FFmpeg WASM if browser cannot decode this variant
        }
    }
    return decodeWithFfmpeg(audioCtx, new Uint8Array(arrayBuffer), ext, DECODE_WINDOW_SEC, onStatus);
}

function extractPeaks(audioBuffer, peaksPerSec = PEAKS_PER_SEC) {
    const totalBins = Math.max(1, Math.ceil(audioBuffer.duration * peaksPerSec));
    const peaks = new Float32Array(totalBins);
    const ch0 = audioBuffer.getChannelData(0);
    const ch1 = audioBuffer.numberOfChannels > 1 ? audioBuffer.getChannelData(1) : null;
    const samplesPerBin = Math.max(1, Math.floor(audioBuffer.sampleRate / peaksPerSec));

    let globalMax = 0.001;
    for (let i = 0; i < totalBins; i += 1) {
        const start = i * samplesPerBin;
        const end = Math.min(ch0.length, start + samplesPerBin);
        const step = Math.max(1, Math.floor((end - start) / 64));
        let maxAmp = 0;
        for (let s = start; s < end; s += step) {
            const v0 = Math.abs(ch0[s]);
            const v1 = ch1 ? Math.abs(ch1[s]) : 0;
            const v = v0 > v1 ? v0 : v1;
            if (v > maxAmp) maxAmp = v;
        }
        peaks[i] = maxAmp;
        if (maxAmp > globalMax) globalMax = maxAmp;
    }

    // Normalize so quiet tracks remain clearly visible
    const inv = 1 / globalMax;
    for (let i = 0; i < totalBins; i += 1) {
        peaks[i] = Math.min(1, peaks[i] * inv);
    }

    return { peaks, duration: audioBuffer.duration, peaksPerSec };
}

function formatTime(sec) {
    const clamped = Math.max(0, sec);
    const mins = Math.floor(clamped / 60);
    const secs = Math.floor(clamped % 60);
    const tenths = Math.floor((clamped % 1) * 10);
    return `${String(mins).padStart(2, '0')}:${String(secs).padStart(2, '0')}.${tenths}`;
}

export default function AudioSyncStudio({ sessionUuid, sourceTrack, delayMs, onDelayChange, torrentUuid, torrentTitle }) {
    const [isOpen, setIsOpen] = useState(Boolean(torrentUuid));

    const [refFileName, setRefFileName] = useState(torrentTitle || '');
    const [refBuffer, setRefBuffer] = useState(null);
    const [dubBuffer, setDubBuffer] = useState(null);

    const [loadingRef, setLoadingRef] = useState(false);
    const [loadingDub, setLoadingDub] = useState(false);
    const [statusText, setStatusText] = useState('');
    const [errorText, setErrorText] = useState('');

    const [isPlaying, setIsPlaying] = useState(false);
    const [playheadSec, setPlayheadSec] = useState(0);
    const [zoomPxPerSec, setZoomPxPerSec] = useState(24);
    const [viewStartSec, setViewStartSec] = useState(0);

    const [refVolume, setRefVolume] = useState(0.85);
    const [dubVolume, setDubVolume] = useState(0.85);
    const [refMuted, setRefMuted] = useState(false);
    const [dubMuted, setDubMuted] = useState(false);
    const [splitPan, setSplitPan] = useState(true); // Left = EN, Right = TR

    const audioCtxRef = useRef(null);
    const activeNodesRef = useRef(null);
    const playStartCtxTimeRef = useRef(0);
    const playStartOffsetRef = useRef(0);
    const rafRef = useRef(null);
    const canvasRef = useRef(null);
    const dragStateRef = useRef(null);
    const rescheduleTimerRef = useRef(null);

    const refPeaks = useMemo(() => (refBuffer ? extractPeaks(refBuffer) : null), [refBuffer]);
    const dubPeaks = useMemo(() => (dubBuffer ? extractPeaks(dubBuffer) : null), [dubBuffer]);

    const getAudioCtx = useCallback(() => {
        if (!audioCtxRef.current || audioCtxRef.current.state === 'closed') {
            const Ctx = window.AudioContext || window.webkitAudioContext;
            audioCtxRef.current = new Ctx();
        }
        if (audioCtxRef.current.state === 'suspended') {
            audioCtxRef.current.resume().catch(() => {});
        }
        return audioCtxRef.current;
    }, []);

    const stopPlayback = useCallback((preservePlayhead = true) => {
        if (rafRef.current) {
            cancelAnimationFrame(rafRef.current);
            rafRef.current = null;
        }
        if (activeNodesRef.current) {
            const { refSrc, dubSrc } = activeNodesRef.current;
            try {
                refSrc?.stop();
            } catch {
                // ignore already stopped
            }
            try {
                dubSrc?.stop();
            } catch {
                // ignore already stopped
            }
            activeNodesRef.current = null;
        }
        if (preservePlayhead && audioCtxRef.current && isPlaying) {
            const elapsed = audioCtxRef.current.currentTime - playStartCtxTimeRef.current;
            setPlayheadSec(Math.max(0, playStartOffsetRef.current + elapsed));
        }
        setIsPlaying(false);
    }, [isPlaying]);

    // Cleanup on unmount
    useEffect(() => {
        return () => {
            if (rafRef.current) cancelAnimationFrame(rafRef.current);
            if (rescheduleTimerRef.current) clearTimeout(rescheduleTimerRef.current);
            if (audioCtxRef.current && audioCtxRef.current.state !== 'closed') {
                audioCtxRef.current.close().catch(() => {});
            }
        };
    }, []);

    // Load Turkish dub preview when studio is opened
    const loadDubPreview = useCallback(async () => {
        if (!sessionUuid || dubBuffer || loadingDub) return;
        setLoadingDub(true);
        setErrorText('');
        try {
            setStatusText('Türkçe dublaj önizlemesi hazırlanıyor (~90 sn)...');
            const response = await fetch(`/api/converter/session/${sessionUuid}/preview`, {
                credentials: 'same-origin',
            });
            if (!response.ok) {
                throw new Error('Sunucudan önizleme sesi alınamadı.');
            }
            const headerName = response.headers.get('X-Audio-File-Name');
            const fileName = headerName
                ? decodeURIComponent(headerName)
                : sourceTrack?.file_name || 'dub.ac3';
            const arrayBuffer = await response.arrayBuffer();
            const ctx = getAudioCtx();
            const decoded = await decodeToAudioBuffer(ctx, arrayBuffer, fileName, setStatusText);
            setDubBuffer(decoded);
            setStatusText('');
        } catch (err) {
            setErrorText(err?.message || 'Türkçe dublaj önizlemesi çözümlenemedi.');
            setStatusText('');
        } finally {
            setLoadingDub(false);
        }
    }, [sessionUuid, dubBuffer, loadingDub, sourceTrack, getAudioCtx]);

    useEffect(() => {
        if (isOpen && !dubBuffer && !loadingDub) {
            loadDubPreview();
        }
    }, [isOpen, dubBuffer, loadingDub, loadDubPreview]);

    const loadTorrentReference = useCallback(async () => {
        if (!torrentUuid || refBuffer || loadingRef) return;
        setLoadingRef(true);
        setErrorText('');
        try {
            setStatusText('Torrent videosundan orijinal referans ses çekiliyor...');
            const response = await fetch(`/api/torrents/${torrentUuid}/audio-preview`, {
                credentials: 'same-origin',
            });
            if (!response.ok) {
                throw new Error('Torrent referans sesi sunucudan alınamadı.');
            }
            const headerName = response.headers.get('X-Audio-File-Name');
            const fileName = headerName
                ? decodeURIComponent(headerName)
                : torrentTitle || 'reference.mkv';
            setRefFileName(fileName);
            const arrayBuffer = await response.arrayBuffer();
            const ctx = getAudioCtx();
            const decoded = await decodeToAudioBuffer(ctx, arrayBuffer, fileName, setStatusText);
            setRefBuffer(decoded);
            setStatusText('');
        } catch (err) {
            setErrorText(err?.message || 'Torrent referans sesi çözümlenemedi.');
            setStatusText('');
        } finally {
            setLoadingRef(false);
        }
    }, [torrentUuid, torrentTitle, refBuffer, loadingRef, getAudioCtx]);

    useEffect(() => {
        if (isOpen && torrentUuid && !refBuffer && !loadingRef) {
            loadTorrentReference();
        }
    }, [isOpen, torrentUuid, refBuffer, loadingRef, loadTorrentReference]);

    const handleSelectReferenceFile = async (e) => {
        const file = e.target.files?.[0];
        if (!file) return;

        stopPlayback(false);
        setPlayheadSec(0);
        setRefFileName(file.name);
        setLoadingRef(true);
        setErrorText('');

        try {
            setStatusText('Referans ses tarayıcıda okunuyor...');
            const slicedBlob = file.size > MAX_PREVIEW_BYTES ? file.slice(0, MAX_PREVIEW_BYTES) : file;
            const arrayBuffer = await slicedBlob.arrayBuffer();
            const ctx = getAudioCtx();
            const decoded = await decodeToAudioBuffer(ctx, arrayBuffer, file.name, setStatusText);
            setRefBuffer(decoded);
            setStatusText('');
        } catch (err) {
            setErrorText(
                err?.message ||
                    'Seçilen referans dosya tarayıcıda çözümlenemedi. Desteklenen bir ses/video dosyası seçin.'
            );
            setStatusText('');
        } finally {
            setLoadingRef(false);
        }
    };

    const startPlaybackAt = useCallback(
        (startSec, overrideDelayMs = delayMs) => {
            if (!refBuffer && !dubBuffer) return;
            const ctx = getAudioCtx();

            if (activeNodesRef.current) {
                try {
                    activeNodesRef.current.refSrc?.stop();
                } catch {
                    // ignore
                }
                try {
                    activeNodesRef.current.dubSrc?.stop();
                } catch {
                    // ignore
                }
            }
            if (rafRef.current) cancelAnimationFrame(rafRef.current);

            const now = ctx.currentTime + 0.03;
            const delaySec = (Number(overrideDelayMs) || 0) / 1000;

            const refGain = ctx.createGain();
            refGain.gain.value = refMuted ? 0 : refVolume;
            const dubGain = ctx.createGain();
            dubGain.gain.value = dubMuted ? 0 : dubVolume;

            if (typeof ctx.createStereoPanner === 'function') {
                const refPan = ctx.createStereoPanner();
                refPan.pan.value = splitPan ? -0.75 : 0;
                const dubPan = ctx.createStereoPanner();
                dubPan.pan.value = splitPan ? 0.75 : 0;
                refGain.connect(refPan).connect(ctx.destination);
                dubGain.connect(dubPan).connect(ctx.destination);
            } else {
                refGain.connect(ctx.destination);
                dubGain.connect(ctx.destination);
            }

            let refSrc = null;
            if (refBuffer && startSec < refBuffer.duration) {
                refSrc = ctx.createBufferSource();
                refSrc.buffer = refBuffer;
                refSrc.connect(refGain);
                refSrc.start(now, Math.max(0, startSec));
            }

            let dubSrc = null;
            if (dubBuffer) {
                const dubOffset = startSec - delaySec;
                if (dubOffset >= 0 && dubOffset < dubBuffer.duration) {
                    dubSrc = ctx.createBufferSource();
                    dubSrc.buffer = dubBuffer;
                    dubSrc.connect(dubGain);
                    dubSrc.start(now, dubOffset);
                } else if (dubOffset < 0) {
                    dubSrc = ctx.createBufferSource();
                    dubSrc.buffer = dubBuffer;
                    dubSrc.connect(dubGain);
                    dubSrc.start(now + Math.abs(dubOffset), 0);
                }
            }

            activeNodesRef.current = { refSrc, dubSrc, refGain, dubGain };
            playStartCtxTimeRef.current = now;
            playStartOffsetRef.current = startSec;
            setIsPlaying(true);

            const maxDuration = Math.max(
                refBuffer?.duration || 0,
                (dubBuffer?.duration || 0) + delaySec
            );

            const tick = () => {
                const elapsed = ctx.currentTime - playStartCtxTimeRef.current;
                const current = Math.max(0, playStartOffsetRef.current + elapsed);
                setPlayheadSec(current);
                if (current >= maxDuration) {
                    stopPlayback(false);
                    setPlayheadSec(0);
                    return;
                }
                rafRef.current = requestAnimationFrame(tick);
            };
            rafRef.current = requestAnimationFrame(tick);
        },
        [refBuffer, dubBuffer, delayMs, refMuted, refVolume, dubMuted, dubVolume, splitPan, getAudioCtx, stopPlayback]
    );

    // Live gain updates while playing
    useEffect(() => {
        if (!activeNodesRef.current) return;
        activeNodesRef.current.refGain.gain.value = refMuted ? 0 : refVolume;
        activeNodesRef.current.dubGain.gain.value = dubMuted ? 0 : dubVolume;
    }, [refVolume, dubVolume, refMuted, dubMuted]);

    const handleTogglePlay = () => {
        if (isPlaying) {
            stopPlayback(true);
        } else {
            startPlaybackAt(playheadSec);
        }
    };

    const applyDelayUpdate = useCallback(
        (nextDelayMs) => {
            const clamped = Math.max(-30000, Math.min(30000, Math.round(nextDelayMs)));
            onDelayChange(clamped);

            if (isPlaying) {
                if (rescheduleTimerRef.current) clearTimeout(rescheduleTimerRef.current);
                rescheduleTimerRef.current = setTimeout(() => {
                    const ctx = audioCtxRef.current;
                    const currentPos = ctx
                        ? Math.max(0, playStartOffsetRef.current + (ctx.currentTime - playStartCtxTimeRef.current))
                        : playheadSec;
                    startPlaybackAt(currentPos, clamped);
                }, 40);
            }
        },
        [onDelayChange, isPlaying, playheadSec, startPlaybackAt]
    );

    // Draw dual waveforms on Canvas
    useEffect(() => {
        const canvas = canvasRef.current;
        if (!canvas) return;
        const dpr = window.devicePixelRatio || 1;
        const width = canvas.clientWidth;
        const height = canvas.clientHeight;
        if (width <= 0 || height <= 0) return;

        if (canvas.width !== Math.floor(width * dpr) || canvas.height !== Math.floor(height * dpr)) {
            canvas.width = Math.floor(width * dpr);
            canvas.height = Math.floor(height * dpr);
        }

        const ctx = canvas.getContext('2d');
        ctx.save();
        ctx.scale(dpr, dpr);

        // Background
        ctx.fillStyle = '#0e1518';
        ctx.fillRect(0, 0, width, height);

        const rulerH = 22;
        const laneH = (height - rulerH) / 2;

        // Ruler background & ticks
        ctx.fillStyle = '#161e24';
        ctx.fillRect(0, 0, width, rulerH);

        const visibleDuration = width / zoomPxPerSec;
        const tickStep = visibleDuration > 60 ? 10 : visibleDuration > 25 ? 5 : 1;
        const firstTick = Math.floor(viewStartSec / tickStep) * tickStep;

        ctx.strokeStyle = '#2a343c';
        ctx.fillStyle = '#959ca3';
        ctx.font = '10px monospace';
        ctx.lineWidth = 1;

        for (let t = firstTick; t <= viewStartSec + visibleDuration + tickStep; t += tickStep) {
            if (t < 0) continue;
            const x = (t - viewStartSec) * zoomPxPerSec;
            ctx.beginPath();
            ctx.moveTo(x, rulerH - 6);
            ctx.lineTo(x, height);
            ctx.stroke();
            ctx.fillText(formatTime(t).slice(0, 5), x + 3, 14);
        }

        // Lane divider
        ctx.strokeStyle = '#2a343c';
        ctx.beginPath();
        ctx.moveTo(0, rulerH + laneH);
        ctx.lineTo(width, rulerH + laneH);
        ctx.stroke();

        const drawLane = (peaksData, topY, color, offsetSec) => {
            if (!peaksData) return;
            const { peaks, peaksPerSec } = peaksData;
            const midY = topY + laneH / 2;
            const maxBarH = laneH * 0.42;

            ctx.fillStyle = color;
            for (let px = 0; px < width; px += 2) {
                const timelineSec = viewStartSec + px / zoomPxPerSec;
                const audioSec = timelineSec - offsetSec;
                if (audioSec < 0 || audioSec >= peaksData.duration) continue;

                const bin = Math.floor(audioSec * peaksPerSec);
                const amp = peaks[bin] || 0;
                const barH = Math.max(1.5, amp * maxBarH);
                ctx.fillRect(px, midY - barH, 1.5, barH * 2);
            }
        };

        // Top lane: English Reference
        drawLane(refPeaks, rulerH, '#60a5fa', 0);
        // Bottom lane: Turkish Dub (shifted by delayMs)
        drawLane(dubPeaks, rulerH + laneH, '#f5c518', (Number(delayMs) || 0) / 1000);

        // Lane labels
        ctx.fillStyle = 'rgba(14, 21, 24, 0.78)';
        ctx.fillRect(8, rulerH + 6, 172, 18);
        ctx.fillRect(8, rulerH + laneH + 6, 192, 18);
        ctx.font = '600 10px sans-serif';
        ctx.fillStyle = '#93c5fd';
        ctx.fillText('REFERANS (ORİJİNAL - LOKAL)', 14, rulerH + 18);
        ctx.fillStyle = '#f5c518';
        ctx.fillText('TÜRKÇE DUBLAJ (SÜRÜKLEYİN)', 14, rulerH + laneH + 18);

        // Playhead
        const playX = (playheadSec - viewStartSec) * zoomPxPerSec;
        if (playX >= 0 && playX <= width) {
            ctx.strokeStyle = '#f9f8ff';
            ctx.lineWidth = 1.5;
            ctx.beginPath();
            ctx.moveTo(playX, 0);
            ctx.lineTo(playX, height);
            ctx.stroke();
        }

        ctx.restore();
    }, [refPeaks, dubPeaks, delayMs, playheadSec, zoomPxPerSec, viewStartSec]);

    // Auto-scroll view to follow playhead
    useEffect(() => {
        const canvas = canvasRef.current;
        if (!canvas || !isPlaying) return;
        const visibleDuration = canvas.clientWidth / zoomPxPerSec;
        if (playheadSec > viewStartSec + visibleDuration * 0.88) {
            setViewStartSec(Math.max(0, playheadSec - visibleDuration * 0.15));
        }
    }, [playheadSec, isPlaying, zoomPxPerSec, viewStartSec]);

    const handleCanvasPointerDown = (e) => {
        const canvas = canvasRef.current;
        if (!canvas) return;
        const rect = canvas.getBoundingClientRect();
        const y = e.clientY - rect.top;
        const x = e.clientX - rect.left;
        const rulerH = 22;
        const laneH = (rect.height - rulerH) / 2;

        // Bottom lane = drag Turkish Dub delay
        if (y >= rulerH + laneH && dubPeaks) {
            canvas.setPointerCapture(e.pointerId);
            dragStateRef.current = {
                startX: e.clientX,
                initialDelayMs: Number(delayMs) || 0,
            };
            return;
        }

        // Top ruler or Reference lane = seek playhead
        const clickedSec = Math.max(0, viewStartSec + x / zoomPxPerSec);
        setPlayheadSec(clickedSec);
        if (isPlaying) {
            startPlaybackAt(clickedSec);
        }
    };

    const handleCanvasPointerMove = (e) => {
        if (!dragStateRef.current) return;
        const deltaPx = e.clientX - dragStateRef.current.startX;
        const deltaMs = (deltaPx / zoomPxPerSec) * 1000;
        applyDelayUpdate(dragStateRef.current.initialDelayMs + deltaMs);
    };

    const handleCanvasPointerUp = (e) => {
        if (!dragStateRef.current) return;
        dragStateRef.current = null;
        try {
            canvasRef.current?.releasePointerCapture(e.pointerId);
        } catch {
            // ignore
        }
    };

    const maxTimelineSec = Math.max(
        refPeaks?.duration || 60,
        (dubPeaks?.duration || 60) + Math.max(0, (Number(delayMs) || 0) / 1000)
    );

    return (
        <div className="bg-[#161e24] border border-[#2a343c]/60 rounded-[18px] overflow-hidden">
            <div className="flex flex-wrap items-center justify-between gap-3 px-4 sm:px-[22px] py-4 border-b border-[#2a343c]/50">
                <div className="flex items-center gap-3 min-w-0">
                    <div className="min-w-0">
                        <h2 className="font-semibold text-[#f9f8ff] text-[14px] flex flex-wrap items-center gap-2">
                            <span>Tarayıcı İçi Ses Senkron Stüdyosu</span>
                        </h2>
                        <p className="text-[12px] text-[#959ca3] truncate">
                            Bilgisayarınızdaki filmin orijinal sesini seçip arşivimizdeki Türkçe dublaj ses dosyasını kaydırarak milisaniye bazında doğru delay değerini keşfedip convert edin. Seçeceğiniz referans dosya sunucularımıza yüklenmez.
                        </p>
                    </div>
                </div>
                <button
                    type="button"
                    onClick={() => {
                        if (isOpen && isPlaying) stopPlayback(true);
                        setIsOpen((prev) => !prev);
                    }}
                    className="bg-[#1f2830] hover:bg-[#263038] border border-[#2a343c] px-4 py-2 rounded-[12px] text-[12px] font-semibold text-[#f9f8ff] cursor-pointer transition-colors shrink-0"
                >
                    {isOpen ? 'Stüdyoyu Gizle' : 'Senkron Stüdyosunu Aç'}
                </button>
            </div>

            {isOpen && (
                <div className="p-4 sm:p-[22px] flex flex-col gap-4">
                    {/* Top row: File picker & status */}
                    <div className="flex flex-wrap items-center justify-between gap-3 bg-[#1f2830]/70 border border-[#2a343c]/60 rounded-[14px] p-3.5">
                        <div className="flex flex-wrap items-center gap-3 min-w-0">
                            <label className="inline-flex items-center gap-2 bg-[#f5c518] hover:brightness-105 text-[#0e1518] font-bold text-[12px] px-4 py-2 rounded-[10px] cursor-pointer shrink-0 transition-all">
                                <FileAudio className="size-4" />
                                <span>{refFileName ? 'Referans Sesi Değiştir' : 'Referans Ses Seç (İngilizce)'}</span>
                                <input
                                    type="file"
                                    accept="audio/*,.ac3,.eac3,.dts,.dtshd,.thd,.mka,.mkv,.mp4,.mov,.aac,.mp3,.flac,.wav,.ogg,.opus,.m4a"
                                    onChange={handleSelectReferenceFile}
                                    className="hidden"
                                />
                            </label>
                            <div className="text-[12px] min-w-0">
                                {refFileName ? (
                                    <span className="text-[#f9f8ff] font-medium truncate block max-w-[280px] sm:max-w-[420px]">
                                        Seçili: <span className="text-[#93c5fd]">{refFileName}</span>
                                    </span>
                                ) : (
                                    <span className="text-[#959ca3]">
                                        AC3, E-AC3, DTS, AAC, MP3, WAV, FLAC desteklenir.
                                    </span>
                                )}
                            </div>
                        </div>

                        {(loadingDub || loadingRef || statusText) && (
                            <div className="flex items-center gap-2 text-[12px] text-[#f5c518]">
                                <Loader2 className="size-4 animate-spin" />
                                <span>{statusText || 'Ses hazırlanıyor...'}</span>
                            </div>
                        )}
                    </div>

                    {errorText && (
                        <div className="bg-red-500/10 border border-red-500/30 text-red-300 text-[12px] rounded-[12px] px-3.5 py-2.5">
                            {errorText}
                        </div>
                    )}

                    {/* Waveform Canvas */}
                    <div className="flex flex-col gap-2">
                        <canvas
                            ref={canvasRef}
                            onPointerDown={handleCanvasPointerDown}
                            onPointerMove={handleCanvasPointerMove}
                            onPointerUp={handleCanvasPointerUp}
                            onPointerCancel={handleCanvasPointerUp}
                            className="w-full h-[180px] rounded-[14px] border border-[#2a343c] cursor-crosshair touch-none select-none"
                        />

                        {/* Timeline scroll slider */}
                        <div className="flex items-center gap-3 text-[11px] text-[#959ca3]">
                            <span className="font-mono shrink-0">{formatTime(viewStartSec)}</span>
                            <input
                                type="range"
                                min={0}
                                max={Math.max(1, maxTimelineSec - 5)}
                                step={0.5}
                                value={viewStartSec}
                                onChange={(e) => setViewStartSec(Number(e.target.value))}
                                className="flex-1 accent-[#f5c518] cursor-pointer"
                            />
                            <span className="font-mono shrink-0">{formatTime(maxTimelineSec)}</span>
                        </div>
                    </div>

                    {/* Transport, Volume & Delay Fine-Tuning Controls */}
                    <div className="grid grid-cols-1 lg:grid-cols-12 gap-3 items-center">
                        {/* Playback & Zoom */}
                        <div className="lg:col-span-4 flex flex-wrap items-center gap-2">
                            <button
                                type="button"
                                disabled={!refBuffer && !dubBuffer}
                                onClick={handleTogglePlay}
                                className="inline-flex items-center gap-1.5 bg-[#f9f8ff] hover:bg-white disabled:opacity-40 text-[#0e1518] font-bold text-[12px] px-4 py-2 rounded-[10px] cursor-pointer disabled:cursor-not-allowed"
                            >
                                {isPlaying ? <Pause className="size-3.5" /> : <Play className="size-3.5" />}
                                <span>{isPlaying ? 'Duraklat' : 'Oynat'}</span>
                            </button>
                            <span className="font-mono text-[12px] text-[#f9f8ff] bg-[#1f2830] px-2.5 py-1.5 rounded-[8px] border border-[#2a343c]">
                                {formatTime(playheadSec)}
                            </span>
                            <button
                                type="button"
                                title="Yakınlaştır"
                                onClick={() => setZoomPxPerSec((z) => Math.min(120, Math.round(z * 1.4)))}
                                className="p-2 rounded-[8px] bg-[#1f2830] hover:bg-[#263038] text-[#f9f8ff] cursor-pointer"
                            >
                                <ZoomIn className="size-3.5" />
                            </button>
                            <button
                                type="button"
                                title="Uzaklaştır"
                                onClick={() => setZoomPxPerSec((z) => Math.max(8, Math.round(z / 1.4)))}
                                className="p-2 rounded-[8px] bg-[#1f2830] hover:bg-[#263038] text-[#f9f8ff] cursor-pointer"
                            >
                                <ZoomOut className="size-3.5" />
                            </button>
                            <button
                                type="button"
                                title="Referansı Sol Kulaklığa, Dublajı Sağ Kulaklığa Ver"
                                onClick={() => {
                                    if (isPlaying) stopPlayback(true);
                                    setSplitPan((p) => !p);
                                }}
                                className={`inline-flex items-center gap-1 px-2.5 py-1.5 rounded-[8px] text-[11px] font-semibold cursor-pointer border transition-colors ${
                                    splitPan
                                        ? 'bg-[#f5c518]/20 border-[#f5c518]/40 text-[#f5c518]'
                                        : 'bg-[#1f2830] border-[#2a343c] text-[#959ca3]'
                                }`}
                            >
                                <Headphones className="size-3.5" />
                                <span>L/R Ayır</span>
                            </button>
                        </div>

                        {/* Channel Volumes */}
                        <div className="lg:col-span-4 flex flex-wrap items-center gap-3 text-[11px]">
                            <div className="flex items-center gap-1.5 bg-[#1f2830] px-2.5 py-1.5 rounded-[8px] flex-1 min-w-[140px]">
                                <button
                                    type="button"
                                    onClick={() => setRefMuted((m) => !m)}
                                    className="text-[#93c5fd] cursor-pointer"
                                    title="Referans Sesi Aç/Kapat"
                                >
                                    {refMuted ? <VolumeX className="size-3.5" /> : <Volume2 className="size-3.5" />}
                                </button>
                                <span className="text-[#93c5fd] font-semibold">EN</span>
                                <input
                                    type="range"
                                    min={0}
                                    max={1}
                                    step={0.05}
                                    value={refMuted ? 0 : refVolume}
                                    onChange={(e) => {
                                        setRefMuted(false);
                                        setRefVolume(Number(e.target.value));
                                    }}
                                    className="w-full accent-[#60a5fa] cursor-pointer"
                                />
                            </div>
                            <div className="flex items-center gap-1.5 bg-[#1f2830] px-2.5 py-1.5 rounded-[8px] flex-1 min-w-[140px]">
                                <button
                                    type="button"
                                    onClick={() => setDubMuted((m) => !m)}
                                    className="text-[#f5c518] cursor-pointer"
                                    title="Dublaj Sesini Aç/Kapat"
                                >
                                    {dubMuted ? <VolumeX className="size-3.5" /> : <Volume2 className="size-3.5" />}
                                </button>
                                <span className="text-[#f5c518] font-semibold">TR</span>
                                <input
                                    type="range"
                                    min={0}
                                    max={1}
                                    step={0.05}
                                    value={dubMuted ? 0 : dubVolume}
                                    onChange={(e) => {
                                        setDubMuted(false);
                                        setDubVolume(Number(e.target.value));
                                    }}
                                    className="w-full accent-[#f5c518] cursor-pointer"
                                />
                            </div>
                        </div>

                        {/* Fine-tune Delay Buttons */}
                        <div className="lg:col-span-4 flex flex-wrap items-center justify-end gap-1.5">
                            {[-1000, -100, -10].map((step) => (
                                <button
                                    key={step}
                                    type="button"
                                    onClick={() => applyDelayUpdate((Number(delayMs) || 0) + step)}
                                    className="bg-[#1f2830] hover:bg-[#263038] text-[#f9f8ff] text-[11px] font-mono px-2 py-1.5 rounded-[8px] cursor-pointer"
                                >
                                    {step}ms
                                </button>
                            ))}
                            <span className="bg-[#f5c518]/15 border border-[#f5c518]/40 text-[#f5c518] font-mono font-bold text-[12px] px-2.5 py-1.5 rounded-[8px]">
                                {delayMs > 0 ? `+${delayMs}` : delayMs} ms
                            </span>
                            {[10, 100, 1000].map((step) => (
                                <button
                                    key={step}
                                    type="button"
                                    onClick={() => applyDelayUpdate((Number(delayMs) || 0) + step)}
                                    className="bg-[#1f2830] hover:bg-[#263038] text-[#f9f8ff] text-[11px] font-mono px-2 py-1.5 rounded-[8px] cursor-pointer"
                                >
                                    +{step}ms
                                </button>
                            ))}
                            <button
                                type="button"
                                title="Gecikmeyi Sıfırla (0 ms)"
                                onClick={() => applyDelayUpdate(0)}
                                className="p-1.5 rounded-[8px] bg-[#1f2830] hover:bg-[#263038] text-[#959ca3] hover:text-[#f9f8ff] cursor-pointer"
                            >
                                <RotateCcw className="size-3.5" />
                            </button>
                        </div>
                    </div>
                </div>
            )}
        </div>
    );
}
