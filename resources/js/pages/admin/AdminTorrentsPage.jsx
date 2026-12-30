import React, { useCallback, useEffect, useMemo, useState } from 'react';
import {
    AlertTriangle,
    CheckCircle2,
    HardDrive,
    Loader2,
    RefreshCw,
    Search,
    Trash2,
    Users,
    X,
    XCircle,
} from 'lucide-react';
import AdminLayout from './AdminLayout';
import Pagination from '../../components/Pagination';
import { api } from '../../lib/api';
import { useApp } from '../../context/AppContext';
import { usePageParam } from '../../hooks/usePageParam';

const PER_PAGE = 20;

const STATUS_BADGE = {
    queued: { label: 'Sırada', cls: 'bg-[#f5c518]/15 text-[#f5c518] border-[#f5c518]/30' },
    downloading: { label: 'İndiriliyor', cls: 'bg-sky-500/15 text-sky-400 border-sky-500/30' },
    completed: { label: 'Hazır', cls: 'bg-emerald-500/15 text-emerald-400 border-emerald-500/30' },
    failed: { label: 'Hata', cls: 'bg-rose-500/15 text-rose-400 border-rose-500/30' },
    cancelled: { label: 'İptal Edildi', cls: 'bg-[#2a343c] text-[#959ca3] border-[#2a343c]' },
    expired: { label: 'Silindi / Süresi Doldu', cls: 'bg-[#2a343c] text-[#959ca3] border-[#2a343c]' },
};

function formatBytes(bytes) {
    if (!bytes || bytes <= 0) return '—';
    const gb = bytes / (1024 * 1024 * 1024);
    if (gb >= 1) return `${gb.toFixed(2)} GB`;
    const mb = bytes / (1024 * 1024);
    if (mb >= 1) return `${mb.toFixed(1)} MB`;
    return `${Math.round(bytes / 1024)} KB`;
}

function formatSpeed(bps) {
    if (!bps || bps <= 0) return '0 KB/s';
    const mbps = bps / (1024 * 1024);
    if (mbps >= 1) return `${mbps.toFixed(2)} MB/s`;
    return `${Math.round(bps / 1024)} KB/s`;
}

export default function AdminTorrentsPage() {
    const { notify } = useApp();
    const [torrents, setTorrents] = useState([]);
    const [loading, setLoading] = useState(true);
    const [busyUuid, setBusyUuid] = useState(null);
    const [meta, setMeta] = useState({ current_page: 1, last_page: 1, per_page: PER_PAGE, total: 0 });
    const [summary, setSummary] = useState({
        total_torrents: 0,
        active_torrents: 0,
        completed_torrents: 0,
        unique_users: 0,
    });
    const [searchInput, setSearchInput] = useState('');
    const [searchQuery, setSearchQuery] = useState('');
    const [statusFilter, setStatusFilter] = useState('all');
    const [page, setPage] = usePageParam();

    useEffect(() => {
        const trimmed = searchInput.trim();
        const timer = setTimeout(() => {
            setSearchQuery((prev) => {
                if (prev === trimmed) return prev;
                if (page !== 1) setPage(1);
                return trimmed;
            });
        }, 300);
        return () => clearTimeout(timer);
    }, [searchInput, page, setPage]);

    const loadTorrents = useCallback(async (silent = false) => {
        if (!silent) setLoading(true);
        try {
            const params = new URLSearchParams({
                page: String(page),
                per_page: String(PER_PAGE),
                status: statusFilter,
            });
            if (searchQuery) {
                params.set('search', searchQuery);
            }
            const res = await api.get(`/admin/torrents?${params.toString()}`);
            setTorrents(Array.isArray(res.data) ? res.data : []);
            if (res.meta) setMeta(res.meta);
            if (res.summary) setSummary(res.summary);
        } catch (err) {
            if (!silent) {
                notify(err.message || 'Torrent kayıtları yüklenemedi.', 'error');
                setTorrents([]);
            }
        } finally {
            if (!silent) setLoading(false);
        }
    }, [page, statusFilter, searchQuery, notify]);

    useEffect(() => {
        loadTorrents(false);
    }, [loadTorrents]);

    const hasActive = useMemo(
        () => torrents.some((t) => t.status === 'queued' || t.status === 'downloading'),
        [torrents]
    );

    useEffect(() => {
        if (!hasActive) return undefined;
        const timer = setInterval(() => loadTorrents(true), 4000);
        return () => clearInterval(timer);
    }, [hasActive, loadTorrents]);

    const handleCancel = async (item) => {
        if (!window.confirm(`"${item.title}" torrent indirmesini iptal etmek istediğinize emin misiniz?`)) {
            return;
        }
        setBusyUuid(item.uuid);
        try {
            const res = await api.post(`/admin/torrents/${item.uuid}/cancel`);
            notify(res.message || 'Torrent indirme işlemi iptal edildi.', 'success');
            await loadTorrents(true);
        } catch (err) {
            notify(err.message || 'Torrent iptal edilemedi.', 'error');
        } finally {
            setBusyUuid(null);
        }
    };

    const handleDelete = async (item) => {
        if (!window.confirm(`"${item.title}" torrent kaydını ve (başka kullanan yoksa) önbellek dosyasını silmek istediğinize emin misiniz?`)) {
            return;
        }
        setBusyUuid(item.uuid);
        try {
            const res = await api.delete(`/admin/torrents/${item.uuid}`);
            notify(res.message || 'Torrent kaydı silindi.', 'success');
            await loadTorrents(true);
        } catch (err) {
            notify(err.message || 'Torrent silinemedi.', 'error');
        } finally {
            setBusyUuid(null);
        }
    };

    return (
        <AdminLayout
            title="Torrent İndirmeleri"
            subtitle="Hangi üyenin hangi torrenti indirdiğini görüntüleyin, aktif indirmeleri iptal edin veya silin"
        >
            <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
                <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-5 flex flex-col gap-1.5">
                    <div className="flex items-center justify-between text-[12px] text-[#959ca3]">
                        <span>Toplam Torrent</span>
                        <HardDrive className="size-4 text-[#f5c518]" />
                    </div>
                    <strong className="text-[24px] font-extrabold text-[#f9f8ff] tabular-nums">
                        {summary.total_torrents}
                    </strong>
                </div>
                <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-5 flex flex-col gap-1.5">
                    <div className="flex items-center justify-between text-[12px] text-[#959ca3]">
                        <span>Aktif İndirilen</span>
                        <Loader2 className={`size-4 text-sky-400 ${summary.active_torrents > 0 ? 'animate-spin' : ''}`} />
                    </div>
                    <strong className="text-[24px] font-extrabold text-[#f9f8ff] tabular-nums">
                        {summary.active_torrents}
                    </strong>
                </div>
                <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-5 flex flex-col gap-1.5">
                    <div className="flex items-center justify-between text-[12px] text-[#959ca3]">
                        <span>Tamamlanan</span>
                        <CheckCircle2 className="size-4 text-emerald-400" />
                    </div>
                    <strong className="text-[24px] font-extrabold text-[#f9f8ff] tabular-nums">
                        {summary.completed_torrents}
                    </strong>
                </div>
                <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-5 flex flex-col gap-1.5">
                    <div className="flex items-center justify-between text-[12px] text-[#959ca3]">
                        <span>Benzersiz Üye</span>
                        <Users className="size-4 text-sky-400" />
                    </div>
                    <strong className="text-[24px] font-extrabold text-[#f9f8ff] tabular-nums">
                        {summary.unique_users}
                    </strong>
                </div>
            </div>

            <div className="bg-[#161e24] border border-[#2a343c] rounded-[20px] p-5 flex flex-col gap-4">
                <div className="flex flex-col md:flex-row md:items-center justify-between gap-3">
                    <div className="relative flex-1 max-w-md">
                        <Search className="size-4 text-[#959ca3] absolute left-3.5 top-1/2 -translate-y-1/2 pointer-events-none" />
                        <input
                            type="text"
                            value={searchInput}
                            onChange={(e) => setSearchInput(e.target.value)}
                            placeholder="Üye adı, e-posta, torrent başlığı veya hash ara..."
                            className="w-full h-[40px] pl-10 pr-9 rounded-[12px] bg-[#0e1518] border border-[#2a343c] focus:border-[#f5c518] text-[13px] text-[#f9f8ff] placeholder-[#71787f] outline-none"
                        />
                        {searchInput && (
                            <button
                                type="button"
                                onClick={() => setSearchInput('')}
                                className="absolute right-2.5 top-1/2 -translate-y-1/2 text-[#959ca3] hover:text-[#f9f8ff] cursor-pointer"
                            >
                                <X className="size-4" />
                            </button>
                        )}
                    </div>

                    <div className="flex flex-wrap items-center gap-2">
                        {[
                            { id: 'all', label: 'Tümü' },
                            { id: 'active', label: 'Aktif' },
                            { id: 'completed', label: 'Hazır' },
                            { id: 'failed', label: 'Hata' },
                            { id: 'cancelled', label: 'İptal' },
                        ].map((tab) => (
                            <button
                                key={tab.id}
                                type="button"
                                onClick={() => {
                                    setStatusFilter(tab.id);
                                    if (page !== 1) setPage(1);
                                }}
                                className={`h-[36px] px-3.5 rounded-[10px] text-[12px] font-semibold cursor-pointer transition-colors ${
                                    statusFilter === tab.id
                                        ? 'bg-[#f5c518] text-[#111518]'
                                        : 'bg-[#0e1518] border border-[#2a343c] text-[#b4b5ba] hover:text-[#f9f8ff]'
                                }`}
                            >
                                {tab.label}
                            </button>
                        ))}
                        <button
                            type="button"
                            onClick={() => loadTorrents(false)}
                            disabled={loading}
                            className="inline-flex items-center gap-1.5 h-[36px] px-3.5 rounded-[10px] bg-[#0e1518] border border-[#2a343c] hover:border-[#f5c518] text-[#f9f8ff] text-[12px] font-semibold cursor-pointer disabled:opacity-50"
                        >
                            <RefreshCw className={`size-3.5 ${loading ? 'animate-spin' : ''}`} />
                            <span>Yenile</span>
                        </button>
                    </div>
                </div>

                {loading ? (
                    <div className="py-12 text-center text-[13px] text-[#959ca3]">
                        Torrent kayıtları yükleniyor...
                    </div>
                ) : torrents.length === 0 ? (
                    <div className="py-12 text-center text-[13px] text-[#959ca3]">
                        Eşleşen torrent kaydı bulunamadı.
                    </div>
                ) : (
                    <div className="overflow-x-auto">
                        <table className="w-full text-left border-collapse">
                            <thead>
                                <tr className="border-b border-[#2a343c] text-[11px] uppercase tracking-wider text-[#959ca3]">
                                    <th className="py-3 px-3">Kullanıcı</th>
                                    <th className="py-3 px-3">Torrent / İçerik</th>
                                    <th className="py-3 px-3">Durum & İlerleme</th>
                                    <th className="py-3 px-3">Boyut</th>
                                    <th className="py-3 px-3">Tarih</th>
                                    <th className="py-3 px-3 text-right">İşlem</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-[#2a343c]/60 text-[13px]">
                                {torrents.map((item) => {
                                    const badge = STATUS_BADGE[item.status] || {
                                        label: item.status,
                                        cls: 'bg-[#2a343c] text-[#959ca3] border-[#2a343c]',
                                    };
                                    const isActive = item.status === 'queued' || item.status === 'downloading';
                                    const isBusy = busyUuid === item.uuid;

                                    return (
                                        <tr key={item.uuid} className="hover:bg-[#1b242c]/60 transition-colors">
                                            <td className="py-3 px-3 align-top">
                                                {item.user ? (
                                                    <div className="flex flex-col">
                                                        <span className="font-semibold text-[#f9f8ff]">
                                                            {item.user.name}
                                                        </span>
                                                        <span className="text-[11px] text-[#959ca3]">
                                                            {item.user.email}
                                                        </span>
                                                    </div>
                                                ) : (
                                                    <span className="text-[#71787f]">Silinmiş üye</span>
                                                )}
                                            </td>
                                            <td className="py-3 px-3 align-top max-w-[340px]">
                                                <div className="flex flex-col gap-0.5">
                                                    <span className="font-medium text-[#f9f8ff] break-words">
                                                        {item.title}
                                                    </span>
                                                    {item.media && (
                                                        <span className="text-[11px] text-[#f5c518]">
                                                            {item.media.title}
                                                        </span>
                                                    )}
                                                    {item.file_name && (
                                                        <span className="text-[11px] text-[#959ca3] truncate" title={item.file_name}>
                                                            {item.file_name}
                                                        </span>
                                                    )}
                                                    <div className="flex flex-wrap items-center gap-2 text-[10px] text-[#71787f]">
                                                        {item.quality && <span>{item.quality}</span>}
                                                        {item.gateway_name && <span>• {item.gateway_name}</span>}
                                                        {item.info_hash && (
                                                            <span className="font-mono">• {item.info_hash.slice(0, 10)}…</span>
                                                        )}
                                                    </div>
                                                </div>
                                            </td>
                                            <td className="py-3 px-3 align-top min-w-[170px]">
                                                <div className="flex flex-col gap-1.5">
                                                    <span className={`inline-flex items-center self-start px-2 py-0.5 rounded-[7px] text-[11px] font-semibold border ${badge.cls}`}>
                                                        {badge.label}
                                                        {isActive && ` (${item.progress}%)`}
                                                    </span>
                                                    {isActive && (
                                                        <>
                                                            <div className="w-full h-1.5 rounded-full bg-[#0e1518] overflow-hidden">
                                                                <div
                                                                    className="h-full bg-sky-400 transition-all"
                                                                    style={{ width: `${Math.min(100, Math.max(0, item.progress || 0))}%` }}
                                                                />
                                                            </div>
                                                            <span className="text-[11px] text-[#959ca3] tabular-nums">
                                                                {formatSpeed(item.speed_bps)} • {item.peers} peer
                                                            </span>
                                                        </>
                                                    )}
                                                    {item.status === 'failed' && item.error_message && (
                                                        <span className="inline-flex items-center gap-1 text-[11px] text-rose-400">
                                                            <AlertTriangle className="size-3 shrink-0" />
                                                            <span className="truncate max-w-[200px]" title={item.error_message}>
                                                                {item.error_message}
                                                            </span>
                                                        </span>
                                                    )}
                                                </div>
                                            </td>
                                            <td className="py-3 px-3 align-top text-[#b4b5ba] whitespace-nowrap tabular-nums">
                                                {formatBytes(item.file_size_bytes)}
                                            </td>
                                            <td className="py-3 px-3 align-top text-[#959ca3] whitespace-nowrap tabular-nums text-[12px]">
                                                {item.created_at
                                                    ? new Date(item.created_at).toLocaleString('tr-TR', {
                                                          day: 'numeric',
                                                          month: 'short',
                                                          year: 'numeric',
                                                          hour: '2-digit',
                                                          minute: '2-digit',
                                                      })
                                                    : '—'}
                                            </td>
                                            <td className="py-3 px-3 align-top text-right whitespace-nowrap">
                                                <div className="inline-flex items-center gap-1.5">
                                                    {isActive && (
                                                        <button
                                                            type="button"
                                                            onClick={() => handleCancel(item)}
                                                            disabled={isBusy}
                                                            title="İndirmeyi İptal Et"
                                                            className="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-[8px] bg-amber-500/15 hover:bg-amber-500/25 border border-amber-500/30 text-amber-300 text-[11px] font-semibold cursor-pointer disabled:opacity-50"
                                                        >
                                                            <XCircle className="size-3.5" />
                                                            <span>İptal Et</span>
                                                        </button>
                                                    )}
                                                    <button
                                                        type="button"
                                                        onClick={() => handleDelete(item)}
                                                        disabled={isBusy}
                                                        title="Torrenti Sil"
                                                        className="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-[8px] bg-rose-500/15 hover:bg-rose-500/25 border border-rose-500/30 text-rose-300 text-[11px] font-semibold cursor-pointer disabled:opacity-50"
                                                    >
                                                        <Trash2 className="size-3.5" />
                                                        <span>Sil</span>
                                                    </button>
                                                </div>
                                            </td>
                                        </tr>
                                    );
                                })}
                            </tbody>
                        </table>
                    </div>
                )}

                <Pagination
                    currentPage={meta.current_page}
                    lastPage={meta.last_page}
                    total={meta.total}
                    onPageChange={setPage}
                />
            </div>
        </AdminLayout>
    );
}
