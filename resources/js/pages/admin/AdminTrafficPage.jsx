import React, { useCallback, useEffect, useMemo, useState } from 'react';
import { useEscapeKey } from '../../hooks/useEscapeKey';
import {
    Activity,
    Ban,
    Calendar,
    CalendarDays,
    CalendarRange,
    Gauge,
    Loader2,
    Pause,
    Play,
    RefreshCw,
    Search,
    StopCircle,
    Users,
    X,
} from 'lucide-react';
import AdminLayout from './AdminLayout';
import { api } from '../../lib/api';
import { usePolling } from '../../lib/usePolling';
import { useApp } from '../../context/AppContext';
import { usePermission } from '../../hooks/usePermission';

const KIND_LABELS = {
    track: 'Ses Dosyası',
    subtitle: 'Altyazı',
    zip_stream: 'ZIP (Akış)',
    zip_cached: 'ZIP (Önbellek)',
    convert: 'Dönüştürme',
    upload: 'Yükleme',
};

const STATUS_META = {
    active: { label: 'Aktif', cls: 'bg-[#22c55e]/15 text-[#4ade80]' },
    throttled: { label: 'Hız Sınırlı', cls: 'bg-amber-500/15 text-amber-400' },
    stalled: { label: 'Beklemede', cls: 'bg-amber-500/15 text-amber-400' },
    completed: { label: 'Tamamlandı', cls: 'bg-sky-500/15 text-sky-400' },
    terminated: { label: 'Sonlandırıldı', cls: 'bg-red-500/15 text-red-400' },
    revoked: { label: 'İptal Edildi', cls: 'bg-red-500/20 text-red-300' },
    failed: { label: 'Hata', cls: 'bg-red-500/15 text-red-400' },
};

function formatBytes(bytes) {
    const n = Number(bytes) || 0;
    if (n <= 0) return '0 B';
    const units = ['B', 'KB', 'MB', 'GB', 'TB'];
    const i = Math.min(units.length - 1, Math.floor(Math.log(n) / Math.log(1024)));
    return `${(n / 1024 ** i).toFixed(i >= 2 ? 2 : 0)} ${units[i]}`;
}

function formatSpeedBps(bps) {
    const n = Number(bps) || 0;
    if (n <= 0) return '0 KB/s';
    if (n >= 1024 * 1024) return `${(n / (1024 * 1024)).toFixed(2)} MB/s`;
    return `${Math.round(n / 1024)} KB/s`;
}

function formatSpeedKbps(kbps) {
    const n = Number(kbps) || 0;
    if (n <= 0) return 'Limitsiz';
    if (n >= 1024) return `${(n / 1024).toFixed(1)} MB/s`;
    return `${n} KB/s`;
}

function formatDuration(seconds) {
    const s = Math.max(0, Math.floor(Number(seconds) || 0));
    if (s >= 3600) {
        const h = Math.floor(s / 3600);
        const m = Math.floor((s % 3600) / 60);
        return `${h} sa ${m} dk`;
    }
    if (s >= 60) {
        const m = Math.floor(s / 60);
        const rem = s % 60;
        return `${m} dk ${rem} sn`;
    }
    return `${s} sn`;
}

function TrafficSummaryCard({ icon: Icon, title, data, accentClass = 'text-[#f5c518]' }) {
    const bytes = data?.bytes_sent ?? data?.bytes_transferred ?? 0;
    const count = data?.downloads_count ?? 0;
    const peakBps = data?.peak_bps ?? data?.peak_speed_bps ?? 0;
    return (
        <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-5 flex flex-col gap-2">
            <div className="flex items-center justify-between gap-2">
                <span className="text-[12px] font-medium text-[#959ca3]">{title}</span>
                <Icon className={`size-4 ${accentClass}`} />
            </div>
            <div className={`text-[26px] font-bold leading-tight tabular-nums ${accentClass}`}>
                {formatBytes(bytes)}
            </div>
            <div className="text-[11px] text-[#959ca3] flex items-center justify-between gap-2">
                <span>{Number(count).toLocaleString('tr-TR')} indirme</span>
                {peakBps > 0 && <span>Zirve: {formatSpeedBps(peakBps)}</span>}
            </div>
        </div>
    );
}

const inputCls = 'w-full bg-[#1f2830] border border-[#2a343c] rounded-[12px] px-3.5 py-2 text-[13px] text-[#f9f8ff] outline-none focus:border-[#f5c518]';

export default function AdminTrafficPage() {
    const { notify } = useApp();
    const { hasPermission } = usePermission();
    const canManage = hasPermission('gateways.traffic.manage');

    const [summary, setSummary] = useState(null);
    const [downloads, setDownloads] = useState([]);
    const [gateways, setGateways] = useState([]);
    const [loading, setLoading] = useState(true);
    const [refreshing, setRefreshing] = useState(false);
    const [pollingEnabled, setPollingEnabled] = useState(true);

    // Filters
    const [search, setSearch] = useState('');
    const [gatewayFilter, setGatewayFilter] = useState('');
    const [kindFilter, setKindFilter] = useState('');
    const [statusFilter, setStatusFilter] = useState('active');

    // Actions
    const [busyRowId, setBusyRowId] = useState(null);
    const [busyUserId, setBusyUserId] = useState(null);
    const [speedModal, setSpeedModal] = useState(null); // { user_id, user_name, gateway_id, max_speed_kbps }
    useEscapeKey(Boolean(speedModal), () => setSpeedModal(null));
    const [savingSpeed, setSavingSpeed] = useState(false);

    const loadGateways = useCallback(() => {
        api.get('/admin/gateways').then((res) => setGateways(res.data || [])).catch(() => {});
    }, []);

    const loadData = useCallback(async (isManual = false) => {
        if (isManual) setRefreshing(true);
        try {
            const params = new URLSearchParams();
            if (search.trim()) params.set('search', search.trim());
            if (gatewayFilter) params.set('gateway_id', gatewayFilter);
            if (kindFilter) params.set('kind', kindFilter);
            params.set('status', statusFilter || 'all');
            const qs = params.toString();

            const [sumRes, dlRes] = await Promise.all([
                api.get('/admin/traffic/summary?live=1').catch(() => null),
                api.get(`/admin/traffic/downloads?live=1${qs ? `&${qs}` : ''}`),
            ]);
            if (sumRes) setSummary(sumRes);
            setDownloads(dlRes.data || []);
        } catch (err) {
            if (isManual) notify(err.message, 'error');
        } finally {
            setLoading(false);
            if (isManual) setRefreshing(false);
        }
    }, [search, gatewayFilter, kindFilter, statusFilter, notify]);

    useEffect(() => {
        loadGateways();
    }, [loadGateways]);

    useEffect(() => {
        loadData(false);
    }, [loadData]);

    usePolling(() => loadData(false), 3000, pollingEnabled);

    const liveStats = useMemo(() => {
        if (summary?.live) {
            return summary.live;
        }
        let totalSpeed = 0;
        let totalConns = 0;
        let activeCount = 0;
        for (const d of downloads) {
            if (d.status === 'active' || d.status === 'throttled') {
                activeCount++;
                totalSpeed += Number(d.current_bps ?? 0);
                totalConns += Number(d.connections ?? 1);
            }
        }
        return { active_downloads: activeCount, active_connections: totalConns, current_bps: totalSpeed };
    }, [summary, downloads]);

    const handleTerminate = async (dl) => {
        if (!confirm(`'${dl.file_name || dl.download_id}' indirmesini sonlandırmak istediğinize emin misiniz?`)) return;
        setBusyRowId(dl.id);
        try {
            const res = await api.post(`/admin/traffic/downloads/${dl.id}/terminate`);
            notify(res.message || 'İndirme sonlandırıldı.');
            loadData(false);
        } catch (err) {
            notify(err.message, 'error');
        } finally {
            setBusyRowId(null);
        }
    };

    const handleRevokeUser = async (dl) => {
        const userName = dl.user?.name || dl.user_name || `Kullanıcı #${dl.user_id}`;
        if (!confirm(`${userName} kullanıcısının tüm aktif indirmelerini ve indirme tokenlarını iptal etmek istiyor musunuz?`)) return;
        setBusyUserId(dl.user_id);
        try {
            const res = await api.post(`/admin/traffic/users/${dl.user_id}/revoke`);
            notify(res.message || 'Kullanıcının aktif indirmeleri iptal edildi.');
            loadData(false);
        } catch (err) {
            notify(err.message, 'error');
        } finally {
            setBusyUserId(null);
        }
    };

    const openSpeedOverride = (dl) => {
        const currentLimitKbps = dl.max_bps ? Math.round(Number(dl.max_bps) / 1000) : '';
        setSpeedModal({
            user_id: dl.user_id,
            user_name: dl.user?.name || `Kullanıcı #${dl.user_id}`,
            gateway_id: dl.gateway_server_id || '',
            max_speed_kbps: currentLimitKbps === 0 ? '0' : (currentLimitKbps ?? ''),
        });
    };

    const handleSaveSpeedOverride = async (e) => {
        e.preventDefault();
        if (!speedModal) return;
        setSavingSpeed(true);
        try {
            const val = speedModal.max_speed_kbps === '' ? null : Number(speedModal.max_speed_kbps);
            const payload = {
                max_speed_kbps: val,
                gateway_id: speedModal.gateway_id ? Number(speedModal.gateway_id) : undefined,
            };
            const res = await api.post(`/admin/traffic/users/${speedModal.user_id}/speed-override`, payload);
            notify(res.message || 'Özel hız sınırı uygulandı.');
            setSpeedModal(null);
            loadData(false);
        } catch (err) {
            notify(err.message, 'error');
        } finally {
            setSavingSpeed(false);
        }
    };

    return (
        <AdminLayout
            title="Trafik & Aktif İndirmeler"
            subtitle="Gateway üzerindeki canlı indirmeleri izleyin, hız sınırı uygulayın, indirmeleri sonlandırın ve trafik özetlerini inceleyin"
        >
            {/* Traffic Summary Cards */}
            <div className="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-4">
                <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-5 flex flex-col gap-2">
                    <div className="flex items-center justify-between gap-2">
                        <span className="text-[12px] font-medium text-[#959ca3]">Anlık Trafik</span>
                        <Activity className="size-4 text-[#4ade80]" />
                    </div>
                    <div className="text-[26px] font-bold text-[#4ade80] leading-tight tabular-nums">
                        {formatSpeedBps(liveStats.current_bps ?? 0)}
                    </div>
                    <div className="text-[11px] text-[#959ca3] flex items-center justify-between gap-2">
                        <span>{liveStats.active_downloads ?? 0} aktif indirme</span>
                        <span className="inline-flex items-center gap-1">
                            <Users className="size-3" />
                            {liveStats.active_connections ?? 0} bağlantı
                        </span>
                    </div>
                </div>
                <TrafficSummaryCard
                    icon={Calendar}
                    title="Günlük Trafik"
                    data={summary?.daily}
                    accentClass="text-[#f5c518]"
                />
                <TrafficSummaryCard
                    icon={CalendarDays}
                    title="Haftalık Trafik"
                    data={summary?.weekly}
                    accentClass="text-[#f9f8ff]"
                />
                <TrafficSummaryCard
                    icon={CalendarRange}
                    title="Aylık Trafik"
                    data={summary?.monthly}
                    accentClass="text-[#f9f8ff]"
                />
            </div>

            {/* Filter & Control Toolbar */}
            <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-4 flex flex-wrap items-center justify-between gap-3">
                <div className="flex flex-wrap items-center gap-2.5 flex-1 min-w-[260px]">
                    <div className="relative flex-1 min-w-[200px] max-w-sm">
                        <Search className="size-4 text-[#959ca3] absolute left-3 top-1/2 -translate-y-1/2 pointer-events-none" />
                        <input
                            value={search}
                            onChange={(e) => setSearch(e.target.value)}
                            placeholder="Kullanıcı, dosya, IP veya JTI ara..."
                            className={`${inputCls} pl-9`}
                        />
                    </div>
                    <select
                        value={gatewayFilter}
                        onChange={(e) => setGatewayFilter(e.target.value)}
                        className="bg-[#1f2830] border border-[#2a343c] rounded-[12px] px-3 py-2 text-[13px] text-[#f9f8ff] outline-none focus:border-[#f5c518]"
                    >
                        <option value="">Tüm Gateway'ler</option>
                        {gateways.map((gw) => (
                            <option key={gw.id} value={gw.id}>{gw.name}</option>
                        ))}
                    </select>
                    <select
                        value={kindFilter}
                        onChange={(e) => setKindFilter(e.target.value)}
                        className="bg-[#1f2830] border border-[#2a343c] rounded-[12px] px-3 py-2 text-[13px] text-[#f9f8ff] outline-none focus:border-[#f5c518]"
                    >
                        <option value="">Tüm Türler</option>
                        {Object.entries(KIND_LABELS).map(([k, label]) => (
                            <option key={k} value={k}>{label}</option>
                        ))}
                    </select>
                    <select
                        value={statusFilter}
                        onChange={(e) => setStatusFilter(e.target.value)}
                        className="bg-[#1f2830] border border-[#2a343c] rounded-[12px] px-3 py-2 text-[13px] text-[#f9f8ff] outline-none focus:border-[#f5c518]"
                    >
                        <option value="active">Aktif İndirmeler</option>
                        <option value="">Tüm Durumlar</option>
                        <option value="throttled">Hız Sınırlı</option>
                        <option value="stalled">Beklemede</option>
                        <option value="completed">Tamamlanan</option>
                        <option value="terminated">Sonlandırılan</option>
                        <option value="revoked">İptal Edilen</option>
                    </select>
                </div>

                <div className="flex items-center gap-2">
                    <button
                        type="button"
                        onClick={() => setPollingEnabled((v) => !v)}
                        className={`inline-flex items-center gap-1.5 px-3 py-2 rounded-[12px] text-[12px] font-semibold cursor-pointer ${
                            pollingEnabled
                                ? 'bg-[#22c55e]/15 text-[#4ade80]'
                                : 'bg-[#1f2830] text-[#959ca3]'
                        }`}
                    >
                        {pollingEnabled ? <Pause className="size-3.5" /> : <Play className="size-3.5" />}
                        {pollingEnabled ? 'Canlı (3 sn)' : 'Duraklatıldı'}
                    </button>
                    <button
                        type="button"
                        onClick={() => loadData(true)}
                        disabled={refreshing}
                        className="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-[12px] bg-[#1f2830] hover:bg-[#2a343c] text-[#f9f8ff] text-[12px] font-semibold cursor-pointer disabled:opacity-60"
                    >
                        <RefreshCw className={`size-3.5 ${refreshing ? 'animate-spin' : ''}`} />
                        Yenile
                    </button>
                </div>
            </div>

            {/* Active Downloads Live Table */}
            <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] overflow-x-auto">
                {loading ? (
                    <div className="p-10 flex items-center justify-center gap-2 text-[#959ca3] text-[13px]">
                        <Loader2 className="size-4 animate-spin text-[#f5c518]" />
                        İndirme kayıtları yükleniyor...
                    </div>
                ) : downloads.length === 0 ? (
                    <div className="p-12 flex flex-col items-center gap-2 text-center text-[#959ca3]">
                        <Activity className="size-8 text-[#f5c518]/60" />
                        <p className="text-[14px] font-medium text-[#f9f8ff]">Gösterilecek indirme kaydı yok</p>
                        <p className="text-[12px]">Filtrelerinizi değiştirebilir veya aktif indirme başladığında buradan canlı izleyebilirsiniz.</p>
                    </div>
                ) : (
                    <table className="w-full text-left border-collapse min-w-[1040px]">
                        <thead>
                            <tr className="border-b border-[#2a343c] text-[12px] text-[#959ca3]">
                                <th className="py-3.5 px-4 font-semibold">Kullanıcı</th>
                                <th className="py-3.5 px-4 font-semibold">VIP Plan</th>
                                <th className="py-3.5 px-4 font-semibold">Dosya / Tür</th>
                                <th className="py-3.5 px-4 font-semibold">Gateway</th>
                                <th className="py-3.5 px-4 font-semibold">Hız / Limit</th>
                                <th className="py-3.5 px-4 font-semibold">İndirilen</th>
                                <th className="py-3.5 px-4 font-semibold">Bağlantı</th>
                                <th className="py-3.5 px-4 font-semibold">Süre</th>
                                <th className="py-3.5 px-4 font-semibold">Durum</th>
                                {canManage && <th className="py-3.5 px-4 font-semibold text-right">İşlemler</th>}
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-[#2a343c]/60 text-[13px]">
                            {downloads.map((dl) => {
                                const st = STATUS_META[dl.status] || { label: dl.status || '—', cls: 'bg-[#263038] text-[#959ca3]' };
                                const curBps = Number(dl.current_bps ?? 0);
                                const maxBps = Number(dl.max_bps ?? 0);
                                const speedPct = maxBps > 0 ? Math.min(100, Math.round((curBps / maxBps) * 100)) : 0;
                                const isActiveRow = dl.status === 'active' || dl.status === 'throttled';
                                const userName = dl.user?.name || (dl.user_id ? `Kullanıcı #${dl.user_id}` : 'Misafir');
                                const planName = dl.user?.vip_plan || dl.vip_plan_name || 'Standart';
                                const gwName = dl.gateway_server?.name || (dl.gateway_server_id ? `#${dl.gateway_server_id}` : '—');
                                const dlBytes = Number(dl.bytes_sent ?? 0);
                                const totalBytes = Number(dl.total_bytes ?? 0);
                                const dlPct = totalBytes > 0 ? Math.min(100, Math.round((dlBytes / totalBytes) * 100)) : null;

                                return (
                                    <tr key={dl.id || dl.download_id} className="hover:bg-[#1f2830]/50 transition-colors">
                                        <td className="py-3 px-4">
                                            <p className="font-semibold text-[#f9f8ff]">{userName}</p>
                                            <p className="text-[11px] text-[#959ca3] font-mono">{dl.client_ip || '—'}</p>
                                        </td>
                                        <td className="py-3 px-4">
                                            <span className="px-2 py-0.5 rounded-[7px] text-[11px] font-semibold bg-[#f5c518]/15 text-[#f5c518] whitespace-nowrap">
                                                {planName}
                                            </span>
                                        </td>
                                        <td className="py-3 px-4 max-w-[260px]">
                                            <p className="font-medium text-[#f9f8ff] truncate" title={dl.file_name}>
                                                {dl.file_name || dl.download_id || '—'}
                                            </p>
                                            <span className="text-[11px] text-[#959ca3]">
                                                {KIND_LABELS[dl.kind] || dl.kind || 'Dosya'}
                                            </span>
                                        </td>
                                        <td className="py-3 px-4 text-[#d1d5db] whitespace-nowrap">{gwName}</td>
                                        <td className="py-3 px-4 min-w-[155px]">
                                            <div className="flex items-center justify-between gap-2 text-[12px] tabular-nums">
                                                <span className="font-semibold text-[#4ade80]">{formatSpeedBps(curBps)}</span>
                                                <span className="text-[#959ca3] text-[11px]">
                                                    / {maxBps > 0 ? formatSpeedKbps(Math.round(maxBps / 1000)) : 'Limitsiz'}
                                                </span>
                                            </div>
                                            {maxBps > 0 && (
                                                <div className="mt-1 h-1.5 w-full rounded-full bg-[#1f2830] overflow-hidden">
                                                    <div
                                                        className={`h-full rounded-full ${speedPct >= 95 ? 'bg-amber-400' : 'bg-[#4ade80]'}`}
                                                        style={{ width: `${speedPct}%` }}
                                                    />
                                                </div>
                                            )}
                                        </td>
                                        <td className="py-3 px-4 tabular-nums whitespace-nowrap">
                                            <span className="font-medium text-[#f9f8ff]">{formatBytes(dlBytes)}</span>
                                            {totalBytes > 0 && (
                                                <span className="block text-[11px] text-[#959ca3]">
                                                    / {formatBytes(totalBytes)} {dlPct !== null ? `(%${dlPct})` : ''}
                                                </span>
                                            )}
                                        </td>
                                        <td className="py-3 px-4 tabular-nums whitespace-nowrap">
                                            <span className="font-semibold text-[#f9f8ff]">{dl.connections ?? 1}</span>
                                        </td>
                                        <td className="py-3 px-4 text-[#d1d5db] tabular-nums whitespace-nowrap">
                                            {formatDuration(dl.duration_seconds)}
                                        </td>
                                        <td className="py-3 px-4 whitespace-nowrap">
                                            <span className={`px-2.5 py-1 rounded-[8px] text-[11px] font-semibold ${st.cls}`}>
                                                {st.label}
                                            </span>
                                        </td>
                                        {canManage && (
                                            <td className="py-3 px-4">
                                                <div className="flex items-center justify-end gap-1.5">
                                                    {dl.user_id && (
                                                        <button
                                                            type="button"
                                                            onClick={() => openSpeedOverride(dl)}
                                                            title="Özel Hız Sınırı Uygula"
                                                            className="bg-[#1f2830] hover:bg-[#2a343c] p-2 rounded-[10px] text-[#f5c518] cursor-pointer"
                                                        >
                                                            <Gauge className="size-3.5" />
                                                        </button>
                                                    )}
                                                    {isActiveRow && (
                                                        <button
                                                            type="button"
                                                            disabled={busyRowId === dl.id}
                                                            onClick={() => handleTerminate(dl)}
                                                            title="İndirmeyi Sonlandır"
                                                            className="bg-[#1f2830] hover:bg-amber-500/20 p-2 rounded-[10px] text-amber-400 cursor-pointer disabled:opacity-50"
                                                        >
                                                            {busyRowId === dl.id ? <Loader2 className="size-3.5 animate-spin" /> : <StopCircle className="size-3.5" />}
                                                        </button>
                                                    )}
                                                    {dl.user_id && (
                                                        <button
                                                            type="button"
                                                            disabled={busyUserId === dl.user_id}
                                                            onClick={() => handleRevokeUser(dl)}
                                                            title="Kullanıcının Tüm İndirmelerini İptal Et"
                                                            className="bg-[#1f2830] hover:bg-red-500/20 p-2 rounded-[10px] text-red-400 cursor-pointer disabled:opacity-50"
                                                        >
                                                            {busyUserId === dl.user_id ? <Loader2 className="size-3.5 animate-spin" /> : <Ban className="size-3.5" />}
                                                        </button>
                                                    )}
                                                </div>
                                            </td>
                                        )}
                                    </tr>
                                );
                            })}
                        </tbody>
                    </table>
                )}
            </div>

            {/* Custom Speed Override Modal */}
            {speedModal && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/75 backdrop-blur-sm p-4">
                    <form
                        onSubmit={handleSaveSpeedOverride}
                        className="bg-[#161e24] border border-[#2a343c] rounded-[22px] p-6 w-full max-w-md flex flex-col gap-4"
                    >
                        <div className="flex items-center justify-between">
                            <h3 className="font-bold text-[17px] text-[#f9f8ff] flex items-center gap-2">
                                <Gauge className="size-5 text-[#f5c518]" />
                                Özel Hız Sınırı Ayarla
                            </h3>
                            <button type="button" onClick={() => setSpeedModal(null)} className="text-[#959ca3] hover:text-[#f9f8ff] cursor-pointer">
                                <X className="size-5" />
                            </button>
                        </div>

                        <p className="text-[12px] text-[#959ca3]">
                            <strong className="text-[#f9f8ff]">{speedModal.user_name}</strong> kullanıcısının canlı indirme hız sınırını anında güncelleyin.
                        </p>

                        <label className="flex flex-col gap-1 text-[13px]">
                            <span className="text-[11px] font-medium text-[#959ca3]">Hız Limiti (KB/s)</span>
                            <input
                                type="number"
                                min="0"
                                value={speedModal.max_speed_kbps}
                                onChange={(e) => setSpeedModal({ ...speedModal, max_speed_kbps: e.target.value })}
                                placeholder="0 = Limitsiz, boş = VIP plan varsayılanı"
                                className={inputCls}
                            />
                            <span className="text-[11px] text-[#959ca3]">
                                Örn: 5120 = 5 MB/s, 10240 = 10 MB/s, 0 = Sınırsız hız.
                            </span>
                        </label>

                        <label className="flex flex-col gap-1 text-[13px]">
                            <span className="text-[11px] font-medium text-[#959ca3]">Gateway Kapsamı</span>
                            <select
                                value={speedModal.gateway_id}
                                onChange={(e) => setSpeedModal({ ...speedModal, gateway_id: e.target.value })}
                                className={inputCls}
                            >
                                <option value="">Tüm Gateway Sunucuları</option>
                                {gateways.map((gw) => (
                                    <option key={gw.id} value={gw.id}>{gw.name}</option>
                                ))}
                            </select>
                        </label>

                        <div className="flex justify-end gap-2 pt-2 border-t border-[#2a343c]">
                            <button
                                type="button"
                                onClick={() => setSpeedModal(null)}
                                className="px-4 py-2 rounded-[12px] bg-[#1f2830] text-[13px] text-[#f9f8ff] cursor-pointer"
                            >
                                Vazgeç
                            </button>
                            <button
                                type="submit"
                                disabled={savingSpeed}
                                className="px-5 py-2 rounded-[12px] bg-[#f5c518] text-[#0e1518] font-bold text-[13px] cursor-pointer disabled:opacity-60"
                            >
                                {savingSpeed ? 'Uygulanıyor...' : 'Hız Sınırını Uygula'}
                            </button>
                        </div>
                    </form>
                </div>
            )}
        </AdminLayout>
    );
}
