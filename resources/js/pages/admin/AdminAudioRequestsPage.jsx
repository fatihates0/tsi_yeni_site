import React, { useCallback, useEffect, useRef, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { Search, Trash2, Plus, Layers, Loader2, Users } from 'lucide-react';
import AdminLayout from './AdminLayout';
import Pagination from '../../components/Pagination';
import { usePageParam } from '../../hooks/usePageParam';
import { api } from '../../lib/api';
import { useApp } from '../../context/AppContext';
import { usePermission } from '../../hooks/usePermission';

export default function AdminAudioRequestsPage() {
    const { notify } = useApp();
    const { hasPermission } = usePermission();
    const navigate = useNavigate();
    const [items, setItems] = useState([]);
    const [counts, setCounts] = useState({ all: 0, pending: 0, reviewing: 0, in_progress: 0, completed: 0, rejected: 0 });
    const [fulfillingId, setFulfillingId] = useState(null);
    const [meta, setMeta] = useState({ current_page: 1, last_page: 1, total: 0 });
    const [page, setPage] = usePageParam();
    const [statusFilter, setStatusFilter] = useState('pending');
    const [search, setSearch] = useState('');
    const prevFilterRef = useRef(`${statusFilter}:${search}`);
    const [loading, setLoading] = useState(true);
    const [selectedIds, setSelectedIds] = useState([]);
    const [bulkStatus, setBulkStatus] = useState('reviewing');
    const [bulkBusy, setBulkBusy] = useState(false);

    const load = useCallback(async () => {
        setLoading(true);
        try {
            const params = new URLSearchParams({ page: String(page) });
            if (statusFilter !== 'all') params.set('status', statusFilter);
            if (search.trim()) params.set('search', search.trim());
            const res = await api.get(`/admin/audio-requests?${params.toString()}`);
            setItems(res.data || []);
            if (res.counts) setCounts(res.counts);
            if (res.meta) setMeta(res.meta);
        } catch (err) {
            notify(err.message || 'İstekler yüklenemedi.', 'error');
        } finally {
            setLoading(false);
        }
    }, [page, statusFilter, search, notify]);

    useEffect(() => {
        const timer = setTimeout(load, search.trim() ? 250 : 0);
        return () => clearTimeout(timer);
    }, [load, search]);

    useEffect(() => {
        const key = `${statusFilter}:${search}`;
        if (prevFilterRef.current !== key) {
            prevFilterRef.current = key;
            setPage(1, { replace: true });
        }
    }, [statusFilter, search, setPage]);

    useEffect(() => {
        setSelectedIds([]);
    }, [statusFilter, search, page]);

    const allSelected = items.length > 0 && items.every((i) => selectedIds.includes(i.id));

    const toggleSelectAll = () => {
        if (allSelected) {
            setSelectedIds([]);
        } else {
            setSelectedIds(items.map((i) => i.id));
        }
    };

    const toggleSelect = (id) => {
        setSelectedIds((prev) => (prev.includes(id) ? prev.filter((x) => x !== id) : [...prev, id]));
    };

    const handleBulkStatus = async () => {
        if (selectedIds.length === 0) return;
        setBulkBusy(true);
        try {
            const res = await api.post('/admin/audio-requests/bulk-status', {
                ids: selectedIds,
                status: bulkStatus,
            });
            notify(res.message || 'İstekler güncellendi.');
            setSelectedIds([]);
            load();
        } catch (err) {
            notify(err.message || 'Toplu güncelleme başarısız.', 'error');
        } finally {
            setBulkBusy(false);
        }
    };

    const updateStatus = async (id, status) => {
        try {
            const res = await api.put(`/admin/audio-requests/${id}`, { status });
            notify(res.message || 'Durum güncellendi.');
            load();
        } catch (err) {
            notify(err.message || 'Güncellenemedi.', 'error');
        }
    };

    const handleFulfill = async (item) => {
        setFulfillingId(item.id);
        try {
            const res = await api.post(`/admin/audio-requests/${item.id}/fulfill`);
            notify(res.message || 'Talep karşılandı olarak güncellendi.');
            navigate(`/admin/media?tracks=${res.media_id}`);
        } catch (err) {
            notify(err.message || 'İşlem başarısız.', 'error');
        } finally {
            setFulfillingId(null);
        }
    };

    const handleDelete = async (id) => {
        if (!window.confirm('Bu ses isteği silinsin mi?')) return;
        try {
            const res = await api.delete(`/admin/audio-requests/${id}`);
            notify(res.message || 'Silindi.');
            load();
        } catch (err) {
            notify(err.message || 'Silinemedi.', 'error');
        }
    };

    return (
        <AdminLayout
            title="Ses İstekleri"
            subtitle="Kullanıcıların IMDb ID üzerinden oluşturduğu içerik talepleri"
        >
            <div className="flex flex-wrap items-center justify-between gap-3">
                <div className="flex items-center gap-2 flex-wrap">
                    {[
                        { value: 'pending', label: 'Yeni' },
                        { value: 'reviewing', label: 'İnceleniyor' },
                        { value: 'in_progress', label: 'Hazırlanıyor' },
                        { value: 'completed', label: 'Eklendi' },
                        { value: 'rejected', label: 'Reddedildi' },
                        { value: 'all', label: 'Tümü' },
                    ].map((tab) => (
                        <button
                            key={tab.value}
                            onClick={() => setStatusFilter(tab.value)}
                            className={`px-3.5 py-2 rounded-[12px] text-[12px] font-semibold cursor-pointer ${statusFilter === tab.value
                                    ? 'bg-[#f5c518] text-[#0e1518]'
                                    : 'bg-[#1f2830] text-[#f9f8ff] hover:bg-[#263038]'
                                }`}
                        >
                            {tab.label} ({counts[tab.value] ?? 0})
                        </button>
                    ))}
                </div>
                <div className="bg-[#1f2830] border border-[#2a343c] rounded-[12px] px-3 py-2 flex items-center gap-2 w-full sm:w-64">
                    <Search className="size-4 text-[#959ca3] shrink-0" />
                    <input
                        type="text"
                        value={search}
                        onChange={(e) => setSearch(e.target.value)}
                        placeholder="IMDb ID, başlık veya üye ara..."
                        className="bg-transparent text-[13px] text-[#f9f8ff] placeholder-[#959ca3] outline-none w-full"
                    />
                </div>
            </div>

            {loading ? (
                <div className="flex flex-col gap-2.5">
                    {Array.from({ length: 4 }).map((_, i) => (
                        <div key={i} className="h-[74px] rounded-[16px] bg-[#161e24] animate-pulse" />
                    ))}
                </div>
            ) : items.length === 0 ? (
                <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-10 text-center text-[14px] text-[#959ca3]">
                    Kayıtlı ses isteği bulunamadı.
                </div>
            ) : (
                <>
                    {hasPermission('audio_requests.approve') && (
                        <div className="flex items-center justify-between gap-3 flex-wrap px-1">
                            <label className="flex items-center gap-2 text-[12px] font-medium text-[#959ca3] cursor-pointer select-none">
                                <input
                                    type="checkbox"
                                    checked={allSelected}
                                    onChange={toggleSelectAll}
                                    className="accent-[#f5c518] size-4 cursor-pointer"
                                />
                                Tümünü Seç ({items.length})
                            </label>

                            {selectedIds.length > 0 && (
                                <div className="flex items-center gap-2 flex-wrap bg-[#1a2329] border border-[#f5c518]/40 rounded-[12px] px-3 py-1.5">
                                    <span className="text-[12px] font-semibold text-[#f5c518]">
                                        {selectedIds.length} istek seçildi
                                    </span>
                                    <select
                                        value={bulkStatus}
                                        onChange={(e) => setBulkStatus(e.target.value)}
                                        className="bg-[#1f2830] border border-[#2a343c] rounded-[8px] px-2.5 py-1 text-[12px] font-semibold text-[#f9f8ff] outline-none cursor-pointer"
                                    >
                                        <option value="pending">Yeni</option>
                                        <option value="reviewing">İnceleniyor</option>
                                        <option value="in_progress">Hazırlanıyor</option>
                                        <option value="completed">Eklendi</option>
                                        <option value="rejected">Reddedildi</option>
                                    </select>
                                    <button
                                        type="button"
                                        onClick={handleBulkStatus}
                                        disabled={bulkBusy}
                                        className="bg-[#f5c518] hover:brightness-105 text-[#0e1518] text-[12px] font-bold px-3 py-1 rounded-[8px] cursor-pointer disabled:opacity-50"
                                    >
                                        {bulkBusy ? 'Uygulanıyor...' : 'Uygula'}
                                    </button>
                                    <button
                                        type="button"
                                        onClick={() => setSelectedIds([])}
                                        className="text-[11px] text-[#959ca3] hover:text-[#f9f8ff] cursor-pointer px-1"
                                    >
                                        Temizle
                                    </button>
                                </div>
                            )}
                        </div>
                    )}

                    <div className="flex flex-col gap-2.5">
                        {items.map((item) => (
                            <div
                                key={item.id}
                                className={`bg-[#161e24] border rounded-[16px] px-5 py-3.5 flex flex-wrap items-center justify-between gap-4 transition-colors ${
                                    selectedIds.includes(item.id) ? 'border-[#f5c518]/60' : 'border-[#2a343c]'
                                }`}
                            >
                                <div className="flex items-center gap-3.5 min-w-0 flex-1">
                                    {hasPermission('audio_requests.approve') && (
                                        <input
                                            type="checkbox"
                                            checked={selectedIds.includes(item.id)}
                                            onChange={() => toggleSelect(item.id)}
                                            className="accent-[#f5c518] size-4 shrink-0 cursor-pointer"
                                        />
                                    )}
                                    {item.poster_url ? (
                                        <img
                                            src={item.poster_url}
                                            alt={item.title || item.imdb_id}
                                            className="w-[38px] h-[54px] rounded-[6px] object-cover shrink-0 bg-[#0e1518]"
                                        />
                                    ) : (
                                        <div className="w-[38px] h-[54px] rounded-[6px] bg-[#1f2830] flex items-center justify-center text-[10px] font-mono text-[#959ca3] shrink-0">
                                            IMDb
                                        </div>
                                    )}
                                    <div className="min-w-0">
                                        <p className="font-semibold text-[14px] text-[#f9f8ff] truncate">
                                            {item.title || item.imdb_id}
                                            {item.release_year ? ` (${item.release_year})` : ''}
                                        </p>
                                        <p className="text-[11px] text-[#959ca3] mt-0.5 flex items-center gap-2 flex-wrap">
                                            <span
                                                className={`px-2 py-0.5 rounded-[6px] text-[10px] font-semibold ${item.request_kind === 'high_bitrate'
                                                        ? 'bg-[#f59e0b]/15 text-[#fbbf24]'
                                                        : 'bg-[#2a343c] text-[#d5dbe0]'
                                                    }`}
                                            >
                                                {item.request_kind === 'high_bitrate' ? 'Ses İşleme Talebi' : 'Yeni İçerik Talebi'}
                                            </span>
                                            <span className="px-2 py-0.5 rounded-[6px] text-[10px] font-semibold bg-[#f5c518]/10 text-[#f5c518] flex items-center gap-1">
                                                <Users className="size-3" />
                                                {item.requester_count ?? 1} kişi istedi
                                            </span>
                                            <a
                                                href={`https://www.imdb.com/title/${item.imdb_id}/`}
                                                target="_blank"
                                                rel="noreferrer"
                                                className="font-mono text-[#f5c518] hover:underline"
                                            >
                                                {item.imdb_id}
                                            </a>
                                            <span>•</span>
                                            <span>{item.user?.name || 'Üye'}</span>
                                            <span>•</span>
                                            <span>{new Date(item.created_at).toLocaleDateString('tr-TR')}</span>
                                        </p>
                                    </div>
                                </div>
                                <div className="flex items-center gap-2 shrink-0 flex-wrap">
                                    {hasPermission('audio_requests.approve') && (
                                        <button
                                            type="button"
                                            onClick={() => handleFulfill(item)}
                                            disabled={fulfillingId === item.id || item.status === 'completed' || item.status === 'rejected'}
                                            className="bg-[#f5c518] hover:brightness-105 text-[#0e1518] text-[12px] font-bold px-3 py-2 rounded-[10px] flex items-center gap-1.5 cursor-pointer disabled:opacity-60"
                                        >
                                            {fulfillingId === item.id ? (
                                                <Loader2 className="size-3.5 animate-spin" />
                                            ) : item.resolved_media_id ? (
                                                <Layers className="size-3.5" />
                                            ) : (
                                                <Plus className="size-3.5" />
                                            )}
                                            {item.resolved_media_id ? 'Ses Ekle' : 'İçerik Oluştur'}
                                        </button>
                                    )}
                                    <select
                                        value={item.status}
                                        disabled={!hasPermission('audio_requests.edit')}
                                        onChange={(e) => updateStatus(item.id, e.target.value)}
                                        className="bg-[#1f2830] border border-[#2a343c] rounded-[10px] px-3 py-2 text-[12px] font-semibold text-[#f5c518] outline-none cursor-pointer disabled:opacity-60 disabled:cursor-not-allowed"
                                    >
                                        <option value="pending">Yeni</option>
                                        <option value="reviewing">İnceleniyor</option>
                                        <option value="in_progress">Hazırlanıyor</option>
                                        <option value="completed">Eklendi</option>
                                        <option value="rejected">Reddedildi</option>
                                    </select>
                                    {hasPermission('audio_requests.delete') && (
                                        <button
                                            type="button"
                                            onClick={() => handleDelete(item.id)}
                                            className="p-2 rounded-[10px] text-[#959ca3] hover:text-[#f87171] hover:bg-[#ef4444]/10 cursor-pointer"
                                        >
                                            <Trash2 className="size-4" />
                                        </button>
                                    )}
                                </div>
                            </div>
                        ))}
                    </div>
                    <Pagination page={page} totalPages={meta.last_page} onPageChange={setPage} />
                </>
            )}
        </AdminLayout>
    );
}
