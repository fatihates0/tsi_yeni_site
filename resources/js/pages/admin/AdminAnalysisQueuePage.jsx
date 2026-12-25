import React, { useCallback, useEffect, useMemo, useState } from 'react';
import { Clock, Loader2, RotateCcw, Search, Trash2, X, XCircle } from 'lucide-react';
import { Link } from 'react-router-dom';
import AdminLayout from './AdminLayout';
import Pagination from '../../components/Pagination';
import { api } from '../../lib/api';
import { usePolling } from '../../lib/usePolling';
import { useApp } from '../../context/AppContext';
import { usePermission } from '../../hooks/usePermission';
import { usePageParam } from '../../hooks/usePageParam';

const PER_PAGE = 20;

export default function AdminAnalysisQueuePage() {
    const { notify } = useApp();
    const { hasPermission } = usePermission();
    const [probes, setProbes] = useState([]);
    const [meta, setMeta] = useState({ current_page: 1, last_page: 1, per_page: PER_PAGE, total: 0 });
    const [counts, setCounts] = useState({
        all: 0,
        kucuk_analiz: 0,
        buyuk_analiz: 0,
        status_all: 0,
        status_active: 0,
        status_failed: 0,
    });
    const [busyId, setBusyId] = useState(null);
    const [probeQueueFilter, setProbeQueueFilter] = useState('all');
    const [probeStatusFilter, setProbeStatusFilter] = useState('all');
    const [searchInput, setSearchInput] = useState('');
    const [searchQuery, setSearchQuery] = useState('');
    const [selectedProbeIds, setSelectedProbeIds] = useState([]);
    const [bulkRetryingProbes, setBulkRetryingProbes] = useState(false);
    const [bulkCancellingProbes, setBulkCancellingProbes] = useState(false);
    const [bulkDeletingProbes, setBulkDeletingProbes] = useState(false);
    const [extensionStats, setExtensionStats] = useState([]);
    const [selectedExtensions, setSelectedExtensions] = useState([]);
    const [customExtInput, setCustomExtInput] = useState('');
    const [reanalyzeScope, setReanalyzeScope] = useState('all');
    const [reanalyzingByExt, setReanalyzingByExt] = useState(false);
    const [now, setNow] = useState(() => Date.now());
    const [page, setPage] = usePageParam();

    useEffect(() => {
        const trimmed = searchInput.trim();
        const timer = setTimeout(() => {
            setSearchQuery((prev) => {
                if (prev === trimmed) return prev;
                setSelectedProbeIds([]);
                if (page !== 1) setPage(1);
                return trimmed;
            });
        }, 300);
        return () => clearTimeout(timer);
    }, [searchInput, page, setPage]);

    const loadProbes = useCallback(async () => {
        try {
            const params = new URLSearchParams({
                page: String(page),
                per_page: String(PER_PAGE),
                queue: probeQueueFilter,
                status: probeStatusFilter,
            });
            if (searchQuery) {
                params.set('search', searchQuery);
            }
            const res = await api.get(`/admin/analysis-queue?${params.toString()}`);
            setProbes(res.data || []);
            if (res.meta) {
                setMeta(res.meta);
            }
            if (res.counts) {
                setCounts(res.counts);
            }
        } catch {
            // ignore transient polling errors
        }
    }, [page, probeQueueFilter, probeStatusFilter, searchQuery]);

    useEffect(() => {
        loadProbes();
    }, [loadProbes]);

    const loadExtensionStats = useCallback(async () => {
        try {
            const res = await api.get('/admin/tracks/extension-stats');
            setExtensionStats(res.data || []);
        } catch {
            // ignore
        }
    }, []);

    useEffect(() => {
        loadExtensionStats();
    }, [loadExtensionStats]);

    const hasActive = counts.status_active > 0
        || probes.some((probe) => ['pending', 'scanning'].includes(probe.probe_status));

    usePolling(loadProbes, hasActive ? 2000 : 5000);

    useEffect(() => {
        if (!hasActive) return;
        setNow(Date.now());
        const timer = setInterval(() => setNow(Date.now()), 1000);
        return () => clearInterval(timer);
    }, [hasActive]);

    const handleQueueFilterChange = (nextQueue) => {
        setProbeQueueFilter(nextQueue);
        setSelectedProbeIds([]);
        if (page !== 1) setPage(1);
    };

    const handleStatusFilterChange = (nextStatus) => {
        setProbeStatusFilter(nextStatus);
        setSelectedProbeIds([]);
        if (page !== 1) setPage(1);
    };

    const handleCancelProbe = async (probeId) => {
        setBusyId('probe-' + probeId);
        try {
            const res = await api.post(`/admin/tracks/${probeId}/cancel-analysis`);
            notify(res.message || 'Analiz iptal edildi.');
            await loadProbes();
        } catch (error) {
            notify(error.message || 'Analiz iptal edilemedi.', 'error');
        } finally {
            setBusyId(null);
        }
    };

    const handleRetryProbe = async (id) => {
        setBusyId('probe-' + id);
        try {
            const res = await api.post('/admin/tracks/' + id + '/retry-analysis');
            notify(res.message);
            await loadProbes();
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

    const retryablePageIds = useMemo(
        () => probes.filter((p) => ['failed', 'cancelled'].includes(p.probe_status)).map((p) => p.id),
        [probes]
    );

    const canCancelProbe = hasPermission('media.tracks.manage') || hasPermission('jobs.stop');
    const canRetryProbe = hasPermission('jobs.retry') || hasPermission('media.tracks.manage');
    const canDeleteTrack = canRetryProbe;

    const toggleProbeSelection = (probeId) => {
        setSelectedProbeIds((prev) =>
            prev.includes(probeId) ? prev.filter((id) => id !== probeId) : [...prev, probeId]
        );
    };

    const toggleAllRetryableOnPage = () => {
        if (retryablePageIds.length === 0) return;
        const allSelected = retryablePageIds.every((id) => selectedProbeIds.includes(id));
        setSelectedProbeIds(allSelected ? [] : retryablePageIds);
    };

    const handleBulkRetrySelected = async () => {
        if (selectedProbeIds.length === 0 || bulkRetryingProbes) return;
        setBulkRetryingProbes(true);
        try {
            const res = await api.post('/admin/tracks/bulk-retry-analysis', { ids: selectedProbeIds });
            notify(res.message || `${selectedProbeIds.length} analiz tekrar kuyruğa alındı.`);
            setSelectedProbeIds([]);
            await loadProbes();
        } catch (error) {
            notify(error.message || 'Toplu analiz tekrar başlatılamadı.', 'error');
        } finally {
            setBulkRetryingProbes(false);
        }
    };

    const handleBulkRetryAll = async () => {
        if (counts.status_failed === 0 || bulkRetryingProbes) return;
        setBulkRetryingProbes(true);
        try {
            const res = await api.post('/admin/tracks/bulk-retry-analysis', {
                retry_all: true,
                queue: probeQueueFilter,
                ...(searchQuery ? { search: searchQuery } : {}),
            });
            notify(res.message || 'Tüm hatalı analizler tekrar kuyruğa alındı.');
            setSelectedProbeIds([]);
            await loadProbes();
        } catch (error) {
            notify(error.message || 'Toplu analiz tekrar başlatılamadı.', 'error');
        } finally {
            setBulkRetryingProbes(false);
        }
    };

    const handleBulkCancelAll = async () => {
        if (counts.status_active === 0 || bulkCancellingProbes) return;
        if (!window.confirm(`${counts.status_active} aktif analiz işini iptal etmek istiyor musunuz?`)) {
            return;
        }
        setBulkCancellingProbes(true);
        try {
            const res = await api.post('/admin/tracks/bulk-cancel-analysis', {
                cancel_all: true,
                queue: probeQueueFilter,
                ...(searchQuery ? { search: searchQuery } : {}),
            });
            notify(res.message || 'Aktif analizler iptal edildi.');
            await loadProbes();
        } catch (error) {
            notify(error.message || 'Toplu analiz iptal edilemedi.', 'error');
        } finally {
            setBulkCancellingProbes(false);
        }
    };

    const handleDeleteProbe = async (probe) => {
        setBusyId('probe-' + probe.id);
        try {
            const res = await api.post('/admin/tracks/bulk-dismiss-analysis', { ids: [probe.id] });
            setSelectedProbeIds((prev) => prev.filter((id) => id !== probe.id));
            notify(res.message || 'Kayıt kuyruktan kaldırıldı.');
            await loadProbes();
        } catch (error) {
            notify(error.message || 'Kayıt kuyruktan kaldırılamadı.', 'error');
        } finally {
            setBusyId(null);
        }
    };

    const handleBulkDeleteSelected = async () => {
        if (selectedProbeIds.length === 0 || bulkDeletingProbes) return;
        setBulkDeletingProbes(true);
        try {
            const res = await api.post('/admin/tracks/bulk-dismiss-analysis', { ids: selectedProbeIds });
            setSelectedProbeIds([]);
            notify(res.message || 'Seçili kayıtlar kuyruktan kaldırıldı.');
            await loadProbes();
        } catch (error) {
            notify(error.message || 'Kuyruktan kaldırma başarısız oldu.', 'error');
        } finally {
            setBulkDeletingProbes(false);
        }
    };

    const handleBulkDeleteAllFailed = async () => {
        if (counts.status_failed === 0 || bulkDeletingProbes) return;
        if (!window.confirm(`${counts.status_failed} hatalı/iptal edilmiş kaydı analiz kuyruğundan kaldırmak istiyor musunuz? (Ses dosyaları silinmez)`)) {
            return;
        }
        setBulkDeletingProbes(true);
        try {
            const res = await api.post('/admin/tracks/bulk-dismiss-analysis', {
                dismiss_all: true,
                queue: probeQueueFilter,
                ...(searchQuery ? { search: searchQuery } : {}),
            });
            setSelectedProbeIds([]);
            notify(res.message || 'Hatalı kayıtlar kuyruktan kaldırıldı.');
            await loadProbes();
        } catch (error) {
            notify(error.message || 'Kuyruktan kaldırma başarısız oldu.', 'error');
        } finally {
            setBulkDeletingProbes(false);
        }
    };

    const toggleExtensionSelection = (ext) => {
        const clean = String(ext || '').trim().toLowerCase().replace(/^\./, '');
        if (!clean) return;
        setSelectedExtensions((prev) =>
            prev.includes(clean) ? prev.filter((e) => e !== clean) : [...prev, clean]
        );
    };

    const handleAddCustomExtension = (e) => {
        e.preventDefault();
        const clean = customExtInput.trim().toLowerCase().replace(/^\./, '');
        if (!clean || !/^[a-z0-9_-]+$/.test(clean)) {
            notify('Geçerli bir uzantı girin (ör. eac3, dts, thd).', 'error');
            return;
        }
        setSelectedExtensions((prev) => (prev.includes(clean) ? prev : [...prev, clean]));
        setCustomExtInput('');
    };

    const selectedExtensionCount = useMemo(() => {
        if (selectedExtensions.length === 0) return 0;
        const statsMap = new Map(extensionStats.map((s) => [s.extension, s]));
        return selectedExtensions.reduce((sum, ext) => {
            const item = statsMap.get(ext);
            if (!item) return sum;
            if (reanalyzeScope === 'done') return sum + item.done;
            if (reanalyzeScope === 'failed') return sum + item.failed;
            return sum + item.total;
        }, 0);
    }, [selectedExtensions, extensionStats, reanalyzeScope]);

    const handleReanalyzeByExtension = async () => {
        if (selectedExtensions.length === 0 || reanalyzingByExt) return;
        const extLabels = selectedExtensions.map((e) => `.${e}`).join(', ');
        const scopeLabel = reanalyzeScope === 'done'
            ? 'tamamlanmış'
            : reanalyzeScope === 'failed'
                ? 'hatalı/iptal edilmiş'
                : 'tüm (tamamlanmış + hatalı)';
        const confirmMsg = `${extLabels} uzantılı ${scopeLabel} ses dosyaları (${selectedExtensionCount} kayıt) tekrar analiz kuyruğuna alınsın mı?`;
        if (!window.confirm(confirmMsg)) {
            return;
        }

        setReanalyzingByExt(true);
        try {
            const res = await api.post('/admin/tracks/reanalyze-by-extension', {
                extensions: selectedExtensions,
                scope: reanalyzeScope,
            });
            notify(res.message || 'Seçili uzantılar tekrar analiz kuyruğuna alındı.');
            setSelectedExtensions([]);
            await Promise.all([loadProbes(), loadExtensionStats()]);
        } catch (error) {
            notify(error.message || 'Uzantı bazlı tekrar analiz başlatılamadı.', 'error');
        } finally {
            setReanalyzingByExt(false);
        }
    };

    return (
        <AdminLayout
            title="Analiz Kuyruğu"
            subtitle="Ses analizi ve depolamaya aktarım kuyruğu"
        >
            <section className="bg-[#161e24] border border-[#2a343c] p-4 rounded-[16px] flex flex-col gap-3">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <h2 className="font-semibold text-[#f9f8ff]">Analiz ve depolamaya aktarım</h2>
                    <div className="flex flex-wrap items-center gap-2">
                        <div className="relative">
                            <Search className="size-3.5 text-[#959ca3] absolute left-2.5 top-1/2 -translate-y-1/2 pointer-events-none" />
                            <input
                                type="text"
                                value={searchInput}
                                onChange={(e) => setSearchInput(e.target.value)}
                                placeholder="İçerik, dosya, gateway veya hata ara..."
                                className="bg-[#0e1518] border border-[#2a343c] focus:border-[#f5c518] rounded-[8px] pl-8 pr-7 py-1 text-[12px] text-[#f9f8ff] placeholder:text-[#6b7280] outline-none w-[240px] sm:w-[280px] transition-colors"
                            />
                            {searchInput && (
                                <button
                                    type="button"
                                    onClick={() => setSearchInput('')}
                                    aria-label="Aramayı temizle"
                                    className="absolute right-2 top-1/2 -translate-y-1/2 text-[#959ca3] hover:text-[#f9f8ff] cursor-pointer"
                                >
                                    <X className="size-3.5" />
                                </button>
                            )}
                        </div>
                        <div className="flex flex-wrap items-center gap-1.5">
                        <button
                            type="button"
                            onClick={() => handleQueueFilterChange('all')}
                            className={`px-2.5 py-1 rounded-[8px] text-[11px] font-semibold cursor-pointer transition-colors ${probeQueueFilter === 'all' ? 'bg-[#f5c518] text-[#0e1518]' : 'bg-[#1f2830] text-[#959ca3] hover:text-[#f9f8ff]'}`}
                        >
                            Tüm Kuyruklar ({counts.all})
                        </button>
                        <button
                            type="button"
                            onClick={() => handleQueueFilterChange('kucuk_analiz')}
                            className={`px-2.5 py-1 rounded-[8px] text-[11px] font-semibold cursor-pointer transition-colors ${probeQueueFilter === 'kucuk_analiz' ? 'bg-[#38bdf8] text-[#0e1518]' : 'bg-[#1f2830] text-[#38bdf8] hover:bg-[#263038]'}`}
                        >
                            kucuk_analiz ({counts.kucuk_analiz})
                        </button>
                        <button
                            type="button"
                            onClick={() => handleQueueFilterChange('buyuk_analiz')}
                            className={`px-2.5 py-1 rounded-[8px] text-[11px] font-semibold cursor-pointer transition-colors ${probeQueueFilter === 'buyuk_analiz' ? 'bg-amber-400 text-[#0e1518]' : 'bg-[#1f2830] text-amber-300 hover:bg-[#263038]'}`}
                        >
                            buyuk_analiz ({counts.buyuk_analiz})
                        </button>
                        </div>
                    </div>
                </div>

                <div className="flex flex-wrap items-center justify-between gap-2">
                    <div className="flex flex-wrap items-center gap-1.5">
                        <button
                            type="button"
                            onClick={() => handleStatusFilterChange('all')}
                            className={`px-2.5 py-1 rounded-[8px] text-[11px] font-semibold cursor-pointer transition-colors ${probeStatusFilter === 'all' ? 'bg-[#2a343c] text-[#f9f8ff]' : 'bg-[#0e1518] text-[#959ca3] hover:text-[#f9f8ff]'}`}
                        >
                            Tümü ({counts.status_all})
                        </button>
                        <button
                            type="button"
                            onClick={() => handleStatusFilterChange('active')}
                            className={`px-2.5 py-1 rounded-[8px] text-[11px] font-semibold cursor-pointer transition-colors ${probeStatusFilter === 'active' ? 'bg-[#38bdf8]/20 text-[#38bdf8] border border-[#38bdf8]/40' : 'bg-[#0e1518] text-[#959ca3] hover:text-[#f9f8ff]'}`}
                        >
                            Aktif ({counts.status_active})
                        </button>
                        <button
                            type="button"
                            onClick={() => handleStatusFilterChange('failed')}
                            className={`px-2.5 py-1 rounded-[8px] text-[11px] font-semibold cursor-pointer transition-colors ${probeStatusFilter === 'failed' ? 'bg-red-500/20 text-red-300 border border-red-500/40' : 'bg-[#0e1518] text-[#959ca3] hover:text-[#f9f8ff]'}`}
                        >
                            Hatalı / İptal ({counts.status_failed})
                        </button>
                    </div>

                    {(canCancelProbe && counts.status_active > 0 || ((canRetryProbe || canDeleteTrack) && (retryablePageIds.length > 0 || counts.status_failed > 0))) && (
                        <div className="flex flex-wrap items-center gap-2">
                            {canCancelProbe && counts.status_active > 0 && (
                                <button
                                    type="button"
                                    disabled={bulkCancellingProbes || bulkRetryingProbes || bulkDeletingProbes}
                                    onClick={handleBulkCancelAll}
                                    className="inline-flex items-center gap-1.5 bg-red-500/15 hover:bg-red-500/25 border border-red-500/30 text-red-300 px-3 py-1 rounded-[8px] text-[11.5px] font-semibold cursor-pointer disabled:opacity-50 transition-colors"
                                >
                                    {bulkCancellingProbes ? <Loader2 className="size-3.5 animate-spin" /> : <XCircle className="size-3.5" />}
                                    <span>Tümünü İptal Et ({counts.status_active})</span>
                                </button>
                            )}
                            {(canRetryProbe || canDeleteTrack) && retryablePageIds.length > 0 && (
                                <label className="inline-flex items-center gap-1.5 text-[11.5px] text-[#d1d5db] bg-[#1f2830] border border-[#2a343c] px-2.5 py-1 rounded-[8px] cursor-pointer select-none">
                                    <input
                                        type="checkbox"
                                        checked={retryablePageIds.every((id) => selectedProbeIds.includes(id))}
                                        onChange={toggleAllRetryableOnPage}
                                        disabled={bulkRetryingProbes || bulkCancellingProbes || bulkDeletingProbes}
                                        className="accent-[#f5c518] size-3.5 cursor-pointer"
                                    />
                                    <span>Sayfadakileri Seç ({retryablePageIds.length})</span>
                                </label>
                            )}
                            {selectedProbeIds.length > 0 ? (
                                <>
                                    {canRetryProbe && (
                                        <button
                                            type="button"
                                            disabled={bulkRetryingProbes || bulkCancellingProbes || bulkDeletingProbes}
                                            onClick={handleBulkRetrySelected}
                                            className="inline-flex items-center gap-1.5 bg-[#f5c518] hover:brightness-105 text-[#0e1518] px-3 py-1 rounded-[8px] text-[11.5px] font-bold cursor-pointer disabled:opacity-50"
                                        >
                                            {bulkRetryingProbes ? <Loader2 className="size-3.5 animate-spin" /> : <RotateCcw className="size-3.5" />}
                                            <span>Seçilenleri Tekrar Dene ({selectedProbeIds.length})</span>
                                        </button>
                                    )}
                                    {canDeleteTrack && (
                                        <button
                                            type="button"
                                            disabled={bulkDeletingProbes || bulkRetryingProbes || bulkCancellingProbes}
                                            onClick={handleBulkDeleteSelected}
                                            className="inline-flex items-center gap-1.5 bg-red-500/15 hover:bg-red-500/25 border border-red-500/30 text-red-300 px-3 py-1 rounded-[8px] text-[11.5px] font-semibold cursor-pointer disabled:opacity-50 transition-colors"
                                        >
                                            {bulkDeletingProbes ? <Loader2 className="size-3.5 animate-spin" /> : <Trash2 className="size-3.5" />}
                                            <span>Seçilenleri Kuyruktan Kaldır ({selectedProbeIds.length})</span>
                                        </button>
                                    )}
                                </>
                            ) : counts.status_failed > 0 && (
                                <>
                                    {canRetryProbe && (
                                        <button
                                            type="button"
                                            disabled={bulkRetryingProbes || bulkCancellingProbes || bulkDeletingProbes}
                                            onClick={handleBulkRetryAll}
                                            className="inline-flex items-center gap-1.5 bg-[#263038] hover:bg-[#313e48] border border-[#38444e] text-[#f9f8ff] px-3 py-1 rounded-[8px] text-[11.5px] font-semibold cursor-pointer disabled:opacity-50"
                                        >
                                            {bulkRetryingProbes ? <Loader2 className="size-3.5 animate-spin" /> : <RotateCcw className="size-3.5" />}
                                            <span>Tümünü Tekrar Dene ({counts.status_failed})</span>
                                        </button>
                                    )}
                                    {canDeleteTrack && (
                                        <button
                                            type="button"
                                            disabled={bulkDeletingProbes || bulkRetryingProbes || bulkCancellingProbes}
                                            onClick={handleBulkDeleteAllFailed}
                                            className="inline-flex items-center gap-1.5 bg-red-500/15 hover:bg-red-500/25 border border-red-500/30 text-red-300 px-3 py-1 rounded-[8px] text-[11.5px] font-semibold cursor-pointer disabled:opacity-50 transition-colors"
                                        >
                                            {bulkDeletingProbes ? <Loader2 className="size-3.5 animate-spin" /> : <Trash2 className="size-3.5" />}
                                            <span>Hatalıları Kuyruktan Kaldır ({counts.status_failed})</span>
                                        </button>
                                    )}
                                </>
                            )}
                        </div>
                    )}
                </div>

                {probes.length === 0 && (
                    <p className="text-[13px] text-[#959ca3] py-2">
                        {counts.all === 0 ? 'Bekleyen veya hatalı analiz yok.' : 'Seçilen filtreye uygun analiz işi bulunamadı.'}
                    </p>
                )}

                {probes.map((probe) => {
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
                                {(canRetryProbe || canDeleteTrack) && ['failed', 'cancelled'].includes(probe.probe_status) && (
                                    <input
                                        type="checkbox"
                                        checked={selectedProbeIds.includes(probe.id)}
                                        onChange={() => toggleProbeSelection(probe.id)}
                                        disabled={bulkRetryingProbes || bulkDeletingProbes || isProbeBusy}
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
                                    {['failed', 'cancelled'].includes(probe.probe_status) && canRetryProbe && (
                                        <button
                                            type="button"
                                            disabled={isProbeBusy}
                                            onClick={() => handleRetryProbe(probe.id)}
                                            className="inline-flex items-center gap-1.5 bg-[#263038] hover:bg-[#313e48] text-[#f9f8ff] rounded-[10px] px-3 py-1 text-[12px] font-semibold cursor-pointer disabled:opacity-50"
                                        >
                                            <RotateCcw className="size-3" />
                                            <span>Tekrar Dene</span>
                                        </button>
                                    )}
                                    {['failed', 'cancelled'].includes(probe.probe_status) && canDeleteTrack && (
                                        <button
                                            type="button"
                                            disabled={isProbeBusy}
                                            onClick={() => handleDeleteProbe(probe)}
                                            className="inline-flex items-center gap-1.5 bg-red-500/15 hover:bg-red-500/25 border border-red-500/30 text-red-300 rounded-[10px] px-3 py-1 text-[12px] font-semibold cursor-pointer disabled:opacity-50 transition-colors"
                                        >
                                            <Trash2 className="size-3" />
                                            <span>Kuyruktan Kaldır</span>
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

            <Pagination
                currentPage={meta.current_page}
                lastPage={meta.last_page}
                onPageChange={(nextPage) => {
                    setSelectedProbeIds([]);
                    setPage(nextPage);
                }}
            />

            {canRetryProbe && (
                <section className="bg-[#161e24] border border-[#2a343c] p-4 rounded-[16px] flex flex-col gap-3 mt-4">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <div>
                            <h2 className="font-semibold text-[#f9f8ff]">Uzantı Bazlı Tekrar Analiz</h2>
                            <p className="text-[12px] text-[#959ca3]">
                                Seçtiğiniz uzantılara sahip ses dosyalarını (ör. hatalı analiz edilmiş .eac3 veya .dtshd dosyalarını) toplu olarak tekrar analiz kuyruğuna alın.
                            </p>
                        </div>
                        <div className="flex items-center gap-2">
                            <select
                                value={reanalyzeScope}
                                onChange={(e) => setReanalyzeScope(e.target.value)}
                                className="bg-[#0e1518] border border-[#2a343c] focus:border-[#f5c518] rounded-[8px] px-2.5 py-1.5 text-[12px] text-[#f9f8ff] outline-none"
                            >
                                <option value="all">Tamamlanan + Hatalı (Tümü)</option>
                                <option value="done">Sadece Tamamlananlar</option>
                                <option value="failed">Sadece Hatalı / İptal Olanlar</option>
                            </select>
                            <button
                                type="button"
                                disabled={selectedExtensions.length === 0 || reanalyzingByExt}
                                onClick={handleReanalyzeByExtension}
                                className="inline-flex items-center gap-1.5 bg-[#f5c518] hover:bg-[#e5b814] text-[#0e1518] px-3.5 py-1.5 rounded-[8px] text-[12px] font-semibold cursor-pointer disabled:opacity-50 transition-colors"
                            >
                                {reanalyzingByExt ? <Loader2 className="size-3.5 animate-spin" /> : <RotateCcw className="size-3.5" />}
                                <span>
                                    Tekrar Analiz Et{selectedExtensions.length > 0 ? ` (${selectedExtensionCount})` : ''}
                                </span>
                            </button>
                        </div>
                    </div>

                    <div className="flex flex-wrap items-center gap-1.5">
                        {extensionStats.map((stat) => {
                            const active = selectedExtensions.includes(stat.extension);
                            const count = reanalyzeScope === 'done'
                                ? stat.done
                                : reanalyzeScope === 'failed'
                                    ? stat.failed
                                    : stat.total;
                            return (
                                <button
                                    key={stat.extension}
                                    type="button"
                                    onClick={() => toggleExtensionSelection(stat.extension)}
                                    className={`px-2.5 py-1 rounded-[8px] text-[11.5px] font-semibold cursor-pointer border transition-colors ${
                                        active
                                            ? 'bg-[#f5c518]/20 text-[#f5c518] border-[#f5c518]/60'
                                            : 'bg-[#0e1518] text-[#d1d5db] border-[#2a343c] hover:border-[#4b5563]'
                                    }`}
                                >
                                    .{stat.extension} ({count})
                                </button>
                            );
                        })}
                        {selectedExtensions
                            .filter((ext) => !extensionStats.some((s) => s.extension === ext))
                            .map((ext) => (
                                <button
                                    key={ext}
                                    type="button"
                                    onClick={() => toggleExtensionSelection(ext)}
                                    className="px-2.5 py-1 rounded-[8px] text-[11.5px] font-semibold cursor-pointer border bg-[#f5c518]/20 text-[#f5c518] border-[#f5c518]/60"
                                >
                                    .{ext}
                                </button>
                            ))}

                        <form onSubmit={handleAddCustomExtension} className="inline-flex items-center gap-1 ml-1">
                            <input
                                type="text"
                                value={customExtInput}
                                onChange={(e) => setCustomExtInput(e.target.value)}
                                placeholder="Uzantı ekle (ör. thd)"
                                className="bg-[#0e1518] border border-[#2a343c] focus:border-[#f5c518] rounded-[8px] px-2.5 py-1 text-[11.5px] text-[#f9f8ff] placeholder:text-[#6b7280] outline-none w-[140px]"
                            />
                            <button
                                type="submit"
                                className="px-2.5 py-1 rounded-[8px] text-[11.5px] font-semibold bg-[#1f2830] text-[#d1d5db] hover:text-[#f9f8ff] border border-[#2a343c] cursor-pointer"
                            >
                                Ekle
                            </button>
                        </form>
                    </div>
                </section>
            )}
        </AdminLayout>
    );
}
