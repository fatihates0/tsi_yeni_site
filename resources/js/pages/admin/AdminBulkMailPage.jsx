import React, { useCallback, useEffect, useState } from 'react';
import {
    AlertCircle,
    CheckCircle2,
    Clock,
    Eye,
    History,
    ListOrdered,
    Loader2,
    Mail,
    RefreshCw,
    RotateCcw,
    Send,
    Users,
    X,
    XCircle,
} from 'lucide-react';
import AdminLayout from './AdminLayout';
import Pagination from '../../components/Pagination';
import { api } from '../../lib/api';
import { useApp } from '../../context/AppContext';
import { usePermission } from '../../hooks/usePermission';
import { usePolling } from '../../lib/usePolling';

const CAMPAIGN_STATUS_META = {
    queued: { label: 'Kuyrukta', cls: 'bg-amber-500/15 text-amber-300 border-amber-500/30' },
    processing: { label: 'Gönderiliyor', cls: 'bg-cyan-500/15 text-cyan-300 border-cyan-500/30' },
    completed: { label: 'Tamamlandı', cls: 'bg-emerald-500/15 text-emerald-300 border-emerald-500/30' },
    cancelled: { label: 'İptal Edildi', cls: 'bg-slate-500/15 text-slate-300 border-slate-500/30' },
    failed: { label: 'Başarısız', cls: 'bg-red-500/15 text-red-300 border-red-500/30' },
};

const RECIPIENT_STATUS_META = {
    pending: { label: 'Bekliyor', cls: 'bg-amber-500/15 text-amber-300' },
    sent: { label: 'Gönderildi', cls: 'bg-emerald-500/15 text-emerald-300' },
    failed: { label: 'Başarısız', cls: 'bg-red-500/15 text-red-300' },
    skipped: { label: 'Atlandı', cls: 'bg-slate-500/15 text-slate-300' },
};

const TONE_OPTIONS = [
    { value: 'info', label: 'Bilgilendirme (Mavi)' },
    { value: 'success', label: 'Olumlu / Duyuru (Yeşil)' },
    { value: 'warning', label: 'Uyarı (Turuncu)' },
    { value: 'danger', label: 'Önemli / Kritik (Kırmızı)' },
];

const INITIAL_FORM = {
    target_type: 'all_users',
    target_id: '',
    only_verified: false,
    subject: '',
    heading: '',
    body: '',
    tone: 'info',
    action_text: '',
    action_url: '',
};

export default function AdminBulkMailPage() {
    const { notify } = useApp();
    const { hasPermission } = usePermission();
    const canSend = hasPermission('mail.send');

    const [activeTab, setActiveTab] = useState(canSend ? 'compose' : 'queue');
    const [meta, setMeta] = useState({
        target_types: [],
        vip_plans: [],
        roles: [],
        queue_stats: { queue_name: 'mail_gonderimi', pending_jobs: 0, failed_jobs: 0, active_campaigns: 0, pending_recipients: 0 },
    });

    // Compose state
    const [form, setForm] = useState(INITIAL_FORM);
    const [preview, setPreview] = useState({ count: null, target_label: '', sample: [], loading: false });
    const [submitting, setSubmitting] = useState(false);

    // Queue state
    const [queueData, setQueueData] = useState({
        pending_jobs_in_queue: 0,
        active_campaigns: [],
        pending_recipients: { data: [], current_page: 1, last_page: 1, total: 0 },
    });
    const [queuePage, setQueuePage] = useState(1);

    // History state
    const [historyData, setHistoryData] = useState({ data: [], current_page: 1, last_page: 1, total: 0 });
    const [historyPage, setHistoryPage] = useState(1);
    const [loadingHistory, setLoadingHistory] = useState(false);

    // Detail modal state
    const [detailModal, setDetailModal] = useState({
        open: false,
        loading: false,
        campaign: null,
        recipients: { data: [], current_page: 1, last_page: 1, total: 0 },
        statusFilter: '',
        search: '',
        page: 1,
    });
    const [busyId, setBusyId] = useState(null);

    const loadMeta = useCallback(async () => {
        try {
            const res = await api.get('/admin/bulk-mail/meta');
            setMeta(res);
        } catch {
            // ignore transient errors
        }
    }, []);

    const loadQueue = useCallback(async (page = queuePage) => {
        try {
            const res = await api.get(`/admin/bulk-mail/queue?page=${page}&per_page=20`);
            setQueueData(res);
        } catch {
            // ignore transient polling errors
        }
    }, [queuePage]);

    const loadHistory = useCallback(async (page = historyPage) => {
        setLoadingHistory(true);
        try {
            const res = await api.get(`/admin/bulk-mail/campaigns?page=${page}&per_page=15`);
            setHistoryData(res);
        } catch (err) {
            notify(err.message || 'Gönderim geçmişi yüklenemedi.', 'error');
        } finally {
            setLoadingHistory(false);
        }
    }, [historyPage, notify]);

    useEffect(() => {
        loadMeta();
    }, [loadMeta]);

    useEffect(() => {
        if (activeTab === 'queue') {
            loadQueue(queuePage);
        } else if (activeTab === 'history') {
            loadHistory(historyPage);
        }
    }, [activeTab, queuePage, historyPage, loadQueue, loadHistory]);

    const hasActiveQueue = (queueData.active_campaigns?.length || 0) > 0 || (meta.queue_stats?.active_campaigns || 0) > 0;
    usePolling(() => {
        loadMeta();
        if (activeTab === 'queue') {
            loadQueue(queuePage);
        } else if (activeTab === 'history' && hasActiveQueue) {
            loadHistory(historyPage);
        }
    }, hasActiveQueue ? 3000 : 8000);

    // Live recipient count preview on compose tab
    useEffect(() => {
        if (!canSend || activeTab !== 'compose') {
            return;
        }
        if ((form.target_type === 'vip_plan' || form.target_type === 'role') && !form.target_id) {
            setPreview({ count: null, target_label: '', sample: [], loading: false });
            return;
        }

        let cancelled = false;
        setPreview((prev) => ({ ...prev, loading: true }));

        const timer = setTimeout(async () => {
            try {
                const res = await api.post('/admin/bulk-mail/preview', {
                    target_type: form.target_type,
                    target_id: form.target_id ? Number(form.target_id) : null,
                    only_verified: form.only_verified,
                });
                if (!cancelled) {
                    setPreview({
                        count: res.count,
                        target_label: res.target_label,
                        sample: res.sample || [],
                        loading: false,
                    });
                }
            } catch {
                if (!cancelled) {
                    setPreview((prev) => ({ ...prev, loading: false }));
                }
            }
        }, 250);

        return () => {
            cancelled = true;
            clearTimeout(timer);
        };
    }, [canSend, activeTab, form.target_type, form.target_id, form.only_verified]);

    const openCampaignDetail = useCallback(async (campaignId, page = 1, statusFilter = '', search = '') => {
        setDetailModal((prev) => ({
            ...prev,
            open: true,
            loading: true,
            statusFilter,
            search,
            page,
        }));
        try {
            const params = new URLSearchParams({ page: String(page), per_page: '20' });
            if (statusFilter) params.set('status', statusFilter);
            if (search.trim()) params.set('search', search.trim());

            const res = await api.get(`/admin/bulk-mail/campaigns/${campaignId}?${params.toString()}`);
            setDetailModal((prev) => ({
                ...prev,
                loading: false,
                campaign: res.campaign,
                recipients: res.recipients,
            }));
        } catch (err) {
            notify(err.message || 'Kampanya detayları yüklenemedi.', 'error');
            setDetailModal((prev) => ({ ...prev, loading: false }));
        }
    }, [notify]);

    const handleSubmit = async (e) => {
        e.preventDefault();
        if (!canSend || submitting) return;

        if ((form.target_type === 'vip_plan' || form.target_type === 'role') && !form.target_id) {
            notify('Lütfen hedef grubu seçin.', 'error');
            return;
        }

        const countText = preview.count !== null ? `${preview.count} üyeye` : 'seçili üye grubuna';
        if (!window.confirm(`${countText} toplu mail kuyruğa eklenecek. Onaylıyor musunuz?`)) {
            return;
        }

        setSubmitting(true);
        try {
            const res = await api.post('/admin/bulk-mail/campaigns', {
                target_type: form.target_type,
                target_id: form.target_id ? Number(form.target_id) : null,
                only_verified: form.only_verified,
                subject: form.subject,
                heading: form.heading || null,
                body: form.body,
                tone: form.tone,
                action_text: form.action_text || null,
                action_url: form.action_url || null,
            });
            notify(res.message || 'Toplu mail kuyruğa eklendi.');
            setForm(INITIAL_FORM);
            setActiveTab('queue');
            loadMeta();
            loadQueue(1);
        } catch (err) {
            notify(err.message || 'Toplu mail kuyruğa eklenemedi.', 'error');
        } finally {
            setSubmitting(false);
        }
    };

    const handleCancelCampaign = async (campaign) => {
        if (!window.confirm(`"${campaign.subject}" kampanyasını iptal etmek istiyor musunuz? Bekleyen gönderimler atlanacaktır.`)) {
            return;
        }
        setBusyId(campaign.id);
        try {
            const res = await api.post(`/admin/bulk-mail/campaigns/${campaign.id}/cancel`);
            notify(res.message || 'Kampanya iptal edildi.');
            loadMeta();
            loadQueue(queuePage);
            if (activeTab === 'history') loadHistory(historyPage);
            if (detailModal.open && detailModal.campaign?.id === campaign.id) {
                openCampaignDetail(campaign.id, detailModal.page, detailModal.statusFilter, detailModal.search);
            }
        } catch (err) {
            notify(err.message || 'Kampanya iptal edilemedi.', 'error');
        } finally {
            setBusyId(null);
        }
    };

    const handleRetryFailed = async (campaign) => {
        setBusyId(campaign.id);
        try {
            const res = await api.post(`/admin/bulk-mail/campaigns/${campaign.id}/retry-failed`);
            notify(res.message || 'Başarısız alıcılar yeniden kuyruğa eklendi.');
            loadMeta();
            loadHistory(historyPage);
            if (detailModal.open && detailModal.campaign?.id === campaign.id) {
                openCampaignDetail(campaign.id, detailModal.page, detailModal.statusFilter, detailModal.search);
            }
        } catch (err) {
            notify(err.message || 'Yeniden deneme başarısız oldu.', 'error');
        } finally {
            setBusyId(null);
        }
    };

    const formatDate = (val) => (val ? new Date(val).toLocaleString('tr-TR') : '—');

    const renderStatusBadge = (status) => {
        const info = CAMPAIGN_STATUS_META[status] || CAMPAIGN_STATUS_META.queued;
        return (
            <span className={`inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium border ${info.cls}`}>
                {info.label}
            </span>
        );
    };

    return (
        <AdminLayout
            title="Toplu Mail Yönetimi"
            subtitle="Tüm üyelere veya belirli üye gruplarına kuyruk üzerinden sırayla e-posta gönderin, kuyruğu ve geçmişi takip edin."
        >
            {/* Queue summary bar */}
            <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3 mb-6">
                <div className="bg-slate-900/70 border border-slate-800 rounded-xl p-4">
                    <div className="text-xs text-slate-400">Kuyruk Kanalı</div>
                    <div className="mt-1 text-lg font-semibold text-cyan-400 font-mono">{meta.queue_stats?.queue_name || 'mail_gonderimi'}</div>
                </div>
                <div className="bg-slate-900/70 border border-slate-800 rounded-xl p-4">
                    <div className="text-xs text-slate-400">Aktif Kampanya</div>
                    <div className="mt-1 text-lg font-semibold text-white">{meta.queue_stats?.active_campaigns ?? 0}</div>
                </div>
                <div className="bg-slate-900/70 border border-slate-800 rounded-xl p-4">
                    <div className="text-xs text-slate-400">Bekleyen Alıcı</div>
                    <div className="mt-1 text-lg font-semibold text-amber-300">{meta.queue_stats?.pending_recipients ?? 0}</div>
                </div>
                <div className="bg-slate-900/70 border border-slate-800 rounded-xl p-4">
                    <div className="text-xs text-slate-400">Kuyruktaki İş (jobs)</div>
                    <div className="mt-1 text-lg font-semibold text-slate-200">{meta.queue_stats?.pending_jobs ?? 0}</div>
                </div>
            </div>

            {/* Tabs */}
            <div className="flex flex-wrap items-center gap-2 border-b border-slate-800 mb-6 pb-3">
                {canSend && (
                    <button
                        type="button"
                        onClick={() => setActiveTab('compose')}
                        className={`inline-flex items-center gap-2 px-4 py-2 rounded-lg text-sm font-medium transition ${
                            activeTab === 'compose'
                                ? 'bg-cyan-500 text-slate-950'
                                : 'bg-slate-900 text-slate-300 hover:bg-slate-800 border border-slate-800'
                        }`}
                    >
                        <Send className="w-4 h-4" />
                        Toplu Mail Gönder
                    </button>
                )}
                <button
                    type="button"
                    onClick={() => setActiveTab('queue')}
                    className={`inline-flex items-center gap-2 px-4 py-2 rounded-lg text-sm font-medium transition ${
                        activeTab === 'queue'
                            ? 'bg-cyan-500 text-slate-950'
                            : 'bg-slate-900 text-slate-300 hover:bg-slate-800 border border-slate-800'
                    }`}
                >
                    <ListOrdered className="w-4 h-4" />
                    Gönderim Kuyruğu
                    {(meta.queue_stats?.pending_recipients || 0) > 0 && (
                        <span className="px-1.5 py-0.5 text-xs rounded-full bg-amber-500/20 text-amber-300">
                            {meta.queue_stats.pending_recipients}
                        </span>
                    )}
                </button>
                <button
                    type="button"
                    onClick={() => setActiveTab('history')}
                    className={`inline-flex items-center gap-2 px-4 py-2 rounded-lg text-sm font-medium transition ${
                        activeTab === 'history'
                            ? 'bg-cyan-500 text-slate-950'
                            : 'bg-slate-900 text-slate-300 hover:bg-slate-800 border border-slate-800'
                    }`}
                >
                    <History className="w-4 h-4" />
                    Gönderim Geçmişi
                </button>
            </div>

            {/* COMPOSE TAB */}
            {activeTab === 'compose' && canSend && (
                <form onSubmit={handleSubmit} className="grid grid-cols-1 lg:grid-cols-3 gap-6">
                    <div className="lg:col-span-2 bg-slate-900/70 border border-slate-800 rounded-xl p-5 space-y-4">
                        <h2 className="text-base font-semibold text-white flex items-center gap-2">
                            <Mail className="w-4 h-4 text-cyan-400" />
                            E-posta İçeriği
                        </h2>

                        <div>
                            <label className="block text-xs font-medium text-slate-300 mb-1.5">Konu (Subject) *</label>
                            <input
                                type="text"
                                required
                                maxLength={255}
                                value={form.subject}
                                onChange={(e) => setForm((f) => ({ ...f, subject: e.target.value }))}
                                placeholder="Örn: Yeni Özellikler ve Sistem Güncellemesi"
                                className="w-full px-3 py-2 bg-slate-950 border border-slate-800 rounded-lg text-sm text-white focus:outline-none focus:border-cyan-500"
                            />
                        </div>

                        <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                            <div>
                                <label className="block text-xs font-medium text-slate-300 mb-1.5">Başlık (Opsiyonel)</label>
                                <input
                                    type="text"
                                    maxLength={255}
                                    value={form.heading}
                                    onChange={(e) => setForm((f) => ({ ...f, heading: e.target.value }))}
                                    placeholder="Boş bırakılırsa konu kullanılır"
                                    className="w-full px-3 py-2 bg-slate-950 border border-slate-800 rounded-lg text-sm text-white focus:outline-none focus:border-cyan-500"
                                />
                            </div>
                            <div>
                                <label className="block text-xs font-medium text-slate-300 mb-1.5">Tema / Ton</label>
                                <select
                                    value={form.tone}
                                    onChange={(e) => setForm((f) => ({ ...f, tone: e.target.value }))}
                                    className="w-full px-3 py-2 bg-slate-950 border border-slate-800 rounded-lg text-sm text-white focus:outline-none focus:border-cyan-500"
                                >
                                    {TONE_OPTIONS.map((opt) => (
                                        <option key={opt.value} value={opt.value}>{opt.label}</option>
                                    ))}
                                </select>
                            </div>
                        </div>

                        <div>
                            <label className="block text-xs font-medium text-slate-300 mb-1.5">
                                Mesaj Metni * <span className="text-slate-500">(Her satır ayrı paragraf olarak biçimlendirilir)</span>
                            </label>
                            <textarea
                                required
                                rows={7}
                                maxLength={10000}
                                value={form.body}
                                onChange={(e) => setForm((f) => ({ ...f, body: e.target.value }))}
                                placeholder="Üyelere iletilecek mesajı buraya yazın..."
                                className="w-full px-3 py-2 bg-slate-950 border border-slate-800 rounded-lg text-sm text-white focus:outline-none focus:border-cyan-500"
                            />
                        </div>

                        <div className="grid grid-cols-1 sm:grid-cols-2 gap-4 pt-2 border-t border-slate-800/80">
                            <div>
                                <label className="block text-xs font-medium text-slate-300 mb-1.5">Aksiyon Butonu Metni (Opsiyonel)</label>
                                <input
                                    type="text"
                                    maxLength={100}
                                    value={form.action_text}
                                    onChange={(e) => setForm((f) => ({ ...f, action_text: e.target.value }))}
                                    placeholder="Örn: Siteye Git"
                                    className="w-full px-3 py-2 bg-slate-950 border border-slate-800 rounded-lg text-sm text-white focus:outline-none focus:border-cyan-500"
                                />
                            </div>
                            <div>
                                <label className="block text-xs font-medium text-slate-300 mb-1.5">Aksiyon Butonu URL</label>
                                <input
                                    type="url"
                                    maxLength={500}
                                    required={Boolean(form.action_text.trim())}
                                    value={form.action_url}
                                    onChange={(e) => setForm((f) => ({ ...f, action_url: e.target.value }))}
                                    placeholder="https://..."
                                    className="w-full px-3 py-2 bg-slate-950 border border-slate-800 rounded-lg text-sm text-white focus:outline-none focus:border-cyan-500"
                                />
                            </div>
                        </div>
                    </div>

                    <div className="bg-slate-900/70 border border-slate-800 rounded-xl p-5 space-y-4 h-fit">
                        <h2 className="text-base font-semibold text-white flex items-center gap-2">
                            <Users className="w-4 h-4 text-cyan-400" />
                            Hedef Kitle
                        </h2>

                        <div>
                            <label className="block text-xs font-medium text-slate-300 mb-1.5">Üye Grubu</label>
                            <select
                                value={form.target_type}
                                onChange={(e) => setForm((f) => ({ ...f, target_type: e.target.value, target_id: '' }))}
                                className="w-full px-3 py-2 bg-slate-950 border border-slate-800 rounded-lg text-sm text-white focus:outline-none focus:border-cyan-500"
                            >
                                {(meta.target_types || []).map((t) => (
                                    <option key={t.value} value={t.value}>{t.label}</option>
                                ))}
                            </select>
                        </div>

                        {form.target_type === 'vip_plan' && (
                            <div>
                                <label className="block text-xs font-medium text-slate-300 mb-1.5">VIP Planı Seçin</label>
                                <select
                                    required
                                    value={form.target_id}
                                    onChange={(e) => setForm((f) => ({ ...f, target_id: e.target.value }))}
                                    className="w-full px-3 py-2 bg-slate-950 border border-slate-800 rounded-lg text-sm text-white focus:outline-none focus:border-cyan-500"
                                >
                                    <option value="">Plan seçin...</option>
                                    {(meta.vip_plans || []).map((plan) => (
                                        <option key={plan.id} value={plan.id}>
                                            {plan.name} {!plan.is_active ? '(Pasif)' : ''}
                                        </option>
                                    ))}
                                </select>
                            </div>
                        )}

                        {form.target_type === 'role' && (
                            <div>
                                <label className="block text-xs font-medium text-slate-300 mb-1.5">Rol Seçin</label>
                                <select
                                    required
                                    value={form.target_id}
                                    onChange={(e) => setForm((f) => ({ ...f, target_id: e.target.value }))}
                                    className="w-full px-3 py-2 bg-slate-950 border border-slate-800 rounded-lg text-sm text-white focus:outline-none focus:border-cyan-500"
                                >
                                    <option value="">Rol seçin...</option>
                                    {(meta.roles || []).map((role) => (
                                        <option key={role.id} value={role.id}>{role.name}</option>
                                    ))}
                                </select>
                            </div>
                        )}

                        <label className="flex items-center gap-2.5 text-sm text-slate-300 cursor-pointer select-none pt-1">
                            <input
                                type="checkbox"
                                checked={form.only_verified}
                                onChange={(e) => setForm((f) => ({ ...f, only_verified: e.target.checked }))}
                                className="rounded border-slate-700 bg-slate-950 text-cyan-500 focus:ring-cyan-500"
                            />
                            Sadece e-postası doğrulanmış üyeler
                        </label>

                        <div className="rounded-lg bg-slate-950 border border-slate-800 p-3.5 space-y-2">
                            <div className="flex items-center justify-between text-xs text-slate-400">
                                <span>Tahmini Alıcı Sayısı</span>
                                {preview.loading && <Loader2 className="w-3.5 h-3.5 animate-spin text-cyan-400" />}
                            </div>
                            <div className="text-2xl font-bold text-white">
                                {preview.count === null ? '—' : `${preview.count} üye`}
                            </div>
                            {preview.sample?.length > 0 && (
                                <div className="text-xs text-slate-400 pt-1 border-t border-slate-800/80 space-y-0.5">
                                    <div className="text-slate-500">Örnek alıcılar:</div>
                                    {preview.sample.map((u) => (
                                        <div key={u.id} className="truncate">{u.name} ({u.email})</div>
                                    ))}
                                </div>
                            )}
                        </div>

                        <button
                            type="submit"
                            disabled={submitting || preview.count === 0}
                            className="w-full inline-flex items-center justify-center gap-2 px-4 py-2.5 rounded-lg bg-cyan-500 hover:bg-cyan-400 disabled:opacity-50 disabled:cursor-not-allowed text-slate-950 font-semibold text-sm transition"
                        >
                            {submitting ? <Loader2 className="w-4 h-4 animate-spin" /> : <Send className="w-4 h-4" />}
                            Kuyruğa Ekle ve Gönder
                        </button>
                    </div>
                </form>
            )}

            {/* QUEUE TAB */}
            {activeTab === 'queue' && (
                <div className="space-y-6">
                    <div className="bg-slate-900/70 border border-slate-800 rounded-xl p-5">
                        <div className="flex items-center justify-between mb-4">
                            <h2 className="text-base font-semibold text-white flex items-center gap-2">
                                <Clock className="w-4 h-4 text-amber-400" />
                                Aktif / Kuyruktaki Kampanyalar
                            </h2>
                            <button
                                type="button"
                                onClick={() => { loadMeta(); loadQueue(queuePage); }}
                                className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-slate-800 hover:bg-slate-700 text-xs text-slate-200"
                            >
                                <RefreshCw className="w-3.5 h-3.5" />
                                Yenile
                            </button>
                        </div>

                        {queueData.active_campaigns?.length === 0 ? (
                            <div className="text-sm text-slate-400 py-6 text-center">
                                Şu anda kuyrukta bekleyen veya gönderilen aktif kampanya bulunmuyor.
                            </div>
                        ) : (
                            <div className="space-y-3">
                                {queueData.active_campaigns.map((c) => {
                                    const processed = (c.sent_count || 0) + (c.failed_count || 0) + (c.skipped_count || 0);
                                    const pct = c.total_recipients > 0 ? Math.round((processed / c.total_recipients) * 100) : 0;
                                    return (
                                        <div key={c.id} className="bg-slate-950/80 border border-slate-800 rounded-lg p-4">
                                            <div className="flex flex-wrap items-start justify-between gap-3">
                                                <div>
                                                    <div className="flex items-center gap-2">
                                                        <span className="font-semibold text-white text-sm">{c.subject}</span>
                                                        {renderStatusBadge(c.status)}
                                                    </div>
                                                    <div className="text-xs text-slate-400 mt-1">
                                                        Hedef: <span className="text-slate-200">{c.target_label}</span> • Oluşturan: {c.creator?.name || '—'} • {formatDate(c.created_at)}
                                                    </div>
                                                </div>
                                                <div className="flex items-center gap-2">
                                                    <button
                                                        type="button"
                                                        onClick={() => openCampaignDetail(c.id)}
                                                        className="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg bg-slate-800 hover:bg-slate-700 text-xs text-slate-200"
                                                    >
                                                        <Eye className="w-3.5 h-3.5" />
                                                        Detay
                                                    </button>
                                                    {canSend && (
                                                        <button
                                                            type="button"
                                                            disabled={busyId === c.id}
                                                            onClick={() => handleCancelCampaign(c)}
                                                            className="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg bg-red-500/15 hover:bg-red-500/25 text-xs text-red-300 border border-red-500/30 disabled:opacity-50"
                                                        >
                                                            <XCircle className="w-3.5 h-3.5" />
                                                            İptal Et
                                                        </button>
                                                    )}
                                                </div>
                                            </div>
                                            <div className="mt-3">
                                                <div className="flex justify-between text-xs text-slate-400 mb-1">
                                                    <span>İlerleme: {processed} / {c.total_recipients} (%{pct})</span>
                                                    <span>Gönderilen: {c.sent_count} • Başarısız: {c.failed_count}</span>
                                                </div>
                                                <div className="w-full h-2 bg-slate-800 rounded-full overflow-hidden">
                                                    <div className="h-full bg-cyan-500 transition-all" style={{ width: `${pct}%` }} />
                                                </div>
                                            </div>
                                        </div>
                                    );
                                })}
                            </div>
                        )}
                    </div>

                    <div className="bg-slate-900/70 border border-slate-800 rounded-xl p-5">
                        <h2 className="text-base font-semibold text-white mb-4">
                            Sıradaki Alıcılar ({queueData.pending_recipients?.total ?? 0})
                        </h2>
                        {queueData.pending_recipients?.data?.length === 0 ? (
                            <div className="text-sm text-slate-400 py-6 text-center">Kuyrukta bekleyen alıcı yok.</div>
                        ) : (
                            <>
                                <div className="overflow-x-auto">
                                    <table className="w-full text-left text-sm">
                                        <thead>
                                            <tr className="border-b border-slate-800 text-xs text-slate-400">
                                                <th className="pb-2 pr-4">Sıra</th>
                                                <th className="pb-2 pr-4">Alıcı</th>
                                                <th className="pb-2 pr-4">E-posta</th>
                                                <th className="pb-2 pr-4">Kampanya</th>
                                                <th className="pb-2">Durum</th>
                                            </tr>
                                        </thead>
                                        <tbody className="divide-y divide-slate-800/70">
                                            {queueData.pending_recipients.data.map((r) => (
                                                <tr key={r.id} className="text-slate-300">
                                                    <td className="py-2.5 pr-4 font-mono text-xs text-slate-400">#{r.id}</td>
                                                    <td className="py-2.5 pr-4">{r.name || '—'}</td>
                                                    <td className="py-2.5 pr-4 font-mono text-xs">{r.email}</td>
                                                    <td className="py-2.5 pr-4 text-xs">{r.campaign?.subject || '—'}</td>
                                                    <td className="py-2.5">
                                                        <span className="px-2 py-0.5 rounded-full text-xs bg-amber-500/15 text-amber-300">
                                                            Bekliyor
                                                        </span>
                                                    </td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>
                                <Pagination
                                    currentPage={queueData.pending_recipients.current_page}
                                    lastPage={queueData.pending_recipients.last_page}
                                    onPageChange={(p) => setQueuePage(p)}
                                />
                            </>
                        )}
                    </div>
                </div>
            )}

            {/* HISTORY TAB */}
            {activeTab === 'history' && (
                <div className="bg-slate-900/70 border border-slate-800 rounded-xl p-5">
                    <div className="flex items-center justify-between mb-4">
                        <h2 className="text-base font-semibold text-white">Gönderim Geçmişi</h2>
                        <button
                            type="button"
                            onClick={() => loadHistory(historyPage)}
                            className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-slate-800 hover:bg-slate-700 text-xs text-slate-200"
                        >
                            <RefreshCw className={`w-3.5 h-3.5 ${loadingHistory ? 'animate-spin' : ''}`} />
                            Yenile
                        </button>
                    </div>

                    {historyData.data?.length === 0 ? (
                        <div className="text-sm text-slate-400 py-8 text-center">Henüz toplu mail gönderim kaydı yok.</div>
                    ) : (
                        <>
                            <div className="overflow-x-auto">
                                <table className="w-full text-left text-sm">
                                    <thead>
                                        <tr className="border-b border-slate-800 text-xs text-slate-400">
                                            <th className="pb-2.5 pr-4">Konu</th>
                                            <th className="pb-2.5 pr-4">Hedef Grup</th>
                                            <th className="pb-2.5 pr-4">Alıcılar</th>
                                            <th className="pb-2.5 pr-4">Durum</th>
                                            <th className="pb-2.5 pr-4">Oluşturan</th>
                                            <th className="pb-2.5 pr-4">Tarih</th>
                                            <th className="pb-2.5 text-right">İşlem</th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-slate-800/70">
                                        {historyData.data.map((c) => (
                                            <tr key={c.id} className="text-slate-300 hover:bg-slate-800/30">
                                                <td className="py-3 pr-4 font-medium text-white">{c.subject}</td>
                                                <td className="py-3 pr-4 text-xs">{c.target_label}</td>
                                                <td className="py-3 pr-4 text-xs">
                                                    <span className="text-emerald-400">{c.sent_count}</span>
                                                    {' / '}
                                                    <span>{c.total_recipients}</span>
                                                    {c.failed_count > 0 && (
                                                        <span className="ml-1.5 text-red-400">({c.failed_count} hata)</span>
                                                    )}
                                                </td>
                                                <td className="py-3 pr-4">{renderStatusBadge(c.status)}</td>
                                                <td className="py-3 pr-4 text-xs">{c.creator?.name || '—'}</td>
                                                <td className="py-3 pr-4 text-xs text-slate-400">{formatDate(c.created_at)}</td>
                                                <td className="py-3 text-right space-x-2">
                                                    <button
                                                        type="button"
                                                        onClick={() => openCampaignDetail(c.id)}
                                                        className="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg bg-slate-800 hover:bg-slate-700 text-xs text-slate-200"
                                                    >
                                                        <Eye className="w-3.5 h-3.5" />
                                                        Detay
                                                    </button>
                                                    {canSend && c.failed_count > 0 && (
                                                        <button
                                                            type="button"
                                                            disabled={busyId === c.id}
                                                            onClick={() => handleRetryFailed(c)}
                                                            className="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg bg-amber-500/15 hover:bg-amber-500/25 text-xs text-amber-300 border border-amber-500/30 disabled:opacity-50"
                                                        >
                                                            <RotateCcw className="w-3.5 h-3.5" />
                                                            Hatalıları Dene
                                                        </button>
                                                    )}
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                            <Pagination
                                currentPage={historyData.current_page}
                                lastPage={historyData.last_page}
                                onPageChange={(p) => setHistoryPage(p)}
                            />
                        </>
                    )}
                </div>
            )}

            {/* CAMPAIGN DETAIL MODAL */}
            {detailModal.open && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/75 p-4">
                    <div className="bg-slate-900 border border-slate-800 rounded-2xl w-full max-w-4xl max-h-[90vh] flex flex-col overflow-hidden">
                        <div className="flex items-center justify-between px-5 py-4 border-b border-slate-800">
                            <div>
                                <h3 className="text-base font-semibold text-white">
                                    {detailModal.campaign?.subject || 'Kampanya Detayı'}
                                </h3>
                                {detailModal.campaign && (
                                    <p className="text-xs text-slate-400 mt-0.5">
                                        {detailModal.campaign.target_label} • Toplam {detailModal.campaign.total_recipients} alıcı
                                    </p>
                                )}
                            </div>
                            <button
                                type="button"
                                onClick={() => setDetailModal((prev) => ({ ...prev, open: false }))}
                                className="p-1.5 rounded-lg text-slate-400 hover:text-white hover:bg-slate-800"
                            >
                                <X className="w-5 h-5" />
                            </button>
                        </div>

                        <div className="p-5 overflow-y-auto space-y-4">
                            {detailModal.campaign && (
                                <>
                                    <div className="grid grid-cols-2 sm:grid-cols-4 gap-3">
                                        <div className="bg-slate-950 border border-slate-800 rounded-lg p-3">
                                            <div className="text-xs text-slate-400">Gönderildi</div>
                                            <div className="text-lg font-semibold text-emerald-400">{detailModal.campaign.sent_count}</div>
                                        </div>
                                        <div className="bg-slate-950 border border-slate-800 rounded-lg p-3">
                                            <div className="text-xs text-slate-400">Başarısız</div>
                                            <div className="text-lg font-semibold text-red-400">{detailModal.campaign.failed_count}</div>
                                        </div>
                                        <div className="bg-slate-950 border border-slate-800 rounded-lg p-3">
                                            <div className="text-xs text-slate-400">Atlandı</div>
                                            <div className="text-lg font-semibold text-slate-300">{detailModal.campaign.skipped_count}</div>
                                        </div>
                                        <div className="bg-slate-950 border border-slate-800 rounded-lg p-3">
                                            <div className="text-xs text-slate-400">Durum</div>
                                            <div className="mt-1">{renderStatusBadge(detailModal.campaign.status)}</div>
                                        </div>
                                    </div>

                                    <div className="bg-slate-950 border border-slate-800 rounded-lg p-4">
                                        <div className="text-xs font-medium text-slate-400 mb-1.5">Mesaj İçeriği</div>
                                        <div className="text-sm text-slate-200 whitespace-pre-line">{detailModal.campaign.body}</div>
                                    </div>

                                    <div className="flex flex-wrap items-center gap-2 justify-between">
                                        <div className="flex flex-wrap items-center gap-2">
                                            {[
                                                { value: '', label: 'Tümü' },
                                                { value: 'sent', label: 'Gönderildi' },
                                                { value: 'pending', label: 'Bekliyor' },
                                                { value: 'failed', label: 'Başarısız' },
                                                { value: 'skipped', label: 'Atlandı' },
                                            ].map((opt) => (
                                                <button
                                                    key={opt.value}
                                                    type="button"
                                                    onClick={() => openCampaignDetail(detailModal.campaign.id, 1, opt.value, detailModal.search)}
                                                    className={`px-2.5 py-1 rounded-lg text-xs font-medium ${
                                                        detailModal.statusFilter === opt.value
                                                            ? 'bg-cyan-500 text-slate-950'
                                                            : 'bg-slate-800 text-slate-300 hover:bg-slate-700'
                                                    }`}
                                                >
                                                    {opt.label}
                                                </button>
                                            ))}
                                        </div>

                                        {canSend && detailModal.campaign.failed_count > 0 && (
                                            <button
                                                type="button"
                                                disabled={busyId === detailModal.campaign.id}
                                                onClick={() => handleRetryFailed(detailModal.campaign)}
                                                className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-amber-500/15 hover:bg-amber-500/25 text-xs text-amber-300 border border-amber-500/30"
                                            >
                                                <RotateCcw className="w-3.5 h-3.5" />
                                                Başarısızları Yeniden Dene
                                            </button>
                                        )}
                                    </div>
                                </>
                            )}

                            {detailModal.loading ? (
                                <div className="py-8 flex justify-center">
                                    <Loader2 className="w-6 h-6 animate-spin text-cyan-400" />
                                </div>
                            ) : (
                                <>
                                    <div className="overflow-x-auto">
                                        <table className="w-full text-left text-xs">
                                            <thead>
                                                <tr className="border-b border-slate-800 text-slate-400">
                                                    <th className="pb-2 pr-3">Üye</th>
                                                    <th className="pb-2 pr-3">E-posta</th>
                                                    <th className="pb-2 pr-3">Durum</th>
                                                    <th className="pb-2 pr-3">Deneme</th>
                                                    <th className="pb-2 pr-3">Zaman</th>
                                                    <th className="pb-2">Hata</th>
                                                </tr>
                                            </thead>
                                            <tbody className="divide-y divide-slate-800/70">
                                                {(detailModal.recipients?.data || []).map((r) => {
                                                    const rMeta = RECIPIENT_STATUS_META[r.status] || RECIPIENT_STATUS_META.pending;
                                                    return (
                                                        <tr key={r.id} className="text-slate-300">
                                                            <td className="py-2 pr-3">{r.name || '—'}</td>
                                                            <td className="py-2 pr-3 font-mono">{r.email}</td>
                                                            <td className="py-2 pr-3">
                                                                <span className={`px-2 py-0.5 rounded-full ${rMeta.cls}`}>
                                                                    {rMeta.label}
                                                                </span>
                                                            </td>
                                                            <td className="py-2 pr-3">{r.attempts}</td>
                                                            <td className="py-2 pr-3 text-slate-400">
                                                                {formatDate(r.sent_at || r.failed_at)}
                                                            </td>
                                                            <td className="py-2 text-red-400 max-w-xs truncate" title={r.error_message || ''}>
                                                                {r.error_message || '—'}
                                                            </td>
                                                        </tr>
                                                    );
                                                })}
                                            </tbody>
                                        </table>
                                    </div>
                                    <Pagination
                                        currentPage={detailModal.recipients.current_page}
                                        lastPage={detailModal.recipients.last_page}
                                        onPageChange={(p) => openCampaignDetail(detailModal.campaign.id, p, detailModal.statusFilter, detailModal.search)}
                                    />
                                </>
                            )}
                        </div>
                    </div>
                </div>
            )}
        </AdminLayout>
    );
}
