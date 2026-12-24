import React, { useEffect, useMemo, useRef, useState } from 'react';
import {
    Film,
    Loader2,
    Upload,
    X,
    CheckCircle2,
    AlertTriangle,
    Volume2,
    Subtitles,
    ShieldCheck,
    FileAudio,
} from 'lucide-react';
import { VideoExtractorClient } from '../lib/video/videoExtractorClient';
import {
    buildTsiAudioFileName,
    buildTsiSubtitleFileName,
    formatLanguageBadge,
    isTurkishLanguage,
    parseEpisodeFromFileName,
    suggestAudioTrackSelection,
    suggestSubtitleSelections,
} from '../lib/video/trackClassifier';
import { classifySubtitles } from '../lib/video/subtitleFormatter';

const VIDEO_EXTENSIONS = ['mkv', 'mp4', 'm4v', 'mov'];

function formatDuration(sec) {
    if (!sec || !Number.isFinite(sec)) return '-';
    const total = Math.round(sec);
    const h = Math.floor(total / 3600);
    const m = Math.floor((total % 3600) / 60);
    const s = total % 60;
    if (h > 0) return `${h} sa ${String(m).padStart(2, '0')} dk`;
    return `${m} dk ${String(s).padStart(2, '0')} sn`;
}

function formatBytes(bytes) {
    if (!bytes) return '0 MB';
    const gb = bytes / (1024 * 1024 * 1024);
    if (gb >= 1) return `${gb.toFixed(2)} GB`;
    return `${(bytes / (1024 * 1024)).toFixed(1)} MB`;
}

export default function VideoExtractorPanel({
    media,
    isSeries,
    sourceReleaseOptions = [],
    subtitleExtensions = ['srt', 'ass', 'ssa', 'vtt'],
    uploadingTracks,
    uploadProgress,
    uploadStats,
    uploadStatusText,
    onCancelUpload,
    startUpload,
    notify,
}) {
    const clientRef = useRef(null);
    const [videoFile, setVideoFile] = useState(null);
    const [isDragging, setIsDragging] = useState(false);

    const [analyzing, setAnalyzing] = useState(false);
    const [analyzeProgress, setAnalyzeProgress] = useState({ percent: 0, stage: '' });
    const [analysis, setAnalysis] = useState(null);
    const [analyzeError, setAnalyzeError] = useState('');

    const [selectedAudioNum, setSelectedAudioNum] = useState(null);
    const [audioHintStatus, setAudioHintStatus] = useState('');
    const [subtitleChoices, setSubtitleChoices] = useState(() => new Map()); // trackNumber -> 'full' | 'forced'
    const [manualSubOverrides, setManualSubOverrides] = useState(() => new Set());

    const [seasonNumber, setSeasonNumber] = useState('');
    const [episodeNumber, setEpisodeNumber] = useState('');
    const [sourceRelease, setSourceRelease] = useState('');
    const [edition, setEdition] = useState('');

    const [extracting, setExtracting] = useState(false);
    const [extractProgress, setExtractProgress] = useState({ percent: 0, processedBytes: 0, totalBytes: 0 });

    useEffect(() => {
        return () => {
            clientRef.current?.terminate();
            clientRef.current = null;
        };
    }, []);

    const getClient = () => {
        if (!clientRef.current) {
            clientRef.current = new VideoExtractorClient();
        }
        return clientRef.current;
    };

    const resetVideoState = () => {
        clientRef.current?.cancel();
        setVideoFile(null);
        setAnalyzing(false);
        setAnalyzeProgress({ percent: 0, stage: '' });
        setAnalysis(null);
        setAnalyzeError('');
        setSelectedAudioNum(null);
        setAudioHintStatus('');
        setSubtitleChoices(new Map());
        setManualSubOverrides(new Set());
        setExtracting(false);
        setExtractProgress({ percent: 0, processedBytes: 0, totalBytes: 0 });
    };

    const handlePickVideo = async (file) => {
        if (!file) return;
        const ext = file.name.split('.').pop()?.toLowerCase() || '';
        if (!VIDEO_EXTENSIONS.includes(ext)) {
            notify(`Desteklenmeyen video uzantısı (.${ext}). Desteklenenler: ${VIDEO_EXTENSIONS.map((e) => `.${e}`).join(', ')}`, 'error');
            return;
        }

        setVideoFile(file);
        setAnalysis(null);
        setAnalyzeError('');
        setAnalyzing(true);
        setAnalyzeProgress({ percent: 5, stage: 'Video başlığı okunuyor...' });

        if (isSeries) {
            const ep = parseEpisodeFromFileName(file.name);
            if (ep.seasonNumber) setSeasonNumber(ep.seasonNumber);
            if (ep.episodeNumber) setEpisodeNumber(ep.episodeNumber);
        }

        try {
            const res = await getClient().analyze(file, (p) => {
                setAnalyzeProgress({ percent: p.percent || 0, stage: p.stage || 'Analiz ediliyor...' });
            });
            setAnalysis(res);

            const audioSuggestion = suggestAudioTrackSelection(res.audioTracks);
            setSelectedAudioNum(audioSuggestion.selectedTrackNumber);
            setAudioHintStatus(audioSuggestion.status);

            setSubtitleChoices(suggestSubtitleSelections(res.subtitleTracks));
            setManualSubOverrides(new Set());
        } catch (err) {
            if (err?.name === 'AbortError') {
                notify('Video analizi iptal edildi.');
                setVideoFile(null);
            } else {
                const msg = err?.message || 'Video dosyası tarayıcıda analiz edilemedi.';
                setAnalyzeError(msg);
                notify(msg, 'error');
            }
        } finally {
            setAnalyzing(false);
        }
    };

    const selectedAudioTrack = useMemo(
        () => analysis?.audioTracks?.find((t) => t.trackNumber === selectedAudioNum) || null,
        [analysis, selectedAudioNum]
    );

    const detectedFps = analysis?.video?.fps || '23.976 FPS';

    const previewAudioFileName = useMemo(() => {
        if (!selectedAudioTrack) return '';
        return buildTsiAudioFileName({
            media,
            seasonNumber,
            episodeNumber,
            bitrate: selectedAudioTrack.bitrateBps ? `${Math.round(selectedAudioTrack.bitrateBps / 1000)} kbps` : selectedAudioTrack.bitrate,
            fps: detectedFps,
            channels: selectedAudioTrack.channels,
            codec: selectedAudioTrack.codec,
            sourceRelease,
            edition,
            ext: selectedAudioTrack.ext,
        });
    }, [selectedAudioTrack, media, seasonNumber, episodeNumber, detectedFps, sourceRelease, edition]);

    const previewSubtitleNames = useMemo(() => {
        if (!analysis || !previewAudioFileName) return [];
        const list = [];
        for (const sub of analysis.subtitleTracks) {
            const mode = subtitleChoices.get(sub.trackNumber);
            if (!mode) continue;
            list.push({
                trackNumber: sub.trackNumber,
                mode,
                fileName: buildTsiSubtitleFileName({
                    audioFileName: previewAudioFileName,
                    media,
                    seasonNumber,
                    episodeNumber,
                    subtitleExt: sub.format,
                    isForced: mode === 'forced',
                }),
            });
        }
        return list;
    }, [analysis, subtitleChoices, previewAudioFileName, media, seasonNumber, episodeNumber]);

    const handleSubtitleModeChange = (trackNumber, mode) => {
        setManualSubOverrides((prev) => new Set(prev).add(trackNumber));
        setSubtitleChoices((prev) => {
            const next = new Map(prev);
            if (!mode) next.delete(trackNumber);
            else next.set(trackNumber, mode);
            return next;
        });
    };

    const handleExtractAndUpload = async () => {
        if (!analysis || !selectedAudioTrack) {
            notify('Lütfen çıkarılacak ses parçasını seçin.', 'error');
            return;
        }
        if (isSeries && (!seasonNumber || !episodeNumber)) {
            notify('Dizi/belgesel içerikleri için lütfen sezon ve bölüm numarası girin.', 'error');
            return;
        }

        const subTrackNums = Array.from(subtitleChoices.keys());
        setExtracting(true);
        setExtractProgress({ percent: 0, processedBytes: 0, totalBytes: videoFile?.size || 0 });

        try {
            const extracted = await getClient().extract([selectedAudioTrack.trackNumber], subTrackNums, (p) => {
                setExtractProgress({
                    percent: p.percent || 0,
                    processedBytes: p.processedBytes || 0,
                    totalBytes: p.totalBytes || videoFile?.size || 0,
                });
            });

            const extAudio = extracted.audio[0];
            if (!extAudio || !extAudio.blob || extAudio.blob.size === 0) {
                throw new Error('Seçilen ses parçası çıkarılamadı (boş veri).');
            }

            const finalAudioName = buildTsiAudioFileName({
                media,
                seasonNumber,
                episodeNumber,
                bitrate: extAudio.bitrateBps ? `${Math.round(extAudio.bitrateBps / 1000)} kbps` : selectedAudioTrack.bitrate,
                fps: detectedFps,
                channels: selectedAudioTrack.channels,
                codec: selectedAudioTrack.codec,
                sourceRelease,
                edition,
                ext: extAudio.ext,
            });

            const filesToUpload = [new File([extAudio.blob], finalAudioName, { type: 'application/octet-stream' })];

            // Re-evaluate heuristic subtitle classification using actual extracted cueCount if user didn't override
            const subTrackMetaMap = new Map(analysis.subtitleTracks.map((t) => [t.trackNumber, t]));
            const extractedWithMeta = extracted.subtitles.map((s) => {
                const orig = subTrackMetaMap.get(s.trackNumber) || {};
                return { ...orig, cueCount: s.cueCount, byteSize: s.blob.size };
            });
            const reclassified = classifySubtitles(extractedWithMeta, analysis.durationSec);
            const reclassifiedMap = new Map(reclassified.map((t) => [t.trackNumber, t]));

            for (const extSub of extracted.subtitles) {
                if (!extSub.blob || extSub.blob.size === 0) continue;
                let chosenMode = subtitleChoices.get(extSub.trackNumber) || 'full';
                const origMeta = subTrackMetaMap.get(extSub.trackNumber);
                const reMeta = reclassifiedMap.get(extSub.trackNumber);
                if (!manualSubOverrides.has(extSub.trackNumber) && origMeta?.classificationSource === 'default' && reMeta?.subtitleType) {
                    chosenMode = reMeta.subtitleType;
                }

                const subFileName = buildTsiSubtitleFileName({
                    audioFileName: finalAudioName,
                    media,
                    seasonNumber,
                    episodeNumber,
                    subtitleExt: extSub.format,
                    isForced: chosenMode === 'forced',
                });
                filesToUpload.push(new File([extSub.blob], subFileName, { type: 'text/plain;charset=utf-8' }));
            }

            setExtracting(false);

            const ok = await startUpload({
                media,
                files: filesToUpload,
                options: {
                    fps: detectedFps,
                    source_release: sourceRelease,
                    season_number: seasonNumber,
                    episode_number: episodeNumber,
                },
                subtitleExtensions,
            });

            if (ok) {
                resetVideoState();
            }
        } catch (err) {
            setExtracting(false);
            if (err?.name === 'AbortError') {
                notify('Dosya çıkarma işlemi iptal edildi.');
            } else {
                notify(err?.message || 'Ses ve altyazı çıkarılırken hata oluştu.', 'error');
            }
        }
    };

    const busy = analyzing || extracting || uploadingTracks;

    return (
        <div className="flex flex-col gap-3 flex-1 min-h-0 overflow-y-auto pr-0.5">
            <div className="flex items-center gap-1.5 text-[10.5px] text-emerald-300 bg-emerald-500/10 border border-emerald-500/25 rounded-[10px] px-2.5 py-1.5 shrink-0">
                <ShieldCheck className="size-3.5 shrink-0" />
                <span>Tamamı tarayıcıda işlenir — video dosyası sunucuya yüklenmez.</span>
            </div>

            {!videoFile && (
                <label
                    onDragEnter={(e) => { e.preventDefault(); e.stopPropagation(); setIsDragging(true); }}
                    onDragOver={(e) => { e.preventDefault(); e.stopPropagation(); if (!isDragging) setIsDragging(true); }}
                    onDragLeave={(e) => {
                        e.preventDefault();
                        e.stopPropagation();
                        if (!e.currentTarget.contains(e.relatedTarget)) setIsDragging(false);
                    }}
                    onDrop={(e) => {
                        e.preventDefault();
                        e.stopPropagation();
                        setIsDragging(false);
                        const dropped = e.dataTransfer?.files?.[0];
                        if (dropped) handlePickVideo(dropped);
                    }}
                    className={`border-2 border-dashed transition-colors rounded-[14px] p-5 flex flex-col items-center justify-center gap-2 cursor-pointer text-center shrink-0 ${
                        isDragging
                            ? 'border-[#f5c518] bg-[#f5c518]/10'
                            : 'border-[#2a343c] hover:border-[#f5c518] bg-[#1f2830]/50'
                    }`}
                >
                    <div className="size-10 rounded-full bg-[#f5c518]/15 flex items-center justify-center">
                        <Film className="size-5 text-[#f5c518]" />
                    </div>
                    <span className="text-[12.5px] font-semibold text-[#f9f8ff]">
                        {isDragging ? 'Video dosyasını bırakın' : 'MKV veya MP4 video seçin'}
                    </span>
                    <span className="text-[10.5px] text-[#959ca3]">
                        .mkv, .mp4, .m4v, .mov • Parçalı bellek dostu okuma
                    </span>
                    <input
                        type="file"
                        accept={VIDEO_EXTENSIONS.map((e) => `.${e}`).join(',')}
                        onChange={(e) => {
                            const picked = e.target.files?.[0];
                            if (picked) handlePickVideo(picked);
                            e.target.value = '';
                        }}
                        className="hidden"
                    />
                </label>
            )}

            {videoFile && (
                <div className="flex items-center justify-between gap-2 bg-[#1f2830] border border-[#2a343c] rounded-[10px] px-2.5 py-2 text-[11px] shrink-0">
                    <div className="min-w-0 flex-1">
                        <p className="font-semibold text-[#f9f8ff] truncate" title={videoFile.name}>{videoFile.name}</p>
                        <p className="text-[10px] text-[#959ca3]">{formatBytes(videoFile.size)}</p>
                    </div>
                    {!busy && (
                        <button
                            type="button"
                            onClick={resetVideoState}
                            className="text-[#959ca3] hover:text-[#ef4444] p-1 cursor-pointer"
                            title="Videoyu değiştir"
                        >
                            <X className="size-4" />
                        </button>
                    )}
                </div>
            )}

            {analyzing && (
                <div className="bg-[#0e1518]/70 border border-[#2a343c] rounded-[12px] p-3 flex flex-col gap-2 shrink-0">
                    <div className="flex items-center justify-between text-[11px]">
                        <span className="text-[#d1d5db] flex items-center gap-1.5">
                            <Loader2 className="size-3.5 animate-spin text-[#f5c518]" />
                            {analyzeProgress.stage || 'Analiz ediliyor...'}
                        </span>
                        <span className="font-bold text-[#f5c518]">%{analyzeProgress.percent}</span>
                    </div>
                    <div className="w-full h-1.5 bg-[#1f2830] rounded-full overflow-hidden">
                        <div className="h-full bg-[#f5c518] transition-all" style={{ width: `${analyzeProgress.percent}%` }} />
                    </div>
                    <button
                        type="button"
                        onClick={() => clientRef.current?.cancel()}
                        className="self-end text-[11px] text-[#f87171] hover:underline cursor-pointer"
                    >
                        Analizi İptal Et
                    </button>
                </div>
            )}

            {analyzeError && (
                <div className="bg-[#ef4444]/10 border border-[#ef4444]/30 rounded-[12px] p-3 text-[11px] text-[#fca5a5] flex items-start gap-2 shrink-0">
                    <AlertTriangle className="size-4 shrink-0 mt-0.5 text-[#f87171]" />
                    <span>{analyzeError}</span>
                </div>
            )}

            {analysis && !analyzing && (
                <>
                    {/* Video Technical Summary */}
                    <div className="bg-[#0e1518]/60 border border-[#2a343c] rounded-[10px] px-2.5 py-2 text-[10.5px] flex flex-wrap items-center gap-x-3 gap-y-1 text-[#d1d5db] shrink-0">
                        <span className="font-bold text-[#f5c518]">{analysis.container}</span>
                        {analysis.video?.fps && <span>{analysis.video.fps}</span>}
                        {analysis.video?.width > 0 && <span>{analysis.video.width}x{analysis.video.height}</span>}
                        {analysis.durationSec > 0 && <span>{formatDuration(analysis.durationSec)}</span>}
                    </div>

                    {/* Series Season / Episode & Optional Release/Edition */}
                    <div className="grid grid-cols-2 gap-2 text-[11px] text-[#d1d5db] shrink-0">
                        {isSeries && (
                            <>
                                <label className="flex flex-col gap-1">
                                    Sezon
                                    <input
                                        type="number"
                                        min="1"
                                        max="65535"
                                        value={seasonNumber}
                                        disabled={busy}
                                        onChange={(e) => setSeasonNumber(e.target.value)}
                                        className="w-full rounded-[8px] border border-[#2a343c] bg-[#0e1518] px-2 py-1 text-[#f9f8ff]"
                                    />
                                </label>
                                <label className="flex flex-col gap-1">
                                    Bölüm
                                    <input
                                        type="number"
                                        min="1"
                                        max="65535"
                                        value={episodeNumber}
                                        disabled={busy}
                                        onChange={(e) => setEpisodeNumber(e.target.value)}
                                        className="w-full rounded-[8px] border border-[#2a343c] bg-[#0e1518] px-2 py-1 text-[#f9f8ff]"
                                    />
                                </label>
                            </>
                        )}
                        <label className="flex flex-col gap-1">
                            Kaynak (Opsiyonel)
                            <select
                                value={sourceRelease}
                                disabled={busy}
                                onChange={(e) => setSourceRelease(e.target.value)}
                                className="w-full rounded-[8px] border border-[#2a343c] bg-[#0e1518] px-2 py-1 text-[#f9f8ff]"
                            >
                                <option value="">Belirtilmedi</option>
                                {sourceReleaseOptions.map((s) => (
                                    <option key={s} value={s}>{s}</option>
                                ))}
                            </select>
                        </label>
                        <label className="flex flex-col gap-1">
                            Sürüm (Opsiyonel)
                            <input
                                type="text"
                                placeholder="ör. Extended, IMAX"
                                value={edition}
                                disabled={busy}
                                onChange={(e) => setEdition(e.target.value)}
                                className="w-full rounded-[8px] border border-[#2a343c] bg-[#0e1518] px-2 py-1 text-[#f9f8ff]"
                            />
                        </label>
                    </div>

                    {/* Audio Tracks */}
                    <div className="flex flex-col gap-1.5 shrink-0">
                        <div className="flex items-center justify-between text-[11px]">
                            <span className="font-semibold text-[#f9f8ff] flex items-center gap-1.5">
                                <Volume2 className="size-3.5 text-[#f5c518]" />
                                Ses Parçaları ({analysis.audioTracks.length})
                            </span>
                            {audioHintStatus === 'multiple_turkish' && (
                                <span className="text-[10px] text-amber-300">Birden fazla TR ses bulundu</span>
                            )}
                            {audioHintStatus === 'manual_required' && (
                                <span className="text-[10px] text-amber-300">Manuel ses seçin</span>
                            )}
                        </div>

                        {analysis.audioTracks.length === 0 ? (
                            <p className="text-[11px] text-[#959ca3] bg-[#1f2830]/60 rounded-[8px] p-2">Ses parçası bulunamadı.</p>
                        ) : (
                            <div className="flex flex-col gap-1 max-h-[150px] overflow-y-auto pr-0.5">
                                {analysis.audioTracks.map((t) => {
                                    const isTr = isTurkishLanguage(t.language, t.name);
                                    const checked = selectedAudioNum === t.trackNumber;
                                    return (
                                        <button
                                            key={t.trackNumber}
                                            type="button"
                                            disabled={busy}
                                            onClick={() => setSelectedAudioNum(t.trackNumber)}
                                            className={`text-left rounded-[9px] border px-2.5 py-1.5 text-[10.5px] transition-colors cursor-pointer ${
                                                checked
                                                    ? 'border-[#f5c518] bg-[#f5c518]/10'
                                                    : 'border-[#2a343c] bg-[#1f2830]/60 hover:border-[#4b5563]'
                                            }`}
                                        >
                                            <div className="flex items-center justify-between gap-1.5">
                                                <div className="flex items-center gap-1.5 min-w-0">
                                                    <span className={`px-1.5 py-0.5 rounded text-[9.5px] font-bold shrink-0 ${
                                                        isTr ? 'bg-emerald-500/20 text-emerald-300' : 'bg-[#2a343c] text-[#d1d5db]'
                                                    }`}>
                                                        {formatLanguageBadge(t.language)}
                                                    </span>
                                                    <span className="font-semibold text-[#f9f8ff] truncate">
                                                        {t.codec} • {t.channels}
                                                    </span>
                                                </div>
                                                <span className="text-[#959ca3] shrink-0">.{t.ext}</span>
                                            </div>
                                            <div className="flex items-center gap-2 text-[9.5px] text-[#959ca3] mt-0.5 truncate">
                                                <span>{t.bitrate}</span>
                                                <span>•</span>
                                                <span>{t.sampleRate}</span>
                                                {t.name && (
                                                    <>
                                                        <span>•</span>
                                                        <span className="truncate">{t.name}</span>
                                                    </>
                                                )}
                                            </div>
                                        </button>
                                    );
                                })}
                            </div>
                        )}
                    </div>

                    {/* Subtitle Tracks */}
                    {analysis.subtitleTracks.length > 0 && (
                        <div className="flex flex-col gap-1.5 shrink-0">
                            <span className="font-semibold text-[11px] text-[#f9f8ff] flex items-center gap-1.5">
                                <Subtitles className="size-3.5 text-[#38bdf8]" />
                                Altyazı Parçaları ({analysis.subtitleTracks.length})
                            </span>
                            <div className="flex flex-col gap-1 max-h-[160px] overflow-y-auto pr-0.5">
                                {analysis.subtitleTracks.map((sub) => {
                                    const isTr = isTurkishLanguage(sub.language, sub.name);
                                    const mode = subtitleChoices.get(sub.trackNumber) || '';
                                    return (
                                        <div
                                            key={sub.trackNumber}
                                            className={`rounded-[9px] border px-2.5 py-1.5 text-[10.5px] ${
                                                mode ? 'border-[#38bdf8]/60 bg-[#38bdf8]/5' : 'border-[#2a343c] bg-[#1f2830]/40'
                                            }`}
                                        >
                                            <div className="flex items-center justify-between gap-2">
                                                <div className="flex items-center gap-1.5 min-w-0">
                                                    <span className={`px-1.5 py-0.5 rounded text-[9.5px] font-bold shrink-0 ${
                                                        isTr ? 'bg-emerald-500/20 text-emerald-300' : 'bg-[#2a343c] text-[#d1d5db]'
                                                    }`}>
                                                        {formatLanguageBadge(sub.language)}
                                                    </span>
                                                    <span className="text-[#f9f8ff] font-medium uppercase">.{sub.format}</span>
                                                    {sub.name && <span className="text-[#959ca3] truncate">{sub.name}</span>}
                                                </div>
                                                {sub.supported ? (
                                                    <select
                                                        value={mode}
                                                        disabled={busy}
                                                        onChange={(e) => handleSubtitleModeChange(sub.trackNumber, e.target.value)}
                                                        className="rounded-[6px] border border-[#2a343c] bg-[#0e1518] px-1.5 py-0.5 text-[10px] text-[#f9f8ff]"
                                                    >
                                                        <option value="">Atla</option>
                                                        <option value="full">Full Altyazı</option>
                                                        <option value="forced">Forced Altyazı</option>
                                                    </select>
                                                ) : (
                                                    <span className="text-[9.5px] text-amber-400" title={sub.unsupportedReason}>Görsel (Desteklenmez)</span>
                                                )}
                                            </div>
                                            {sub.supported && (
                                                <p className="text-[9.5px] text-[#959ca3] mt-0.5 truncate" title={sub.classificationReason}>
                                                    Tespit: {sub.subtitleType === 'forced' ? 'Forced' : 'Full'} ({sub.classificationReason})
                                                </p>
                                            )}
                                        </div>
                                    );
                                })}
                            </div>
                        </div>
                    )}

                    {/* Canonical Filename Preview */}
                    {previewAudioFileName && (
                        <div className="bg-[#0e1518]/70 border border-[#2a343c] rounded-[10px] p-2.5 flex flex-col gap-1 text-[10px] shrink-0">
                            <span className="font-semibold text-[#d1d5db] flex items-center gap-1">
                                <FileAudio className="size-3 text-[#f5c518]" />
                                Oluşturulacak Standart İsimler:
                            </span>
                            <p className="text-[#f5c518] font-mono break-all leading-snug">{previewAudioFileName}</p>
                            {previewSubtitleNames.map((s) => (
                                <p key={s.trackNumber} className="text-[#38bdf8] font-mono break-all leading-snug">
                                    {s.fileName}
                                </p>
                            ))}
                        </div>
                    )}
                </>
            )}

            {/* Extraction Progress */}
            {extracting && (
                <div className="flex flex-col gap-1.5 bg-[#0e1518]/70 border border-[#2a343c] rounded-[12px] p-3 shrink-0">
                    <div className="flex items-center justify-between text-[11px]">
                        <span className="text-[#d1d5db] flex items-center gap-1.5">
                            <Loader2 className="size-3.5 animate-spin text-[#f5c518]" />
                            Tarayıcıda ses/altyazı çıkarılıyor...
                        </span>
                        <span className="font-bold text-[#f5c518]">%{extractProgress.percent}</span>
                    </div>
                    <div className="w-full h-2 bg-[#1f2830] rounded-full overflow-hidden border border-[#2a343c]">
                        <div className="h-full bg-[#f5c518] transition-all" style={{ width: `${extractProgress.percent}%` }} />
                    </div>
                    <span className="text-[10px] text-[#959ca3]">
                        {formatBytes(extractProgress.processedBytes)} / {formatBytes(extractProgress.totalBytes)}
                    </span>
                </div>
            )}

            {/* Upload Progress (after extraction) */}
            {uploadingTracks && (
                <div className="flex flex-col gap-1.5 bg-[#0e1518]/60 border border-[#2a343c] rounded-[12px] p-3 shrink-0">
                    <div className="flex items-center justify-between text-[11.5px] gap-2">
                        <span className="text-[#d1d5db] truncate">
                            {uploadStatusText || (uploadProgress < 100 ? 'Çıkarılan dosyalar yükleniyor...' : 'Sunucu analizi başlatılıyor...')}
                        </span>
                        <span className="font-bold text-[#f5c518] shrink-0">%{uploadStats.percentLabel}</span>
                    </div>
                    <div className="w-full h-2 bg-[#1f2830] rounded-full overflow-hidden border border-[#2a343c]">
                        <div className="h-full bg-[#f5c518] transition-all duration-150" style={{ width: `${Math.min(100, uploadProgress)}%` }} />
                    </div>
                    <div className="flex items-center justify-between text-[10.5px] text-[#959ca3]">
                        <span>{uploadStats.totalMB > 0 ? `${uploadStats.loadedMB.toFixed(1)} / ${uploadStats.totalMB.toFixed(1)} MB` : ''}</span>
                        <span className="flex items-center gap-2">
                            {uploadStats.speedText && <span className="text-[#f5c518] font-medium">{uploadStats.speedText}</span>}
                            {uploadStats.etaText && <span>~{uploadStats.etaText}</span>}
                        </span>
                    </div>
                </div>
            )}

            {/* Action Buttons */}
            {analysis && !analyzing && (
                <div className="flex items-center gap-2 mt-auto pt-1 shrink-0">
                    <button
                        type="button"
                        disabled={busy || !selectedAudioTrack}
                        onClick={handleExtractAndUpload}
                        className="flex-1 bg-[#f5c518] hover:brightness-105 disabled:opacity-50 text-[#0e1518] font-bold text-[12.5px] py-2.5 rounded-[12px] flex items-center justify-center gap-2 cursor-pointer"
                    >
                        {extracting ? (
                            <>
                                <Loader2 className="size-4 animate-spin" />
                                Çıkarılıyor (%{extractProgress.percent})...
                            </>
                        ) : uploadingTracks ? (
                            <>
                                <Loader2 className="size-4 animate-spin" />
                                Yükleniyor (%{uploadStats.percentLabel})...
                            </>
                        ) : (
                            <>
                                <CheckCircle2 className="size-4" />
                                Çıkar ve Yükle
                            </>
                        )}
                    </button>
                    {(extracting || uploadingTracks) && (
                        <button
                            type="button"
                            onClick={() => {
                                if (extracting) clientRef.current?.cancel();
                                if (uploadingTracks) onCancelUpload?.();
                            }}
                            className="bg-[#ef4444]/15 hover:bg-[#ef4444]/25 border border-[#ef4444]/40 text-[#f87171] font-bold text-[12px] px-3 py-2.5 rounded-[12px] flex items-center gap-1 cursor-pointer shrink-0"
                        >
                            <X className="size-4" />
                            İptal
                        </button>
                    )}
                </div>
            )}
        </div>
    );
}
