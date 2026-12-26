import React, { useCallback, useEffect, useState } from 'react';
import { useSearchParams } from 'react-router-dom';
import {
    AlertTriangle,
    ArrowRight,
    CheckCircle2,
    Clock,
    FileAudio,
    FileText,
    History,
    Loader2,
    Play,
    RefreshCw,
    RotateCcw,
    Search,
    Tags,
    XCircle,
} from 'lucide-react';
import AdminLayout from './AdminLayout';
import { api } from '../../lib/api';
import { useApp } from '../../context/AppContext';

const inputCls =
    'bg-[#1f2830] border border-[#2a343c] focus:border-[#f5c518] rounded-[12px] px-[14px] py-[10px] text-[#f9f8ff] placeholder-[#6c757d] text-[13px] outline-none w-full';

const STATUS_BADGE = {
    pending: { label: 'Bekliyor', cls: 'bg-[#1f2830] text-[#959ca3] border-[#2a343c]' },
    processing: { label: 'İşleniyor', cls: 'bg-amber-500/15 text-amber-300 border-amber-500/35' },
    completed: { label: 'Tamamlandı', cls: 'bg-emerald-500/15 text-emerald-300 border-emerald-500/35' },
    completed_with_errors: { label: 'Kısmen Tamamlandı', cls: 'bg-amber-500/15 text-amber-300 border-amber-500/35' },
    failed: { label: 'Başarısız', cls: 'bg-red-500/15 text-red-300 border-red-500/35' },
    succeeded: { label: 'Başarılı', cls: 'bg-emerald-500/15 text-emerald-300 border-emerald-500/35' },
    skipped: { label: 'Atlandı', cls: 'bg-[#1f2830] text-[#959ca3] border-[#2a343c]' },
};

export default function AdminBulkRenamePage() {
    const { notify } = useApp();
    const [searchParams] = useSearchParams();

    const [form, setForm] = useState({
        search: searchParams.get('search') || '',
        replace: searchParams.get('replace') || '',
        target_scope: 'all',
        case_sensitive: true,
        sync_source_mapping: true,
        skip_conflicts: true,
    });

    const [previewing, setPreviewing] = useState(false);
    const [preview, setPreview] = useState(null);
    const [confirmModalOpen, setConfirmModalOpen] = useState(false);
    const [executing, setExecuting] = useState(false);

    const [batches, setBatches] = useState([]);
    const [loadingBatches, setLoadingBatches] = useState(true);
    const [selectedBatchId, setSelectedBatchId] = useState(null);
    const [batchDetail, setBatchDetail] = useState(null);
    const [detailFilter, setDetailFilter] = useState('all');
    const [retryingId, setRetryingId] = useState(null);

    const loadBatches = useCallback(async () => {
        try {
            const res = await api.get('/admin/bulk-rename/batches');
            setBatches(Array.isArray(res?.data) ? res.data : []);
        } catch (err) {
            notify(err.message || 'İşlem geçmişi yüklenemedi.', 'error');
        } finally {
            setLoadingBatches(false);
        }
    }, [notify]);

    const loadBatchDetail = useCallback(
        async (id, statusFilter = detailFilter) => {
            if (!id) return;
            try {
                const query = statusFilter && statusFilter !== 'all' ? `?status=${statusFilter}` : '';
                const res = await api.get(`/admin/bulk-rename/batches/${id}${query}`);
                setBatchDetail(res);
            } catch (err) {
                notify(err.message || 'İşlem detayı yüklenemedi.', 'error');
            }
        },
        [detailFilter, notify]
    );

    useEffect(() => {
        loadBatches();
    }, [loadBatches]);

    // Auto-poll while any batch is processing
    useEffect(() => {
        const hasActive = batches.some((b) => b.status === 'processing' || b.status === 'pending');
        if (!hasActive) return;

        const id = setInterval(() => {
            loadBatches();
            if (selectedBatchId) {
                loadBatchDetail(selectedBatchId, detailFilter);
            }
        }, 2500);

        return () => clearInterval(id);
    }, [batches, selectedBatchId, detailFilter, loadBatches, loadBatchDetail]);

    const runPreview = useCallback(
        async (payload) => {
            if (!payload.search.trim()) {
                notify('Lütfen aranacak bir değer girin.', 'error');
                return;
            }
            setPreviewing(true);
            try {
                const res = await api.post('/admin/bulk-rename/preview', payload);
                setPreview(res);
            } catch (err) {
                notify(err.message || 'Ön izleme oluşturulamadı.', 'error');
            } finally {
                setPreviewing(false);
            }
        },
        [notify]
    );

    // Auto-preview if navigated from AdminSourcesPage with ?search=...&replace=...
    useEffect(() => {
        const initialSearch = searchParams.get('search');
        const initialReplace = searchParams.get('replace');
        if (initialSearch && initialReplace !== null) {
            runPreview({
                search: initialSearch,
                replace: initialReplace,
                target_scope: 'all',
                case_sensitive: true,
                sync_source_mapping: true,
            });
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    const handlePreviewSubmit = (e) => {
        e.preventDefault();
        runPreview(form);
    };

    const handleExecute = async () => {
        if (!preview || preview.summary.ready_count === 0) return;
        setExecuting(true);
        try {
            const res = await api.post('/admin/bulk-rename/execute', form);
            notify(res.message || 'Toplu yeniden adlandırma başlatıldı.');
            setConfirmModalOpen(false);
            setPreview(null);
            await loadBatches();
            if (res?.data?.id) {
                setSelectedBatchId(res.data.id);
                loadBatchDetail(res.data.id, 'all');
            }
        } catch (err) {
            notify(err.message || 'İşlem başlatılamadı.', 'error');
        } finally {
            setExecuting(false);
        }
    };

    const handleRetryFailed = async (batchId) => {
        setRetryingId(batchId);
        try {
            const res = await api.post(`/admin/bulk-rename/batches/${batchId}/retry-failed`);
            notify(res.message || 'Başarısız dosyalar yeniden kuyruğa alındı.');
            await loadBatches();
            if (selectedBatchId === batchId) {
                loadBatchDetail(batchId, detailFilter);
            }
        } catch (err) {
            notify(err.message || 'Yeniden deneme başarısız.', 'error');
        } finally {
            setRetryingId(null);
        }
    };

    return (
        <AdminLayout
            title="Toplu Dosya Adı Değiştirme"
            subtitle="Mevcut ses ve altyazı dosyalarını depolama sunucusu, veritabanı ve kaynak eşleştirmeleriyle senkronize şekilde toplu yeniden adlandırın"
        >
            {/* Filter & Replace Form */}
            <form
                onSubmit={handlePreviewSubmit}
                className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-5 flex flex-col gap-4"
            >
                <div className="grid grid-cols-1 md:grid-cols-3 gap-4">
                    <label className="flex flex-col gap-1.5 text-[12px]">
                        <span className="text-[#959ca3] font-medium">Aranacak Değer (Eski)</span>
                        <input
                            type="text"
                            required
                            value={form.search}
                            onChange={(e) => setForm((f) => ({ ...f, search: e.target.value }))}
                            placeholder="Örn: AMZN"
                            className={inputCls}
                        />
                    </label>

                    <label className="flex flex-col gap-1.5 text-[12px]">
                        <span className="text-[#959ca3] font-medium">Yeni Değer</span>
                        <input
                            type="text"
                            required
                            value={form.replace}
                            onChange={(e) => setForm((f) => ({ ...f, replace: e.target.value }))}
                            placeholder="Örn: PrimeVideo"
                            className={inputCls}
                        />
                    </label>

                    <label className="flex flex-col gap-1.5 text-[12px]">
                        <span className="text-[#959ca3] font-medium">Hedef Dosya Türü</span>
                        <select
                            value={form.target_scope}
                            onChange={(e) => setForm((f) => ({ ...f, target_scope: e.target.value }))}
                            className={inputCls}
                        >
                            <option value="all">Ses ve Altyazı Dosyaları (Tümü)</option>
                            <option value="audio">Yalnızca Ses Dosyaları</option>
                            <option value="subtitle">Yalnızca Altyazı Dosyaları</option>
                        </select>
                    </label>
                </div>

                <div className="flex flex-wrap items-center justify-between gap-4 pt-1">
                    <div className="flex flex-wrap items-center gap-5 text-[12.5px] text-[#d1d5db]">
                        <label className="flex items-center gap-2 cursor-pointer">
                            <input
                                type="checkbox"
                                checked={form.case_sensitive}
                                onChange={(e) => setForm((f) => ({ ...f, case_sensitive: e.target.checked }))}
                                className="accent-[#f5c518] size-4"
                            />
                            <span>Büyük/küçük harf duyarlı</span>
                        </label>

                        <label className="flex items-center gap-2 cursor-pointer">
                            <input
                                type="checkbox"
                                checked={form.sync_source_mapping}
                                onChange={(e) => setForm((f) => ({ ...f, sync_source_mapping: e.target.checked }))}
                                className="accent-[#f5c518] size-4"
                            />
                            <span>Ses kaynağı eşleştirmelerini otomatik güncelle</span>
                        </label>

                        <label className="flex items-center gap-2 cursor-pointer">
                            <input
                                type="checkbox"
                                checked={form.skip_conflicts}
                                onChange={(e) => setForm((f) => ({ ...f, skip_conflicts: e.target.checked }))}
                                className="accent-[#f5c518] size-4"
                            />
                            <span>Çakışan dosyaları otomatik atla</span>
                        </label>
                    </div>

                    <button
                        type="submit"
                        disabled={previewing}
                        className="flex items-center gap-2 bg-[#f5c518] hover:brightness-105 disabled:opacity-50 text-[#0e1518] font-bold text-[13px] px-5 py-2.5 rounded-[12px] cursor-pointer"
                    >
                        {previewing ? <Loader2 className="size-4 animate-spin" /> : <Search className="size-4" />}
                        {previewing ? 'Taranıyor...' : 'Ön İzleme Oluştur'}
                    </button>
                </div>
            </form>

            {/* Preview & Confirmation Panel */}
            {preview && (
                <div className="bg-[#161e24] border border-[#f5c518]/35 rounded-[18px] p-5 flex flex-col gap-4">
                    <div className="flex flex-wrap items-center justify-between gap-3">
                        <div>
                            <h2 className="font-bold text-[16px] text-[#f9f8ff]">
                                Ön İzleme ve Onay
                            </h2>
                            <p className="text-[12px] text-[#959ca3]">
                                Değişiklikler onayınızdan sonra arka plan kuyruğu üzerinden uygulanacaktır.
                            </p>
                        </div>

                        <div className="flex items-center gap-2.5">
                            <button
                                type="button"
                                onClick={() => setPreview(null)}
                                className="bg-[#1f2830] hover:bg-[#263038] border border-[#2a343c] text-[#959ca3] hover:text-[#f9f8ff] text-[12.5px] font-semibold px-4 py-2 rounded-[10px] cursor-pointer"
                            >
                                Kapat
                            </button>
                            <button
                                type="button"
                                disabled={
                                    executing
                                    || preview.summary.ready_count === 0
                                    || (!form.skip_conflicts && preview.summary.conflict_count > 0)
                                }
                                onClick={() => setConfirmModalOpen(true)}
                                className="flex items-center gap-2 bg-emerald-500 hover:bg-emerald-400 disabled:opacity-50 text-[#0e1518] font-bold text-[13px] px-5 py-2 rounded-[10px] cursor-pointer"
                            >
                                <Play className="size-4" />
                                {`${preview.summary.ready_count} Dosyayı Yeniden Adlandır`}
                            </button>
                        </div>
                    </div>

                    {/* Summary Metrics */}
                    <div className="grid grid-cols-2 sm:grid-cols-5 gap-3">
                        <div className="bg-[#12191e] border border-[#2a343c] rounded-[12px] p-3">
                            <span className="text-[11px] text-[#959ca3]">Toplam Eşleşen</span>
                            <p className="text-[20px] font-bold text-[#f9f8ff]">{preview.summary.total_matched}</p>
                        </div>
                        <div className="bg-[#12191e] border border-[#2a343c] rounded-[12px] p-3">
                            <span className="text-[11px] text-[#959ca3] flex items-center gap-1">
                                <FileAudio className="size-3 text-[#f5c518]" /> Ses Dosyası
                            </span>
                            <p className="text-[20px] font-bold text-[#f9f8ff]">{preview.summary.audio_count}</p>
                        </div>
                        <div className="bg-[#12191e] border border-[#2a343c] rounded-[12px] p-3">
                            <span className="text-[11px] text-[#959ca3] flex items-center gap-1">
                                <FileText className="size-3 text-sky-400" /> Altyazı Dosyası
                            </span>
                            <p className="text-[20px] font-bold text-[#f9f8ff]">{preview.summary.subtitle_count}</p>
                        </div>
                        <div className="bg-[#12191e] border border-[#2a343c] rounded-[12px] p-3">
                            <span className="text-[11px] text-[#959ca3] flex items-center gap-1">
                                <Tags className="size-3 text-emerald-400" /> Kaynak Güncellemesi
                            </span>
                            <p className="text-[20px] font-bold text-emerald-300">{preview.summary.source_updates_count}</p>
                        </div>
                        <div className="bg-[#12191e] border border-[#2a343c] rounded-[12px] p-3">
                            <span className="text-[11px] text-[#959ca3] flex items-center gap-1">
                                <AlertTriangle className="size-3 text-red-400" /> Çakışma
                            </span>
                            <p
                                className={`text-[20px] font-bold ${preview.summary.conflict_count > 0 ? 'text-red-400' : 'text-[#959ca3]'
                                    }`}
                            >
                                {preview.summary.conflict_count}
                            </p>
                        </div>
                    </div>

                    {/* Detected Source Mapping Banner */}
                    {preview.source_mapping?.to_source && (
                        <div className="bg-emerald-500/10 border border-emerald-500/30 rounded-[12px] px-4 py-3 text-[12.5px] text-emerald-200 flex items-center gap-2.5">
                            <Tags className="size-4 text-emerald-400 shrink-0" />
                            <span>
                                Otomatik Kaynak Eşleştirmesi:{' '}
                                <strong className="text-white">
                                    {preview.source_mapping.to_source.name}
                                </strong>{' '}
                                ({preview.source_mapping.to_source.file_label || preview.source_mapping.to_source.name}) kaynağı tespit edildi.
                                {form.sync_source_mapping
                                    ? ` ${preview.summary.source_updates_count} ses dosyasının kaynak ilişkisi otomatik güncellenecek.`
                                    : ' Kaynak senkronizasyonu kapalı olduğu için yalnızca dosya adları değişecek.'}
                            </span>
                        </div>
                    )}

                    {/* Preview Table */}
                    {preview.items.length === 0 ? (
                        <div className="text-center py-8 text-[13px] text-[#959ca3]">
                            Belirtilen filtreyle eşleşen dosya bulunamadı.
                        </div>
                    ) : (
                        <div className="overflow-x-auto border border-[#2a343c] rounded-[14px]">
                            <table className="w-full text-left text-[12px]">
                                <thead className="bg-[#12191e] text-[#959ca3] border-b border-[#2a343c]">
                                    <tr>
                                        <th className="px-3.5 py-2.5 font-semibold">Tür</th>
                                        <th className="px-3.5 py-2.5 font-semibold">İçerik / Depolama</th>
                                        <th className="px-3.5 py-2.5 font-semibold">Mevcut Ad</th>
                                        <th className="px-3.5 py-2.5 font-semibold">Yeni Ad</th>
                                        <th className="px-3.5 py-2.5 font-semibold">Durum</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-[#2a343c]/60">
                                    {preview.items.map((item) => (
                                        <tr
                                            key={`${item.item_type}-${item.item_id}`}
                                            className={item.has_conflict ? 'bg-red-500/8' : 'hover:bg-[#1b242b]/60'}
                                        >
                                            <td className="px-3.5 py-2.5 whitespace-nowrap">
                                                <span
                                                    className={`px-2 py-0.5 rounded text-[11px] font-semibold ${item.item_type === 'audio'
                                                            ? 'bg-[#f5c518]/15 text-[#f5c518]'
                                                            : 'bg-sky-500/15 text-sky-300'
                                                        }`}
                                                >
                                                    {item.item_type === 'audio' ? 'Ses' : 'Altyazı'}
                                                </span>
                                            </td>
                                            <td className="px-3.5 py-2.5">
                                                <div className="font-medium text-[#f9f8ff] truncate max-w-[200px]">
                                                    {item.media_title}
                                                </div>
                                                <div className="text-[11px] text-[#959ca3]">{item.gateway_name}</div>
                                            </td>
                                            <td className="px-3.5 py-2.5 font-mono text-[11.5px] text-[#959ca3] break-all max-w-[280px]">
                                                {item.old_file_name}
                                            </td>
                                            <td className="px-3.5 py-2.5 font-mono text-[11.5px] text-[#f9f8ff] break-all max-w-[280px]">
                                                <div className="flex items-center gap-1.5">
                                                    <ArrowRight className="size-3 text-[#f5c518] shrink-0" />
                                                    <span>{item.new_file_name}</span>
                                                </div>
                                                {item.source_changed && (
                                                    <div className="text-[10.5px] text-emerald-300 mt-0.5 font-sans">
                                                        Kaynak: {item.old_source_name || 'Yok'} → {item.new_source_name}
                                                    </div>
                                                )}
                                            </td>
                                            <td className="px-3.5 py-2.5 whitespace-nowrap">
                                                {item.has_conflict ? (
                                                    <span
                                                        title={item.conflict_reason}
                                                        className="inline-flex items-center gap-1 text-red-300 text-[11px] font-semibold"
                                                    >
                                                        <AlertTriangle className="size-3.5" />
                                                        {item.conflict_reason}
                                                    </span>
                                                ) : (
                                                    <span className="inline-flex items-center gap-1 text-emerald-300 text-[11px] font-semibold">
                                                        <CheckCircle2 className="size-3.5" />
                                                        Hazır
                                                    </span>
                                                )}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}

                    {preview.preview_truncated && (
                        <p className="text-[11.5px] text-[#959ca3]">
                            Ön izleme tablosunda ilk 500 kayıt gösteriliyor. Onayladığınızda eşleşen tüm ({preview.summary.ready_count}) dosya işlenecektir.
                        </p>
                    )}
                </div>
            )}

            {/* History & Progress Panel */}
            <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-5 flex flex-col gap-4">
                <div className="flex items-center justify-between gap-3">
                    <h2 className="font-bold text-[16px] text-[#f9f8ff] flex items-center gap-2">
                        <History className="size-4 text-[#f5c518]" /> İşlem Geçmişi ve Kuyruk Takibi
                    </h2>
                    <button
                        type="button"
                        onClick={loadBatches}
                        className="flex items-center gap-1.5 bg-[#1f2830] hover:bg-[#263038] border border-[#2a343c] text-[#d1d5db] text-[12px] font-semibold px-3 py-1.5 rounded-[10px] cursor-pointer"
                    >
                        <RefreshCw className="size-3.5" /> Yenile
                    </button>
                </div>

                {loadingBatches ? (
                    <div className="text-[13px] text-[#959ca3] py-6 text-center">Yükleniyor...</div>
                ) : batches.length === 0 ? (
                    <div className="text-[13px] text-[#959ca3] py-6 text-center">
                        Henüz toplu dosya adı değiştirme işlemi yapılmamış.
                    </div>
                ) : (
                    <div className="flex flex-col gap-3">
                        {batches.map((batch) => {
                            const badge = STATUS_BADGE[batch.status] || STATUS_BADGE.pending;
                            const pct =
                                batch.total_items > 0
                                    ? Math.min(100, Math.round((batch.processed_items / batch.total_items) * 100))
                                    : 0;
                            const isSelected = selectedBatchId === batch.id;

                            return (
                                <div
                                    key={batch.id}
                                    className={`bg-[#12191e] border rounded-[14px] p-4 flex flex-col gap-3 transition-colors ${isSelected ? 'border-[#f5c518]/60' : 'border-[#2a343c]'
                                        }`}
                                >
                                    <div className="flex flex-wrap items-center justify-between gap-3">
                                        <div className="flex flex-wrap items-center gap-2.5">
                                            <span className="font-mono text-[12px] font-bold text-[#f5c518]">
                                                #{batch.id}
                                            </span>
                                            <span className="font-mono text-[12.5px] text-[#f9f8ff] bg-[#1b242b] px-2.5 py-0.5 rounded">
                                                {batch.search} → {batch.replace}
                                            </span>
                                            <span className={`px-2.5 py-0.5 rounded-full text-[11px] font-bold border ${badge.cls}`}>
                                                {badge.label}
                                            </span>
                                        </div>

                                        <div className="flex items-center gap-2 text-[12px]">
                                            {batch.failed_items > 0 && batch.status !== 'processing' && (
                                                <button
                                                    type="button"
                                                    disabled={retryingId === batch.id}
                                                    onClick={() => handleRetryFailed(batch.id)}
                                                    className="flex items-center gap-1.5 bg-amber-500/15 hover:bg-amber-500/25 border border-amber-500/40 text-amber-200 font-semibold px-3 py-1.5 rounded-[8px] cursor-pointer"
                                                >
                                                    <RotateCcw className="size-3.5" />
                                                    {retryingId === batch.id ? 'Başlatılıyor...' : 'Başarısızları Yeniden Dene'}
                                                </button>
                                            )}
                                            <button
                                                type="button"
                                                onClick={() => {
                                                    if (isSelected) {
                                                        setSelectedBatchId(null);
                                                        setBatchDetail(null);
                                                    } else {
                                                        setSelectedBatchId(batch.id);
                                                        setDetailFilter('all');
                                                        loadBatchDetail(batch.id, 'all');
                                                    }
                                                }}
                                                className="bg-[#1f2830] hover:bg-[#263038] border border-[#2a343c] text-[#f9f8ff] font-semibold px-3 py-1.5 rounded-[8px] cursor-pointer"
                                            >
                                                {isSelected ? 'Detayı Gizle' : 'Detayları Gör'}
                                            </button>
                                        </div>
                                    </div>

                                    <div className="flex flex-wrap items-center justify-between gap-3 text-[12px] text-[#959ca3]">
                                        <div className="flex flex-wrap items-center gap-4">
                                            <span>
                                                İlerleme:{' '}
                                                <strong className="text-[#f9f8ff]">
                                                    {batch.processed_items} / {batch.total_items}
                                                </strong>{' '}
                                                (%{pct})
                                            </span>
                                            <span className="text-emerald-300">
                                                Başarılı: <strong>{batch.succeeded_items}</strong>
                                            </span>
                                            {batch.failed_items > 0 && (
                                                <span className="text-red-400">
                                                    Başarısız: <strong>{batch.failed_items}</strong>
                                                </span>
                                            )}
                                            {batch.skipped_items > 0 && (
                                                <span>
                                                    Atlanan Çakışma: <strong>{batch.skipped_items}</strong>
                                                </span>
                                            )}
                                        </div>
                                        <div className="flex items-center gap-2 text-[11px]">
                                            <Clock className="size-3.5" />
                                            <span>{new Date(batch.created_at).toLocaleString('tr-TR')}</span>
                                            {batch.user?.name && <span>• {batch.user.name}</span>}
                                        </div>
                                    </div>

                                    <div className="h-1.5 w-full bg-[#1b242b] rounded-full overflow-hidden">
                                        <div
                                            className={`h-full transition-all ${batch.failed_items > 0 ? 'bg-amber-400' : 'bg-emerald-400'
                                                }`}
                                            style={{ width: `${pct}%` }}
                                        />
                                    </div>

                                    {isSelected && batchDetail?.batch?.id === batch.id && (
                                        <div className="mt-2 pt-3 border-t border-[#2a343c] flex flex-col gap-3">
                                            <div className="flex flex-wrap items-center gap-2">
                                                {[
                                                    { key: 'all', label: 'Tümü' },
                                                    { key: 'succeeded', label: 'Başarılı' },
                                                    { key: 'failed', label: 'Başarısız' },
                                                    { key: 'pending', label: 'Bekliyor' },
                                                ].map((tab) => (
                                                    <button
                                                        key={tab.key}
                                                        type="button"
                                                        onClick={() => {
                                                            setDetailFilter(tab.key);
                                                            loadBatchDetail(batch.id, tab.key);
                                                        }}
                                                        className={`px-3 py-1 rounded-[8px] text-[11.5px] font-semibold cursor-pointer ${detailFilter === tab.key
                                                                ? 'bg-[#f5c518] text-[#0e1518]'
                                                                : 'bg-[#1b242b] text-[#959ca3] hover:text-[#f9f8ff]'
                                                            }`}
                                                    >
                                                        {tab.label}
                                                    </button>
                                                ))}
                                            </div>

                                            <div className="overflow-x-auto border border-[#2a343c] rounded-[12px]">
                                                <table className="w-full text-left text-[11.5px]">
                                                    <thead className="bg-[#161e24] text-[#959ca3] border-b border-[#2a343c]">
                                                        <tr>
                                                            <th className="px-3 py-2">Tür</th>
                                                            <th className="px-3 py-2">Eski Dosya Adı</th>
                                                            <th className="px-3 py-2">Yeni Dosya Adı</th>
                                                            <th className="px-3 py-2">Durum / Hata</th>
                                                        </tr>
                                                    </thead>
                                                    <tbody className="divide-y divide-[#2a343c]/50">
                                                        {(batchDetail.items?.data || []).map((row) => {
                                                            const rowBadge = STATUS_BADGE[row.status] || STATUS_BADGE.pending;
                                                            return (
                                                                <tr key={row.id}>
                                                                    <td className="px-3 py-2 whitespace-nowrap">
                                                                        {row.item_type === 'audio' ? 'Ses' : 'Altyazı'}
                                                                    </td>
                                                                    <td className="px-3 py-2 font-mono text-[#959ca3] break-all max-w-[260px]">
                                                                        {row.old_file_name}
                                                                    </td>
                                                                    <td className="px-3 py-2 font-mono text-[#f9f8ff] break-all max-w-[260px]">
                                                                        {row.new_file_name}
                                                                    </td>
                                                                    <td className="px-3 py-2">
                                                                        <span className={`px-2 py-0.5 rounded-full text-[10.5px] font-bold border ${rowBadge.cls}`}>
                                                                            {rowBadge.label}
                                                                        </span>
                                                                        {row.error_message && (
                                                                            <p className="text-[11px] text-red-300 mt-1 flex items-center gap-1">
                                                                                <XCircle className="size-3 shrink-0" />
                                                                                {row.error_message}
                                                                            </p>
                                                                        )}
                                                                    </td>
                                                                </tr>
                                                            );
                                                        })}
                                                    </tbody>
                                                </table>
                                            </div>
                                        </div>
                                    )}
                                </div>
                            );
                        })}
                    </div>
                )}
            </div>

            {confirmModalOpen && preview && (
                <div className="fixed inset-0 z-50 bg-black/70 backdrop-blur-sm flex items-center justify-center p-4">
                    <div className="bg-[#161e24] border border-[#2a343c] rounded-[20px] p-6 max-w-lg w-full flex flex-col gap-4 shadow-2xl">
                        <div className="flex items-start gap-3">
                            <div className="size-10 rounded-[12px] bg-[#f5c518]/15 border border-[#f5c518]/35 flex items-center justify-center shrink-0">
                                <AlertTriangle className="size-5 text-[#f5c518]" />
                            </div>
                            <div>
                                <h3 className="font-bold text-[17px] text-[#f9f8ff]">
                                    Toplu Yeniden Adlandırmayı Onayla
                                </h3>
                                <p className="text-[12.5px] text-[#959ca3] mt-1">
                                    Aşağıdaki işlem depolama sunucusundaki gerçek dosyaları ve veritabanı kayıtlarını güncelleyecektir:
                                </p>
                            </div>
                        </div>

                        <div className="bg-[#12191e] border border-[#2a343c] rounded-[14px] p-4 flex flex-col gap-2 text-[13px]">
                            <div className="flex justify-between">
                                <span className="text-[#959ca3]">Dönüşüm:</span>
                                <span className="font-mono font-bold text-[#f5c518]">
                                    {form.search} → {form.replace}
                                </span>
                            </div>
                            <div className="flex justify-between">
                                <span className="text-[#959ca3]">Değiştirilecek Dosya:</span>
                                <strong className="text-[#f9f8ff]">
                                    {preview.summary.ready_count} dosya ({preview.summary.audio_count} ses, {preview.summary.subtitle_count} altyazı)
                                </strong>
                            </div>
                            {preview.summary.source_updates_count > 0 && form.sync_source_mapping && (
                                <div className="flex justify-between">
                                    <span className="text-[#959ca3]">Kaynak Eşleştirmesi:</span>
                                    <strong className="text-emerald-300">
                                        {preview.summary.source_updates_count} dosya güncellenecek
                                    </strong>
                                </div>
                            )}
                            {preview.summary.conflict_count > 0 && (
                                <div className="flex justify-between">
                                    <span className="text-[#959ca3]">Atlanacak Çakışma:</span>
                                    <strong className="text-amber-300">{preview.summary.conflict_count} dosya</strong>
                                </div>
                            )}
                        </div>

                        <div className="flex items-center justify-end gap-2.5 pt-1">
                            <button
                                type="button"
                                disabled={executing}
                                onClick={() => setConfirmModalOpen(false)}
                                className="bg-[#1f2830] hover:bg-[#263038] border border-[#2a343c] text-[#d1d5db] text-[13px] font-semibold px-4 py-2.5 rounded-[12px] cursor-pointer"
                            >
                                Vazgeç
                            </button>
                            <button
                                type="button"
                                disabled={executing}
                                onClick={handleExecute}
                                className="flex items-center gap-2 bg-emerald-500 hover:bg-emerald-400 disabled:opacity-50 text-[#0e1518] font-bold text-[13px] px-5 py-2.5 rounded-[12px] cursor-pointer"
                            >
                                {executing ? <Loader2 className="size-4 animate-spin" /> : <Play className="size-4" />}
                                {executing ? 'Başlatılıyor...' : 'Evet, Onaylıyorum ve Başlat'}
                            </button>
                        </div>
                    </div>
                </div>
            )}
        </AdminLayout>
    );
}
