import React, { useEffect, useMemo, useRef, useState } from 'react';
import {
    Film,
    FolderOpen,
    Loader2,
    X,
    CheckCircle2,
    AlertTriangle,
    Volume2,
    Subtitles,
    ShieldCheck,
    FileAudio,
    Trash2,
    Play,
    RotateCcw,
} from 'lucide-react';
import { VideoExtractorClient } from '../lib/video/videoExtractorClient';
import {
    buildTsiAudioFileName,
    buildTsiSubtitleFileName,
    formatLanguageBadge,
    isTurkishLanguage,
    matchAudioSourceFromText,
    sanitizeDotToken,
    suggestAudioTrackSelection,
    suggestSubtitleSelections,
} from '../lib/video/trackClassifier';
import { classifySubtitles } from '../lib/video/subtitleFormatter';
import {
    collectFilesFromDataTransfer,
    isExtractableVideoFile,
    parseEpisodeFromPath,
    sortCollectedFiles,
    VIDEO_EXTRACT_EXTENSIONS,
} from '../lib/video/fileCollector';
import { buildZipBlob, triggerLocalDownload } from '../lib/video/zipBuilder';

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

let itemUid = 0;

function createQueueItem({ file, relativePath }, isSeries) {
    const ep = isSeries ? parseEpisodeFromPath(file.name, relativePath) : { seasonNumber: '', episodeNumber: '' };
    return {
        id: `vid_${++itemUid}`,
        file,
        relativePath: relativePath || file.name,
        status: 'pending', // 'pending' | 'analyzing' | 'ready' | 'needs_choice' | 'extracting' | 'uploading' | 'done' | 'error'
        error: '',
        analysis: null,
        fpsOverride: '',
        selectedAudioNum: null,
        audioHintStatus: '',
        subtitleChoices: new Map(),
        manualSubOverrides: new Set(),
        seasonNumber: ep.seasonNumber,
        episodeNumber: ep.episodeNumber,
    };
}

export default function VideoExtractorPanel({
    media,
    isSeries,
    audioSources = [],
    subtitleExtensions = ['srt', 'ass', 'ssa', 'vtt'],
    initialVideoEntries = null,
    onConsumedInitialVideos,
    uploadingTracks,
    uploadProgress,
    uploadStats,
    uploadStatusText,
    onCancelUpload,
    startUpload,
    notify,
    onBusyChange,
}) {
    const clientRef = useRef(null);
    const batchAbortRef = useRef(false);
    const folderInputRef = useRef(null);
    const manualSourceOverrideRef = useRef(false);

    const requiresEpisode = isSeries && media?.type !== 'documentary';
    const [queue, setQueue] = useState([]);
    const [activeItemId, setActiveItemId] = useState(null);
    const [isDragging, setIsDragging] = useState(false);

    const [selectedAudioSourceId, setSelectedAudioSourceId] = useState('');
    const [edition, setEdition] = useState('');
    const [alsoDownloadZip, setAlsoDownloadZip] = useState(false);

    const selectedAudioSource = useMemo(
        () => audioSources.find((s) => String(s.id) === String(selectedAudioSourceId)) || null,
        [audioSources, selectedAudioSourceId]
    );
    const sourceFileToken = selectedAudioSource?.file_label || selectedAudioSource?.name || '';

    const [batchRunning, setBatchRunning] = useState(false);
    const [currentStageLabel, setCurrentStageLabel] = useState('');
    const [extractProgress, setExtractProgress] = useState({ percent: 0, processedBytes: 0, totalBytes: 0 });
    const [preScanning, setPreScanning] = useState(false);

    useEffect(() => {
        onBusyChange?.(batchRunning || preScanning);
        return () => onBusyChange?.(false);
    }, [batchRunning, preScanning, onBusyChange]);

    useEffect(() => {
        return () => {
            batchAbortRef.current = true;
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

    const updateItem = (id, updater) => {
        setQueue((prev) => prev.map((it) => (it.id === id ? (typeof updater === 'function' ? updater(it) : { ...it, ...updater }) : it)));
    };

    const analyzeSingleItem = async (item) => {
        updateItem(item.id, { status: 'analyzing', error: '' });
        try {
            const res = await getClient().analyze(item.file);
            const audioSuggestion = suggestAudioTrackSelection(res.audioTracks);
            const subChoices = suggestSubtitleSelections(res.subtitleTracks);
            const hasAudio = audioSuggestion.selectedTrackNumber !== null;
            const missingEp = requiresEpisode && (!item.seasonNumber || !item.episodeNumber);

            updateItem(item.id, {
                analysis: res,
                fpsOverride: res.video?.fps || '',
                selectedAudioNum: audioSuggestion.selectedTrackNumber,
                audioHintStatus: audioSuggestion.status,
                subtitleChoices: subChoices,
                manualSubOverrides: new Set(),
                status: hasAudio && !missingEp ? 'ready' : 'needs_choice',
            });
        } catch (err) {
            if (err?.name === 'AbortError') {
                updateItem(item.id, { status: 'pending' });
                throw err;
            }
            updateItem(item.id, {
                status: 'error',
                error: err?.message || 'Video analiz edilemedi.',
            });
        }
    };

    const enqueueEntries = async (entries) => {
        const videoEntries = sortCollectedFiles(entries.filter((e) => isExtractableVideoFile(e.file)));
        if (videoEntries.length === 0) {
            notify(`Desteklenen video dosyası bulunamadı (${VIDEO_EXTRACT_EXTENSIONS.map((e) => `.${e}`).join(', ')}).`, 'error');
            return;
        }

        const newItems = videoEntries.map((e) => createQueueItem(e, isSeries));
        setQueue((prev) => [...prev, ...newItems]);
        setActiveItemId((prevId) => prevId || newItems[0].id);

        if (!manualSourceOverrideRef.current && !selectedAudioSourceId && audioSources.length > 0) {
            for (const entry of videoEntries) {
                const haystack = [entry.file?.name, entry.relativePath].filter(Boolean).join(' ');
                const matched = matchAudioSourceFromText(audioSources, haystack);
                if (matched) {
                    setSelectedAudioSourceId(String(matched.id));
                    break;
                }
            }
        }

        // Sequentially pre-scan headers in the background (reads only metadata, <100ms/file)
        setPreScanning(true);
        try {
            for (const item of newItems) {
                if (batchAbortRef.current) break;
                await analyzeSingleItem(item);
            }
        } catch {
            // Cancelled
        } finally {
            setPreScanning(false);
        }
    };

    useEffect(() => {
        if (manualSourceOverrideRef.current || selectedAudioSourceId || queue.length === 0 || audioSources.length === 0) {
            return;
        }
        for (const item of queue) {
            const haystack = [item.file?.name, item.relativePath].filter(Boolean).join(' ');
            const matched = matchAudioSourceFromText(audioSources, haystack);
            if (matched) {
                setSelectedAudioSourceId(String(matched.id));
                break;
            }
        }
    }, [audioSources, queue, selectedAudioSourceId]);

    useEffect(() => {
        if (initialVideoEntries && initialVideoEntries.length > 0) {
            batchAbortRef.current = false;
            enqueueEntries(initialVideoEntries);
            onConsumedInitialVideos?.();
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [initialVideoEntries]);

    const handleDrop = async (e) => {
        e.preventDefault();
        e.stopPropagation();
        setIsDragging(false);
        if (batchRunning) return;
        const collected = await collectFilesFromDataTransfer(e.dataTransfer);
        if (collected.length > 0) {
            batchAbortRef.current = false;
            enqueueEntries(collected);
        }
    };

    const handleFileInput = (fileList) => {
        const files = Array.from(fileList || []);
        if (files.length === 0) return;
        batchAbortRef.current = false;
        enqueueEntries(files.map((file) => ({ file, relativePath: file.webkitRelativePath || file.name })));
    };

    const activeItem = useMemo(
        () => queue.find((it) => it.id === activeItemId) || queue[0] || null,
        [queue, activeItemId]
    );

    const selectedAudioTrack = useMemo(
        () => activeItem?.analysis?.audioTracks?.find((t) => t.trackNumber === activeItem.selectedAudioNum) || null,
        [activeItem]
    );

    const previewAudioFileName = useMemo(() => {
        if (!activeItem || !selectedAudioTrack) return '';
        return buildTsiAudioFileName({
            media,
            seasonNumber: activeItem.seasonNumber,
            episodeNumber: activeItem.episodeNumber,
            bitrate: selectedAudioTrack.bitrateBps ? `${Math.round(selectedAudioTrack.bitrateBps / 1000)} kbps` : selectedAudioTrack.bitrate,
            fps: activeItem.fpsOverride || activeItem.analysis?.video?.fps || '23.976 FPS',
            channels: selectedAudioTrack.channels,
            codec: selectedAudioTrack.codec,
            sourceRelease: sourceFileToken,
            edition,
            ext: selectedAudioTrack.ext,
        });
    }, [activeItem, selectedAudioTrack, media, sourceFileToken, edition]);

    const previewSubtitleNames = useMemo(() => {
        if (!activeItem?.analysis || !previewAudioFileName) return [];
        const list = [];
        for (const sub of activeItem.analysis.subtitleTracks) {
            const mode = activeItem.subtitleChoices.get(sub.trackNumber);
            if (!mode) continue;
            list.push({
                trackNumber: sub.trackNumber,
                fileName: buildTsiSubtitleFileName({
                    audioFileName: previewAudioFileName,
                    media,
                    seasonNumber: activeItem.seasonNumber,
                    episodeNumber: activeItem.episodeNumber,
                    subtitleExt: sub.format,
                    isForced: mode === 'forced',
                }),
            });
        }
        return list;
    }, [activeItem, previewAudioFileName, media]);

    const handleSelectAudio = (itemId, trackNum) => {
        updateItem(itemId, (it) => {
            const missingEp = requiresEpisode && (!it.seasonNumber || !it.episodeNumber);
            return {
                ...it,
                selectedAudioNum: trackNum,
                status: trackNum && !missingEp ? 'ready' : 'needs_choice',
            };
        });
    };

    const handleUpdateEpisodeField = (itemId, field, value) => {
        updateItem(itemId, (it) => {
            const next = { ...it, [field]: value };
            const missingEp = requiresEpisode && (!next.seasonNumber || !next.episodeNumber);
            if (it.analysis) {
                next.status = next.selectedAudioNum && !missingEp ? 'ready' : 'needs_choice';
            }
            return next;
        });
    };

    const handleSubtitleModeChange = (itemId, trackNumber, mode) => {
        updateItem(itemId, (it) => {
            const nextChoices = new Map(it.subtitleChoices);
            if (!mode) nextChoices.delete(trackNumber);
            else nextChoices.set(trackNumber, mode);
            const nextOverrides = new Set(it.manualSubOverrides);
            nextOverrides.add(trackNumber);
            return { ...it, subtitleChoices: nextChoices, manualSubOverrides: nextOverrides };
        });
    };

    const processableItems = useMemo(
        () => queue.filter((it) => it.status !== 'done' && it.status !== 'error'),
        [queue]
    );

    const readyCount = useMemo(
        () => queue.filter((it) => it.status === 'ready').length,
        [queue]
    );

    const doneCount = useMemo(
        () => queue.filter((it) => it.status === 'done').length,
        [queue]
    );

    const errorCount = useMemo(
        () => queue.filter((it) => it.status === 'error').length,
        [queue]
    );

    const handleRunBatch = async (uploadToServer = true, retryIds = null) => {
        const retrySet = retryIds ? new Set(retryIds) : null;
        if (retrySet) {
            setQueue((prev) => prev.map((it) => (
                retrySet.has(it.id)
                    ? { ...it, status: it.analysis ? (it.selectedAudioNum ? 'ready' : 'needs_choice') : 'pending', error: null }
                    : it
            )));
        }

        const targets = queue.filter((it) => (
            retrySet
                ? retrySet.has(it.id)
                : (it.status === 'ready' || it.status === 'pending' || it.status === 'needs_choice')
        ));
        if (targets.length === 0) return;

        // Check if any item is missing required audio selection or episode code
        const invalid = targets.find((it) => it.analysis && (!it.selectedAudioNum || (requiresEpisode && (!it.seasonNumber || !it.episodeNumber))));
        if (invalid) {
            setActiveItemId(invalid.id);
            notify(
                !invalid.selectedAudioNum
                    ? `"${invalid.file.name}" için lütfen ses parçası seçin.`
                    : `"${invalid.file.name}" için sezon ve bölüm numarası girin.`,
                'error'
            );
            return;
        }

        batchAbortRef.current = false;
        setBatchRunning(true);
        let completedInBatch = 0;
        let failedInBatch = 0;
        const extractedQueue = [];
        const batchZipEntries = [];
        const batchSeasons = new Set();

        try {
            // Phase 1: Extract all queued videos sequentially (fast, local, zero network)
            for (let i = 0; i < targets.length; i++) {
                if (batchAbortRef.current) break;
                const item = targets[i];
                setActiveItemId(item.id);
                const prefix = targets.length > 1 ? `[${i + 1}/${targets.length}] ` : '';

                setCurrentStageLabel(`${prefix}${item.file.name} hazırlanıyor...`);
                const analysis = await getClient().analyze(item.file);
                if (batchAbortRef.current) break;

                const audioTrackNum = item.selectedAudioNum ?? suggestAudioTrackSelection(analysis.audioTracks).selectedTrackNumber;
                const audioMeta = analysis.audioTracks.find((t) => t.trackNumber === audioTrackNum);
                if (!audioMeta) {
                    failedInBatch++;
                    updateItem(item.id, { status: 'error', error: 'Ses parçası seçilmediği için atlandı.' });
                    continue;
                }
                if (requiresEpisode && (!item.seasonNumber || !item.episodeNumber)) {
                    failedInBatch++;
                    updateItem(item.id, { status: 'error', error: 'Sezon/bölüm numarası eksik.' });
                    continue;
                }

                const detectedFps = item.fpsOverride || analysis.video?.fps || '23.976 FPS';
                const subNums = Array.from(item.subtitleChoices.keys());

                updateItem(item.id, { status: 'extracting' });
                setCurrentStageLabel(`${prefix}Tarayıcıda çıkarılıyor: ${item.file.name}`);
                setExtractProgress({ percent: 0, processedBytes: 0, totalBytes: item.file.size });

                const extracted = await getClient().extract([audioTrackNum], subNums, (p) => {
                    setExtractProgress({
                        percent: p.percent || 0,
                        processedBytes: p.processedBytes || 0,
                        totalBytes: p.totalBytes || item.file.size,
                    });
                });

                if (batchAbortRef.current) break;

                const extAudio = extracted.audio[0];
                if (!extAudio || !extAudio.blob || extAudio.blob.size === 0) {
                    failedInBatch++;
                    updateItem(item.id, { status: 'error', error: 'Ses parçası çıkarılamadı (boş veri).' });
                    continue;
                }

                const finalAudioName = buildTsiAudioFileName({
                    media,
                    seasonNumber: item.seasonNumber,
                    episodeNumber: item.episodeNumber,
                    bitrate: extAudio.bitrateBps ? `${Math.round(extAudio.bitrateBps / 1000)} kbps` : audioMeta.bitrate,
                    fps: detectedFps,
                    channels: audioMeta.channels,
                    codec: audioMeta.codec,
                    sourceRelease: sourceFileToken,
                    edition,
                    ext: audioMeta.ext,
                });

                const filesToUpload = [new File([extAudio.blob], finalAudioName, { type: 'application/octet-stream' })];

                const subTrackMetaMap = new Map(analysis.subtitleTracks.map((t) => [t.trackNumber, t]));
                const extractedWithMeta = extracted.subtitles.map((s) => ({
                    ...(subTrackMetaMap.get(s.trackNumber) || {}),
                    cueCount: s.cueCount,
                    byteSize: s.blob.size,
                }));
                const reclassifiedMap = new Map(classifySubtitles(extractedWithMeta, analysis.durationSec).map((t) => [t.trackNumber, t]));

                for (const extSub of extracted.subtitles) {
                    if (!extSub.blob || extSub.blob.size === 0) continue;
                    let chosenMode = item.subtitleChoices.get(extSub.trackNumber) || 'full';
                    const origMeta = subTrackMetaMap.get(extSub.trackNumber);
                    const reMeta = reclassifiedMap.get(extSub.trackNumber);
                    if (!item.manualSubOverrides.has(extSub.trackNumber) && origMeta?.classificationSource === 'default' && reMeta?.subtitleType) {
                        chosenMode = reMeta.subtitleType;
                    }
                    const subFileName = buildTsiSubtitleFileName({
                        audioFileName: finalAudioName,
                        media,
                        seasonNumber: item.seasonNumber,
                        episodeNumber: item.episodeNumber,
                        subtitleExt: extSub.format,
                        isForced: chosenMode === 'forced',
                    });
                    filesToUpload.push(new File([extSub.blob], subFileName, { type: 'text/plain;charset=utf-8' }));
                }

                if (alsoDownloadZip || !uploadToServer) {
                    for (const f of filesToUpload) {
                        batchZipEntries.push({ name: f.name, blob: f });
                    }
                    if (item.seasonNumber) batchSeasons.add(String(item.seasonNumber).padStart(2, '0'));
                }

                if (!uploadToServer) {
                    completedInBatch++;
                    updateItem(item.id, { status: 'done' });
                } else {
                    extractedQueue.push({ item, filesToUpload, finalAudioName, detectedFps });
                    updateItem(item.id, { status: 'ready' });
                }
            }

            // Download single ZIP immediately after all local extractions (before slow uploads)
            if (!batchAbortRef.current && (alsoDownloadZip || !uploadToServer) && batchZipEntries.length > 0) {
                setCurrentStageLabel(`ZIP hazırlanıyor (${batchZipEntries.length} dosya)...`);
                let zipName;
                if (targets.length === 1) {
                    const firstAudio = batchZipEntries[0]?.name || 'TSI';
                    zipName = `${firstAudio.replace(/\.[^.]+$/, '')}.zip`;
                } else {
                    const titleTok = sanitizeDotToken(media?.title || 'TSI') || 'TSI';
                    const seasonTag = batchSeasons.size === 1 ? `.S${Array.from(batchSeasons)[0]}` : '';
                    zipName = `${titleTok}${seasonTag}.TR.Audio.TSI.zip`;
                }
                const zipBlob = await buildZipBlob(batchZipEntries);
                triggerLocalDownload(zipBlob, zipName);
                batchZipEntries.length = 0;
            }

            // Phase 2: Upload extracted files sequentially and free each item right after upload
            for (let i = 0; i < extractedQueue.length; i++) {
                if (batchAbortRef.current) break;
                const entry = extractedQueue[i];
                const { item, filesToUpload, finalAudioName, detectedFps } = entry;
                const prefix = extractedQueue.length > 1 ? `[${i + 1}/${extractedQueue.length}] ` : '';

                setActiveItemId(item.id);
                updateItem(item.id, { status: 'uploading' });
                setCurrentStageLabel(`${prefix}Sunucuya yükleniyor: ${finalAudioName}`);

                const ok = await startUpload({
                    media,
                    files: filesToUpload,
                    options: {
                        fps: detectedFps,
                        season_number: item.seasonNumber,
                        episode_number: item.episodeNumber,
                    },
                    subtitleExtensions,
                });

                entry.filesToUpload = null;

                if (ok) {
                    completedInBatch++;
                    setQueue((prev) => prev.filter((x) => x.id !== item.id));
                } else {
                    if (batchAbortRef.current) break;
                    failedInBatch++;
                    updateItem(item.id, { status: 'error', error: 'Yükleme başarısız veya iptal edildi.' });
                }
            }

            if (failedInBatch > 0) {
                notify(`${failedInBatch} içerik yüklenemedi. Listeden "Tekrar Dene" ile yeniden deneyebilirsiniz.`, 'error');
            } else if (completedInBatch > 1) {
                notify(
                    uploadToServer
                        ? `${completedInBatch} video başarıyla çıkarılıp yüklendi.`
                        : `${completedInBatch} video çıkarılıp ZIP olarak indirildi.`
                );
            } else if (completedInBatch === 1 && !uploadToServer) {
                notify('Dosyalar çıkarılıp ZIP olarak bilgisayara indirildi.');
            }
        } catch (err) {
            if (err?.name === 'AbortError') {
                notify('Toplu video işlemi iptal edildi.');
            } else {
                notify(err?.message || 'Toplu işlem sırasında hata oluştu.', 'error');
            }
        } finally {
            setBatchRunning(false);
            setCurrentStageLabel('');
        }
    };

    const handleCancelAll = () => {
        batchAbortRef.current = true;
        clientRef.current?.cancel();
        if (uploadingTracks) onCancelUpload?.();
    };

    const busy = batchRunning || uploadingTracks;

    return (
        <div className="flex flex-col gap-2.5 flex-1 min-h-0 overflow-y-auto pr-0.5">

            {/* Dropzone (accepts single/multiple videos AND nested season folders) */}
            <div
                onDragEnter={(e) => { e.preventDefault(); e.stopPropagation(); setIsDragging(true); }}
                onDragOver={(e) => { e.preventDefault(); e.stopPropagation(); if (!isDragging) setIsDragging(true); }}
                onDragLeave={(e) => {
                    e.preventDefault();
                    e.stopPropagation();
                    if (!e.currentTarget.contains(e.relatedTarget)) setIsDragging(false);
                }}
                onDrop={handleDrop}
                className={`border-2 border-dashed transition-colors rounded-[14px] p-3.5 flex flex-col items-center justify-center gap-2 text-center shrink-0 ${
                    isDragging
                        ? 'border-[#f5c518] bg-[#f5c518]/10'
                        : 'border-[#2a343c] hover:border-[#f5c518] bg-[#1f2830]/50'
                }`}
            >
                <div className="size-8 rounded-full bg-[#f5c518]/15 flex items-center justify-center">
                    <Film className="size-4 text-[#f5c518]" />
                </div>
                <span className="text-[12px] font-semibold text-[#f9f8ff]">
                    {isDragging ? 'Video veya sezon klasörünü bırakın' : 'Video veya Klasör Sürükleyin'}
                </span>
                <span className="text-[10px] text-[#959ca3]">
                    Tek video, çoklu seçim veya sezon klasörleri (.mkv, .mp4, .m4v, .mov)
                </span>
                <div className="flex items-center gap-2 mt-0.5">
                    <label className={`px-2.5 py-1 rounded-[8px] bg-[#263038] hover:bg-[#313e48] text-[10.5px] font-semibold text-[#f9f8ff] cursor-pointer ${busy ? 'opacity-50 pointer-events-none' : ''}`}>
                        Dosya Seç
                        <input
                            type="file"
                            multiple
                            accept={VIDEO_EXTRACT_EXTENSIONS.map((e) => `.${e}`).join(',')}
                            onChange={(e) => { handleFileInput(e.target.files); e.target.value = ''; }}
                            className="hidden"
                        />
                    </label>
                    <button
                        type="button"
                        disabled={busy}
                        onClick={() => folderInputRef.current?.click()}
                        className="px-2.5 py-1 rounded-[8px] bg-[#263038] hover:bg-[#313e48] text-[10.5px] font-semibold text-[#f5c518] flex items-center gap-1 cursor-pointer disabled:opacity-50"
                    >
                        <FolderOpen className="size-3" />
                        Klasör Seç
                    </button>
                    <input
                        ref={folderInputRef}
                        type="file"
                        webkitdirectory=""
                        directory=""
                        multiple
                        onChange={(e) => { handleFileInput(e.target.files); e.target.value = ''; }}
                        className="hidden"
                    />
                </div>
            </div>

            {/* Global Source & Edition options */}
            {queue.length > 0 && (
                <div className="grid grid-cols-2 gap-2 text-[10.5px] text-[#d1d5db] shrink-0">
                    <label className="flex flex-col gap-0.5">
                        Ses Kaynağı (Tümü)
                        <select
                            value={selectedAudioSourceId}
                            disabled={busy}
                            onChange={(e) => {
                                manualSourceOverrideRef.current = true;
                                setSelectedAudioSourceId(e.target.value);
                            }}
                            className="w-full rounded-[7px] border border-[#2a343c] bg-[#0e1518] px-2 py-1 text-[#f9f8ff]"
                        >
                            <option value="">Belirtilmedi</option>
                            {audioSources.map((s) => (
                                <option key={s.id} value={String(s.id)}>{s.name}</option>
                            ))}
                        </select>
                    </label>
                    <label className="flex flex-col gap-0.5">
                        Sürüm (Tümü)
                        <input
                            type="text"
                            placeholder="ör. Extended"
                            value={edition}
                            disabled={busy}
                            onChange={(e) => setEdition(e.target.value)}
                            className="w-full rounded-[7px] border border-[#2a343c] bg-[#0e1518] px-2 py-1 text-[#f9f8ff]"
                        />
                    </label>
                </div>
            )}

            {/* Video Queue List */}
            {queue.length > 0 && (
                <div className="flex flex-col gap-1 shrink-0">
                    <div className="flex items-center justify-between text-[10.5px]">
                        <span className="font-semibold text-[#d1d5db]">
                            {processableItems.length === 0 && errorCount > 0 ? (
                                <span className="text-[#f87171]">Hatalı / Yüklenemeyen İçerikler ({errorCount})</span>
                            ) : (
                                <>
                                    Kuyruk ({queue.length} video) {doneCount > 0 ? `• ${doneCount} tamamlandı` : ''}
                                    {errorCount > 0 && <span className="text-[#f87171] ml-1.5">• {errorCount} hatalı</span>}
                                </>
                            )}
                            {preScanning && <span className="text-[#f5c518] ml-1.5">• Taranıyor...</span>}
                        </span>
                        {!busy && (
                            <div className="flex items-center gap-2">
                                {errorCount > 0 && (
                                    <button
                                        type="button"
                                        onClick={() => handleRunBatch(true, queue.filter((x) => x.status === 'error').map((x) => x.id))}
                                        className="text-[#f5c518] hover:underline font-semibold inline-flex items-center gap-1 cursor-pointer"
                                    >
                                        <RotateCcw className="size-3" />
                                        Tekrar Dene ({errorCount})
                                    </button>
                                )}
                                <button
                                    type="button"
                                    onClick={() => {
                                        batchAbortRef.current = true;
                                        clientRef.current?.cancel();
                                        manualSourceOverrideRef.current = false;
                                        setSelectedAudioSourceId('');
                                        setQueue([]);
                                        setActiveItemId(null);
                                    }}
                                    className="text-[#ef4444] hover:underline cursor-pointer"
                                >
                                    Temizle
                                </button>
                            </div>
                        )}
                    </div>

                    <div className="flex flex-col gap-1 max-h-[135px] overflow-y-auto pr-0.5">
                        {queue.map((it) => {
                            const selected = it.id === activeItem?.id;
                            const epLabel = (it.seasonNumber && it.episodeNumber)
                                ? `S${String(it.seasonNumber).padStart(2, '0')}E${String(it.episodeNumber).padStart(2, '0')}`
                                : null;

                            return (
                                <div
                                    key={it.id}
                                    onClick={() => setActiveItemId(it.id)}
                                    className={`flex items-center justify-between gap-2 px-2 py-1.5 rounded-[8px] border text-[10.5px] cursor-pointer transition-colors ${
                                        selected
                                            ? 'border-[#f5c518] bg-[#f5c518]/10'
                                            : it.status === 'error'
                                                ? 'border-[#ef4444]/40 bg-[#ef4444]/5 hover:border-[#ef4444]/70'
                                                : 'border-[#2a343c] bg-[#1f2830]/60 hover:border-[#4b5563]'
                                    }`}
                                >
                                    <div className="min-w-0 flex-1">
                                        <div className="flex items-center gap-1.5">
                                            {epLabel && (
                                                <span className="px-1 py-0.5 rounded bg-[#0e1518] text-[#f5c518] font-mono text-[9.5px] shrink-0">
                                                    {epLabel}
                                                </span>
                                            )}
                                            <span className="text-[#f9f8ff] truncate font-medium" title={it.relativePath}>
                                                {it.file.name}
                                            </span>
                                        </div>
                                        <div className="text-[9.5px] text-[#959ca3] flex items-center gap-1.5 mt-0.5">
                                            <span>{formatBytes(it.file.size)}</span>
                                            {it.status === 'analyzing' && <span className="text-[#f5c518]">• Analiz ediliyor</span>}
                                            {it.status === 'ready' && <span className="text-emerald-400">• Hazır</span>}
                                            {it.status === 'needs_choice' && <span className="text-amber-400">• Seçim gerekli</span>}
                                            {it.status === 'extracting' && <span className="text-[#f5c518]">• Çıkarılıyor</span>}
                                            {it.status === 'uploading' && <span className="text-[#38bdf8]">• Yükleniyor</span>}
                                            {it.status === 'done' && <span className="text-emerald-400">• Tamamlandı</span>}
                                            {it.status === 'error' && <span className="text-[#f87171] truncate">• {it.error}</span>}
                                        </div>
                                    </div>
                                    {!busy && (
                                        <div className="flex items-center gap-1 shrink-0">
                                            {it.status === 'error' && (
                                                <button
                                                    type="button"
                                                    onClick={(e) => {
                                                        e.stopPropagation();
                                                        handleRunBatch(true, [it.id]);
                                                    }}
                                                    className="text-[#f5c518] hover:text-[#fde047] p-0.5 cursor-pointer"
                                                    title="Tekrar Dene"
                                                >
                                                    <RotateCcw className="size-3.5" />
                                                </button>
                                            )}
                                            <button
                                                type="button"
                                                onClick={(e) => {
                                                    e.stopPropagation();
                                                    setQueue((prev) => prev.filter((x) => x.id !== it.id));
                                                }}
                                                className="text-[#959ca3] hover:text-[#ef4444] p-0.5 cursor-pointer"
                                                title="Kuyruktan çıkar"
                                            >
                                                <Trash2 className="size-3.5" />
                                            </button>
                                        </div>
                                    )}
                                </div>
                            );
                        })}
                    </div>
                </div>
            )}

            {/* Active Item Inspector */}
            {activeItem && activeItem.analysis && (
                <div className="flex flex-col gap-2 border-t border-[#2a343c] pt-2 shrink-0">
                    <div className="bg-[#0e1518]/60 border border-[#2a343c] rounded-[9px] px-2.5 py-1.5 text-[10px] flex flex-wrap items-center justify-between gap-2 text-[#d1d5db]">
                        <div className="flex flex-wrap items-center gap-x-2.5 gap-y-0.5">
                            <span className="font-bold text-[#f5c518]">{activeItem.analysis.container}</span>
                            {activeItem.analysis.video?.width > 0 && (
                                <span>{activeItem.analysis.video.width}x{activeItem.analysis.video.height}</span>
                            )}
                            {activeItem.analysis.durationSec > 0 && <span>{formatDuration(activeItem.analysis.durationSec)}</span>}
                        </div>
                        <select
                            value={activeItem.fpsOverride || activeItem.analysis.video?.fps || '23.976 FPS'}
                            disabled={busy}
                            onChange={(e) => updateItem(activeItem.id, { fpsOverride: e.target.value })}
                            className="rounded-[6px] border border-[#2a343c] bg-[#0e1518] px-1.5 py-0.5 text-[10px] font-semibold text-[#f5c518]"
                            title="Tespit edilen FPS (gerekirse değiştirebilirsiniz)"
                        >
                            {['23.976 FPS', '24 FPS', '25 FPS', '29.97 FPS', '30 FPS', '50 FPS', '59.94 FPS', '60 FPS'].map((f) => (
                                <option key={f} value={f}>{f}</option>
                            ))}
                            {activeItem.analysis.video?.fps &&
                                !['23.976 FPS', '24 FPS', '25 FPS', '29.97 FPS', '30 FPS', '50 FPS', '59.94 FPS', '60 FPS'].includes(activeItem.analysis.video.fps) && (
                                    <option value={activeItem.analysis.video.fps}>{activeItem.analysis.video.fps}</option>
                                )}
                        </select>
                    </div>

                    {isSeries && (
                        <div className="grid grid-cols-2 gap-2 text-[10.5px] text-[#d1d5db]">
                            <label className="flex flex-col gap-0.5">
                                Sezon
                                <input
                                    type="number"
                                    min="1"
                                    max="65535"
                                    value={activeItem.seasonNumber}
                                    disabled={busy}
                                    onChange={(e) => handleUpdateEpisodeField(activeItem.id, 'seasonNumber', e.target.value)}
                                    className="w-full rounded-[7px] border border-[#2a343c] bg-[#0e1518] px-2 py-1 text-[#f9f8ff]"
                                />
                            </label>
                            <label className="flex flex-col gap-0.5">
                                Bölüm
                                <input
                                    type="number"
                                    min="1"
                                    max="65535"
                                    value={activeItem.episodeNumber}
                                    disabled={busy}
                                    onChange={(e) => handleUpdateEpisodeField(activeItem.id, 'episodeNumber', e.target.value)}
                                    className="w-full rounded-[7px] border border-[#2a343c] bg-[#0e1518] px-2 py-1 text-[#f9f8ff]"
                                />
                            </label>
                        </div>
                    )}

                    {/* Audio Tracks */}
                    <div className="flex flex-col gap-1">
                        <div className="flex items-center justify-between text-[10.5px]">
                            <span className="font-semibold text-[#f9f8ff] flex items-center gap-1">
                                <Volume2 className="size-3.5 text-[#f5c518]" />
                                Ses ({activeItem.analysis.audioTracks.length})
                            </span>
                            {activeItem.audioHintStatus === 'multiple_turkish' && !activeItem.selectedAudioNum && (
                                <span className="text-[10px] text-amber-300">Türkçe ses seçin</span>
                            )}
                            {activeItem.audioHintStatus === 'manual_required' && !activeItem.selectedAudioNum && (
                                <span className="text-[10px] text-amber-300">Manuel ses seçin</span>
                            )}
                        </div>
                        <div className="flex flex-col gap-1 max-h-[115px] overflow-y-auto pr-0.5">
                            {activeItem.analysis.audioTracks.map((t) => {
                                const isTr = isTurkishLanguage(t.language, t.name);
                                const checked = activeItem.selectedAudioNum === t.trackNumber;
                                return (
                                    <button
                                        key={t.trackNumber}
                                        type="button"
                                        disabled={busy}
                                        onClick={() => handleSelectAudio(activeItem.id, t.trackNumber)}
                                        className={`text-left rounded-[8px] border px-2 py-1 text-[10px] cursor-pointer ${
                                            checked ? 'border-[#f5c518] bg-[#f5c518]/10' : 'border-[#2a343c] bg-[#1f2830]/60'
                                        }`}
                                    >
                                        <div className="flex items-center justify-between gap-1">
                                            <span className="flex items-center gap-1 min-w-0">
                                                <span className={`px-1 py-0.5 rounded text-[9px] font-bold ${isTr ? 'bg-emerald-500/20 text-emerald-300' : 'bg-[#2a343c] text-[#d1d5db]'}`}>
                                                    {formatLanguageBadge(t.language)}
                                                </span>
                                                <span className="font-semibold text-[#f9f8ff] truncate">{t.codec} • {t.channels}</span>
                                            </span>
                                            <span className="text-[#959ca3] shrink-0">{t.bitrate} • .{t.ext}</span>
                                        </div>
                                    </button>
                                );
                            })}
                        </div>
                    </div>

                    {/* Subtitle Tracks */}
                    {activeItem.analysis.subtitleTracks.length > 0 && (
                        <div className="flex flex-col gap-1">
                            <span className="font-semibold text-[10.5px] text-[#f9f8ff] flex items-center gap-1">
                                <Subtitles className="size-3.5 text-[#38bdf8]" />
                                Altyazılar ({activeItem.analysis.subtitleTracks.length})
                            </span>
                            <div className="flex flex-col gap-1 max-h-[115px] overflow-y-auto pr-0.5">
                                {activeItem.analysis.subtitleTracks.map((sub) => {
                                    const isTr = isTurkishLanguage(sub.language, sub.name);
                                    const mode = activeItem.subtitleChoices.get(sub.trackNumber) || '';
                                    return (
                                        <div key={sub.trackNumber} className={`rounded-[8px] border px-2 py-1 text-[10px] ${mode ? 'border-[#38bdf8]/60 bg-[#38bdf8]/5' : 'border-[#2a343c] bg-[#1f2830]/40'}`}>
                                            <div className="flex items-center justify-between gap-1.5">
                                                <span className="flex items-center gap-1 min-w-0">
                                                    <span className={`px-1 py-0.5 rounded text-[9px] font-bold ${isTr ? 'bg-emerald-500/20 text-emerald-300' : 'bg-[#2a343c] text-[#d1d5db]'}`}>
                                                        {formatLanguageBadge(sub.language)}
                                                    </span>
                                                    <span className="text-[#f9f8ff] uppercase">.{sub.format}</span>
                                                    {sub.name && <span className="text-[#959ca3] truncate">{sub.name}</span>}
                                                </span>
                                                {sub.supported ? (
                                                    <select
                                                        value={mode}
                                                        disabled={busy}
                                                        onChange={(e) => handleSubtitleModeChange(activeItem.id, sub.trackNumber, e.target.value)}
                                                        className="rounded-[6px] border border-[#2a343c] bg-[#0e1518] px-1.5 py-0.5 text-[9.5px] text-[#f9f8ff]"
                                                    >
                                                        <option value="">Atla</option>
                                                        <option value="full">Full</option>
                                                        <option value="forced">Forced</option>
                                                    </select>
                                                ) : (
                                                    <span className="text-[9px] text-amber-400">Görsel</span>
                                                )}
                                            </div>
                                        </div>
                                    );
                                })}
                            </div>
                        </div>
                    )}

                    {/* Filename Preview */}
                    {previewAudioFileName && (
                        <div className="bg-[#0e1518]/70 border border-[#2a343c] rounded-[9px] p-2 flex flex-col gap-0.5 text-[9.5px]">
                            <span className="font-semibold text-[#d1d5db] flex items-center gap-1">
                                <FileAudio className="size-3 text-[#f5c518]" />
                                Standart İsim Önizleme:
                            </span>
                            <p className="text-[#f5c518] font-mono break-all">{previewAudioFileName}</p>
                            {previewSubtitleNames.map((s) => (
                                <p key={s.trackNumber} className="text-[#38bdf8] font-mono break-all">{s.fileName}</p>
                            ))}
                        </div>
                    )}
                </div>
            )}

            {/* Progress Bars */}
            {batchRunning && (
                <div className="flex flex-col gap-1.5 bg-[#0e1518]/70 border border-[#2a343c] rounded-[11px] p-2.5 shrink-0">
                    <div className="flex items-center justify-between text-[10.5px] gap-2">
                        <span className="text-[#d1d5db] truncate flex items-center gap-1.5">
                            <Loader2 className="size-3.5 animate-spin text-[#f5c518] shrink-0" />
                            {currentStageLabel || 'İşleniyor...'}
                        </span>
                        <span className="font-bold text-[#f5c518] shrink-0">
                            %{uploadingTracks ? uploadStats.percentLabel : extractProgress.percent}
                        </span>
                    </div>
                    <div className="w-full h-1.5 bg-[#1f2830] rounded-full overflow-hidden">
                        <div
                            className="h-full bg-[#f5c518] transition-all"
                            style={{ width: `${uploadingTracks ? Math.min(100, uploadProgress) : extractProgress.percent}%` }}
                        />
                    </div>
                    <div className="flex items-center justify-between text-[9.5px] text-[#959ca3]">
                        <span>
                            {uploadingTracks && uploadStats.totalMB > 0
                                ? `${uploadStats.loadedMB.toFixed(1)} / ${uploadStats.totalMB.toFixed(1)} MB`
                                : `${formatBytes(extractProgress.processedBytes)} / ${formatBytes(extractProgress.totalBytes)}`}
                        </span>
                        {uploadingTracks && uploadStats.speedText && (
                            <span className="text-[#f5c518]">{uploadStats.speedText} {uploadStats.etaText ? `• ~${uploadStats.etaText}` : ''}</span>
                        )}
                    </div>
                </div>
            )}

            <label className="flex items-center gap-2 text-[10.5px] text-[#d1d5db] bg-[#1f2830]/50 border border-[#2a343c] rounded-[9px] px-2.5 py-1.5 cursor-pointer select-none shrink-0">
                <input
                    type="checkbox"
                    checked={alsoDownloadZip}
                    disabled={busy}
                    onChange={(e) => setAlsoDownloadZip(e.target.checked)}
                    className="rounded border-[#2a343c] bg-[#0e1518] accent-[#f5c518]"
                />
                <span>Çıkarırken bilgisayara ZIP olarak da indir</span>
            </label>

            {/* Start / Cancel Batch */}
            {queue.length > 0 && (
                <div className="flex flex-col gap-2 mt-auto pt-1 shrink-0">
                    <div className="flex items-center gap-1.5">
                        {!busy && !preScanning && processableItems.length === 0 && errorCount > 0 ? (
                            <button
                                type="button"
                                onClick={() => handleRunBatch(true, queue.filter((x) => x.status === 'error').map((x) => x.id))}
                                className="flex-1 bg-[#ef4444]/15 hover:bg-[#ef4444]/25 border border-[#ef4444]/40 text-[#fca5a5] font-bold text-[12px] py-2.5 rounded-[12px] flex items-center justify-center gap-1.5 cursor-pointer"
                            >
                                <RotateCcw className="size-4" />
                                Hatalı İçerikleri Tekrar Dene ({errorCount})
                            </button>
                        ) : (
                        <button
                            type="button"
                            disabled={busy || preScanning || processableItems.length === 0}
                            onClick={() => handleRunBatch(true)}
                            className="flex-1 bg-[#f5c518] hover:brightness-105 disabled:opacity-50 text-[#0e1518] font-bold text-[12px] py-2.5 rounded-[12px] flex items-center justify-center gap-1.5 cursor-pointer"
                        >
                            {batchRunning ? (
                                <>
                                    <Loader2 className="size-4 animate-spin" />
                                    İşleniyor ({doneCount}/{queue.length})...
                                </>
                            ) : preScanning ? (
                                <>
                                    <Loader2 className="size-4 animate-spin" />
                                    Videolar Taranıyor...
                                </>
                            ) : (
                                <>
                                    <Play className="size-4" />
                                    {processableItems.length > 1
                                        ? `Tümünü Çıkar ve Yükle (${readyCount}/${processableItems.length})`
                                        : 'Çıkar ve Yükle'}
                                </>
                            )}
                        </button>
                        )}
                        {!busy && (
                            <button
                                type="button"
                                disabled={preScanning || processableItems.length === 0}
                                onClick={() => handleRunBatch(false)}
                                title="Sunucuya yüklemeden yalnızca çıkarıp ZIP olarak bilgisayara indirir"
                                className="bg-[#1f2830] hover:bg-[#263038] disabled:opacity-50 border border-[#2a343c] text-[#f9f8ff] font-semibold text-[11px] px-2.5 py-2.5 rounded-[12px] shrink-0 cursor-pointer"
                            >
                                Sadece ZIP
                            </button>
                        )}
                    {busy && (
                        <button
                            type="button"
                            onClick={handleCancelAll}
                            className="bg-[#ef4444]/15 hover:bg-[#ef4444]/25 border border-[#ef4444]/40 text-[#f87171] font-bold text-[12px] px-3 py-2.5 rounded-[12px] flex items-center gap-1 cursor-pointer shrink-0"
                        >
                            <X className="size-4" />
                            İptal
                        </button>
                    )}
                    </div>
                </div>
            )}
        </div>
    );
}
