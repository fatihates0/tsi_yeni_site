import React, { useCallback, useEffect, useMemo, useState } from 'react';
import { Clock, Loader2, RotateCcw, Square, Trash2, XCircle } from 'lucide-react';
import { Link } from 'react-router-dom';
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
    const [probes, setProbes] = useState([]);
    const { uploading, targetMedia, statusText, stats } = useTrackUpload();
    const [busyId, setBusyId] = useState(null);
    const [probeQueueFilter, setProbeQueueFilter] = useState('all');
    const [probeStatusFilter, setProbeStatusFilter] = useState('all');
    const [selectedProbeIds, setSelectedProbeIds] = useState([]);
    const [bulkRetryingProbes, setBulkRetryingProbes] = useState(false);
    const [now, setNow] = useState(() => Date.now());
    const [page, setPage] = usePageParam();

    const loadJobs = useCallback(async () => {
        try {
            const res = await api.get('/admin/jobs');
            setJobs(res.data || []);
            setProbes(res.probes || []);
        } catch {
            // ignore transient polling errors
        }
    }, []);

    useEffect(() => {
        loadJobs();
    }, [loadJobs]);

    const hasActive = jobs.some((job) => ['queued', 'processing'].includes(job.status))
        || probes.some((probe) => ['pending', 'scanning'].includes(probe.probe_status));

    usePolling(loadJobs, hasActive ? 2000 : 5000);

    useEffect(() => {
        if (!hasActive) return;
        setNow(Date.now());
        const timer = setInterval(() => setNow(Date.now()), 1000);
        return () => clearInterval(timer);
    }, [hasActive]);

    const handleCancelProbe = async (probeId) => {
        setBusyId('probe-' + probeId);
        try {
            const res = await api.post(`/admin/tracks/${probeId}/cancel-analysis`);
            notify(res.message || 'Analiz iptal edildi.');
            await loadJobs();
        } catch (error) {
            notify(error.message || 'Analiz iptal edilemedi.', 'error');
        } finally {
            setBusyId(null);
        }
    };

    const handleRetry = async (id, analysis = false) => {
        setBusyId(analysis ? 'probe-' + id : id);
        try {
            const url = analysis ? '/admin/tracks/' + id + '/retry-analysis' : '/admin/jobs/' + id + '/retry';
            const res = await api.post(url);
            notify(res.message);
            await loadJobs();
        } catch (error) {
            notify(error.message, 'error');
        } finally {
            setBusyId(null);
        }
    };

    const formatTime = (timestamp) => timestamp ? new Date(timestamp).toLocaleString('tr-TR') : '—';
    const formatElapsed = (start, currentNow = now) => {
        if (!start) return '0 dk 00 sn';
        const totalSec = Math.max(0, Math.floor((currentNow - new Date(start).getTime()) / 1000));
        const mins = Math.floor(totalSec / 60);
        const secs = totalSec % 60;
        return `${mins} dk ${String(secs).padStart(2, '0')} sn`;
    };
    const waitTime = (start, end = now) => formatElapsed(start, end);

    const probeMeta = useMemo(() => {
        const activeCount = probes.filter((p) => ['pending', 'scanning'].includes(p.probe_status)).length;
        const failedCount = probes.filter((p) => ['failed', 'cancelled'].includes(p.probe_status)).length;
        const smallCount = probes.filter((p) => p.queue_name === 'kucuk_analiz').length;
        const largeCount = probes.filter((p) => p.queue_name === 'buyuk_analiz').length;
        const filtered = probes.filter((p) => {
            if (probeQueueFilter !== 'all' && p.queue_name !== probeQueueFilter) return false;
            if (probeStatusFilter === 'active' && !['pending', 'scanning'].includes(p.probe_status)) return false;
            if (probeStatusFilter === 'failed' && !['failed', 'cancelled'].includes(p.probe_status)) return false;
            return true;
        });
        const retryableFilteredIds = filtered
            .filter((p) => ['failed', 'cancelled'].includes(p.probe_status))
            .map((p) => p.id);
        return { activeCount, failedCount, smallCount, largeCount, filtered, retryableFilteredIds };
    }, [probes, probeQueueFilter, probeStatusFilter]);

    const canCancelProbe = hasPermission('media.tracks.manage') || hasPermission('jobs.stop');
    const canRetryProbe = hasPermission('jobs.retry') || hasPermission('media.tracks.manage');

    const toggleProbeSelection = (probeId) => {
        setSelectedProbeIds((prev) =>
            prev.includes(probeId) ? prev.filter((id) => id !== probeId) : [...prev, probeId]
        );
    };

    const toggleAllRetryableProbes = () => {
        const allIds = probeMeta.retryableFilteredIds;
        if (allIds.length === 0) return;
        const allSelected = allIds.every((id) => selectedProbeIds.includes(id));
        setSelectedProbeIds(allSelected ? [] : allIds);
    };

    const handleBulkRetryProbes = async (targetIds) => {
        const ids = Array.isArray(targetIds) ? targetIds : [];
        if (ids.length === 0 || bulkRetryingProbes) return;
        setBulkRetryingProbes(true);
        try {
            const res = await api.post('/admin/tracks/bulk-retry-analysis', { ids });
            notify(res.message || `${ids.length} analiz tekrar kuyruğa alındı.`);
            setSelectedProbeIds([]);
            await loadJobs();
        } catch (error) {
            notify(error.message || 'Toplu analiz tekrar başlatılamadı.', 'error');
        } finally {
            setBulkRetryingProbes(false);
        }
    };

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
            setJobs((prev) => prev.filter((j) => j.id !== job.id));
            notify(res.message || 'İş silindi.');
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
            title="Ses İşleri"
            subtitle="Yükleme, ses analizi ve dönüştürme durumları"
        >
            {uploading && (
                <div className="bg-[#161e24] border border-[#2a343c] p-4 rounded-[16px] text-[13px] text-[#f9f8ff]">
                    {targetMedia?.title} • {statusText} • %{stats.percentLabel}
                </div>
            )}
            <section className="bg-[#161e24] border border-[#2a343c] p-4 rounded-[16px] flex flex-col gap-3">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <h2 className="font-semibold text-[#f9f8ff]">Analiz ve depolamaya aktarım</h2>
                    <div className="flex flex-wrap items-center gap-1.5">
                        <button
                            type="button"
                            onClick={() => setProbeQueueFilter('all')}
                            className={`px-2.5 py-1 rounded-[8px] text-[11px] font-semibold cursor-pointer transition-colors ${probeQueueFilter === 'all' ? 'bg-[#f5c518] text-[#0e1518]' : 'bg-[#1f2830] text-[#959ca3] hover:text-[#f9f8ff]'}`}
                        >
                            Tüm Kuyruklar ({probes.length})
                        </button>
                        <button
                            type="button"
                            onClick={() => setProbeQueueFilter('kucuk_analiz')}
                            className={`px-2.5 py-1 rounded-[8px] text-[11px] font-semibold cursor-pointer transition-colors ${probeQueueFilter === 'kucuk_analiz' ? 'bg-[#38bdf8] text-[#0e1518]' : 'bg-[#1f2830] text-[#38bdf8] hover:bg-[#263038]'}`}
                        >
                            kucuk_analiz ({probeMeta.smallCount})
                        </button>
                        <button
                            type="button"
                            onClick={() => setProbeQueueFilter('buyuk_analiz')}
                            className={`px-2.5 py-1 rounded-[8px] text-[11px] font-semibold cursor-pointer transition-colors ${probeQueueFilter === 'buyuk_analiz' ? 'bg-amber-400 text-[#0e1518]' : 'bg-[#1f2830] text-amber-300 hover:bg-[#263038]'}`}
                        >
                            buyuk_analiz ({probeMeta.largeCount})
                        </button>
                    </div>
                </div>
                <div className="flex flex-wrap items-center justify-between gap-2">
                    <div className="flex flex-wrap items-center gap-1.5">
                        <button
                            type="button"
                            onClick={() => setProbeStatusFilter('all')}
                            className={`px-2.5 py-1 rounded-[8px] text-[11px] font-semibold cursor-pointer transition-colors ${probeStatusFilter === 'all' ? 'bg-[#2a343c] text-[#f9f8ff]' : 'bg-[#0e1518] text-[#959ca3] hover:text-[#f9f8ff]'}`}
                        >
                            Tümü ({probes.length})
                        </button>
                        <button
                            type="button"
                            onClick={() => setProbeStatusFilter('active')}
                            className={`px-2.5 py-1 rounded-[8px] text-[11px] font-semibold cursor-pointer transition-colors ${probeStatusFilter === 'active' ? 'bg-[#38bdf8]/20 text-[#38bdf8] border border-[#38bdf8]/40' : 'bg-[#0e1518] text-[#959ca3] hover:text-[#f9f8ff]'}`}
                        >
                            Aktif ({probeMeta.activeCount})
                        </button>
                        <button
                            type="button"
                            onClick={() => setProbeStatusFilter('failed')}
                            className={`px-2.5 py-1 rounded-[8px] text-[11px] font-semibold cursor-pointer transition-colors ${probeStatusFilter === 'failed' ? 'bg-red-500/20 text-red-300 border border-red-500/40' : 'bg-[#0e1518] text-[#959ca3] hover:text-[#f9f8ff]'}`}
                        >
                            Hatalı / İptal ({probeMeta.failedCount})
                        </button>
                    </div>
                    {canRetryProbe && probeMeta.retryableFilteredIds.length > 0 && (
                        <div className="flex flex-wrap items-center gap-2">
                            <label className="inline-flex items-center gap-1.5 text-[11.5px] text-[#d1d5db] bg-[#1f2830] border border-[#2a343c] px-2.5 py-1 rounded-[8px] cursor-pointer select-none">
                                <input
                                    type="checkbox"
                                    checked={probeMeta.retryableFilteredIds.every((id) => selectedProbeIds.includes(id))}
                                    onChange={toggleAllRetryableProbes}
                                    disabled={bulkRetryingProbes}
                                    className="accent-[#f5c518] size-3.5 cursor-pointer"
                                />
                                <span>Tümünü Seç ({probeMeta.retryableFilteredIds.length})</span>
                            </label>
                            {selectedProbeIds.length > 0 ? (
                                <button
                                    type="button"
                                    disabled={bulkRetryingProbes}
                                    onClick={() => handleBulkRetryProbes(selectedProbeIds)}
                                    className="inline-flex items-center gap-1.5 bg-[#f5c518] hover:brightness-105 text-[#0e1518] px-3 py-1 rounded-[8px] text-[11.5px] font-bold cursor-pointer disabled:opacity-50"
                                >
                                    {bulkRetryingProbes ? <Loader2 className="size-3.5 animate-spin" /> : <RotateCcw className="size-3.5" />}
                                    <span>Seçilenleri Tekrar Dene ({selectedProbeIds.length})</span>
                                </button>
                            ) : (
                                <button
                                    type="button"
                                    disabled={bulkRetryingProbes}
                                    onClick={() => handleBulkRetryProbes(probeMeta.retryableFilteredIds)}
                                    className="inline-flex items-center gap-1.5 bg-[#263038] hover:bg-[#313e48] border border-[#38444e] text-[#f9f8ff] px-3 py-1 rounded-[8px] text-[11.5px] font-semibold cursor-pointer disabled:opacity-50"
                                >
                                    {bulkRetryingProbes ? <Loader2 className="size-3.5 animate-spin" /> : <RotateCcw className="size-3.5" />}
                                    <span>Tümünü Tekrar Dene ({probeMeta.retryableFilteredIds.length})</span>
                                </button>
                            )}
                        </div>
                    )}
                </div>
                {probeMeta.filtered.length === 0 && (
                    <p className="text-[13px] text-[#959ca3] py-2">
                        {probes.length === 0 ? 'Bekleyen veya hatalı analiz yok.' : 'Seçilen filtreye uygun analiz işi bulunamadı.'}
                    </p>
                )}
                {probeMeta.filtered.map((probe) => {
                    const isProbeActive = ['pending', 'scanning'].includes(probe.probe_status);
                    const isProbeBusy = busyId === 'probe-' + probe.id;
                    const queueCls = probe.queue_name === 'buyuk_analiz'
                        ? 'bg-amber-500/15 text-amber-300 border border-amber-500/30'
                        : 'bg-[#38bdf8]/15 text-[#38bdf8] border border-[#38bdf8]/30';
                    const probeStatusBadge = probe.probe_status === 'scanning'
                        ? { text: `Analiz Ediliyor (%${probe.probe_progress ?? 0})`, cls: 'bg-[#38bdf8]/20 text-[#38bdf8]' }
                        : probe.probe_status === 'pending'
                            ? { text: 'Kuyrukta', cls: 'bg-[#2a343c] text-[#d1d5db]' }
                            : probe.probe_status === 'failed'
                                ? { text: 'Tarama Hatası', cls: 'bg-red-500/20 text-red-300' }
                                : { text: 'İptal Edildi', cls: 'bg-[#959ca3]/20 text-[#959ca3]' };
                    const elapsedStart = probe.probe_status === 'scanning'
                        ? (probe.probe_started_at || probe.created_at)
                        : (probe.probe_stage?.includes('tekrar') ? probe.updated_at : probe.created_at);

                    return (
                        <div key={probe.id} className={`flex flex-col gap-2 border-t border-[#2a343c] pt-3 ${isProbeBusy ? 'opacity-60' : ''}`}>
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                {canRetryProbe && ['failed', 'cancelled'].includes(probe.probe_status) && (
                                    <input
                                        type="checkbox"
                                        checked={selectedProbeIds.includes(probe.id)}
                                        onChange={() => toggleProbeSelection(probe.id)}
                                        disabled={bulkRetryingProbes || isProbeBusy}
                                        aria-label={`${probe.file_name} seç`}
                                        className="accent-[#f5c518] size-3.5 cursor-pointer shrink-0"
                                    />
                                )}
                                <div className="min-w-0 text-[13px] flex-1">
                                    <div className="flex flex-wrap items-center gap-2">
                                        <Link to={'/admin/media?tracks=' + probe.media_item_id} className="text-[#f5c518] font-semibold hover:underline">
                                            {probe.media_item?.title || `İçerik #${probe.media_item_id}`}
                                        </Link>
                                        <span className={`text-[10px] font-bold px-2 py-0.5 rounded-[6px] ${queueCls}`}>
                                            {probe.queue_name || 'kucuk_analiz'}
                                        </span>
                                        {probe.gateway_server?.name && (
                                            <span className="text-[10px] font-semibold px-2 py-0.5 rounded-[6px] bg-[#f5c518]/15 text-[#f5c518]">
                                                {probe.gateway_server.name}
                                            </span>
                                        )}
                                        {probe.file_size_text && (
                                            <span className="text-[11px] text-[#959ca3]">{probe.file_size_text}</span>
                                        )}
                                    </div>
                                    <p className="break-all text-[#f9f8ff] mt-0.5">{probe.file_name}</p>
                                    <p className="text-[12px] text-[#959ca3] flex flex-wrap items-center gap-x-2 gap-y-1 mt-0.5">
                                        <span>{probe.probe_stage || '—'}</span>
                                        <span>• %{probe.probe_progress ?? 0}</span>
                                        <span>• Son güncelleme {formatTime(probe.updated_at)}</span>
                                        {isProbeActive && (
                                            <span className="inline-flex items-center gap-1 text-[#f5c518] font-semibold">
                                                <Clock className="size-3" />
                                                {probe.probe_status === 'scanning' ? 'Çalışma: ' : 'Bekliyor: '}
                                                {formatElapsed(elapsedStart, now)}
                                            </span>
                                        )}
                                    </p>
                                </div>
                                <div className="flex items-center gap-2 shrink-0">
                                    <span className={`inline-flex items-center gap-1.5 px-2.5 py-1 rounded-[10px] text-[11px] font-bold ${probeStatusBadge.cls}`}>
                                        {probe.probe_status === 'scanning' && <Loader2 className="size-3 animate-spin" />}
                                        {probeStatusBadge.text}
                                    </span>
                                    {isProbeActive && canCancelProbe && (
                                        <button
                                            type="button"
                                            disabled={isProbeBusy}
                                            onClick={() => handleCancelProbe(probe.id)}
                                            className="inline-flex items-center gap-1.5 bg-red-500/15 hover:bg-red-500/25 border border-red-500/30 text-red-300 px-3 py-1 rounded-[10px] text-[12px] font-semibold cursor-pointer disabled:opacity-50 transition-colors"
                                        >
                                            {isProbeBusy ? <Loader2 className="size-3.5 animate-spin" /> : <XCircle className="size-3.5" />}
                                            <span>İptal Et</span>
                                        </button>
                                    )}
                                    {['failed', 'cancelled'].includes(probe.probe_status) && hasPermission('jobs.retry') && (
                                        <button
                                            type="button"
                                            disabled={isProbeBusy}
                                            onClick={() => handleRetry(probe.id, true)}
                                            className="inline-flex items-center gap-1.5 bg-[#263038] hover:bg-[#313e48] text-[#f9f8ff] rounded-[10px] px-3 py-1 text-[12px] font-semibold cursor-pointer disabled:opacity-50"
                                        >
                                            <RotateCcw className="size-3" />
                                            <span>Tekrar Dene</span>
                                        </button>
                                    )}
                                </div>
                            </div>
                            {isProbeActive && (
                                <div className="bg-[#263038] h-[5px] rounded-[3px] w-full overflow-hidden">
                                    <div
                                        className="h-full rounded-[3px] bg-[#38bdf8] transition-all duration-300"
                                        style={{ width: `${Math.max(2, Math.min(100, Number(probe.probe_progress ?? 0)))}%` }}
                                    />
                                </div>
                            )}
                        </div>
                    );
                })}
            </section>
            <h2 className="font-semibold text-[#f9f8ff]">FFmpeg dönüştürmeleri</h2>
            <div className="flex flex-col gap-3">
                {jobs.length === 0 && (
                    <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-8 text-center text-[#959ca3] text-[13px]">
                        Kayıtlı dönüştürme işi bulunmuyor.
                    </div>
                )}
                {jobs
                    .slice(
                        (Math.min(page, Math.max(1, Math.ceil(jobs.length / PER_PAGE))) - 1) * PER_PAGE,
                        Math.min(page, Math.max(1, Math.ceil(jobs.length / PER_PAGE))) * PER_PAGE
                    )
                    .map((job) => {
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
                page={Math.min(page, Math.max(1, Math.ceil(jobs.length / PER_PAGE)))}
                totalPages={Math.max(1, Math.ceil(jobs.length / PER_PAGE))}
                onPageChange={setPage}
            />
        </AdminLayout>
    );
}
