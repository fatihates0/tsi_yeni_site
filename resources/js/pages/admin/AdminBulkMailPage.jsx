import React, { useCallback, useEffect, useState } from 'react';
import { useEscapeKey } from '../../hooks/useEscapeKey';
import {
    Bell,
    Clock,
    Eye,
    History,
    ListOrdered,
    Loader2,
    Mail,
    RefreshCw,
    RotateCcw,
    Search,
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
import { usePageParam } from '../../hooks/usePageParam';
import { usePolling } from '../../lib/usePolling';

const CAMPAIGN_STATUS_META = {
    queued: { label: 'Kuyrukta', cls: 'bg-amber-500/15 text-amber-300 border-amber-500/30' },
    processing: { label: 'Gönderiliyor', cls: 'bg-[#f5c518]/15 text-[#f5c518] border-[#f5c518]/30' },
    completed: { label: 'Tamamlandı', cls: 'bg-emerald-500/15 text-emerald-300 border-emerald-500/30' },
    cancelled: { label: 'İptal Edildi', cls: 'bg-[#2a343c] text-[#959ca3] border-[#3a4650]' },
    failed: { label: 'Başarısız', cls: 'bg-rose-500/15 text-rose-300 border-rose-500/30' },
};

const RECIPIENT_STATUS_META = {
    pending: { label: 'Bekliyor', cls: 'bg-amber-500/15 text-amber-300' },
    sent: { label: 'Gönderildi', cls: 'bg-emerald-500/15 text-emerald-300' },
    failed: { label: 'Başarısız', cls: 'bg-rose-500/15 text-rose-300' },
    skipped: { label: 'Atlandı', cls: 'bg-[#2a343c] text-[#959ca3]' },
};

const TONE_OPTIONS = [
    { value: 'info', label: 'Bilgilendirme (Mavi)' },
    { value: 'success', label: 'Olumlu / Duyuru (Yeşil)' },
    { value: 'warning', label: 'Uyarı (Turuncu)' },
    { value: 'danger', label: 'Önemli / Kritik (Kırmızı)' },
];

const CHANNEL_META = {
    mail: { label: 'E-posta', cls: 'bg-sky-500/15 text-sky-300 border-sky-500/30' },
    notification: { label: 'Bildirim', cls: 'bg-purple-500/15 text-purple-300 border-purple-500/30' },
    both: { label: 'E-posta + Bildirim', cls: 'bg-[#f5c518]/15 text-[#f5c518] border-[#f5c518]/30' },
};

const INITIAL_FORM = {
    channel: 'mail',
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

const INPUT_CLASS = 'w-full bg-[#0e1518] border border-[#2a343c] focus:border-[#f5c518] rounded-[12px] px-3.5 py-2.5 text-[13px] text-[#f9f8ff] placeholder-[#6c757d] outline-none transition-colors';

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
    const [userSearch, setUserSearch] = useState('');
    const [userResults, setUserResults] = useState([]);
    const [searchingUsers, setSearchingUsers] = useState(false);
    const [selectedUser, setSelectedUser] = useState(null);
    const [preview, setPreview] = useState({ count: null, target_label: '', sample: [], loading: false });
    const [previewModal, setPreviewModal] = useState({
        open: false,
        loading: false,
        count: 0,
        target_label: '',
        recipients: { data: [], current_page: 1, last_page: 1, total: 0 },
    });
    const [submitting, setSubmitting] = useState(false);

    // Queue state
    const [queueData, setQueueData] = useState({
        pending_jobs_in_queue: 0,
        active_campaigns: [],
        pending_recipients: { data: [], current_page: 1, last_page: 1, total: 0 },
    });
    const [queuePage, setQueuePage] = usePageParam('queue_page');

    // History state
    const [historyData, setHistoryData] = useState({ data: [], current_page: 1, last_page: 1, total: 0 });
    const [historyPage, setHistoryPage] = usePageParam('history_page');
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

    useEscapeKey(detailModal.open, () => setDetailModal((prev) => ({ ...prev, open: false })));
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

    // Search single user when target_type === 'single_user'
    useEffect(() => {
        if (!canSend || activeTab !== 'compose' || form.target_type !== 'single_user') {
            return;
        }

        let cancelled = false;
        setSearchingUsers(true);

        const timer = setTimeout(async () => {
            try {
                const params = new URLSearchParams();
                if (userSearch.trim()) {
                    params.set('search', userSearch.trim());
                }
                const res = await api.get(`/admin/bulk-mail/users?${params.toString()}`);
                if (!cancelled) {
                    setUserResults(res.data || []);
                }
            } catch {
                if (!cancelled) {
                    setUserResults([]);
                }
            } finally {
                if (!cancelled) {
                    setSearchingUsers(false);
                }
            }
        }, 250);

        return () => {
            cancelled = true;
            clearTimeout(timer);
        };
    }, [canSend, activeTab, form.target_type, userSearch]);

    // Live recipient count preview on compose tab
    useEffect(() => {
        if (!canSend || activeTab !== 'compose') {
            return;
        }
        if ((form.target_type === 'vip_plan' || form.target_type === 'role' || form.target_type === 'single_user') && !form.target_id) {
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

    const loadPreviewModalRecipients = useCallback(async (page = 1) => {
        setPreviewModal((prev) => ({
            ...prev,
            open: true,
            loading: true,
        }));
        try {
            const res = await api.post(`/admin/bulk-mail/preview?page=${page}&per_page=15`, {
                target_type: form.target_type,
                target_id: form.target_id ? Number(form.target_id) : null,
                only_verified: form.only_verified,
            });
            setPreviewModal((prev) => ({
                ...prev,
                loading: false,
                count: res.count ?? 0,
                target_label: res.target_label || '',
                recipients: res.recipients || { data: [], current_page: 1, last_page: 1, total: 0 },
            }));
        } catch (err) {
            notify(err.message || 'Önizleme verileri yüklenemedi.', 'error');
            setPreviewModal((prev) => ({ ...prev, open: false, loading: false }));
        }
    }, [form.target_type, form.target_id, form.only_verified, notify]);

    const handleOpenPreview = async (e) => {
        e.preventDefault();
        if (!canSend || submitting) return;

        if ((form.target_type === 'vip_plan' || form.target_type === 'role' || form.target_type === 'single_user') && !form.target_id) {
            notify(form.target_type === 'single_user' ? 'Lütfen gönderim yapılacak üyeyi seçin.' : 'Lütfen hedef grubu seçin.', 'error');
            return;
        }

        await loadPreviewModalRecipients(1);
    };

    const handleConfirmSend = async () => {
        if (!canSend || submitting) return;

        setSubmitting(true);
        try {
            const res = await api.post('/admin/bulk-mail/campaigns', {
                channel: form.channel,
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
            notify(res.message || 'Toplu gönderim kuyruğa eklendi.');
            setPreviewModal((prev) => ({ ...prev, open: false }));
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
            <span className={`inline-flex items-center px-2.5 py-0.5 rounded-full text-[11px] font-semibold border ${info.cls}`}>
                {info.label}
            </span>
        );
    };

    const renderChannelBadge = (channel) => {
        const info = CHANNEL_META[channel] || CHANNEL_META.mail;
        return (
            <span className={`inline-flex items-center px-2 py-0.5 rounded-full text-[11px] font-semibold border ${info.cls}`}>
                {info.label}
            </span>
        );
    };

    return (
        <AdminLayout
            title="Toplu Mail & Bildirim Yönetimi"
            subtitle="Tüm üyelere veya belirli üye gruplarına kuyruk üzerinden sırayla e-posta ve site içi bildirim gönderin, kuyruğu ve geçmişi takip edin"
        >
            <div className="flex flex-col gap-6">
                {/* Summary Stat Cards */}
                <div className="grid grid-cols-2 lg:grid-cols-4 gap-3">
                    <div className="rounded-[12px] bg-[#141d21] border border-[#243038] p-3.5">
                        <div className="text-[11px] text-[#959ca3]">Kuyruk Kanalı</div>
                        <div className="text-[18px] font-bold text-[#f5c518] font-mono mt-1">
                            {meta.queue_stats?.queue_name || 'mail_gonderimi'}
                        </div>
                    </div>
                    <div className="rounded-[12px] bg-[#141d21] border border-[#243038] p-3.5">
                        <div className="text-[11px] text-[#959ca3]">Aktif Kampanya</div>
                        <div className="text-[20px] font-bold text-[#f9f8ff] mt-1">
                            {meta.queue_stats?.active_campaigns ?? 0}
                        </div>
                    </div>
                    <div className="rounded-[12px] bg-[#141d21] border border-[#243038] p-3.5">
                        <div className="text-[11px] text-[#959ca3]">Bekleyen Alıcı</div>
                        <div className="text-[20px] font-bold text-amber-300 mt-1">
                            {meta.queue_stats?.pending_recipients ?? 0}
                        </div>
                    </div>
                    <div className="rounded-[12px] bg-[#141d21] border border-[#243038] p-3.5">
                        <div className="text-[11px] text-[#959ca3]">Kuyruktaki İş (jobs)</div>
                        <div className="text-[20px] font-bold text-[#f9f8ff] mt-1">
                            {meta.queue_stats?.pending_jobs ?? 0}
                        </div>
                    </div>
                </div>

                {/* Tab Bar */}
                <div className="flex flex-wrap gap-2 border-b border-[#243038] pb-3">
                    {canSend && (
                        <button
                            type="button"
                            onClick={() => setActiveTab('compose')}
                            className={`inline-flex items-center gap-2 px-3.5 py-2 rounded-[10px] text-[13px] font-medium cursor-pointer transition-colors ${
                                activeTab === 'compose'
                                    ? 'bg-[#f5c518] text-[#0e1518] font-bold'
                                    : 'bg-[#141d21] text-[#959ca3] hover:text-[#f9f8ff] border border-[#243038]'
                            }`}
                        >
                            <Send className="size-4" />
                            Yeni Gönderim
                        </button>
                    )}
                    <button
                        type="button"
                        onClick={() => setActiveTab('queue')}
                        className={`inline-flex items-center gap-2 px-3.5 py-2 rounded-[10px] text-[13px] font-medium cursor-pointer transition-colors ${
                            activeTab === 'queue'
                                ? 'bg-[#f5c518] text-[#0e1518] font-bold'
                                : 'bg-[#141d21] text-[#959ca3] hover:text-[#f9f8ff] border border-[#243038]'
                        }`}
                    >
                        <ListOrdered className="size-4" />
                        Gönderim Kuyruğu
                        {(meta.queue_stats?.pending_recipients || 0) > 0 && (
                            <span className={`px-1.5 py-0.5 text-[11px] rounded-full font-bold ${
                                activeTab === 'queue'
                                    ? 'bg-[#0e1518]/20 text-[#0e1518]'
                                    : 'bg-amber-500/20 text-amber-300'
                            }`}>
                                {meta.queue_stats.pending_recipients}
                            </span>
                        )}
                    </button>
                    <button
                        type="button"
                        onClick={() => setActiveTab('history')}
                        className={`inline-flex items-center gap-2 px-3.5 py-2 rounded-[10px] text-[13px] font-medium cursor-pointer transition-colors ${
                            activeTab === 'history'
                                ? 'bg-[#f5c518] text-[#0e1518] font-bold'
                                : 'bg-[#141d21] text-[#959ca3] hover:text-[#f9f8ff] border border-[#243038]'
                        }`}
                    >
                        <History className="size-4" />
                        Gönderim Geçmişi
                    </button>
                </div>

                {/* COMPOSE TAB */}
                {activeTab === 'compose' && canSend && (
                    <form onSubmit={handleOpenPreview} className="grid grid-cols-1 lg:grid-cols-3 gap-5">
                        <div className="lg:col-span-2 bg-[#161e24] border border-[#2a343c] rounded-[18px] p-5 space-y-4">
                            <h2 className="text-[15px] font-semibold text-[#f9f8ff] flex items-center gap-2">
                                {form.channel === 'notification' ? (
                                    <Bell className="size-4 text-[#f5c518]" />
                                ) : (
                                    <Mail className="size-4 text-[#f5c518]" />
                                )}
                                {form.channel === 'notification'
                                    ? 'Bildirim İçeriği'
                                    : form.channel === 'both'
                                        ? 'E-posta & Bildirim İçeriği'
                                        : 'E-posta İçeriği'}
                            </h2>

                            <div>
                                <label className="block text-[12px] font-medium text-[#959ca3] mb-1.5">Gönderim Kanalı</label>
                                <div className="grid grid-cols-1 sm:grid-cols-3 gap-2">
                                    {[
                                        { value: 'mail', label: 'Sadece E-posta', icon: Mail },
                                        { value: 'notification', label: 'Sadece Bildirim', icon: Bell },
                                        { value: 'both', label: 'E-posta + Bildirim', icon: Send },
                                    ].map((ch) => {
                                        const Icon = ch.icon;
                                        const active = form.channel === ch.value;
                                        return (
                                            <button
                                                key={ch.value}
                                                type="button"
                                                onClick={() => setForm((f) => ({ ...f, channel: ch.value }))}
                                                className={`inline-flex items-center justify-center gap-2 px-3 py-2.5 rounded-[12px] text-[12px] font-semibold border cursor-pointer transition-colors ${
                                                    active
                                                        ? 'bg-[#f5c518]/15 text-[#f5c518] border-[#f5c518]'
                                                        : 'bg-[#0e1518] text-[#959ca3] border-[#2a343c] hover:text-[#f9f8ff]'
                                                }`}
                                            >
                                                <Icon className="size-3.5" />
                                                {ch.label}
                                            </button>
                                        );
                                    })}
                                </div>
                            </div>

                            <div>
                                <label className="block text-[12px] font-medium text-[#959ca3] mb-1.5">
                                    {form.channel === 'notification' ? 'Bildirim Başlığı *' : 'Konu (Subject) *'}
                                </label>
                                <input
                                    type="text"
                                    required
                                    maxLength={255}
                                    value={form.subject}
                                    onChange={(e) => setForm((f) => ({ ...f, subject: e.target.value }))}
                                    placeholder="Örn: Yeni Özellikler ve Sistem Güncellemesi"
                                    className={INPUT_CLASS}
                                />
                            </div>

                            {form.channel !== 'notification' && (
                                <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                                    <div>
                                        <label className="block text-[12px] font-medium text-[#959ca3] mb-1.5">Başlık (Opsiyonel)</label>
                                        <input
                                            type="text"
                                            maxLength={255}
                                            value={form.heading}
                                            onChange={(e) => setForm((f) => ({ ...f, heading: e.target.value }))}
                                            placeholder="Boş bırakılırsa konu kullanılır"
                                            className={INPUT_CLASS}
                                        />
                                    </div>
                                    <div>
                                        <label className="block text-[12px] font-medium text-[#959ca3] mb-1.5">Tema / Ton</label>
                                        <select
                                            value={form.tone}
                                            onChange={(e) => setForm((f) => ({ ...f, tone: e.target.value }))}
                                            className={INPUT_CLASS}
                                        >
                                            {TONE_OPTIONS.map((opt) => (
                                                <option key={opt.value} value={opt.value}>{opt.label}</option>
                                            ))}
                                        </select>
                                    </div>
                                </div>
                            )}

                            <div>
                                <label className="block text-[12px] font-medium text-[#959ca3] mb-1.5">
                                    Mesaj Metni * <span className="text-[#6c757d]">(E-postada her satır ayrı paragraf olarak biçimlendirilir)</span>
                                </label>
                                <textarea
                                    required
                                    rows={7}
                                    maxLength={10000}
                                    value={form.body}
                                    onChange={(e) => setForm((f) => ({ ...f, body: e.target.value }))}
                                    placeholder="Üyelere iletilecek mesajı buraya yazın..."
                                    className={INPUT_CLASS}
                                />
                            </div>

                            <div className="grid grid-cols-1 sm:grid-cols-2 gap-4 pt-3 border-t border-[#2a343c]">
                                {form.channel !== 'notification' && (
                                    <div>
                                        <label className="block text-[12px] font-medium text-[#959ca3] mb-1.5">Aksiyon Butonu Metni (Opsiyonel)</label>
                                        <input
                                            type="text"
                                            maxLength={100}
                                            value={form.action_text}
                                            onChange={(e) => setForm((f) => ({ ...f, action_text: e.target.value }))}
                                            placeholder="Örn: Siteye Git"
                                            className={INPUT_CLASS}
                                        />
                                    </div>
                                )}
                                <div className={form.channel === 'notification' ? 'sm:col-span-2' : ''}>
                                    <label className="block text-[12px] font-medium text-[#959ca3] mb-1.5">
                                        {form.channel === 'notification' ? 'Yönlendirme Linki (Opsiyonel)' : 'Aksiyon Butonu URL'}
                                    </label>
                                    <input
                                        type="text"
                                        maxLength={500}
                                        required={form.channel !== 'notification' && Boolean(form.action_text.trim())}
                                        value={form.action_url}
                                        onChange={(e) => setForm((f) => ({ ...f, action_url: e.target.value }))}
                                        placeholder="/vip veya https://..."
                                        className={INPUT_CLASS}
                                    />
                                </div>
                            </div>
                        </div>

                        <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-5 space-y-4 h-fit">
                            <h2 className="text-[15px] font-semibold text-[#f9f8ff] flex items-center gap-2">
                                <Users className="size-4 text-[#f5c518]" />
                                Hedef Kitle
                            </h2>

                            <div>
                                <label className="block text-[12px] font-medium text-[#959ca3] mb-1.5">Üye Grubu</label>
                                <select
                                    value={form.target_type}
                                    onChange={(e) => {
                                        setForm((f) => ({ ...f, target_type: e.target.value, target_id: '' }));
                                        setSelectedUser(null);
                                        setUserSearch('');
                                    }}
                                    className={INPUT_CLASS}
                                >
                                    {(meta.target_types || []).map((t) => (
                                        <option key={t.value} value={t.value}>{t.label}</option>
                                    ))}
                                </select>
                            </div>

                            {form.target_type === 'vip_plan' && (
                                <div>
                                    <label className="block text-[12px] font-medium text-[#959ca3] mb-1.5">VIP Planı Seçin</label>
                                    <select
                                        required
                                        value={form.target_id}
                                        onChange={(e) => setForm((f) => ({ ...f, target_id: e.target.value }))}
                                        className={INPUT_CLASS}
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
                                    <label className="block text-[12px] font-medium text-[#959ca3] mb-1.5">Rol Seçin</label>
                                    <select
                                        required
                                        value={form.target_id}
                                        onChange={(e) => setForm((f) => ({ ...f, target_id: e.target.value }))}
                                        className={INPUT_CLASS}
                                    >
                                        <option value="">Rol seçin...</option>
                                        {(meta.roles || []).map((role) => (
                                            <option key={role.id} value={role.id}>{role.name}</option>
                                        ))}
                                    </select>
                                </div>
                            )}

                            {form.target_type === 'single_user' && (
                                <div className="space-y-2">
                                    <label className="block text-[12px] font-medium text-[#959ca3]">Üye Seçin</label>

                                    {selectedUser ? (
                                        <div className="flex items-center justify-between gap-2 rounded-[12px] bg-[#0e1518] border border-[#f5c518]/50 px-3.5 py-2.5">
                                            <div className="min-w-0">
                                                <div className="text-[13px] font-semibold text-[#f9f8ff] truncate">
                                                    {selectedUser.name}
                                                </div>
                                                <div className="text-[11.5px] text-[#959ca3] truncate">
                                                    {selectedUser.email}
                                                </div>
                                            </div>
                                            <button
                                                type="button"
                                                onClick={() => {
                                                    setSelectedUser(null);
                                                    setForm((f) => ({ ...f, target_id: '' }));
                                                }}
                                                className="p-1 rounded-lg text-[#959ca3] hover:text-[#f9f8ff] hover:bg-[#1f2830] cursor-pointer shrink-0"
                                                title="Seçimi temizle"
                                            >
                                                <X className="size-4" />
                                            </button>
                                        </div>
                                    ) : (
                                        <>
                                            <div className="relative">
                                                <Search className="size-4 text-[#6c757d] absolute left-3 top-1/2 -translate-y-1/2 pointer-events-none" />
                                                <input
                                                    type="text"
                                                    value={userSearch}
                                                    onChange={(e) => setUserSearch(e.target.value)}
                                                    placeholder="Ad, e-posta veya ID ile üye ara..."
                                                    className={`${INPUT_CLASS} pl-9`}
                                                />
                                                {searchingUsers && (
                                                    <Loader2 className="size-3.5 animate-spin text-[#f5c518] absolute right-3 top-1/2 -translate-y-1/2" />
                                                )}
                                            </div>

                                            <div className="max-h-48 overflow-y-auto rounded-[12px] bg-[#0e1518] border border-[#2a343c] divide-y divide-[#2a343c]/60">
                                                {userResults.length === 0 ? (
                                                    <div className="px-3.5 py-3 text-[12px] text-[#959ca3] text-center">
                                                        {searchingUsers ? 'Üyeler aranıyor...' : 'Eşleşen üye bulunamadı.'}
                                                    </div>
                                                ) : (
                                                    userResults.map((u) => (
                                                        <button
                                                            key={u.id}
                                                            type="button"
                                                            onClick={() => {
                                                                setSelectedUser(u);
                                                                setForm((f) => ({ ...f, target_id: String(u.id) }));
                                                            }}
                                                            className="w-full text-left px-3.5 py-2 hover:bg-[#1f2830] transition-colors flex items-center justify-between gap-2 cursor-pointer"
                                                        >
                                                            <div className="min-w-0">
                                                                <div className="text-[12.5px] font-medium text-[#f9f8ff] truncate">
                                                                    {u.name}
                                                                </div>
                                                                <div className="text-[11px] text-[#959ca3] truncate">
                                                                    {u.email}
                                                                </div>
                                                            </div>
                                                            <span className="text-[10.5px] text-[#959ca3] bg-[#161e24] border border-[#2a343c] px-2 py-0.5 rounded-[6px] shrink-0">
                                                                #{u.id}
                                                            </span>
                                                        </button>
                                                    ))
                                                )}
                                            </div>
                                        </>
                                    )}
                                </div>
                            )}

                            <label className="flex items-center gap-2.5 text-[13px] text-[#f9f8ff] cursor-pointer select-none pt-1">
                                <input
                                    type="checkbox"
                                    checked={form.only_verified}
                                    onChange={(e) => setForm((f) => ({ ...f, only_verified: e.target.checked }))}
                                    className="rounded border-[#2a343c] bg-[#0e1518] text-[#f5c518] focus:ring-[#f5c518]"
                                />
                                Sadece e-postası doğrulanmış üyeler
                            </label>

                            <div className="rounded-[12px] bg-[#0e1518] border border-[#2a343c] p-4 space-y-2">
                                <div className="flex items-center justify-between text-[11px] text-[#959ca3]">
                                    <span>Tahmini Alıcı Sayısı</span>
                                    {preview.loading && <Loader2 className="size-3.5 animate-spin text-[#f5c518]" />}
                                </div>
                                <div className="text-[22px] font-bold text-[#f9f8ff]">
                                    {preview.count === null ? '—' : `${preview.count} üye`}
                                </div>
                                {preview.sample?.length > 0 && (
                                    <div className="text-[11px] text-[#959ca3] pt-2 border-t border-[#2a343c]/80 space-y-0.5">
                                        <div className="text-[#6c757d]">Örnek alıcılar:</div>
                                        {preview.sample.map((u) => (
                                            <div key={u.id} className="truncate">{u.name} ({u.email})</div>
                                        ))}
                                    </div>
                                )}
                            </div>

                            <button
                                type="submit"
                                disabled={submitting || preview.count === 0}
                                className="w-full inline-flex items-center justify-center gap-2 px-4 py-2.5 rounded-[12px] bg-[#f5c518] hover:bg-[#eab308] disabled:opacity-50 disabled:cursor-not-allowed text-[#0e1518] font-bold text-[13px] cursor-pointer transition-colors"
                            >
                                <Eye className="size-4" />
                                Önizle ve Gönder
                            </button>
                        </div>
                    </form>
                )}

                {/* QUEUE TAB */}
                {activeTab === 'queue' && (
                    <div className="flex flex-col gap-5">
                        <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-5">
                            <div className="flex items-center justify-between mb-4">
                                <h2 className="text-[15px] font-semibold text-[#f9f8ff] flex items-center gap-2">
                                    <Clock className="size-4 text-[#f5c518]" />
                                    Aktif / Kuyruktaki Kampanyalar
                                </h2>
                                <button
                                    type="button"
                                    onClick={() => { loadMeta(); loadQueue(queuePage); }}
                                    className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-[10px] bg-[#1f2830] hover:bg-[#2a343c] border border-[#2a343c] text-[12px] text-[#f9f8ff] cursor-pointer transition-colors"
                                >
                                    <RefreshCw className="size-3.5" />
                                    Yenile
                                </button>
                            </div>

                            {queueData.active_campaigns?.length === 0 ? (
                                <div className="text-[13px] text-[#959ca3] py-6 text-center">
                                    Şu anda kuyrukta bekleyen veya gönderilen aktif kampanya bulunmuyor.
                                </div>
                            ) : (
                                <div className="space-y-3">
                                    {queueData.active_campaigns.map((c) => {
                                        const processed = (c.sent_count || 0) + (c.failed_count || 0) + (c.skipped_count || 0);
                                        const pct = c.total_recipients > 0 ? Math.round((processed / c.total_recipients) * 100) : 0;
                                        return (
                                            <div key={c.id} className="bg-[#141d21] border border-[#243038] rounded-[14px] p-4">
                                                <div className="flex flex-wrap items-start justify-between gap-3">
                                                    <div>
                                                        <div className="flex items-center gap-2">
                                                            <span className="font-semibold text-[#f9f8ff] text-[14px]">{c.subject}</span>
                                                            {renderChannelBadge(c.channel)}
                                                            {renderStatusBadge(c.status)}
                                                        </div>
                                                        <div className="text-[12px] text-[#959ca3] mt-1">
                                                            Hedef: <span className="text-[#f9f8ff]">{c.target_label}</span> • Oluşturan: {c.creator?.name || '—'} • {formatDate(c.created_at)}
                                                        </div>
                                                    </div>
                                                    <div className="flex items-center gap-2">
                                                        <button
                                                            type="button"
                                                            onClick={() => openCampaignDetail(c.id)}
                                                            className="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-[10px] bg-[#1f2830] hover:bg-[#2a343c] border border-[#2a343c] text-[12px] text-[#f9f8ff] cursor-pointer"
                                                        >
                                                            <Eye className="size-3.5" />
                                                            Detay
                                                        </button>
                                                        {canSend && (
                                                            <button
                                                                type="button"
                                                                disabled={busyId === c.id}
                                                                onClick={() => handleCancelCampaign(c)}
                                                                className="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-[10px] bg-rose-500/15 hover:bg-rose-500/25 text-[12px] text-rose-300 border border-rose-500/30 disabled:opacity-50 cursor-pointer"
                                                            >
                                                                <XCircle className="size-3.5" />
                                                                İptal Et
                                                            </button>
                                                        )}
                                                    </div>
                                                </div>
                                                <div className="mt-3">
                                                    <div className="flex justify-between text-[12px] text-[#959ca3] mb-1.5">
                                                        <span>İlerleme: {processed} / {c.total_recipients} (%{pct})</span>
                                                        <span>Gönderilen: {c.sent_count} • Başarısız: {c.failed_count}</span>
                                                    </div>
                                                    <div className="w-full h-2 bg-[#0e1518] rounded-full overflow-hidden border border-[#243038]">
                                                        <div className="h-full bg-[#f5c518] transition-all" style={{ width: `${pct}%` }} />
                                                    </div>
                                                </div>
                                            </div>
                                        );
                                    })}
                                </div>
                            )}
                        </div>

                        <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] overflow-x-auto">
                            <div className="px-5 py-4 border-b border-[#2a343c] flex items-center justify-between">
                                <h2 className="text-[15px] font-semibold text-[#f9f8ff]">
                                    Sıradaki Alıcılar ({queueData.pending_recipients?.total ?? 0})
                                </h2>
                            </div>
                            {queueData.pending_recipients?.data?.length === 0 ? (
                                <div className="text-[13px] text-[#959ca3] py-8 text-center">Kuyrukta bekleyen alıcı yok.</div>
                            ) : (
                                <>
                                    <table className="w-full text-left border-collapse">
                                        <thead>
                                            <tr className="border-b border-[#2a343c] text-[12px] text-[#959ca3]">
                                                <th className="py-3.5 px-4 font-semibold">Sıra</th>
                                                <th className="py-3.5 px-4 font-semibold">Alıcı</th>
                                                <th className="py-3.5 px-4 font-semibold">E-posta</th>
                                                <th className="py-3.5 px-4 font-semibold">Kampanya</th>
                                                <th className="py-3.5 px-4 font-semibold">Durum</th>
                                            </tr>
                                        </thead>
                                        <tbody className="divide-y divide-[#2a343c]/60 text-[13px]">
                                            {queueData.pending_recipients.data.map((r) => (
                                                <tr key={r.id} className="hover:bg-[#1f2830]/50">
                                                    <td className="py-3 px-4 font-mono text-[12px] text-[#959ca3]">#{r.id}</td>
                                                    <td className="py-3 px-4 text-[#f9f8ff] font-medium">{r.name || '—'}</td>
                                                    <td className="py-3 px-4 font-mono text-[12px] text-[#959ca3]">{r.email}</td>
                                                    <td className="py-3 px-4 text-[12px] text-[#f9f8ff]">{r.campaign?.subject || '—'}</td>
                                                    <td className="py-3 px-4">
                                                        <span className="px-2.5 py-0.5 rounded-full text-[11px] font-semibold bg-amber-500/15 text-amber-300">
                                                            Bekliyor
                                                        </span>
                                                    </td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                    <div className="p-4 border-t border-[#2a343c]">
                                        <Pagination
                                            page={queueData.pending_recipients.current_page}
                                            totalPages={queueData.pending_recipients.last_page}
                                            onPageChange={(p) => setQueuePage(p)}
                                            className="pt-0"
                                        />
                                    </div>
                                </>
                            )}
                        </div>
                    </div>
                )}

                {/* HISTORY TAB */}
                {activeTab === 'history' && (
                    <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] overflow-x-auto">
                        <div className="px-5 py-4 border-b border-[#2a343c] flex items-center justify-between">
                            <h2 className="text-[15px] font-semibold text-[#f9f8ff]">Gönderim Geçmişi</h2>
                            <button
                                type="button"
                                onClick={() => loadHistory(historyPage)}
                                className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-[10px] bg-[#1f2830] hover:bg-[#2a343c] border border-[#2a343c] text-[12px] text-[#f9f8ff] cursor-pointer transition-colors"
                            >
                                <RefreshCw className={`size-3.5 ${loadingHistory ? 'animate-spin' : ''}`} />
                                Yenile
                            </button>
                        </div>

                        {historyData.data?.length === 0 ? (
                            <div className="text-[13px] text-[#959ca3] py-10 text-center">Henüz toplu mail gönderim kaydı yok.</div>
                        ) : (
                            <>
                                <table className="w-full text-left border-collapse">
                                    <thead>
                                        <tr className="border-b border-[#2a343c] text-[12px] text-[#959ca3]">
                                            <th className="py-3.5 px-4 font-semibold">Konu</th>
                                            <th className="py-3.5 px-4 font-semibold">Kanal</th>
                                            <th className="py-3.5 px-4 font-semibold">Hedef Grup</th>
                                            <th className="py-3.5 px-4 font-semibold">Alıcılar</th>
                                            <th className="py-3.5 px-4 font-semibold">Durum</th>
                                            <th className="py-3.5 px-4 font-semibold">Oluşturan</th>
                                            <th className="py-3.5 px-4 font-semibold">Tarih</th>
                                            <th className="py-3.5 px-4 font-semibold text-right">İşlem</th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-[#2a343c]/60 text-[13px]">
                                        {historyData.data.map((c) => (
                                            <tr key={c.id} className="hover:bg-[#1f2830]/50">
                                                <td className="py-3 px-4 font-semibold text-[#f9f8ff]">{c.subject}</td>
                                                <td className="py-3 px-4">{renderChannelBadge(c.channel)}</td>
                                                <td className="py-3 px-4 text-[12px] text-[#959ca3]">{c.target_label}</td>
                                                <td className="py-3 px-4 text-[12px]">
                                                    <span className="text-emerald-400 font-semibold">{c.sent_count}</span>
                                                    <span className="text-[#959ca3]"> / {c.total_recipients}</span>
                                                    {c.failed_count > 0 && (
                                                        <span className="ml-1.5 text-rose-400">({c.failed_count} hata)</span>
                                                    )}
                                                </td>
                                                <td className="py-3 px-4">{renderStatusBadge(c.status)}</td>
                                                <td className="py-3 px-4 text-[12px] text-[#959ca3]">{c.creator?.name || '—'}</td>
                                                <td className="py-3 px-4 text-[12px] text-[#959ca3]">{formatDate(c.created_at)}</td>
                                                <td className="py-3 px-4 text-right space-x-2">
                                                    <button
                                                        type="button"
                                                        onClick={() => openCampaignDetail(c.id)}
                                                        className="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-[10px] bg-[#1f2830] hover:bg-[#2a343c] border border-[#2a343c] text-[12px] text-[#f9f8ff] cursor-pointer"
                                                    >
                                                        <Eye className="size-3.5" />
                                                        Detay
                                                    </button>
                                                    {canSend && c.failed_count > 0 && (
                                                        <button
                                                            type="button"
                                                            disabled={busyId === c.id}
                                                            onClick={() => handleRetryFailed(c)}
                                                            className="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-[10px] bg-amber-500/15 hover:bg-amber-500/25 text-[12px] text-amber-300 border border-amber-500/30 disabled:opacity-50 cursor-pointer"
                                                        >
                                                            <RotateCcw className="size-3.5" />
                                                            Hatalıları Dene
                                                        </button>
                                                    )}
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                                <div className="p-4 border-t border-[#2a343c]">
                                    <Pagination
                                        page={historyData.current_page}
                                        totalPages={historyData.last_page}
                                        onPageChange={(p) => setHistoryPage(p)}
                                        className="pt-0"
                                    />
                                </div>
                            </>
                        )}
                    </div>
                )}
            </div>

            {/* PREVIEW & CONFIRM MODAL */}
            {previewModal.open && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/75 p-4">
                    <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] w-full max-w-4xl max-h-[90vh] flex flex-col overflow-hidden">
                        <div className="flex items-center justify-between px-5 py-4 border-b border-[#2a343c]">
                            <div>
                                <h3 className="text-[16px] font-bold text-[#f9f8ff]">
                                    Gönderim Önizleme ve Onay
                                </h3>
                                <p className="text-[12px] text-[#959ca3] mt-0.5">
                                    Kuyruğa eklemeden önce gönderilecek içeriği ve alıcı listesini kontrol edin
                                </p>
                            </div>
                            <button
                                type="button"
                                onClick={() => setPreviewModal((prev) => ({ ...prev, open: false }))}
                                className="p-1.5 rounded-[10px] text-[#959ca3] hover:text-[#f9f8ff] hover:bg-[#1f2830] cursor-pointer"
                            >
                                <X className="size-5" />
                            </button>
                        </div>

                        <div className="p-5 overflow-y-auto space-y-5">
                            {/* What will be sent */}
                            <div className="bg-[#0e1518] border border-[#2a343c] rounded-[14px] p-4 space-y-3">
                                <div className="flex flex-wrap items-center justify-between gap-2 border-b border-[#2a343c] pb-2.5">
                                    <span className="text-[12px] font-semibold text-[#959ca3]">Ne Gönderilecek?</span>
                                    <div className="flex items-center gap-2">
                                        {renderChannelBadge(form.channel)}
                                        <span className="px-2.5 py-0.5 rounded-full text-[11px] font-semibold bg-[#161e24] border border-[#2a343c] text-[#f9f8ff]">
                                            {previewModal.target_label || 'Seçili Grup'}
                                        </span>
                                    </div>
                                </div>

                                <div className="space-y-1">
                                    <div className="text-[11px] text-[#6c757d]">
                                        {form.channel === 'notification' ? 'Bildirim Başlığı' : 'Konu / Başlık'}
                                    </div>
                                    <div className="text-[14px] font-bold text-[#f9f8ff]">
                                        {form.subject}
                                        {form.channel !== 'notification' && form.heading && form.heading !== form.subject && (
                                            <span className="ml-2 text-[12px] font-normal text-[#959ca3]">({form.heading})</span>
                                        )}
                                    </div>
                                </div>

                                <div className="space-y-1">
                                    <div className="text-[11px] text-[#6c757d]">Mesaj İçeriği</div>
                                    <div className="text-[13px] text-[#f9f8ff] whitespace-pre-line bg-[#141d21] border border-[#243038] rounded-[10px] p-3">
                                        {form.body}
                                    </div>
                                </div>

                                {form.action_url && (
                                    <div className="text-[12px] text-[#959ca3]">
                                        <span className="text-[#6c757d]">Bağlantı / Buton: </span>
                                        {form.action_text ? <strong className="text-[#f5c518] mr-1.5">{form.action_text}</strong> : null}
                                        <span className="font-mono text-[#f9f8ff]">{form.action_url}</span>
                                    </div>
                                )}
                            </div>

                            {/* Who will receive it */}
                            <div className="space-y-3">
                                <div className="flex flex-wrap items-center justify-between gap-2">
                                    <h4 className="text-[14px] font-semibold text-[#f9f8ff] flex items-center gap-2">
                                        <Users className="size-4 text-[#f5c518]" />
                                        Kimlere Gönderilecek? ({previewModal.count} üye)
                                    </h4>
                                    {form.only_verified && (
                                        <span className="text-[11px] px-2.5 py-0.5 rounded-full bg-emerald-500/15 text-emerald-300 border border-emerald-500/30">
                                            Yalnızca e-postası doğrulanmış üyeler
                                        </span>
                                    )}
                                </div>

                                {previewModal.loading ? (
                                    <div className="py-8 flex justify-center">
                                        <Loader2 className="size-6 animate-spin text-[#f5c518]" />
                                    </div>
                                ) : (previewModal.recipients?.data || []).length === 0 ? (
                                    <div className="text-[13px] text-[#959ca3] py-6 text-center bg-[#0e1518] border border-[#2a343c] rounded-[12px]">
                                        Seçilen kriterlere uygun alıcı bulunamadı.
                                    </div>
                                ) : (
                                    <>
                                        <div className="overflow-x-auto border border-[#2a343c] rounded-[12px]">
                                            <table className="w-full text-left text-[12px] border-collapse">
                                                <thead>
                                                    <tr className="border-b border-[#2a343c] text-[#959ca3] bg-[#141d21]">
                                                        <th className="py-2.5 px-3 font-semibold">ID</th>
                                                        <th className="py-2.5 px-3 font-semibold">Üye</th>
                                                        <th className="py-2.5 px-3 font-semibold">E-posta</th>
                                                        <th className="py-2.5 px-3 font-semibold">VIP / Plan</th>
                                                    </tr>
                                                </thead>
                                                <tbody className="divide-y divide-[#2a343c]/60">
                                                    {previewModal.recipients.data.map((u) => (
                                                        <tr key={u.id} className="hover:bg-[#1f2830]/50">
                                                            <td className="py-2 px-3 font-mono text-[#959ca3]">#{u.id}</td>
                                                            <td className="py-2 px-3 text-[#f9f8ff] font-medium">{u.name}</td>
                                                            <td className="py-2 px-3 font-mono text-[#959ca3]">{u.email}</td>
                                                            <td className="py-2 px-3 text-[#959ca3]">{u.vip_plan || 'Standart Üye'}</td>
                                                        </tr>
                                                    ))}
                                                </tbody>
                                            </table>
                                        </div>
                                        <Pagination
                                            page={previewModal.recipients.current_page}
                                            totalPages={previewModal.recipients.last_page}
                                            onPageChange={(p) => loadPreviewModalRecipients(p)}
                                            scrollToTop={false}
                                            compact
                                        />
                                    </>
                                )}
                            </div>
                        </div>

                        <div className="flex flex-wrap items-center justify-end gap-3 px-5 py-4 border-t border-[#2a343c] bg-[#141d21]">
                            <button
                                type="button"
                                onClick={() => setPreviewModal((prev) => ({ ...prev, open: false }))}
                                className="px-4 py-2 rounded-[10px] bg-[#1f2830] hover:bg-[#2a343c] border border-[#2a343c] text-[13px] font-medium text-[#f9f8ff] cursor-pointer transition-colors"
                            >
                                Düzenlemeye Dön
                            </button>
                            <button
                                type="button"
                                disabled={submitting || previewModal.loading || previewModal.count === 0}
                                onClick={handleConfirmSend}
                                className="inline-flex items-center gap-2 px-4 py-2 rounded-[10px] bg-[#f5c518] hover:bg-[#eab308] disabled:opacity-50 disabled:cursor-not-allowed text-[#0e1518] font-bold text-[13px] cursor-pointer transition-colors"
                            >
                                {submitting ? <Loader2 className="size-4 animate-spin" /> : <Send className="size-4" />}
                                Onayla ve Kuyruğa Ekle ({previewModal.count} üye)
                            </button>
                        </div>
                    </div>
                </div>
            )}

            {/* CAMPAIGN DETAIL MODAL */}
            {detailModal.open && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/75 p-4">
                    <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] w-full max-w-4xl max-h-[90vh] flex flex-col overflow-hidden">
                        <div className="flex items-center justify-between px-5 py-4 border-b border-[#2a343c]">
                            <div>
                                <h3 className="text-[16px] font-bold text-[#f9f8ff]">
                                    {detailModal.campaign?.subject || 'Kampanya Detayı'}
                                </h3>
                                {detailModal.campaign && (
                                    <p className="text-[12px] text-[#959ca3] mt-0.5">
                                        {detailModal.campaign.target_label} • Toplam {detailModal.campaign.total_recipients} alıcı
                                    </p>
                                )}
                            </div>
                            <button
                                type="button"
                                onClick={() => setDetailModal((prev) => ({ ...prev, open: false }))}
                                className="p-1.5 rounded-[10px] text-[#959ca3] hover:text-[#f9f8ff] hover:bg-[#1f2830] cursor-pointer"
                            >
                                <X className="size-5" />
                            </button>
                        </div>

                        <div className="p-5 overflow-y-auto space-y-4">
                            {detailModal.campaign && (
                                <>
                                    <div className="grid grid-cols-2 sm:grid-cols-4 gap-3">
                                        <div className="bg-[#141d21] border border-[#243038] rounded-[12px] p-3">
                                            <div className="text-[11px] text-[#959ca3]">Gönderildi</div>
                                            <div className="text-[18px] font-bold text-emerald-400 mt-0.5">{detailModal.campaign.sent_count}</div>
                                        </div>
                                        <div className="bg-[#141d21] border border-[#243038] rounded-[12px] p-3">
                                            <div className="text-[11px] text-[#959ca3]">Başarısız</div>
                                            <div className="text-[18px] font-bold text-rose-400 mt-0.5">{detailModal.campaign.failed_count}</div>
                                        </div>
                                        <div className="bg-[#141d21] border border-[#243038] rounded-[12px] p-3">
                                            <div className="text-[11px] text-[#959ca3]">Atlandı</div>
                                            <div className="text-[18px] font-bold text-[#959ca3] mt-0.5">{detailModal.campaign.skipped_count}</div>
                                        </div>
                                        <div className="bg-[#141d21] border border-[#243038] rounded-[12px] p-3">
                                            <div className="text-[11px] text-[#959ca3]">Durum</div>
                                            <div className="mt-1">{renderStatusBadge(detailModal.campaign.status)}</div>
                                        </div>
                                    </div>

                                    <div className="bg-[#0e1518] border border-[#2a343c] rounded-[12px] p-4">
                                        <div className="text-[11px] font-semibold text-[#959ca3] mb-1.5">Mesaj İçeriği</div>
                                        <div className="text-[13px] text-[#f9f8ff] whitespace-pre-line">{detailModal.campaign.body}</div>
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
                                                    className={`px-3 py-1.5 rounded-[10px] text-[12px] font-medium cursor-pointer transition-colors ${
                                                        detailModal.statusFilter === opt.value
                                                            ? 'bg-[#f5c518] text-[#0e1518] font-bold'
                                                            : 'bg-[#141d21] text-[#959ca3] hover:text-[#f9f8ff] border border-[#243038]'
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
                                                className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-[10px] bg-amber-500/15 hover:bg-amber-500/25 text-[12px] text-amber-300 border border-amber-500/30 cursor-pointer"
                                            >
                                                <RotateCcw className="size-3.5" />
                                                Başarısızları Yeniden Dene
                                            </button>
                                        )}
                                    </div>
                                </>
                            )}

                            {detailModal.loading ? (
                                <div className="py-8 flex justify-center">
                                    <Loader2 className="size-6 animate-spin text-[#f5c518]" />
                                </div>
                            ) : (
                                <>
                                    <div className="overflow-x-auto border border-[#2a343c] rounded-[12px]">
                                        <table className="w-full text-left text-[12px] border-collapse">
                                            <thead>
                                                <tr className="border-b border-[#2a343c] text-[#959ca3] bg-[#141d21]">
                                                    <th className="py-2.5 px-3 font-semibold">Üye</th>
                                                    <th className="py-2.5 px-3 font-semibold">E-posta</th>
                                                    <th className="py-2.5 px-3 font-semibold">Durum</th>
                                                    <th className="py-2.5 px-3 font-semibold">Deneme</th>
                                                    <th className="py-2.5 px-3 font-semibold">Zaman</th>
                                                    <th className="py-2.5 px-3 font-semibold">Hata</th>
                                                </tr>
                                            </thead>
                                            <tbody className="divide-y divide-[#2a343c]/60">
                                                {(detailModal.recipients?.data || []).map((r) => {
                                                    const rMeta = RECIPIENT_STATUS_META[r.status] || RECIPIENT_STATUS_META.pending;
                                                    return (
                                                        <tr key={r.id} className="hover:bg-[#1f2830]/50">
                                                            <td className="py-2.5 px-3 text-[#f9f8ff]">{r.name || '—'}</td>
                                                            <td className="py-2.5 px-3 font-mono text-[#959ca3]">{r.email}</td>
                                                            <td className="py-2.5 px-3">
                                                                <span className={`px-2 py-0.5 rounded-full font-semibold ${rMeta.cls}`}>
                                                                    {rMeta.label}
                                                                </span>
                                                            </td>
                                                            <td className="py-2.5 px-3 text-[#959ca3]">{r.attempts}</td>
                                                            <td className="py-2.5 px-3 text-[#959ca3]">
                                                                {formatDate(r.sent_at || r.failed_at)}
                                                            </td>
                                                            <td className="py-2.5 px-3 text-rose-400 max-w-xs truncate" title={r.error_message || ''}>
                                                                {r.error_message || '—'}
                                                            </td>
                                                        </tr>
                                                    );
                                                })}
                                            </tbody>
                                        </table>
                                    </div>
                                    <Pagination
                                        page={detailModal.recipients.current_page}
                                        totalPages={detailModal.recipients.last_page}
                                        onPageChange={(p) => openCampaignDetail(detailModal.campaign.id, p, detailModal.statusFilter, detailModal.search)}
                                        scrollToTop={false}
                                        compact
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
