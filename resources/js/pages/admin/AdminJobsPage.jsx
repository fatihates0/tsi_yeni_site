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
    const [activeTab, setActiveTab] = useState('user');
    const [selectedIds, setSelectedIds] = useState([]);
    const [bulkDeleting, setBulkDeleting] = useState(false);
    const [meta, setMeta] = useState({ current_page: 1, last_page: 1, per_page: PER_PAGE, total: 0, user_count: 0, subtitle_count: 0, admin_count: 0 });
    const { uploading, targetMedia, statusText, stats } = useTrackUpload();
    const [busyId, setBusyId] = useState(null);
    const [now, setNow] = useState(() => Date.now());
    const [page, setPage] = usePageParam();

    const loadJobs = useCallback(async () => {
        try {
            const params = new URLSearchParams({
                page: String(page),
                per_page: String(PER_PAGE),
                scope: activeTab,
            });
            const res = await api.get(`/admin/jobs?${params.toString()}`);
            const nextJobs = res.data || [];
            setJobs(nextJobs);
            setSelectedIds((prev) => prev.filter((id) => nextJobs.some((j) => j.id === id)));
            if (res.meta) {
                setMeta(res.meta);
            }
        } catch {
            // ignore transient polling errors
        }
    }, [page, activeTab]);

    const handleTabChange = (nextTab) => {
        if (nextTab === activeTab) return;
        setActiveTab(nextTab);
        setSelectedIds([]);
        setPage(1);
    };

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
        const confirmMsg = activeTab === 'subtitle'
            ? `"${job.output_file || job.source_file}" altyazı dönüştürme işini ve varsa çıktısını silmek istiyor musunuz?`
            : job.replace_track
              ? `"${job.source_file}" yönetici dönüştürme kaydını silmek istiyor musunuz? (Aktif ses dosyası korunur.)`
              : `"${job.output_file || job.source_file}" işini ve varsa dönüştürülmüş çıktısını silmek istiyor musunuz?`;
        if (!window.confirm(confirmMsg)) {
            return;
        }
        setBusyId(job.id);
        try {
            const endpoint = activeTab === 'subtitle' ? `/admin/subtitle-jobs/${job.id}` : `/admin/jobs/${job.id}`;
            const res = await api.delete(endpoint);
            notify(res.message || 'İş silindi.');
            await loadJobs();
        } catch (err) {
            notify(err.message || 'İş silinemedi.', 'error');
        } finally {
            setBusyId(null);
        }
    };

    const allSelected = jobs.length > 0 && jobs.every((j) => selectedIds.includes(j.id));

    const toggleSelectAll = () => {
        if (allSelected) {
            setSelectedIds([]);
        } else {
            setSelectedIds(jobs.map((j) => j.id));
        }
    };

    const toggleSelect = (id) => {
        setSelectedIds((prev) => (prev.includes(id) ? prev.filter((item) => item !== id) : [...prev, id]));
    };

    const handleBulkDelete = async () => {
        if (selectedIds.length === 0 || bulkDeleting) return;
        const confirmMsg = activeTab === 'subtitle'
            ? `Seçili ${selectedIds.length} altyazı dönüştürme işini ve varsa çıktı dosyalarını silmek istiyor musunuz?`
            : activeTab === 'admin'
              ? `Seçili ${selectedIds.length} yönetici FFmpeg kaydını silmek istiyor musunuz? (Aktif ses dosyaları silinmez.)`
              : `Seçili ${selectedIds.length} FFmpeg işini ve varsa dönüştürülmüş çıktı dosyalarını silmek istiyor musunuz?`;
        if (!window.confirm(confirmMsg)) {
            return;
        }
        setBulkDeleting(true);
        try {
            const endpoint = activeTab === 'subtitle' ? '/admin/subtitle-jobs/bulk-delete' : '/admin/jobs/bulk-delete';
            const res = await api.post(endpoint, { ids: selectedIds });
            notify(res.message || 'Seçili işler silindi.');
            setSelectedIds([]);
            await loadJobs();
        } catch (err) {
            notify(err.message || 'Toplu silme başarısız oldu.', 'error');
        } finally {
            setBulkDeleting(false);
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
            <div className="flex flex-wrap items-center justify-between gap-3">
                <div className="inline-flex items-center gap-1 rounded-[12px] border border-[#2a343c] bg-[#161e24] p-1">
                    <button
                        type="button"
                        onClick={() => handleTabChange('user')}
                        className={`px-3.5 py-1.5 rounded-[9px] text-[13px] font-semibold transition-colors cursor-pointer ${
                            activeTab === 'user'
                                ? 'bg-[#f5c518] text-[#0e1518]'
                                : 'text-[#959ca3] hover:text-[#f9f8ff]'
                        }`}
                    >
                        Kullanıcı FFmpeg ({meta.user_count ?? 0})
                    </button>
                    <button
                        type="button"
                        onClick={() => handleTabChange('subtitle')}
                        className={`px-3.5 py-1.5 rounded-[9px] text-[13px] font-semibold transition-colors cursor-pointer ${
                            activeTab === 'subtitle'
                                ? 'bg-[#38bdf8] text-[#0e1518]'
                                : 'text-[#959ca3] hover:text-[#f9f8ff]'
                        }`}
                    >
                        Altyazı Dönüştürme ({meta.subtitle_count ?? 0})
                    </button>
                    <button
                        type="button"
                        onClick={() => handleTabChange('admin')}
                        className={`px-3.5 py-1.5 rounded-[9px] text-[13px] font-semibold transition-colors cursor-pointer ${
                            activeTab === 'admin'
                                ? 'bg-[#f5c518] text-[#0e1518]'
                                : 'text-[#959ca3] hover:text-[#f9f8ff]'
                        }`}
                    >
                        Admin FFmpeg ({meta.admin_count ?? 0})
                    </button>
                </div>

                {hasPermission('jobs.delete') && jobs.length > 0 && (
                    <div className="flex items-center gap-2">
                        <label className="inline-flex items-center gap-2 px-3 py-1.5 rounded-[10px] border border-[#2a343c] bg-[#161e24] text-[12px] font-semibold text-[#d1d5db] cursor-pointer">
                            <input
                                type="checkbox"
                                checked={allSelected}
                                onChange={toggleSelectAll}
                                disabled={bulkDeleting}
                                className="accent-[#f5c518] size-3.5 cursor-pointer"
                            />
                            <span>Tümünü Seç ({jobs.length})</span>
                        </label>
                        {selectedIds.length > 0 && (
                            <button
                                type="button"
                                onClick={handleBulkDelete}
                                disabled={bulkDeleting}
                                className="inline-flex items-center gap-1.5 bg-red-500/20 hover:bg-red-500/30 border border-red-500/40 text-red-300 px-3.5 py-1.5 rounded-[10px] text-[12px] font-bold cursor-pointer disabled:opacity-50 transition-colors"
                            >
                                {bulkDeleting ? <Loader2 className="size-3.5 animate-spin" /> : <Trash2 className="size-3.5" />}
                                <span>Seçilenleri Sil ({selectedIds.length})</span>
                            </button>
                        )}
                    </div>
                )}
            </div>
            <div className="flex flex-col gap-3">
                {jobs.length === 0 && (
                    <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-8 text-center text-[#959ca3] text-[13px]">
                        {activeTab === 'subtitle'
                            ? 'Kayıtlı altyazı dönüştürme işi bulunmuyor.'
                            : activeTab === 'admin'
                              ? 'Kayıtlı admin ses dönüştürme işi bulunmuyor.'
                              : 'Kayıtlı kullanıcı dönüştürme işi bulunmuyor.'}
                    </div>
                )}
                {jobs.map((job) => {
                    const badge = statusBadge(job);
                    const isActive = job.status === 'queued' || job.status === 'processing';
                    const isBusy = busyId === job.id || bulkDeleting;
                    const isSelected = selectedIds.includes(job.id);

                    return (
                        <div
                            key={job.id}
                            className={`bg-[#161e24] border rounded-[18px] p-5 flex flex-col gap-3 transition-all ${
                                isSelected ? 'border-[#f5c518]/60 bg-[#f5c518]/[0.03]' : 'border-[#2a343c]'
                            } ${isBusy ? 'opacity-60' : ''}`}
                        >
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <div className="flex items-start gap-3 min-w-0 flex-1">
                                    {hasPermission('jobs.delete') && (
                                        <input
                                            type="checkbox"
                                            checked={isSelected}
                                            onChange={() => toggleSelect(job.id)}
                                            disabled={isBusy}
                                            className="accent-[#f5c518] size-3.5 mt-1 shrink-0 cursor-pointer"
                                        />
                                    )}
                                    <div className="min-w-0">
                                    <p className="font-semibold text-[15px] text-[#f9f8ff] flex items-center gap-2 flex-wrap">
                                        <span>
                                            {activeTab === 'subtitle'
                                                ? `${job.source_file} → ${String(job.target_format || '').toUpperCase()}`
                                                : `${job.source_file} → ${job.target_codec} ${job.channels} (${job.bitrate})`}
                                        </span>
                                        {job.queue_name && (
                                            <span className={`text-[10px] font-bold px-2 py-0.5 rounded-[6px] ${
                                                job.queue_name === 'admin_convert'
                                                    ? 'bg-[#f5c518]/20 text-[#f5c518]'
                                                    : job.queue_name === 'altyazi_convert'
                                                      ? 'bg-[#38bdf8]/20 text-[#38bdf8]'
                                                      : 'bg-[#2a343c] text-[#d1d5db]'
                                            }`}>
                                                {job.queue_name}
                                            </span>
                                        )}
                                    </p>
                                    <p className="text-[12px] text-[#959ca3]">
                                        {activeTab === 'subtitle'
                                            ? `İsteyen: ${job.user?.name || 'Misafir'} • FPS: ${job.source_fps} → ${job.target_fps} • Delay: ${job.delay_ms > 0 ? `+${job.delay_ms}` : job.delay_ms} ms • Çıktı: ${job.output_file}${job.stage ? ' • ' + job.stage : ''}`
                                            : `İsteyen: ${job.user?.name || 'Misafir'} • FPS: ${job.fps_sync} • Çıktı: ${job.output_file}${job.stage ? ' • ' + job.stage : ''}`}
                                    </p>
                                    <p className="text-[12px] text-[#959ca3]">
                                        Son güncelleme {formatTime(job.updated_at)}
                                        {job.status === 'queued' && ' • Bekliyor: ' + waitTime(job.updated_at)}
                                    </p>
                                </div>
                                </div>
                                <div className="flex items-center gap-2 shrink-0">
                                    <span className={`px-3 py-1 rounded-[10px] text-[12px] font-bold ${badge.cls}`}>
                                        {badge.text}
                                    </span>
                                    {activeTab !== 'subtitle' && job.status === 'failed' && hasPermission('jobs.retry') && (
                                        <button type="button" disabled={isBusy} onClick={() => handleRetry(job.id)}
                                            className="inline-flex items-center gap-1.5 bg-[#263038] text-[#f9f8ff] px-3 py-1 rounded-[10px] text-[12px] cursor-pointer disabled:opacity-50">
                                            <RotateCcw className="size-3" /> Tekrar dene
                                        </button>
                                    )}
                                    {activeTab !== 'subtitle' && isActive && hasPermission('jobs.stop') && (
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
                            {job.status !== 'completed' && (
                                <div className="bg-[#263038] h-[6px] rounded-[3px] w-full overflow-hidden">
                                    <div
                                        className={`h-full rounded-[3px] transition-all ${job.status === 'failed' ? 'bg-red-500/70' : 'bg-[#f5c518]'}`}
                                        style={{ width: `${job.progress}%` }}
                                    />
                                </div>
                            )}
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
