import React, { useCallback, useEffect, useState } from 'react';
import { Loader2, RotateCcw, Square, Trash2 } from 'lucide-react';
import { useTrackUpload } from '../../context/TrackUploadContext';
import { usePolling } from '../../lib/usePolling';
import AdminLayout from './AdminLayout';
import Pagination from '../../components/Pagination';
import { api } from '../../lib/api';
import { useApp } from '../../context/AppContext';
import { usePermission } from '../../hooks/usePermission';
import { usePageParam } from '../../hooks/usePageParam';

const PER_PAGE = 10;

export default function AdminJobsPage() {
    const { notify } = useApp();
    const { hasPermission } = usePermission();
    const [jobs, setJobs] = useState([]);
    const [meta, setMeta] = useState({ current_page: 1, last_page: 1, per_page: PER_PAGE, total: 0 });
    const { uploading, targetMedia, statusText, stats } = useTrackUpload();
    const [busyId, setBusyId] = useState(null);
    const [now, setNow] = useState(() => Date.now());
    const [page, setPage] = usePageParam();

    const loadJobs = useCallback(async () => {
        try {
            const params = new URLSearchParams({
                page: String(page),
                per_page: String(PER_PAGE),
            });
            const res = await api.get(`/admin/jobs?${params.toString()}`);
            setJobs(res.data || []);
            if (res.meta) {
                setMeta(res.meta);
            }
        } catch {
            // ignore transient polling errors
        }
    }, [page]);

    useEffect(() => {
        loadJobs();
    }, [loadJobs]);

    const hasActive = jobs.some((job) => ['queued', 'processing'].includes(job.status));

    usePolling(loadJobs, hasActive ? 2000 : 5000);

    useEffect(() => {
        if (!hasActive) return;
        setNow(Date.now());
        const timer = setInterval(() => setNow(Date.now()), 1000);
        return () => clearInterval(timer);
    }, [hasActive]);

    const handleRetry = async (id) => {
        setBusyId(id);
        try {
            const res = await api.post(`/admin/jobs/${id}/retry`);
            notify(res.message);
            await loadJobs();
        } catch (error) {
            notify(error.message, 'error');
        } finally {
            setBusyId(null);
        }
    };

    const formatTime = (timestamp) => (timestamp ? new Date(timestamp).toLocaleString('tr-TR') : '—');
    const formatElapsed = (start, currentNow = now) => {
        if (!start) return '0 dk 00 sn';
        const totalSec = Math.max(0, Math.floor((currentNow - new Date(start).getTime()) / 1000));
        const mins = Math.floor(totalSec / 60);
        const secs = totalSec % 60;
        return `${mins} dk ${String(secs).padStart(2, '0')} sn`;
    };
    const waitTime = (start, end = now) => formatElapsed(start, end);

    const handleStop = async (job) => {
        setBusyId(job.id);
        try {
            const res = await api.post(`/admin/jobs/${job.id}/stop`);
            setJobs((prev) => prev.map((j) => (j.id === job.id ? res.data : j)));
            notify(res.message || 'İşlem durduruldu.');
        } catch (err) {
            notify(err.message || 'İşlem durdurulamadı.', 'error');
        } finally {
            setBusyId(null);
        }
    };

    const handleDelete = async (job) => {
        if (!window.confirm(`"${job.output_file || job.source_file}" işini ve varsa dönüştürülmüş çıktısını silmek istiyor musunuz?`)) {
            return;
        }
        setBusyId(job.id);
        try {
            const res = await api.delete(`/admin/jobs/${job.id}`);
            notify(res.message || 'İş silindi.');
            await loadJobs();
        } catch (err) {
            notify(err.message || 'İş silinemedi.', 'error');
        } finally {
            setBusyId(null);
        }
    };

    const statusBadge = (job) => {
        if (job.status === 'completed') {
            return { text: 'Tamamlandı (%100)', cls: 'bg-emerald-500/20 text-emerald-400' };
        }
        if (job.status === 'failed') {
            return {
                text: job.stage === 'Durduruldu' ? 'Durduruldu' : 'Hata',
                cls: 'bg-red-500/20 text-red-400',
            };
        }
        if (job.status === 'queued') {
            return { text: 'Kuyrukta', cls: 'bg-[#2a343c] text-[#d1d5db]' };
        }
        return { text: `İşleniyor (%${job.progress})`, cls: 'bg-[#f5c518]/20 text-[#f5c518]' };
    };

    return (
        <AdminLayout
            title="FFmpeg İşleri"
            subtitle="Ses dönüştürme işleri ve durumları"
        >
            {uploading && (
                <div className="bg-[#161e24] border border-[#2a343c] p-4 rounded-[16px] text-[13px] text-[#f9f8ff]">
                    {targetMedia?.title} • {statusText} • %{stats.percentLabel}
                </div>
            )}
            <h2 className="font-semibold text-[#f9f8ff]">FFmpeg dönüştürmeleri</h2>
            <div className="flex flex-col gap-3">
                {jobs.length === 0 && (
                    <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-8 text-center text-[#959ca3] text-[13px]">
                        Kayıtlı dönüştürme işi bulunmuyor.
                    </div>
                )}
                {jobs.map((job) => {
                    const badge = statusBadge(job);
                    const isActive = job.status === 'queued' || job.status === 'processing';
                    const isBusy = busyId === job.id;

                    return (
                        <div
                            key={job.id}
                            className={`bg-[#161e24] border border-[#2a343c] rounded-[18px] p-5 flex flex-col gap-3 transition-opacity ${isBusy ? 'opacity-60' : ''}`}
                        >
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <div className="min-w-0">
                                    <p className="font-semibold text-[15px] text-[#f9f8ff] flex items-center gap-2 flex-wrap">
                                        <span>
                                            {job.source_file} → {job.target_codec} {job.channels} ({job.bitrate})
                                        </span>
                                        {job.queue_name && (
                                            <span className={`text-[10px] font-bold px-2 py-0.5 rounded-[6px] ${
                                                job.queue_name === 'admin_convert'
                                                    ? 'bg-[#f5c518]/20 text-[#f5c518]'
                                                    : 'bg-[#2a343c] text-[#d1d5db]'
                                            }`}>
                                                {job.queue_name}
                                            </span>
                                        )}
                                    </p>
                                    <p className="text-[12px] text-[#959ca3]">
                                        İsteyen: {job.user?.name || 'Misafir'} • FPS: {job.fps_sync} • Çıktı: {job.output_file}
                                        {job.stage ? ' • ' + job.stage : ''}
                                    </p>
                                    <p className="text-[12px] text-[#959ca3]">
                                        Son güncelleme {formatTime(job.updated_at)}
                                        {job.status === 'queued' && ' • Bekliyor: ' + waitTime(job.updated_at)}
                                    </p>
                                </div>
                                <div className="flex items-center gap-2 shrink-0">
                                    <span className={`px-3 py-1 rounded-[10px] text-[12px] font-bold ${badge.cls}`}>
                                        {badge.text}
                                    </span>
                                    {job.status === 'failed' && hasPermission('jobs.retry') && (
                                        <button type="button" disabled={isBusy} onClick={() => handleRetry(job.id)}
                                            className="inline-flex items-center gap-1.5 bg-[#263038] text-[#f9f8ff] px-3 py-1 rounded-[10px] text-[12px] cursor-pointer disabled:opacity-50">
                                            <RotateCcw className="size-3" /> Tekrar dene
                                        </button>
                                    )}
                                    {isActive && hasPermission('jobs.stop') && (
                                        <button
                                            type="button"
                                            disabled={isBusy}
                                            onClick={() => handleStop(job)}
                                            className="inline-flex items-center gap-1.5 bg-amber-500/15 hover:bg-amber-500/25 border border-amber-500/30 text-amber-300 px-3 py-1 rounded-[10px] text-[12px] font-semibold cursor-pointer disabled:opacity-50 transition-colors"
                                        >
                                            {isBusy ? <Loader2 className="size-3.5 animate-spin" /> : <Square className="size-3" />}
                                            <span>Durdur</span>
                                        </button>
                                    )}
                                    {hasPermission('jobs.delete') && (
                                        <button
                                            type="button"
                                            disabled={isBusy}
                                            onClick={() => handleDelete(job)}
                                            className="inline-flex items-center gap-1.5 bg-red-500/15 hover:bg-red-500/25 border border-red-500/30 text-red-300 px-3 py-1 rounded-[10px] text-[12px] font-semibold cursor-pointer disabled:opacity-50 transition-colors"
                                        >
                                            {isBusy ? <Loader2 className="size-3.5 animate-spin" /> : <Trash2 className="size-3.5" />}
                                            <span>Sil</span>
                                        </button>
                                    )}
                                </div>
                            </div>
                            {job.error_message && (
                                <p className="text-[12px] text-red-300/90">{job.error_message}</p>
                            )}
                            {job.ffmpeg_command && (
                                <code className="bg-[#0e1518] border border-[#2a343c] rounded-[10px] px-3.5 py-2 text-[12px] text-[#d1d5db] break-all">
                                    {job.ffmpeg_command}
                                </code>
                            )}
                            <div className="bg-[#263038] h-[6px] rounded-[3px] w-full overflow-hidden">
                                <div
                                    className={`h-full rounded-[3px] transition-all ${job.status === 'failed' ? 'bg-red-500/70' : 'bg-[#f5c518]'}`}
                                    style={{ width: `${job.progress}%` }}
                                />
                            </div>
                        </div>
                    );
                })}
            </div>
            <Pagination
                currentPage={meta.current_page}
                lastPage={meta.last_page}
                onPageChange={setPage}
            />
        </AdminLayout>
    );
}
