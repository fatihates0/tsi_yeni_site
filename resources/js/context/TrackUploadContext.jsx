import React, { createContext, useCallback, useContext, useRef, useState } from 'react';
import { useApp } from './AppContext';
import { api } from '../lib/api';

const CHUNK_SIZE = 25 * 1024 * 1024;
const TrackUploadContext = createContext(null);

function normalizeReleaseStem(fileName) {
    const dotIndex = String(fileName || '').lastIndexOf('.');
    const base = dotIndex > 0 ? fileName.slice(0, dotIndex) : String(fileName || '');
    return base
        .toLowerCase()
        .replace(/(?:^|[._\-\s])forced(?=[._\-\s]|$)/gi, '')
        .replace(/[^a-z0-9]+/g, '');
}

export function TrackUploadProvider({ children }) {
    const { notify } = useApp();
    const [uploading, setUploading] = useState(false);
    const [minimized, setMinimized] = useState(false);
    const [targetMedia, setTargetMedia] = useState(null); // { id, title }
    const [progress, setProgress] = useState(0);
    const [stats, setStats] = useState({ percentLabel: '0.0', loadedMB: 0, totalMB: 0, speedText: '', etaText: '' });
    const [statusText, setStatusText] = useState('');
    const [lastCompleted, setLastCompleted] = useState(null);

    const abortRef = useRef(null);
    const activeUploadIdRef = useRef(null);
    const activeMediaIdRef = useRef(null);
    const uploadingRef = useRef(false);

    const startUpload = useCallback(async ({ media, files, options, subtitleExtensions, onFileCompleted }) => {
        if (!media || !files?.length || uploadingRef.current) return false;
        uploadingRef.current = true;

        const applyProgress = (p) => {
            if (typeof p === 'number') {
                setProgress(p);
                setStats((prev) => ({ ...prev, percentLabel: p.toFixed(1) }));
                return;
            }
            setProgress(p.percent);
            setStats({
                percentLabel: p.percentLabel,
                loadedMB: p.loaded / (1024 * 1024),
                totalMB: p.total / (1024 * 1024),
                speedText: p.speedText,
                etaText: p.etaText,
            });
        };

        const controller = new AbortController();
        abortRef.current = controller;
        activeUploadIdRef.current = null;
        activeMediaIdRef.current = media.id;

        setTargetMedia({ id: media.id, title: media.title });
        setUploading(true);
        setMinimized(false);
        setProgress(0);
        setStats({ percentLabel: '0.0', loadedMB: 0, totalMB: 0, speedText: '', etaText: '' });
        setStatusText('');

        let succeeded = false;
        let currentFile = null;
        let currentStage = '';
        try {
            let audioCount = 0;
            const batchTrackByStem = new Map();
            const orderedFiles = [
                ...files.filter((f) => !subtitleExtensions.includes(f.name.split('.').pop().toLowerCase())),
                ...files.filter((f) => subtitleExtensions.includes(f.name.split('.').pop().toLowerCase())),
            ];
            for (let i = 0; i < orderedFiles.length; i++) {
                if (controller.signal.aborted) break;
                const file = orderedFiles[i];
                currentFile = file;
                const prefix = orderedFiles.length > 1 ? `[${i + 1}/${orderedFiles.length}] ` : '';
                const extension = file.name.split('.').pop().toLowerCase();

                try {
                if (subtitleExtensions.includes(extension)) {
                    currentStage = 'Altyazı yükleme';
                    setProgress(0);
                    setStats({ percentLabel: '0.0', loadedMB: 0, totalMB: file.size / (1024 * 1024), speedText: '', etaText: '' });
                    setStatusText(`${prefix}${file.name}`);
                    const formData = new FormData();
                    formData.append('file', file);
                    if (options.season_number) formData.append('season_number', options.season_number);
                    if (options.episode_number) formData.append('episode_number', options.episode_number);
                    const matchedBatchTrackId = batchTrackByStem.get(normalizeReleaseStem(file.name));
                    if (matchedBatchTrackId) formData.append('audio_track_id', String(matchedBatchTrackId));

                    const res = await api.upload(`/admin/media/${media.id}/subtitles`, formData, applyProgress, file.size, controller.signal);
                    succeeded = true;
                    onFileCompleted?.(file);
                    setLastCompleted({ mediaId: media.id, title: media.title, ts: Date.now() });
                    notify(res.message);
                    continue;
                }

                currentStage = 'Yükleme izni (presign)';
                const presign = await api.post(`/admin/media/${media.id}/tracks/presign`, {
                    file_name: file.name,
                });

                if (presign.mode === 'gateway_direct') {
                    currentStage = 'Gateway doğrudan yükleme';
                    setProgress(0);
                    setStats({ percentLabel: '0.0', loadedMB: 0, totalMB: file.size / (1024 * 1024), speedText: '', etaText: '' });
                    setStatusText(`${prefix}${file.name}`);
                    await api.putToUrl(presign.upload_url, file, applyProgress, controller.signal);

                    currentStage = 'Gateway analiz tamamlama';
                    setStatusText('Gateway sunucusunda analiz başlatılıyor');
                    const completePayload = {
                        path: presign.path,
                        file_name: file.name,
                        file_size_bytes: file.size,
                        gateway_server_id: presign.gateway_server_id,
                    };
                    if (options.fps?.trim()) completePayload.fps = options.fps.trim();
                    if (options.source_release?.trim()) completePayload.source_release = options.source_release.trim();
                    if (options.season_number) completePayload.season_number = Number(options.season_number);
                    if (options.episode_number) completePayload.episode_number = Number(options.episode_number);
                    if (options.delay_enabled && Number(options.download_delay_days) > 0) {
                        completePayload.download_delay_days = Number(options.download_delay_days);
                    }

                    const completeRes = await api.post(`/admin/media/${media.id}/tracks/complete`, completePayload);
                    const stem = normalizeReleaseStem(file.name);
                    if (stem && completeRes?.data?.id) {
                        batchTrackByStem.set(stem, completeRes.data.id);
                    }
                    audioCount++;
                    onFileCompleted?.(file);
                    setLastCompleted({ mediaId: media.id, title: media.title, ts: Date.now() });
                    window.dispatchEvent(new Event('tsi:probes-updated'));
                } else {
                    currentStage = 'Parçalı yükleme (chunk)';
                    const uploadId = `${Date.now()}_${Math.random().toString(36).slice(2, 12)}`;
                    activeUploadIdRef.current = uploadId;
                    const totalChunks = Math.max(1, Math.ceil(file.size / CHUNK_SIZE));

                    setProgress(0);
                    setStats({ percentLabel: '0.0', loadedMB: 0, totalMB: file.size / (1024 * 1024), speedText: '', etaText: '' });

                    let completedBytes = 0;
                    for (let chunkIndex = 0; chunkIndex < totalChunks; chunkIndex++) {
                        if (controller.signal.aborted) break;
                        const start = chunkIndex * CHUNK_SIZE;
                        const end = Math.min(file.size, start + CHUNK_SIZE);
                        const blob = file.slice(start, end);
                        const chunkSize = end - start;

                        setStatusText(`${prefix}${file.name} (${chunkIndex + 1}/${totalChunks})`);

                        const fd = new FormData();
                        fd.append('upload_id', uploadId);
                        fd.append('chunk_index', String(chunkIndex));
                        fd.append('total_chunks', String(totalChunks));
                        fd.append('file_name', file.name);
                        fd.append('chunk', blob, `${file.name}.part${chunkIndex}`);

                        await api.upload(
                            `/admin/media/${media.id}/tracks/chunk`,
                            fd,
                            (p) => {
                                const totalLoaded = completedBytes + (p.loaded || 0);
                                const rawPct = file.size > 0 ? Math.min(100, (totalLoaded / file.size) * 100) : 0;
                                setProgress(rawPct);
                                setStats({
                                    percentLabel: rawPct > 0 && rawPct < 1 ? rawPct.toFixed(2) : rawPct.toFixed(1),
                                    loadedMB: totalLoaded / (1024 * 1024),
                                    totalMB: file.size / (1024 * 1024),
                                    speedText: p.speedText || '',
                                    etaText: p.speedBps > 0
                                        ? (() => {
                                            const s = Math.round((file.size - totalLoaded) / p.speedBps);
                                            if (s >= 3600) return `${Math.floor(s / 3600)} sa ${Math.floor((s % 3600) / 60)} dk`;
                                            if (s >= 60) return `${Math.floor(s / 60)} dk ${s % 60} sn`;
                                            return s > 0 ? `${s} sn` : '';
                                        })()
                                        : '',
                                });
                            },
                            chunkSize,
                            controller.signal
                        );
                        completedBytes += chunkSize;
                    }

                    if (controller.signal.aborted) break;

                    currentStage = 'Parçaları birleştirme (finish)';
                    setStatusText(`${prefix}${file.name}`);
                    const finishPayload = {
                        upload_id: uploadId,
                        file_name: file.name,
                        file_size_bytes: file.size,
                    };
                    if (presign.gateway_server_id) finishPayload.gateway_server_id = presign.gateway_server_id;
                    if (options.fps?.trim()) finishPayload.fps = options.fps.trim();
                    if (options.source_release?.trim()) finishPayload.source_release = options.source_release.trim();
                    if (options.season_number) finishPayload.season_number = Number(options.season_number);
                    if (options.episode_number) finishPayload.episode_number = Number(options.episode_number);
                    if (options.delay_enabled && Number(options.download_delay_days) > 0) {
                        finishPayload.download_delay_days = Number(options.download_delay_days);
                    }

                    const finishRes = await api.post(`/admin/media/${media.id}/tracks/chunk/finish`, finishPayload);
                    const stem = normalizeReleaseStem(file.name);
                    if (stem && finishRes?.data?.id) {
                        batchTrackByStem.set(stem, finishRes.data.id);
                    }
                    activeUploadIdRef.current = null;
                    audioCount++;
                    onFileCompleted?.(file);
                    setLastCompleted({ mediaId: media.id, title: media.title, ts: Date.now() });
                    window.dispatchEvent(new Event('tsi:probes-updated'));
                }
                } catch (fileErr) {
                    if (fileErr?.name === 'AbortError' || controller.signal.aborted) {
                        throw fileErr;
                    }
                    const msg = fileErr?.message || 'Dosya yüklenirken beklenmeyen bir hata oluştu.';
                    notify(`${file.name}: ${msg}`, 'error', {
                        ...(fileErr?.meta || {}),
                        fileName: file.name,
                        fileSize: file.size,
                        mediaId: media.id,
                        mediaTitle: media.title,
                        stage: currentStage || undefined,
                    });
                } finally {
                    activeUploadIdRef.current = null;
                }
            }

            if (audioCount > 0) {
                succeeded = true;
                notify(
                    audioCount > 1
                        ? `${audioCount} ses sürümü eklendi.`
                        : 'Ses sürümü eklendi.'
                );
            }
        } catch (err) {
            if (err?.name === 'AbortError') {
                notify('Yükleme iptal edildi.');
            } else {
                const msg = err?.message || 'Dosya yüklenirken beklenmeyen bir hata oluştu.';
                const displayMsg = currentFile?.name ? `${currentFile.name}: ${msg}` : msg;
                notify(displayMsg, 'error', {
                    ...(err?.meta || {}),
                    fileName: currentFile?.name || err?.meta?.fileName,
                    fileSize: currentFile?.size ?? err?.meta?.fileSize,
                    mediaId: media.id,
                    mediaTitle: media.title,
                    stage: currentStage || undefined,
                });
            }
        } finally {
            uploadingRef.current = false;
            abortRef.current = null;
            activeUploadIdRef.current = null;
            activeMediaIdRef.current = null;
            setUploading(false);
            setMinimized(false);
            setProgress(0);
            setStats({ percentLabel: '0.0', loadedMB: 0, totalMB: 0, speedText: '', etaText: '' });
            setStatusText('');
        }

        return succeeded;
    }, [notify]);

    const cancelUpload = useCallback(() => {
        const uploadId = activeUploadIdRef.current;
        const mediaId = activeMediaIdRef.current;
        abortRef.current?.abort();
        if (uploadId && mediaId) {
            api.delete(`/admin/media/${mediaId}/tracks/chunk/${uploadId}`).catch(() => {});
        }
    }, []);

    return (
        <TrackUploadContext.Provider
            value={{
                uploading,
                minimized,
                setMinimized,
                targetMedia,
                progress,
                stats,
                statusText,
                lastCompleted,
                startUpload,
                cancelUpload,
            }}
        >
            {children}
        </TrackUploadContext.Provider>
    );
}

export function useTrackUpload() {
    return useContext(TrackUploadContext);
}
