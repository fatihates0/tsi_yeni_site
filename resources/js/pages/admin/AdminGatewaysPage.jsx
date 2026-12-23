import React, { useCallback, useEffect, useMemo, useState } from 'react';
import { useEscapeKey } from '../../hooks/useEscapeKey';
import {
    Activity,
    AlertTriangle,
    ArrowRightLeft,
    Check,
    CheckCircle2,
    Copy,
    Cpu,
    HardDrive,
    KeyRound,
    Loader2,
    MemoryStick,
    Network,
    Pencil,
    PlugZap,
    Plus,
    RefreshCw,
    RotateCw,
    Server,
    ShieldOff,
    Terminal,
    Trash2,
    Wrench,
    X,
} from 'lucide-react';
import AdminLayout from './AdminLayout';
import { api } from '../../lib/api';
import { usePolling } from '../../lib/usePolling';
import { useApp } from '../../context/AppContext';
import { usePermission } from '../../hooks/usePermission';

const STATUS_META = {
    active: { label: 'Aktif', cls: 'bg-[#22c55e]/15 text-[#4ade80] border-[#22c55e]/30', dot: 'bg-[#4ade80]' },
    passive: { label: 'Pasif', cls: 'bg-[#263038] text-[#959ca3] border-[#2a343c]', dot: 'bg-[#959ca3]' },
    maintenance: { label: 'Bakım', cls: 'bg-amber-500/15 text-amber-400 border-amber-500/30', dot: 'bg-amber-400' },
    offline: { label: 'Çevrimdışı', cls: 'bg-red-500/15 text-red-400 border-red-500/30', dot: 'bg-red-400' },
};

const SEVERITY_META = {
    critical: { label: 'Kritik', cls: 'bg-red-500/15 text-red-400 border-red-500/30' },
    warning: { label: 'Uyarı', cls: 'bg-amber-500/15 text-amber-400 border-amber-500/30' },
    info: { label: 'Bilgi', cls: 'bg-sky-500/15 text-sky-400 border-sky-500/30' },
};

const EMPTY_FORM = {
    pairing_token: '',
    name: '',
    base_url: '',
    public_url: '',
    priority: 10,
    ssl_enabled: true,
    mtls_enabled: false,
    trusted_proxies: '',
    status: 'active',
    max_bandwidth_mbps: '',
    max_concurrent_downloads: '',
    max_zip_concurrency: '',
    analysis_workers: '',
    alert_cpu_percent: 85,
    alert_ram_percent: 85,
    alert_disk_percent: 90,
};

function decodePairingTokenClient(raw) {
    const t = (raw || '').trim();
    if (!t.startsWith('tsi_gw1.')) return null;
    try {
        const b64 = t.slice('tsi_gw1.'.length).replace(/-/g, '+').replace(/_/g, '/');
        const pad = b64.length % 4 ? '='.repeat(4 - (b64.length % 4)) : '';
        const json = decodeURIComponent(escape(atob(b64 + pad)));
        const data = JSON.parse(json);
        return data && data.gid ? data : null;
    } catch {
        return null;
    }
}

function formatBytes(bytes) {
    const n = Number(bytes) || 0;
    if (n <= 0) return '0 B';
    const units = ['B', 'KB', 'MB', 'GB', 'TB'];
    const i = Math.min(units.length - 1, Math.floor(Math.log(n) / Math.log(1024)));
    return `${(n / 1024 ** i).toFixed(i >= 2 ? 1 : 0)} ${units[i]}`;
}

function formatSpeedBps(bps) {
    const n = Number(bps) || 0;
    if (n <= 0) return '0 KB/s';
    if (n >= 1024 * 1024) return `${(n / (1024 * 1024)).toFixed(2)} MB/s`;
    return `${Math.round(n / 1024)} KB/s`;
}

function formatUptime(seconds) {
    const s = Number(seconds) || 0;
    if (s <= 0) return '—';
    const days = Math.floor(s / 86400);
    const hours = Math.floor((s % 86400) / 3600);
    const mins = Math.floor((s % 3600) / 60);
    if (days > 0) return `${days}g ${hours}s`;
    if (hours > 0) return `${hours}s ${mins}dk`;
    return `${mins}dk`;
}

function formatRelativeTime(value) {
    if (!value) return 'Hiç';
    const ts = new Date(value).getTime();
    if (!Number.isFinite(ts)) return '—';
    const diffSec = Math.max(0, Math.floor((Date.now() - ts) / 1000));
    if (diffSec < 10) return 'Az önce';
    if (diffSec < 60) return `${diffSec} sn önce`;
    if (diffSec < 3600) return `${Math.floor(diffSec / 60)} dk önce`;
    if (diffSec < 86400) return `${Math.floor(diffSec / 3600)} sa önce`;
    return new Date(ts).toLocaleString('tr-TR');
}

function MetricBar({ icon: Icon, label, percent, detail, warnAt = 85 }) {
    const pct = Math.max(0, Math.min(100, Number(percent) || 0));
    const barColor = pct >= 95 ? 'bg-red-500' : pct >= warnAt ? 'bg-amber-400' : 'bg-[#4ade80]';
    return (
        <div className="bg-[#0e1518]/70 border border-[#2a343c]/80 rounded-[12px] p-3 flex flex-col gap-1.5">
            <div className="flex items-center justify-between gap-2 text-[11px]">
                <span className="flex items-center gap-1.5 text-[#959ca3] font-medium">
                    <Icon className="size-3.5 text-[#f5c518]" />
                    {label}
                </span>
                <span className="font-bold text-[#f9f8ff] tabular-nums">%{pct.toFixed(0)}</span>
            </div>
            <div className="h-1.5 w-full rounded-full bg-[#1f2830] overflow-hidden">
                <div className={`h-full rounded-full transition-all duration-300 ${barColor}`} style={{ width: `${pct}%` }} />
            </div>
            {detail && <span className="text-[10px] text-[#959ca3] truncate">{detail}</span>}
        </div>
    );
}

function CopyButton({ value, label = 'Kopyala', onCopy }) {
    const [copied, setCopied] = useState(false);
    const handleCopy = async () => {
        try {
            await navigator.clipboard.writeText(value);
            setCopied(true);
            onCopy?.();
            setTimeout(() => setCopied(false), 1800);
        } catch {
            // fallback for non-HTTPS contexts
            const ta = document.createElement('textarea');
            ta.value = value;
            ta.style.position = 'fixed';
            ta.style.opacity = '0';
            document.body.appendChild(ta);
            ta.select();
            document.execCommand('copy');
            document.body.removeChild(ta);
            setCopied(true);
            onCopy?.();
            setTimeout(() => setCopied(false), 1800);
        }
    };
    return (
        <button
            type="button"
            onClick={handleCopy}
            className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-[10px] bg-[#1f2830] hover:bg-[#2a343c] text-[#f9f8ff] text-[12px] font-semibold cursor-pointer transition-colors shrink-0"
        >
            {copied ? <Check className="size-3.5 text-[#4ade80]" /> : <Copy className="size-3.5 text-[#f5c518]" />}
            {copied ? 'Kopyalandı' : label}
        </button>
    );
}

const inputCls = 'w-full bg-[#1f2830] border border-[#2a343c] rounded-[12px] px-3.5 py-2 text-[13px] text-[#f9f8ff] outline-none focus:border-[#f5c518]';

export default function AdminGatewaysPage() {
    const { notify } = useApp();
    const { hasPermission } = usePermission();
    const canManage = hasPermission('gateways.manage');
    const canTest = hasPermission('gateways.test');

    const [gateways, setGateways] = useState([]);
    const [alerts, setAlerts] = useState([]);
    const [loading, setLoading] = useState(true);
    const [refreshing, setRefreshing] = useState(false);

    // Modals & action states
    const [formOpen, setFormOpen] = useState(false);
    const [editingId, setEditingId] = useState(null);
    const [form, setForm] = useState(EMPTY_FORM);
    const [saving, setSaving] = useState(false);

    const [wizard, setWizard] = useState(null); // { gateway, token, expires_at }
    const [transferOpen, setTransferOpen] = useState(false);

    useEscapeKey(formOpen, () => setFormOpen(false));
    useEscapeKey(Boolean(wizard), () => setWizard(null));
    useEscapeKey(transferOpen, () => setTransferOpen(false));
    const [transferForm, setTransferForm] = useState({
        source_gateway_id: '',
        target_gateway_id: '',
        file_path: '',
        mode: 'replicate',
    });
    const [transferring, setTransferring] = useState(false);

    const [testingId, setTestingId] = useState(null);
    const [busyId, setBusyId] = useState(null);
    const [ackingId, setAckingId] = useState(null);
    const [showAcknowledged, setShowAcknowledged] = useState(false);

    const loadAll = useCallback(async (isManual = false) => {
        if (isManual) setRefreshing(true);
        try {
            const [gwRes, alertRes] = await Promise.all([
                api.get('/admin/gateways?live=1'),
                api.get('/admin/gateways/alerts').catch(() => ({ data: [] })),
            ]);
            setGateways(gwRes.data || []);
            setAlerts(alertRes.data || []);
        } catch (err) {
            if (isManual) notify(err.message, 'error');
        } finally {
            setLoading(false);
            if (isManual) setRefreshing(false);
        }
    }, [notify]);

    useEffect(() => {
        loadAll(false);
    }, [loadAll]);

    usePolling(() => loadAll(false), 5000, true);

    const openAlerts = useMemo(
        () => alerts.filter((a) => !a.acknowledged_at && !a.resolved_at),
        [alerts]
    );
    const displayedAlerts = showAcknowledged ? alerts : openAlerts;

    const kpis = useMemo(() => {
        let activeCount = 0;
        let activeDownloads = 0;
        let totalTxBps = 0;
        let activeZip = 0;
        let activeAnalysis = 0;
        for (const gw of gateways) {
            if (gw.status === 'active') activeCount++;
            const m = gw.metrics_snapshot || {};
            activeDownloads += Number(gw.active_downloads_count ?? m.active_downloads ?? 0);
            totalTxBps += Number(m.net_tx_bps ?? m.net_out_bps ?? m.bandwidth_bps ?? 0);
            activeZip += Number(m.zip_active ?? m.active_zip_jobs ?? 0);
            activeAnalysis += Number(m.analysis_active ?? m.active_analysis_jobs ?? 0);
        }
        return {
            total: gateways.length,
            active: activeCount,
            downloads: activeDownloads,
            txBps: totalTxBps,
            zip: activeZip,
            analysis: activeAnalysis,
            alerts: openAlerts.length,
        };
    }, [gateways, openAlerts.length]);

    const openCreate = () => {
        setEditingId(null);
        setForm(EMPTY_FORM);
        setFormOpen(true);
    };

    const openEdit = (gw) => {
        const limits = gw.limits_config || {};
        const thresholds = gw.alert_thresholds || {};
        const proxies = Array.isArray(gw.trusted_proxies) ? gw.trusted_proxies.join(', ') : (gw.trusted_proxies || '');
        setEditingId(gw.id);
        setForm({
            name: gw.name || '',
            base_url: gw.base_url || '',
            public_url: gw.public_url || '',
            priority: gw.priority ?? 10,
            ssl_enabled: gw.ssl_enabled !== false,
            mtls_enabled: Boolean(gw.mtls_enabled),
            trusted_proxies: proxies,
            status: gw.status || 'passive',
            max_bandwidth_mbps: limits.max_bandwidth_mbps ?? '',
            max_concurrent_downloads: limits.max_concurrent_downloads ?? '',
            max_zip_concurrency: limits.max_zip_concurrency ?? '',
            analysis_workers: limits.analysis_workers ?? '',
            alert_cpu_percent: thresholds.cpu_percent ?? thresholds.cpu_pct ?? 85,
            alert_ram_percent: thresholds.ram_percent ?? thresholds.ram_pct ?? 85,
            alert_disk_percent: thresholds.disk_percent ?? thresholds.disk_pct ?? 90,
        });
        setFormOpen(true);
    };

    const handleSave = async (e) => {
        e.preventDefault();
        setSaving(true);
        try {
            const payload = {
                name: form.name.trim(),
                base_url: form.base_url.trim() ? form.base_url.trim().replace(/\/+$/, '') : null,
                public_url: form.public_url.trim()
                    ? form.public_url.trim().replace(/\/+$/, '')
                    : (form.base_url.trim() ? form.base_url.trim().replace(/\/+$/, '') : null),
                priority: Number(form.priority) || 0,
                ssl_enabled: Boolean(form.ssl_enabled),
                mtls_enabled: Boolean(form.mtls_enabled),
                trusted_proxies: form.trusted_proxies
                    .split(',')
                    .map((s) => s.trim())
                    .filter(Boolean),
                status: form.status,
                limits_config: {
                    max_bandwidth_mbps: form.max_bandwidth_mbps === '' ? null : Number(form.max_bandwidth_mbps),
                    max_concurrent_downloads: form.max_concurrent_downloads === '' ? null : Number(form.max_concurrent_downloads),
                    max_zip_concurrency: form.max_zip_concurrency === '' ? null : Number(form.max_zip_concurrency),
                    analysis_workers: form.analysis_workers === '' ? null : Number(form.analysis_workers),
                },
                alert_thresholds: {
                    cpu_percent: Number(form.alert_cpu_percent) || 85,
                    ram_percent: Number(form.alert_ram_percent) || 85,
                    disk_percent: Number(form.alert_disk_percent) || 90,
                },
            };

            if (editingId) {
                const res = await api.put(`/admin/gateways/${editingId}`, payload);
                notify(res.message || 'Gateway sunucusu güncellendi.');
                setFormOpen(false);
            } else {
                if (form.pairing_token?.trim()) {
                    payload.pairing_token = form.pairing_token.trim();
                }
                const res = await api.post('/admin/gateways', payload);
                if (res.connection_test) {
                    notify(
                        res.connection_test.ok
                            ? `${res.message} (${res.connection_test.latency_ms} ms)`
                            : `${res.message}: ${res.connection_test.message}`,
                        res.connection_test.ok ? 'success' : 'error',
                    );
                } else {
                    notify(res.message || 'Gateway sunucusu oluşturuldu.');
                }
                setFormOpen(false);
                if (res.registration_token) {
                    setWizard({
                        gateway: res.data || payload,
                        token: res.registration_token,
                        expires_at: res.registration_token_expires_at || res.expires_at || null,
                    });
                }
            }
            loadAll(false);
        } catch (err) {
            notify(err.message, 'error');
        } finally {
            setSaving(false);
        }
    };

    const handleStatusChange = async (gw, nextStatus) => {
        setBusyId(gw.id);
        try {
            const res = await api.post(`/admin/gateways/${gw.id}/status`, { status: nextStatus });
            notify(res.message || `Gateway durumu '${STATUS_META[nextStatus]?.label || nextStatus}' olarak güncellendi.`);
            loadAll(false);
        } catch (err) {
            notify(err.message, 'error');
        } finally {
            setBusyId(null);
        }
    };

    const handleGenerateToken = async (gw) => {
        setBusyId(gw.id);
        try {
            const res = await api.post(`/admin/gateways/${gw.id}/registration-token`);
            setWizard({
                gateway: gw,
                token: res.registration_token,
                expires_at: res.expires_at || null,
            });
            notify(res.message || 'Tek kullanımlık kayıt tokenı oluşturuldu.');
        } catch (err) {
            notify(err.message, 'error');
        } finally {
            setBusyId(null);
        }
    };

    const handleRotateKeys = async (gw) => {
        if (!confirm(`'${gw.name}' gateway sunucusunun API ve imzalama anahtarlarını yenilemek istediğinize emin misiniz?`)) return;
        setBusyId(gw.id);
        try {
            const res = await api.post(`/admin/gateways/${gw.id}/rotate-keys`);
            notify(res.message || 'Gateway anahtarları yenilendi.', res.pushed === false ? 'error' : 'success');
            loadAll(false);
        } catch (err) {
            notify(err.message, 'error');
        } finally {
            setBusyId(null);
        }
    };

    const handleRevokeKeys = async (gw) => {
        if (!confirm(`'${gw.name}' gateway sunucusunun tüm anahtarlarını iptal etmek istiyor musunuz? Sunucu yeniden kayıt yapılana kadar bağlantı kuramaz.`)) return;
        setBusyId(gw.id);
        try {
            const res = await api.post(`/admin/gateways/${gw.id}/revoke-keys`);
            notify(res.message || 'Gateway anahtarları iptal edildi.');
            loadAll(false);
        } catch (err) {
            notify(err.message, 'error');
        } finally {
            setBusyId(null);
        }
    };

    const handleTest = async (gw) => {
        setTestingId(gw.id);
        try {
            const res = await api.post(`/admin/gateways/${gw.id}/test`);
            const latency = res.latency_ms !== undefined ? ` (${res.latency_ms} ms)` : '';
            notify((res.message || 'Bağlantı başarılı.') + latency, res.ok === false ? 'error' : 'success');
            loadAll(false);
        } catch (err) {
            notify(err.message, 'error');
        } finally {
            setTestingId(null);
        }
    };

    const handleDelete = async (gw) => {
        if (!confirm(`'${gw.name}' gateway sunucusunu silmek istediğinize emin misiniz?`)) return;
        setBusyId(gw.id);
        try {
            const res = await api.delete(`/admin/gateways/${gw.id}`);
            notify(res.message || 'Gateway sunucusu silindi.');
            loadAll(false);
        } catch (err) {
            notify(err.message, 'error');
        } finally {
            setBusyId(null);
        }
    };

    const handleAckAlert = async (alert) => {
        setAckingId(alert.id);
        try {
            const res = await api.post(`/admin/gateways/alerts/${alert.id}/acknowledge`);
            notify(res.message || 'Uyarı onaylandı.');
            loadAll(false);
        } catch (err) {
            notify(err.message, 'error');
        } finally {
            setAckingId(null);
        }
    };

    const handleTransfer = async (e) => {
        e.preventDefault();
        if (!transferForm.source_gateway_id || !transferForm.target_gateway_id || !transferForm.file_path.trim()) return;
        setTransferring(true);
        try {
            const payload = {
                source_gateway_id: Number(transferForm.source_gateway_id),
                target_gateway_id: Number(transferForm.target_gateway_id),
                mode: transferForm.mode,
                file_path: transferForm.file_path.trim(),
            };
            const res = await api.post('/admin/gateways/transfer', payload);
            notify(res.message || 'Gateway transfer/replikasyon işlemi başlatıldı.');
            setTransferOpen(false);
            setTransferForm({ source_gateway_id: '', target_gateway_id: '', file_path: '', mode: 'replicate' });
            loadAll(false);
        } catch (err) {
            notify(err.message, 'error');
        } finally {
            setTransferring(false);
        }
    };

    const mainAppUrl = typeof window !== 'undefined' ? window.location.origin : 'https://turkcesesindir.com';

    const wizardCommands = useMemo(() => {
        if (!wizard) return { curl: '', cli: '' };
        const gw = wizard.gateway || {};
        const body = JSON.stringify({
            registration_token: wizard.token,
            name: gw.name || 'tsi-gw-1',
            base_url: gw.base_url || 'http://GATEWAY_IP:8080',
            public_url: gw.public_url || gw.base_url || 'https://gw1.example.com',
            version: '1.0.0',
            ssl_enabled: gw.ssl_enabled !== false,
        }, null, 2);
        const curl = `curl -sS -X POST "${mainAppUrl}/api/gateway/v1/register" \\\n  -H "Content-Type: application/json" \\\n  -d '${body}'`;
        const cli = `tsi-gateway register \\\n  --config="/etc/tsi-gateway/config.yaml" \\\n  --main-app-url="${mainAppUrl}" \\\n  --token="${wizard.token}" \\\n  --name="${gw.name || 'tsi-gw-1'}" \\\n  --base-url="${gw.base_url || 'http://GATEWAY_IP:8080'}" \\\n  --public-url="${gw.public_url || gw.base_url || 'https://gw1.example.com'}" \\\n  && systemctl restart tsi-gateway`;
        return { curl, cli };
    }, [wizard, mainAppUrl]);

    return (
        <AdminLayout
            title="Gateway Sunucuları"
            subtitle="Go tabanlı indirme, akışkan ZIP ve ses analiz sunucularını yönetin; canlı kaynak kullanımını ve uyarıları izleyin"
        >
            {/* Top Actions */}
            <div className="flex flex-wrap items-center justify-between gap-3">
                <div className="text-[13px] text-[#959ca3] flex items-center gap-2 flex-wrap">
                    <span>
                        Toplam <strong className="text-[#f9f8ff]">{kpis.total}</strong> sunucu •{' '}
                        <strong className="text-[#4ade80]">{kpis.active}</strong> aktif
                    </span>
                    <span className="inline-flex items-center gap-1.5 text-[11px] bg-[#161e24] border border-[#2a343c] px-2.5 py-1 rounded-full">
                        <span className="size-1.5 rounded-full bg-[#4ade80] animate-pulse" />
                        Canlı (5 sn)
                    </span>
                </div>

                <div className="flex flex-wrap gap-2">
                    <button
                        type="button"
                        onClick={() => loadAll(true)}
                        disabled={refreshing}
                        className="flex items-center gap-2 rounded-[14px] bg-[#1f2830] hover:bg-[#263038] px-4 py-2.5 text-[13px] font-semibold text-[#f9f8ff] cursor-pointer disabled:opacity-60"
                    >
                        <RefreshCw className={`size-4 ${refreshing ? 'animate-spin' : ''}`} />
                        Yenile
                    </button>
                    {canManage && gateways.length >= 2 && (
                        <button
                            type="button"
                            onClick={() => setTransferOpen(true)}
                            className="flex items-center gap-2 rounded-[14px] bg-[#263038] hover:bg-[#35424c] px-4 py-2.5 text-[13px] font-semibold text-[#f9f8ff] cursor-pointer"
                        >
                            <ArrowRightLeft className="size-4 text-[#f5c518]" />
                            Transfer / Replikasyon
                        </button>
                    )}
                    {canManage && (
                        <button
                            type="button"
                            onClick={openCreate}
                            className="bg-[#f5c518] hover:brightness-105 text-[#0e1518] font-bold text-[13px] px-5 py-2.5 rounded-[14px] flex items-center gap-2 cursor-pointer"
                        >
                            <Plus className="size-4" />
                            Yeni Gateway Ekle
                        </button>
                    )}
                </div>
            </div>

            {/* KPI Cards */}
            <div className="grid grid-cols-2 lg:grid-cols-5 gap-4">
                {[
                    { label: 'Toplam Gateway', value: kpis.total, sub: `${kpis.active} aktif sunucu`, tone: 'text-[#f5c518]' },
                    { label: 'Aktif İndirmeler', value: kpis.downloads, sub: `${kpis.zip} ZIP • ${kpis.analysis} analiz`, tone: 'text-[#4ade80]' },
                    { label: 'Toplam Çıkış Hızı', value: formatSpeedBps(kpis.txBps), sub: 'Anlık bant genişliği', tone: 'text-[#f9f8ff]' },
                    { label: 'ZIP / Analiz Kuyruğu', value: `${kpis.zip} / ${kpis.analysis}`, sub: 'Çalışan worker işi', tone: 'text-[#f9f8ff]' },
                    {
                        label: 'Açık Uyarılar',
                        value: kpis.alerts,
                        sub: kpis.alerts > 0 ? 'İnceleme bekliyor' : 'Sistem sağlıklı',
                        tone: kpis.alerts > 0 ? 'text-red-400' : 'text-[#4ade80]',
                    },
                ].map((kpi) => (
                    <div key={kpi.label} className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-4 flex flex-col gap-1">
                        <span className="text-[11px] font-medium text-[#959ca3]">{kpi.label}</span>
                        <span className={`text-[24px] font-bold leading-tight tabular-nums ${kpi.tone}`}>{kpi.value}</span>
                        <span className="text-[11px] text-[#959ca3]">{kpi.sub}</span>
                    </div>
                ))}
            </div>

            {/* Alerts Section */}
            {(openAlerts.length > 0 || alerts.length > 0) && (
                <section className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-5 flex flex-col gap-3">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <div className="flex items-center gap-2">
                            <AlertTriangle className={`size-4 ${openAlerts.length > 0 ? 'text-amber-400' : 'text-[#959ca3]'}`} />
                            <h2 className="font-semibold text-[15px] text-[#f9f8ff]">
                                Sunucu Uyarıları ({openAlerts.length} açık)
                            </h2>
                        </div>
                        <button
                            type="button"
                            onClick={() => setShowAcknowledged((v) => !v)}
                            className="text-[12px] text-[#959ca3] hover:text-[#f9f8ff] cursor-pointer"
                        >
                            {showAcknowledged ? 'Sadece açıkları göster' : `Tümünü göster (${alerts.length})`}
                        </button>
                    </div>
                    {displayedAlerts.length === 0 ? (
                        <p className="text-[12px] text-[#959ca3] flex items-center gap-1.5">
                            <CheckCircle2 className="size-4 text-[#4ade80]" />
                            Açık gateway uyarısı bulunmuyor.
                        </p>
                    ) : (
                        <div className="flex flex-col gap-2 max-h-64 overflow-y-auto">
                            {displayedAlerts.map((alert) => {
                                const sev = SEVERITY_META[alert.severity] || SEVERITY_META.warning;
                                const isAcked = Boolean(alert.acknowledged_at || alert.resolved_at);
                                return (
                                    <div
                                        key={alert.id}
                                        className={`flex flex-wrap items-center justify-between gap-3 rounded-[12px] border px-4 py-2.5 text-[12px] ${
                                            isAcked ? 'bg-[#0e1518]/40 border-[#2a343c]/60 opacity-65' : 'bg-[#0e1518]/80 border-[#2a343c]'
                                        }`}
                                    >
                                        <div className="flex items-center gap-2.5 min-w-0 flex-1">
                                            <span className={`px-2 py-0.5 rounded-[6px] text-[10px] font-bold border shrink-0 ${sev.cls}`}>
                                                {sev.label}
                                            </span>
                                            <div className="min-w-0">
                                                <p className="text-[#f9f8ff] font-medium truncate">{alert.message || alert.type}</p>
                                                <p className="text-[11px] text-[#959ca3]">
                                                    {alert.gateway_server?.name || alert.gateway_name || `Gateway #${alert.gateway_server_id}`} •{' '}
                                                    {formatRelativeTime(alert.created_at)}
                                                </p>
                                            </div>
                                        </div>
                                        {!isAcked && canManage && (
                                            <button
                                                type="button"
                                                disabled={ackingId === alert.id}
                                                onClick={() => handleAckAlert(alert)}
                                                className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-[10px] bg-[#1f2830] hover:bg-[#2a343c] text-[#4ade80] font-semibold cursor-pointer disabled:opacity-50"
                                            >
                                                {ackingId === alert.id ? <Loader2 className="size-3.5 animate-spin" /> : <Check className="size-3.5" />}
                                                Onayla
                                            </button>
                                        )}
                                        {isAcked && (
                                            <span className="text-[11px] text-[#4ade80] font-medium">Onaylandı</span>
                                        )}
                                    </div>
                                );
                            })}
                        </div>
                    )}
                </section>
            )}

            {/* Gateways List */}
            {loading ? (
                <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-10 flex items-center justify-center gap-2 text-[#959ca3] text-[13px]">
                    <Loader2 className="size-4 animate-spin text-[#f5c518]" />
                    Gateway sunucuları yükleniyor...
                </div>
            ) : gateways.length === 0 ? (
                <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-12 flex flex-col items-center gap-3 text-center text-[#959ca3]">
                    <Server className="size-9 text-[#f5c518]/70" />
                    <p className="text-[15px] font-semibold text-[#f9f8ff]">Henüz kayıtlı Gateway sunucusu yok</p>
                    <p className="text-[13px] max-w-md">
                        Yeni bir Go Proxy Gateway sunucusu ekleyin, üretilen tek kullanımlık kayıt tokenı ve curl komutuyla sunucuyu saniyeler içinde sisteme bağlayın.
                    </p>
                    {canManage && (
                        <button
                            type="button"
                            onClick={openCreate}
                            className="mt-2 bg-[#f5c518] hover:brightness-105 text-[#0e1518] font-bold text-[13px] px-5 py-2.5 rounded-[14px] flex items-center gap-2 cursor-pointer"
                        >
                            <Plus className="size-4" />
                            İlk Gateway Sunucusunu Ekle
                        </button>
                    )}
                </div>
            ) : (
                <div className="grid grid-cols-1 xl:grid-cols-2 gap-5">
                    {gateways.map((gw) => {
                        const statusMeta = STATUS_META[gw.status] || STATUS_META.offline;
                        const m = gw.metrics_snapshot || {};
                        const thresholds = gw.alert_thresholds || {};
                        const isBusy = busyId === gw.id;
                        const diskDetail = m.disk_total_bytes
                            ? `${formatBytes(m.disk_used_bytes)} / ${formatBytes(m.disk_total_bytes)} (${formatBytes(m.disk_free_bytes)} boş)`
                            : 'Disk bilgisi bekleniyor';
                        const ramUsed = m.memory_used_bytes ?? m.ram_used_bytes;
                        const ramTotal = m.memory_total_bytes ?? m.ram_total_bytes;
                        const ramDetail = ramTotal
                            ? `${formatBytes(ramUsed)} / ${formatBytes(ramTotal)}`
                            : 'RAM bilgisi bekleniyor';

                        return (
                            <article
                                key={gw.id}
                                className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-5 flex flex-col gap-4"
                            >
                                {/* Card Header */}
                                <div className="flex flex-wrap items-start justify-between gap-3">
                                    <div className="min-w-0 flex-1">
                                        <div className="flex items-center gap-2 flex-wrap">
                                            <span className={`size-2.5 rounded-full shrink-0 ${statusMeta.dot}`} />
                                            <h3 className="font-bold text-[17px] text-[#f9f8ff] truncate">{gw.name}</h3>
                                            <span className={`px-2.5 py-0.5 rounded-[8px] text-[11px] font-bold border ${statusMeta.cls}`}>
                                                {statusMeta.label}
                                            </span>
                                            <span className="px-2 py-0.5 rounded-[6px] text-[10px] font-bold bg-[#f5c518]/15 text-[#f5c518]">
                                                Öncelik: {gw.priority ?? 0}
                                            </span>
                                            {gw.version && (
                                                <span className="px-2 py-0.5 rounded-[6px] text-[10px] font-mono bg-[#1f2830] text-[#959ca3]">
                                                    v{gw.version}
                                                </span>
                                            )}
                                            {gw.is_online && (
                                                <span className="px-2 py-0.5 rounded-[6px] text-[10px] font-bold bg-[#22c55e]/15 text-[#4ade80]">
                                                    Çevrimiçi
                                                </span>
                                            )}
                                            {gw.is_registered === false && (
                                                <span className="px-2 py-0.5 rounded-[6px] text-[10px] font-bold bg-amber-500/15 text-amber-400">
                                                    Kayıt Bekliyor
                                                </span>
                                            )}
                                        </div>
                                        <div className="mt-1.5 flex flex-col gap-0.5 text-[12px] text-[#959ca3]">
                                            <span className="truncate">
                                                <strong className="text-[#d1d5db]">Dahili:</strong> {gw.base_url || '—'}
                                            </span>
                                            <span className="truncate">
                                                <strong className="text-[#d1d5db]">Genel:</strong> {gw.public_url || gw.base_url || '—'}
                                            </span>
                                            {gw.uuid && (
                                                <span className="font-mono text-[11px] text-[#959ca3]/80 truncate">
                                                    UUID: {gw.uuid}
                                                </span>
                                            )}
                                        </div>
                                    </div>
                                    <div className="text-right text-[11px] text-[#959ca3] shrink-0">
                                        <div>Son sinyal: <strong className="text-[#f9f8ff]">{formatRelativeTime(gw.last_heartbeat_at)}</strong></div>
                                        <div>Uptime: <strong className="text-[#f9f8ff]">{formatUptime(gw.uptime_seconds)}</strong></div>
                                        <div className="mt-1 flex items-center justify-end gap-1.5">
                                            {gw.ssl_enabled && (
                                                <span className="px-1.5 py-0.5 rounded bg-[#22c55e]/15 text-[#4ade80] text-[10px] font-bold">SSL</span>
                                            )}
                                            {gw.mtls_enabled && (
                                                <span className="px-1.5 py-0.5 rounded bg-sky-500/15 text-sky-400 text-[10px] font-bold">mTLS</span>
                                            )}
                                        </div>
                                    </div>
                                </div>

                                {/* Live Telemetry Bars */}
                                <div className="grid grid-cols-1 sm:grid-cols-3 gap-2.5">
                                    <MetricBar
                                        icon={Cpu}
                                        label="CPU"
                                        percent={m.cpu_percent ?? m.cpu_pct ?? 0}
                                        warnAt={thresholds.cpu_percent ?? thresholds.cpu_pct ?? 85}
                                        detail={m.cpu_cores ? `${m.cpu_cores} çekirdek` : undefined}
                                    />
                                    <MetricBar
                                        icon={MemoryStick}
                                        label="RAM"
                                        percent={m.memory_percent ?? m.ram_percent ?? m.ram_pct ?? 0}
                                        warnAt={thresholds.ram_percent ?? thresholds.ram_pct ?? 85}
                                        detail={ramDetail}
                                    />
                                    <MetricBar
                                        icon={HardDrive}
                                        label="Disk"
                                        percent={m.disk_percent ?? m.disk_pct ?? 0}
                                        warnAt={thresholds.disk_percent ?? thresholds.disk_pct ?? 90}
                                        detail={diskDetail}
                                    />
                                </div>

                                {/* Live Activity Strip */}
                                <div className="grid grid-cols-2 sm:grid-cols-4 gap-2 text-[12px] bg-[#0e1518]/60 border border-[#2a343c]/60 rounded-[12px] p-3">
                                    <div>
                                        <span className="text-[10px] text-[#959ca3] block">Ağ (Çıkış / Giriş)</span>
                                        <strong className="text-[#f9f8ff] tabular-nums">
                                            {formatSpeedBps(m.net_tx_bps ?? m.net_out_bps ?? m.bandwidth_bps)} / {formatSpeedBps(m.net_rx_bps ?? m.net_in_bps)}
                                        </strong>
                                    </div>
                                    <div>
                                        <span className="text-[10px] text-[#959ca3] block">Aktif İndirme</span>
                                        <strong className="text-[#4ade80] tabular-nums">{gw.active_downloads_count ?? m.active_downloads ?? 0}</strong>
                                    </div>
                                    <div>
                                        <span className="text-[10px] text-[#959ca3] block">ZIP / Analiz</span>
                                        <strong className="text-[#f5c518] tabular-nums">{m.zip_active ?? m.active_zip_jobs ?? 0} / {m.analysis_active ?? m.active_analysis_jobs ?? 0}</strong>
                                    </div>
                                    <div>
                                        <span className="text-[10px] text-[#959ca3] block">Hazır Replika</span>
                                        <strong className="text-[#f9f8ff] tabular-nums">{gw.replicas_count ?? 0}</strong>
                                    </div>
                                </div>

                                {/* Card Actions */}
                                <div className="flex flex-wrap items-center justify-between gap-2 pt-2 border-t border-[#2a343c]/60">
                                    <div className="flex flex-wrap items-center gap-1.5">
                                        {canManage && (
                                            <>
                                                <button
                                                    type="button"
                                                    disabled={isBusy}
                                                    onClick={() => handleStatusChange(gw, gw.status === 'active' ? 'passive' : 'active')}
                                                    className={`px-3 py-1.5 rounded-[10px] text-[11px] font-bold cursor-pointer disabled:opacity-50 ${
                                                        gw.status === 'active'
                                                            ? 'bg-[#22c55e]/15 text-[#4ade80] hover:bg-[#22c55e]/25'
                                                            : 'bg-[#1f2830] text-[#959ca3] hover:text-[#f9f8ff]'
                                                    }`}
                                                >
                                                    {gw.status === 'active' ? 'Pasife Al' : 'Aktif Et'}
                                                </button>
                                                <button
                                                    type="button"
                                                    disabled={isBusy}
                                                    onClick={() => handleStatusChange(gw, gw.status === 'maintenance' ? 'active' : 'maintenance')}
                                                    className={`inline-flex items-center gap-1 px-2.5 py-1.5 rounded-[10px] text-[11px] font-semibold cursor-pointer disabled:opacity-50 ${
                                                        gw.status === 'maintenance'
                                                            ? 'bg-amber-500/20 text-amber-300'
                                                            : 'bg-[#1f2830] text-[#959ca3] hover:text-amber-400'
                                                    }`}
                                                >
                                                    <Wrench className="size-3.5" />
                                                    {gw.status === 'maintenance' ? 'Bakımdan Çık' : 'Bakım'}
                                                </button>
                                            </>
                                        )}
                                        {canTest && (
                                            <button
                                                type="button"
                                                disabled={testingId === gw.id}
                                                onClick={() => handleTest(gw)}
                                                className="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-[10px] bg-[#1f2830] hover:bg-[#2a343c] text-[#f5c518] text-[11px] font-semibold cursor-pointer disabled:opacity-50"
                                            >
                                                {testingId === gw.id ? <Loader2 className="size-3.5 animate-spin" /> : <PlugZap className="size-3.5" />}
                                                Test
                                            </button>
                                        )}
                                    </div>

                                    {canManage && (
                                        <div className="flex items-center gap-1.5">
                                            <button
                                                type="button"
                                                disabled={isBusy}
                                                onClick={() => handleGenerateToken(gw)}
                                                title="Kayıt Tokenı Oluştur (Wizard)"
                                                className="bg-[#1f2830] hover:bg-[#2a343c] p-2 rounded-[10px] text-[#f5c518] cursor-pointer disabled:opacity-50"
                                            >
                                                <Terminal className="size-3.5" />
                                            </button>
                                            <button
                                                type="button"
                                                disabled={isBusy}
                                                onClick={() => handleRotateKeys(gw)}
                                                title="Anahtarları Yenile (Rotate)"
                                                className="bg-[#1f2830] hover:bg-[#2a343c] p-2 rounded-[10px] text-sky-400 cursor-pointer disabled:opacity-50"
                                            >
                                                <RotateCw className="size-3.5" />
                                            </button>
                                            <button
                                                type="button"
                                                disabled={isBusy}
                                                onClick={() => handleRevokeKeys(gw)}
                                                title="Anahtarları İptal Et (Revoke)"
                                                className="bg-[#1f2830] hover:bg-amber-500/20 p-2 rounded-[10px] text-amber-400 cursor-pointer disabled:opacity-50"
                                            >
                                                <ShieldOff className="size-3.5" />
                                            </button>
                                            <button
                                                type="button"
                                                disabled={isBusy}
                                                onClick={() => openEdit(gw)}
                                                title="Düzenle"
                                                className="bg-[#1f2830] hover:bg-[#2a343c] p-2 rounded-[10px] text-[#f9f8ff] cursor-pointer disabled:opacity-50"
                                            >
                                                <Pencil className="size-3.5" />
                                            </button>
                                            <button
                                                type="button"
                                                disabled={isBusy}
                                                onClick={() => handleDelete(gw)}
                                                title="Sil"
                                                className="bg-[#1f2830] hover:bg-red-500/20 p-2 rounded-[10px] text-red-400 cursor-pointer disabled:opacity-50"
                                            >
                                                <Trash2 className="size-3.5" />
                                            </button>
                                        </div>
                                    )}
                                </div>
                            </article>
                        );
                    })}
                </div>
            )}

            {/* Create / Edit Modal */}
            {formOpen && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/75 backdrop-blur-sm p-4">
                    <form
                        onSubmit={handleSave}
                        className="bg-[#161e24] border border-[#2a343c] rounded-[22px] p-6 w-full max-w-2xl max-h-[90vh] overflow-y-auto flex flex-col gap-4"
                    >
                        <div className="flex items-center justify-between">
                            <h3 className="font-bold text-[18px] text-[#f9f8ff] flex items-center gap-2">
                                <Network className="size-5 text-[#f5c518]" />
                                {editingId ? 'Gateway Sunucusunu Düzenle' : 'Yeni Gateway Sunucusu Ekle'}
                            </h3>
                            <button type="button" onClick={() => setFormOpen(false)} className="text-[#959ca3] hover:text-[#f9f8ff] cursor-pointer">
                                <X className="size-5" />
                            </button>
                        </div>

                        {!editingId && (
                            <label className="flex flex-col gap-1.5 bg-[#0e1518] border border-[#f5c518]/30 rounded-[14px] p-3 text-[13px]">
                                <span className="text-[11px] font-semibold text-[#f5c518]">
                                    Gateway Eşleştirme Tokenı (tsi_gw1....) — Önerilen
                                </span>
                                <textarea
                                    rows={3}
                                    value={form.pairing_token || ''}
                                    onChange={(e) => {
                                        const val = e.target.value;
                                        const decoded = decodePairingTokenClient(val);
                                        if (decoded) {
                                            setForm((prev) => ({
                                                ...prev,
                                                pairing_token: val,
                                                name: decoded.name || prev.name,
                                                base_url: decoded.base_url || prev.base_url,
                                                public_url: decoded.public_url || prev.public_url,
                                                ssl_enabled: decoded.ssl !== undefined ? Boolean(decoded.ssl) : prev.ssl_enabled,
                                                status: 'active',
                                            }));
                                        } else {
                                            setForm((prev) => ({ ...prev, pairing_token: val }));
                                        }
                                    }}
                                    placeholder="Sunucu kurulumundan veya `tsi-gateway token` komutundan aldığınız tsi_gw1.... tokenını yapıştırın"
                                    className={`${inputCls} font-mono text-[11px]`}
                                />
                                <span className="text-[11px] text-[#959ca3]">
                                    Token yapıştırıldığında ad, URL ve gizli anahtarlar otomatik doldurulur ve bağlantı anında doğrulanır.
                                </span>
                            </label>
                        )}

                        <div className="grid grid-cols-1 sm:grid-cols-2 gap-3 text-[13px]">
                            <label className="flex flex-col gap-1">
                                <span className="text-[11px] font-medium text-[#959ca3]">Gateway Adı *</span>
                                <input
                                    required
                                    value={form.name}
                                    onChange={(e) => setForm({ ...form, name: e.target.value })}
                                    placeholder="Örn: EU-Frankfurt-1"
                                    className={inputCls}
                                />
                            </label>
                            <label className="flex flex-col gap-1">
                                <span className="text-[11px] font-medium text-[#959ca3]">Durum</span>
                                <select
                                    value={form.status}
                                    onChange={(e) => setForm({ ...form, status: e.target.value })}
                                    className={inputCls}
                                >
                                    <option value="passive">Pasif (Kayıt bekliyor)</option>
                                    <option value="active">Aktif</option>
                                    <option value="maintenance">Bakım Modu</option>
                                </select>
                            </label>
                        </div>

                        <div className="grid grid-cols-1 sm:grid-cols-2 gap-3 text-[13px]">
                            <label className="flex flex-col gap-1">
                                <span className="text-[11px] font-medium text-[#959ca3]">Dahili / S2S Base URL (opsiyonel)</span>
                                <input
                                    type="url"
                                    value={form.base_url}
                                    onChange={(e) => setForm({ ...form, base_url: e.target.value })}
                                    placeholder="http://203.0.113.10:8080"
                                    className={inputCls}
                                />
                            </label>
                            <label className="flex flex-col gap-1">
                                <span className="text-[11px] font-medium text-[#959ca3]">Genel İndirme URL'si</span>
                                <input
                                    type="url"
                                    value={form.public_url}
                                    onChange={(e) => setForm({ ...form, public_url: e.target.value })}
                                    placeholder="https://gw1.turkcesesindir.com"
                                    className={inputCls}
                                />
                            </label>
                        </div>

                        <div className="grid grid-cols-1 sm:grid-cols-3 gap-3 text-[13px]">
                            <label className="flex flex-col gap-1">
                                <span className="text-[11px] font-medium text-[#959ca3]">Öncelik</span>
                                <input
                                    type="number"
                                    min="0"
                                    max="1000"
                                    value={form.priority}
                                    onChange={(e) => setForm({ ...form, priority: e.target.value })}
                                    className={inputCls}
                                />
                            </label>
                            <label className="flex flex-col gap-1 sm:col-span-2">
                                <span className="text-[11px] font-medium text-[#959ca3]">Güvenilir Proxy IP'leri (virgülle)</span>
                                <input
                                    value={form.trusted_proxies}
                                    onChange={(e) => setForm({ ...form, trusted_proxies: e.target.value })}
                                    placeholder="127.0.0.1, 10.0.0.0/8"
                                    className={inputCls}
                                />
                            </label>
                        </div>

                        <div className="border-t border-[#2a343c] pt-3 flex flex-col gap-2">
                            <span className="text-[12px] font-semibold text-[#f5c518]">Limit Ayarları (Opsiyonel)</span>
                            <div className="grid grid-cols-2 sm:grid-cols-4 gap-3 text-[13px]">
                                <label className="flex flex-col gap-1">
                                    <span className="text-[11px] text-[#959ca3]">Bant Genişliği (Mbps)</span>
                                    <input
                                        type="number"
                                        min="0"
                                        value={form.max_bandwidth_mbps}
                                        onChange={(e) => setForm({ ...form, max_bandwidth_mbps: e.target.value })}
                                        placeholder="Limitsiz"
                                        className={inputCls}
                                    />
                                </label>
                                <label className="flex flex-col gap-1">
                                    <span className="text-[11px] text-[#959ca3]">Eş Z. İndirme</span>
                                    <input
                                        type="number"
                                        min="1"
                                        value={form.max_concurrent_downloads}
                                        onChange={(e) => setForm({ ...form, max_concurrent_downloads: e.target.value })}
                                        placeholder="Limitsiz"
                                        className={inputCls}
                                    />
                                </label>
                                <label className="flex flex-col gap-1">
                                    <span className="text-[11px] text-[#959ca3]">ZIP Eş Z.</span>
                                    <input
                                        type="number"
                                        min="1"
                                        value={form.max_zip_concurrency}
                                        onChange={(e) => setForm({ ...form, max_zip_concurrency: e.target.value })}
                                        placeholder="Limitsiz"
                                        className={inputCls}
                                    />
                                </label>
                                <label className="flex flex-col gap-1">
                                    <span className="text-[11px] text-[#959ca3]">Analiz Worker</span>
                                    <input
                                        type="number"
                                        min="1"
                                        value={form.analysis_workers}
                                        onChange={(e) => setForm({ ...form, analysis_workers: e.target.value })}
                                        placeholder="Varsayılan"
                                        className={inputCls}
                                    />
                                </label>
                            </div>
                        </div>

                        <div className="border-t border-[#2a343c] pt-3 flex flex-col gap-2">
                            <span className="text-[12px] font-semibold text-[#f5c518]">Uyarı Eşikleri (%)</span>
                            <div className="grid grid-cols-3 gap-3 text-[13px]">
                                <label className="flex flex-col gap-1">
                                    <span className="text-[11px] text-[#959ca3]">CPU %</span>
                                    <input
                                        type="number"
                                        min="1"
                                        max="100"
                                        value={form.alert_cpu_percent}
                                        onChange={(e) => setForm({ ...form, alert_cpu_percent: e.target.value })}
                                        className={inputCls}
                                    />
                                </label>
                                <label className="flex flex-col gap-1">
                                    <span className="text-[11px] text-[#959ca3]">RAM %</span>
                                    <input
                                        type="number"
                                        min="1"
                                        max="100"
                                        value={form.alert_ram_percent}
                                        onChange={(e) => setForm({ ...form, alert_ram_percent: e.target.value })}
                                        className={inputCls}
                                    />
                                </label>
                                <label className="flex flex-col gap-1">
                                    <span className="text-[11px] text-[#959ca3]">Disk %</span>
                                    <input
                                        type="number"
                                        min="1"
                                        max="100"
                                        value={form.alert_disk_percent}
                                        onChange={(e) => setForm({ ...form, alert_disk_percent: e.target.value })}
                                        className={inputCls}
                                    />
                                </label>
                            </div>
                        </div>

                        <div className="flex flex-wrap gap-5 pt-2 border-t border-[#2a343c] text-[13px]">
                            <label className="flex items-center gap-2 cursor-pointer">
                                <input
                                    type="checkbox"
                                    checked={form.ssl_enabled}
                                    onChange={(e) => setForm({ ...form, ssl_enabled: e.target.checked })}
                                    className="accent-[#f5c518]"
                                />
                                SSL/TLS Etkin
                            </label>
                            <label className="flex items-center gap-2 cursor-pointer">
                                <input
                                    type="checkbox"
                                    checked={form.mtls_enabled}
                                    onChange={(e) => setForm({ ...form, mtls_enabled: e.target.checked })}
                                    className="accent-[#f5c518]"
                                />
                                mTLS (Karşılıklı Sertifika)
                            </label>
                        </div>

                        <button
                            type="submit"
                            disabled={saving}
                            className="bg-[#f5c518] hover:brightness-105 text-[#0e1518] font-bold text-[14px] py-3 rounded-[14px] cursor-pointer disabled:opacity-60"
                        >
                            {saving ? 'Kaydediliyor...' : editingId ? 'Değişiklikleri Kaydet' : 'Gateway Oluştur & Token Üret'}
                        </button>
                    </form>
                </div>
            )}

            {/* Registration Token Wizard Modal */}
            {wizard && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/80 backdrop-blur-sm p-4">
                    <div className="bg-[#161e24] border border-[#2a343c] rounded-[22px] p-6 w-full max-w-2xl max-h-[90vh] overflow-y-auto flex flex-col gap-4">
                        <div className="flex items-center justify-between">
                            <div className="flex items-center gap-2">
                                <KeyRound className="size-5 text-[#f5c518]" />
                                <div>
                                    <h3 className="font-bold text-[18px] text-[#f9f8ff]">Gateway Kayıt Sihirbazı</h3>
                                    <p className="text-[12px] text-[#959ca3]">{wizard.gateway?.name}</p>
                                </div>
                            </div>
                            <button type="button" onClick={() => setWizard(null)} className="text-[#959ca3] hover:text-[#f9f8ff] cursor-pointer">
                                <X className="size-5" />
                            </button>
                        </div>

                        <div className="bg-amber-500/10 border border-amber-500/30 rounded-[12px] p-3.5 text-[12px] text-amber-200 leading-relaxed">
                            <strong>Önemli:</strong> Bu kayıt tokenı tek kullanımlıktır ve güvenlik nedeniyle yalnızca bir kez gösterilir.
                            Token ile kayıt tamamlandığında Gateway kendi <code>api_secret</code> ve <code>signing_secret</code> anahtarlarını otomatik olarak alır.
                            {wizard.expires_at && (
                                <span className="block mt-1">
                                    Son geçerlilik: <strong>{new Date(wizard.expires_at).toLocaleString('tr-TR')}</strong>
                                </span>
                            )}
                        </div>

                        <div className="flex flex-col gap-1.5">
                            <span className="text-[11px] font-semibold text-[#959ca3]">Tek Kullanımlık Kayıt Tokenı</span>
                            <div className="flex items-center gap-2 bg-[#0e1518] border border-[#2a343c] rounded-[12px] p-3">
                                <code className="flex-1 text-[12px] text-[#f5c518] font-mono break-all select-all">
                                    {wizard.token}
                                </code>
                                <CopyButton value={wizard.token} onCopy={() => notify('Token kopyalandı.')} />
                            </div>
                        </div>

                        <div className="flex flex-col gap-1.5">
                            <div className="flex items-center justify-between">
                                <span className="text-[11px] font-semibold text-[#959ca3]">Go CLI ile Kayıt</span>
                                <CopyButton value={wizardCommands.cli} label="CLI Kopyala" onCopy={() => notify('CLI komutu kopyalandı.')} />
                            </div>
                            <pre className="bg-[#0e1518] border border-[#2a343c] rounded-[12px] p-3 text-[11px] text-[#4ade80] font-mono overflow-x-auto whitespace-pre">
                                {wizardCommands.cli}
                            </pre>
                        </div>

                        <div className="flex flex-col gap-1.5">
                            <div className="flex items-center justify-between">
                                <span className="text-[11px] font-semibold text-[#959ca3]">cURL ile Kayıt</span>
                                <CopyButton value={wizardCommands.curl} label="cURL Kopyala" onCopy={() => notify('cURL komutu kopyalandı.')} />
                            </div>
                            <pre className="bg-[#0e1518] border border-[#2a343c] rounded-[12px] p-3 text-[11px] text-[#d1d5db] font-mono overflow-x-auto whitespace-pre">
                                {wizardCommands.curl}
                            </pre>
                        </div>

                        <div className="flex justify-end pt-2 border-t border-[#2a343c]">
                            <button
                                type="button"
                                onClick={() => setWizard(null)}
                                className="bg-[#f5c518] text-[#0e1518] font-bold text-[13px] px-5 py-2.5 rounded-[12px] cursor-pointer"
                            >
                                Anladım, Kapat
                            </button>
                        </div>
                    </div>
                </div>
            )}

            {/* Gateway-to-Gateway Transfer / Replication Modal */}
            {transferOpen && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/75 backdrop-blur-sm p-4">
                    <form
                        onSubmit={handleTransfer}
                        className="bg-[#161e24] border border-[#2a343c] rounded-[22px] p-6 w-full max-w-lg flex flex-col gap-4"
                    >
                        <div className="flex items-center justify-between">
                            <h3 className="font-bold text-[18px] text-[#f9f8ff] flex items-center gap-2">
                                <ArrowRightLeft className="size-5 text-[#f5c518]" />
                                Gateway Transfer / Replikasyon
                            </h3>
                            <button type="button" onClick={() => setTransferOpen(false)} className="text-[#959ca3] hover:text-[#f9f8ff] cursor-pointer">
                                <X className="size-5" />
                            </button>
                        </div>

                        <div className="grid grid-cols-1 sm:grid-cols-2 gap-3 text-[13px]">
                            <label className="flex flex-col gap-1">
                                <span className="text-[11px] font-medium text-[#959ca3]">Kaynak Gateway *</span>
                                <select
                                    required
                                    value={transferForm.source_gateway_id}
                                    onChange={(e) => {
                                        const val = e.target.value;
                                        setTransferForm((prev) => ({
                                            ...prev,
                                            source_gateway_id: val,
                                            target_gateway_id: prev.target_gateway_id === val ? '' : prev.target_gateway_id,
                                        }));
                                    }}
                                    className={inputCls}
                                >
                                    <option value="">Seçin</option>
                                    {gateways.map((gw) => (
                                        <option key={gw.id} value={gw.id}>{gw.name}</option>
                                    ))}
                                </select>
                            </label>
                            <label className="flex flex-col gap-1">
                                <span className="text-[11px] font-medium text-[#959ca3]">Hedef Gateway *</span>
                                <select
                                    required
                                    value={transferForm.target_gateway_id}
                                    onChange={(e) => setTransferForm({ ...transferForm, target_gateway_id: e.target.value })}
                                    className={inputCls}
                                >
                                    <option value="">Seçin</option>
                                    {gateways
                                        .filter((gw) => String(gw.id) !== String(transferForm.source_gateway_id))
                                        .map((gw) => (
                                            <option key={gw.id} value={gw.id}>{gw.name}</option>
                                        ))}
                                </select>
                            </label>
                        </div>

                        <label className="flex flex-col gap-1 text-[13px]">
                            <span className="text-[11px] font-medium text-[#959ca3]">İşlem Tipi</span>
                            <select
                                value={transferForm.mode}
                                onChange={(e) => setTransferForm({ ...transferForm, mode: e.target.value })}
                                className={inputCls}
                            >
                                <option value="replicate">Replikasyon (kaynakta koru, hedefte çoğalt)</option>
                                <option value="move">Taşı (hedefte SHA-256 doğrulandıktan sonra kaynakta temizle)</option>
                            </select>
                        </label>

                        <label className="flex flex-col gap-1 text-[13px]">
                            <span className="text-[11px] font-medium text-[#959ca3]">Dosya Yolu *</span>
                            <input
                                required
                                value={transferForm.file_path}
                                onChange={(e) => setTransferForm({ ...transferForm, file_path: e.target.value })}
                                placeholder="Örn: files/tt1234567/ornek.ac3"
                                className={inputCls}
                            />
                        </label>

                        <div className="flex justify-end gap-2 pt-2 border-t border-[#2a343c]">
                            <button
                                type="button"
                                onClick={() => setTransferOpen(false)}
                                className="px-4 py-2 rounded-[12px] bg-[#1f2830] text-[13px] text-[#f9f8ff] cursor-pointer"
                            >
                                Vazgeç
                            </button>
                            <button
                                type="submit"
                                disabled={transferring || !transferForm.source_gateway_id || !transferForm.target_gateway_id || !transferForm.file_path.trim()}
                                className="px-5 py-2 rounded-[12px] bg-[#f5c518] text-[#0e1518] font-bold text-[13px] cursor-pointer disabled:opacity-50"
                            >
                                {transferring ? 'Başlatılıyor...' : 'İşlemi Başlat'}
                            </button>
                        </div>
                    </form>
                </div>
            )}
        </AdminLayout>
    );
}
