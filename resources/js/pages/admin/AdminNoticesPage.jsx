import React, { useCallback, useEffect, useState } from 'react';
import {
    Calendar,
    Edit2,
    Eye,
    Lock,
    Megaphone,
    Plus,
    RefreshCw,
    RotateCcw,
    Search,
    Trash2,
    Unlock,
    X,
} from 'lucide-react';
import AdminLayout from './AdminLayout';
import Pagination from '../../components/Pagination';
import { NoticeCard } from '../../components/SiteNoticeManager';
import { api } from '../../lib/api';
import { useApp } from '../../context/AppContext';
import { usePageParam } from '../../hooks/usePageParam';
import { usePermission } from '../../hooks/usePermission';
import { useEscapeKey } from '../../hooks/useEscapeKey';

const INPUT_CLASS =
    'w-full bg-[#0e1518] border border-[#2a343c] focus:border-[#f5c518] rounded-[12px] px-3.5 py-2.5 text-[13px] text-[#f9f8ff] placeholder-[#6c757d] outline-none transition-colors';

const INITIAL_FORM = {
    title: '',
    content: '',
    display_type: 'block_top',
    style: 'info',
    is_active: true,
    is_dismissible: true,
    dismiss_mode: 'permanent',
    daily_limit: '',
    delay_seconds: 0,
    auto_hide_seconds: 0,
    priority: 0,
    audience_type: 'all',
    audience_target_id: '',
    page_targeting: 'all',
    page_patterns: '',
    action_text: '',
    action_url: '',
    action_new_tab: false,
    starts_at: '',
    ends_at: '',
};

const DISPLAY_BADGES = {
    block_top: 'Sayfa Üstü Blok',
    fixed_bottom: 'Site Altı Sabit',
    floating: 'Sağ Alt Yüzen',
    popup: 'Popup Modal',
};

const STYLE_BADGES = {
    info: { label: 'Bilgi', cls: 'bg-sky-500/15 text-sky-300 border-sky-500/30' },
    success: { label: 'Olumlu', cls: 'bg-emerald-500/15 text-emerald-300 border-emerald-500/30' },
    warning: { label: 'Uyarı', cls: 'bg-amber-500/15 text-amber-300 border-amber-500/30' },
    danger: { label: 'Kritik', cls: 'bg-rose-500/15 text-rose-300 border-rose-500/30' },
    primary: { label: 'Altın', cls: 'bg-[#f5c518]/15 text-[#f5c518] border-[#f5c518]/30' },
    dark: { label: 'Koyu', cls: 'bg-[#2a343c] text-[#c7cdd3] border-[#3a4650]' },
};

function toDateTimeLocal(isoString) {
    if (!isoString) return '';
    const d = new Date(isoString);
    if (Number.isNaN(d.getTime())) return '';
    const pad = (n) => String(n).padStart(2, '0');
    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`;
}

function formatDateTr(isoString) {
    if (!isoString) return '—';
    const d = new Date(isoString);
    if (Number.isNaN(d.getTime())) return '—';
    return d.toLocaleString('tr-TR', {
        day: '2-digit',
        month: '2-digit',
        year: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
    });
}

function resolveNoticeStatus(notice) {
    if (!notice.is_active) {
        return { label: 'Pasif', cls: 'bg-[#2a343c] text-[#959ca3] border-[#3a4650]' };
    }
    const now = Date.now();
    if (notice.starts_at && new Date(notice.starts_at).getTime() > now) {
        return { label: 'Zamanlanmış', cls: 'bg-sky-500/15 text-sky-300 border-sky-500/30' };
    }
    if (notice.ends_at && new Date(notice.ends_at).getTime() < now) {
        return { label: 'Süresi Doldu', cls: 'bg-rose-500/15 text-rose-300 border-rose-500/30' };
    }
    return { label: 'Yayında', cls: 'bg-emerald-500/15 text-emerald-300 border-emerald-500/30' };
}

export default function AdminNoticesPage() {
    const { notify } = useApp();
    const { hasPermission } = usePermission();
    const canManage = hasPermission('notices.manage');

    const [meta, setMeta] = useState({
        display_types: [],
        styles: [],
        dismiss_modes: [],
        audience_types: [],
        page_targeting_types: [],
        vip_plans: [],
        roles: [],
        stats: { total: 0, active_now: 0, scheduled_future: 0, expired: 0 },
    });

    const [list, setList] = useState({ data: [], current_page: 1, last_page: 1, total: 0 });
    const [loading, setLoading] = useState(true);
    const [page, setPage] = usePageParam();
    const [search, setSearch] = useState('');
    const [filterDisplayType, setFilterDisplayType] = useState('');
    const [filterStatus, setFilterStatus] = useState('');

    const [modalOpen, setModalOpen] = useState(false);
    const [editingId, setEditingId] = useState(null);
    const [form, setForm] = useState(INITIAL_FORM);
    const [saving, setSaving] = useState(false);

    useEscapeKey(modalOpen, () => {
        if (!saving) setModalOpen(false);
    });

    const loadMeta = useCallback(async () => {
        try {
            const res = await api.get('/admin/notices/meta');
            setMeta(res);
        } catch {
            // ignore
        }
    }, []);

    const loadNotices = useCallback(
        async (targetPage = page) => {
            setLoading(true);
            try {
                const params = new URLSearchParams({
                    page: String(targetPage),
                    per_page: '20',
                });
                if (search.trim()) params.set('search', search.trim());
                if (filterDisplayType) params.set('display_type', filterDisplayType);
                if (filterStatus) params.set('status', filterStatus);

                const res = await api.get(`/admin/notices?${params.toString()}`);
                setList(res);
            } catch (err) {
                notify(err?.message || 'Uyarılar yüklenemedi.', 'error');
            } finally {
                setLoading(false);
            }
        },
        [page, search, filterDisplayType, filterStatus, notify],
    );

    useEffect(() => {
        loadMeta();
    }, [loadMeta]);

    useEffect(() => {
        loadNotices(page);
    }, [page, loadNotices]);

    const openCreate = () => {
        setEditingId(null);
        setForm(INITIAL_FORM);
        setModalOpen(true);
    };

    const openEdit = (notice) => {
        setEditingId(notice.id);
        setForm({
            title: notice.title || '',
            content: notice.content || '',
            display_type: notice.display_type || 'block_top',
            style: notice.style || 'info',
            is_active: Boolean(notice.is_active),
            is_dismissible: Boolean(notice.is_dismissible),
            dismiss_mode: notice.dismiss_mode || 'permanent',
            daily_limit: notice.daily_limit ? String(notice.daily_limit) : '',
            delay_seconds: Number(notice.delay_seconds || 0),
            auto_hide_seconds: Number(notice.auto_hide_seconds || 0),
            priority: Number(notice.priority || 0),
            audience_type: notice.audience_type || 'all',
            audience_target_id: notice.audience_target_id ? String(notice.audience_target_id) : '',
            page_targeting: notice.page_targeting || 'all',
            page_patterns: notice.page_patterns || '',
            action_text: notice.action_text || '',
            action_url: notice.action_url || '',
            action_new_tab: Boolean(notice.action_new_tab),
            starts_at: toDateTimeLocal(notice.starts_at),
            ends_at: toDateTimeLocal(notice.ends_at),
        });
        setModalOpen(true);
    };

    const handleSubmit = async (e) => {
        e.preventDefault();
        if (!canManage) return;
        setSaving(true);
        try {
            const payload = {
                ...form,
                daily_limit: form.daily_limit ? Number(form.daily_limit) : null,
                delay_seconds: Number(form.delay_seconds || 0),
                auto_hide_seconds: Number(form.auto_hide_seconds || 0),
                priority: Number(form.priority || 0),
                audience_target_id: form.audience_target_id ? Number(form.audience_target_id) : null,
                starts_at: form.starts_at || null,
                ends_at: form.ends_at || null,
            };

            if (editingId) {
                await api.put(`/admin/notices/${editingId}`, payload);
                notify('Uyarı güncellendi.');
            } else {
                await api.post('/admin/notices', payload);
                notify('Uyarı oluşturuldu.');
            }
            setModalOpen(false);
            loadMeta();
            loadNotices(page);
        } catch (err) {
            notify(err?.message || 'Uyarı kaydedilemedi.', 'error');
        } finally {
            setSaving(false);
        }
    };

    const handleToggle = async (notice) => {
        try {
            const res = await api.post(`/admin/notices/${notice.id}/toggle`);
            notify(res.message || 'Durum güncellendi.');
            loadMeta();
            loadNotices(page);
        } catch (err) {
            notify(err?.message || 'İşlem başarısız.', 'error');
        }
    };

    const handleResetDismissals = async (notice) => {
        try {
            const res = await api.post(`/admin/notices/${notice.id}/reset-dismissals`);
            notify(res.message || 'Kapatmalar sıfırlandı.');
            loadNotices(page);
        } catch (err) {
            notify(err?.message || 'Kapatmalar sıfırlanamadı.', 'error');
        }
    };

    const handleDelete = async (notice) => {
        if (!window.confirm(`"${notice.title || 'Başlıksız uyarı'}" kalıcı olarak silinsin mi?`)) {
            return;
        }
        try {
            await api.delete(`/admin/notices/${notice.id}`);
            notify('Uyarı silindi.');
            loadMeta();
            loadNotices(page);
        } catch (err) {
            notify(err?.message || 'Uyarı silinemedi.', 'error');
        }
    };

    const previewNotice = {
        id: 0,
        title: form.title || 'Önizleme Başlığı',
        content: form.content || 'Uyarı mesajınız burada bu şekilde görünecektir.',
        display_type: form.display_type,
        style: form.style,
        is_dismissible: form.is_dismissible,
        dismiss_mode: form.dismiss_mode,
        action_text: form.action_text,
        action_url: form.action_url || '#',
        action_new_tab: form.action_new_tab,
    };

    return (
        <AdminLayout
            title="Site Uyarıları (Duyuru Sistemi)"
            subtitle="XenForo tarzı popup, site altı sabit bant, yüzen kart ve blok uyarıları yönetin."
        >
            {/* Stats */}
            <div className="grid grid-cols-2 lg:grid-cols-4 gap-3 mb-5">
                {[
                    { label: 'Toplam Uyarı', value: meta.stats?.total ?? 0, accent: 'text-[#f9f8ff]' },
                    { label: 'Şu An Yayında', value: meta.stats?.active_now ?? 0, accent: 'text-emerald-400' },
                    { label: 'Zamanlanmış', value: meta.stats?.scheduled_future ?? 0, accent: 'text-sky-400' },
                    { label: 'Süresi Dolmuş', value: meta.stats?.expired ?? 0, accent: 'text-rose-400' },
                ].map((stat) => (
                    <div key={stat.label} className="bg-[#161e24] border border-[#2a343c] rounded-[16px] p-4">
                        <div className="text-[11px] font-semibold uppercase tracking-wider text-[#959ca3]">{stat.label}</div>
                        <div className={`mt-1 text-[24px] font-bold ${stat.accent}`}>{stat.value}</div>
                    </div>
                ))}
            </div>

            {/* Toolbar */}
            <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-4 mb-5 flex flex-col lg:flex-row items-stretch lg:items-center justify-between gap-3">
                <div className="flex flex-col sm:flex-row items-stretch sm:items-center gap-2.5 flex-1">
                    <div className="relative flex-1 max-w-[320px]">
                        <Search className="size-4 text-[#6c757d] absolute left-3.5 top-1/2 -translate-y-1/2" />
                        <input
                            type="text"
                            value={search}
                            onChange={(e) => {
                                setPage(1);
                                setSearch(e.target.value);
                            }}
                            placeholder="Başlık veya içerik ara..."
                            className={`${INPUT_CLASS} pl-9`}
                        />
                    </div>
                    <select
                        value={filterDisplayType}
                        onChange={(e) => {
                            setPage(1);
                            setFilterDisplayType(e.target.value);
                        }}
                        className={`${INPUT_CLASS} sm:w-[190px]`}
                    >
                        <option value="">Tüm Gösterim Tipleri</option>
                        {meta.display_types.map((opt) => (
                            <option key={opt.value} value={opt.value}>{opt.label}</option>
                        ))}
                    </select>
                    <select
                        value={filterStatus}
                        onChange={(e) => {
                            setPage(1);
                            setFilterStatus(e.target.value);
                        }}
                        className={`${INPUT_CLASS} sm:w-[160px]`}
                    >
                        <option value="">Tüm Durumlar</option>
                        <option value="active">Yayında</option>
                        <option value="scheduled">Zamanlanmış</option>
                        <option value="expired">Süresi Dolmuş</option>
                        <option value="inactive">Pasif</option>
                    </select>
                </div>

                <div className="flex items-center gap-2">
                    <button
                        type="button"
                        onClick={() => loadNotices(page)}
                        className="px-3.5 py-2.5 rounded-[12px] bg-[#1f2830] hover:bg-[#2a343c] text-[#c7cdd3] text-[13px] font-medium flex items-center gap-1.5 transition-colors cursor-pointer"
                    >
                        <RefreshCw className="size-4" />
                        <span>Yenile</span>
                    </button>
                    {canManage && (
                        <button
                            type="button"
                            onClick={openCreate}
                            className="px-4 py-2.5 rounded-[12px] bg-[#f5c518] hover:brightness-105 text-[#0e1518] text-[13px] font-bold flex items-center gap-1.5 transition-all cursor-pointer"
                        >
                            <Plus className="size-4" />
                            <span>Yeni Uyarı</span>
                        </button>
                    )}
                </div>
            </div>

            {/* List */}
            {loading ? (
                <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-10 text-center text-[#959ca3] text-[13px]">
                    Uyarılar yükleniyor...
                </div>
            ) : list.data.length === 0 ? (
                <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-12 text-center">
                    <Megaphone className="size-10 text-[#6c757d] mx-auto mb-3" />
                    <div className="text-[15px] font-semibold text-[#f9f8ff]">Henüz uyarı bulunmuyor</div>
                    <p className="text-[13px] text-[#959ca3] mt-1">
                        Kullanıcılarınıza popup, sabit alt bant veya sayfa üstü duyurular göstermek için yeni bir uyarı oluşturun.
                    </p>
                </div>
            ) : (
                <div className="space-y-3">
                    {list.data.map((notice) => {
                        const statusMeta = resolveNoticeStatus(notice);
                        const styleMeta = STYLE_BADGES[notice.style] || STYLE_BADGES.info;
                        const audienceLabel =
                            meta.audience_types.find((a) => a.value === notice.audience_type)?.label || notice.audience_type;

                        return (
                            <div
                                key={notice.id}
                                className="bg-[#161e24] border border-[#2a343c] hover:border-[#3a4650] rounded-[18px] p-4 sm:p-5 transition-colors"
                            >
                                <div className="flex flex-col lg:flex-row lg:items-start justify-between gap-4">
                                    <div className="min-w-0 flex-1">
                                        <div className="flex items-center gap-2 flex-wrap">
                                            <span className={`px-2.5 py-0.5 rounded-full text-[11px] font-semibold border ${statusMeta.cls}`}>
                                                {statusMeta.label}
                                            </span>
                                            <span className="px-2.5 py-0.5 rounded-full text-[11px] font-semibold bg-[#1f2830] text-[#f9f8ff] border border-[#2a343c]">
                                                {DISPLAY_BADGES[notice.display_type] || notice.display_type}
                                            </span>
                                            <span className={`px-2.5 py-0.5 rounded-full text-[11px] font-semibold border ${styleMeta.cls}`}>
                                                {styleMeta.label}
                                            </span>
                                            <span className="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full text-[11px] font-medium bg-[#0e1518] text-[#c7cdd3] border border-[#2a343c]">
                                                {notice.is_dismissible ? (
                                                    <>
                                                        <Unlock className="size-3 text-emerald-400" />
                                                        <span>Kapatılabilir</span>
                                                    </>
                                                ) : (
                                                    <>
                                                        <Lock className="size-3 text-rose-400" />
                                                        <span>Kapatılamaz</span>
                                                    </>
                                                )}
                                            </span>
                                            {notice.priority !== 0 && (
                                                <span className="px-2 py-0.5 rounded-full text-[11px] font-medium bg-[#0e1518] text-[#f5c518] border border-[#2a343c]">
                                                    Öncelik: {notice.priority}
                                                </span>
                                            )}
                                        </div>

                                        <h3 className="mt-2.5 text-[15px] font-bold text-[#f9f8ff]">
                                            {notice.title || <span className="italic text-[#959ca3]">Başlıksız Uyarı</span>}
                                        </h3>
                                        <p className="mt-1 text-[13px] text-[#c7cdd3] line-clamp-2 whitespace-pre-line">
                                            {notice.content}
                                        </p>

                                        <div className="mt-3 flex items-center gap-4 flex-wrap text-[12px] text-[#959ca3]">
                                            <span>
                                                Hedef: <strong className="text-[#f9f8ff]">{audienceLabel}</strong>
                                            </span>
                                            <span>
                                                Günlük Limit:{' '}
                                                <strong className="text-[#f9f8ff]">
                                                    {notice.daily_limit ? `${notice.daily_limit} kez/gün` : 'Sınırsız'}
                                                </strong>
                                            </span>
                                            <span className="inline-flex items-center gap-1">
                                                <Calendar className="size-3.5" />
                                                <span>
                                                    {notice.starts_at ? formatDateTr(notice.starts_at) : 'Hemen'} →{' '}
                                                    {notice.ends_at ? formatDateTr(notice.ends_at) : 'Süresiz'}
                                                </span>
                                            </span>
                                            <span className="inline-flex items-center gap-1">
                                                <Eye className="size-3.5" />
                                                <span>{notice.view_count} görüntülenme / {notice.dismiss_count} kapatma</span>
                                            </span>
                                        </div>
                                    </div>

                                    {canManage && (
                                        <div className="flex items-center gap-2 shrink-0 flex-wrap">
                                            <button
                                                type="button"
                                                onClick={() => handleToggle(notice)}
                                                className={`px-3 py-2 rounded-[10px] text-[12px] font-semibold transition-colors cursor-pointer ${
                                                    notice.is_active
                                                        ? 'bg-emerald-500/15 text-emerald-300 hover:bg-emerald-500/25'
                                                        : 'bg-[#1f2830] text-[#959ca3] hover:bg-[#2a343c]'
                                                }`}
                                            >
                                                {notice.is_active ? 'Aktif' : 'Pasif'}
                                            </button>
                                            <button
                                                type="button"
                                                onClick={() => handleResetDismissals(notice)}
                                                title="Kapatmaları sıfırla (herkese tekrar göster)"
                                                className="p-2 rounded-[10px] bg-[#1f2830] hover:bg-[#2a343c] text-[#c7cdd3] transition-colors cursor-pointer"
                                            >
                                                <RotateCcw className="size-4" />
                                            </button>
                                            <button
                                                type="button"
                                                onClick={() => openEdit(notice)}
                                                title="Düzenle"
                                                className="p-2 rounded-[10px] bg-[#1f2830] hover:bg-[#2a343c] text-[#f5c518] transition-colors cursor-pointer"
                                            >
                                                <Edit2 className="size-4" />
                                            </button>
                                            <button
                                                type="button"
                                                onClick={() => handleDelete(notice)}
                                                title="Sil"
                                                className="p-2 rounded-[10px] bg-rose-500/10 hover:bg-rose-500/20 text-rose-400 transition-colors cursor-pointer"
                                            >
                                                <Trash2 className="size-4" />
                                            </button>
                                        </div>
                                    )}
                                </div>
                            </div>
                        );
                    })}

                    <Pagination
                        currentPage={list.current_page}
                        lastPage={list.last_page}
                        onPageChange={(p) => setPage(p)}
                    />
                </div>
            )}

            {/* Create / Edit Modal */}
            {modalOpen && (
                <div className="fixed inset-0 z-50 bg-black/75 backdrop-blur-sm flex items-start justify-center p-4 overflow-y-auto">
                    <div className="w-full max-w-[920px] my-6 bg-[#161e24] border border-[#2a343c] rounded-[22px] shadow-2xl overflow-hidden">
                        <div className="px-6 py-4 border-b border-[#2a343c] flex items-center justify-between">
                            <div>
                                <h2 className="text-[16px] font-bold text-[#f9f8ff]">
                                    {editingId ? 'Uyarıyı Düzenle' : 'Yeni Site Uyarısı Oluştur'}
                                </h2>
                                <p className="text-[12px] text-[#959ca3]">
                                    Görünüm tipi, zamanlama, günlük gösterim limiti ve hedef kitle ayarlarını yapılandırın.
                                </p>
                            </div>
                            <button
                                type="button"
                                onClick={() => !saving && setModalOpen(false)}
                                className="size-8 rounded-[10px] bg-[#1f2830] hover:bg-[#2a343c] text-[#c7cdd3] flex items-center justify-center cursor-pointer"
                            >
                                <X className="size-4" />
                            </button>
                        </div>

                        <form onSubmit={handleSubmit} className="p-6 space-y-6">
                            {/* Live Preview */}
                            <div className="bg-[#0e1518] border border-[#2a343c] rounded-[16px] p-4">
                                <div className="text-[11px] font-semibold uppercase tracking-wider text-[#959ca3] mb-3">
                                    Canlı Önizleme ({DISPLAY_BADGES[form.display_type]})
                                </div>
                                <div className={form.display_type === 'popup' ? 'flex justify-center' : ''}>
                                    <NoticeCard
                                        notice={previewNotice}
                                        variant={form.display_type}
                                        onDismiss={() => {}}
                                    />
                                </div>
                            </div>

                            {/* Content & Appearance */}
                            <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                                <div>
                                    <label className="block text-[12px] font-semibold text-[#c7cdd3] mb-1.5">
                                        Uyarı Başlığı (Opsiyonel)
                                    </label>
                                    <input
                                        type="text"
                                        value={form.title}
                                        onChange={(e) => setForm({ ...form, title: e.target.value })}
                                        placeholder="Örn: Planlı Bakım Duyurusu"
                                        className={INPUT_CLASS}
                                    />
                                </div>
                                <div className="grid grid-cols-2 gap-3">
                                    <div>
                                        <label className="block text-[12px] font-semibold text-[#c7cdd3] mb-1.5">
                                            Gösterim Tipi
                                        </label>
                                        <select
                                            value={form.display_type}
                                            onChange={(e) => setForm({ ...form, display_type: e.target.value })}
                                            className={INPUT_CLASS}
                                        >
                                            {meta.display_types.map((opt) => (
                                                <option key={opt.value} value={opt.value}>{opt.label}</option>
                                            ))}
                                        </select>
                                    </div>
                                    <div>
                                        <label className="block text-[12px] font-semibold text-[#c7cdd3] mb-1.5">
                                            Tema / Renk
                                        </label>
                                        <select
                                            value={form.style}
                                            onChange={(e) => setForm({ ...form, style: e.target.value })}
                                            className={INPUT_CLASS}
                                        >
                                            {meta.styles.map((opt) => (
                                                <option key={opt.value} value={opt.value}>{opt.label}</option>
                                            ))}
                                        </select>
                                    </div>
                                </div>
                            </div>

                            <div>
                                <label className="block text-[12px] font-semibold text-[#c7cdd3] mb-1.5">
                                    Uyarı Mesajı <span className="text-rose-400">*</span>
                                </label>
                                <textarea
                                    required
                                    rows={3}
                                    value={form.content}
                                    onChange={(e) => setForm({ ...form, content: e.target.value })}
                                    placeholder="Kullanıcılarınıza göstermek istediğiniz mesajı yazın..."
                                    className={INPUT_CLASS}
                                />
                            </div>

                            {/* Dismiss & Frequency */}
                            <div className="grid grid-cols-1 md:grid-cols-4 gap-4 pt-2 border-t border-[#2a343c]">
                                <div className="flex flex-col justify-center gap-2">
                                    <label className="flex items-center gap-2 text-[13px] font-medium text-[#f9f8ff] cursor-pointer">
                                        <input
                                            type="checkbox"
                                            checked={form.is_active}
                                            onChange={(e) => setForm({ ...form, is_active: e.target.checked })}
                                            className="accent-[#f5c518] size-4"
                                        />
                                        <span>Uyarı Aktif</span>
                                    </label>
                                    <label className="flex items-center gap-2 text-[13px] font-medium text-[#f9f8ff] cursor-pointer">
                                        <input
                                            type="checkbox"
                                            checked={form.is_dismissible}
                                            onChange={(e) => setForm({ ...form, is_dismissible: e.target.checked })}
                                            className="accent-[#f5c518] size-4"
                                        />
                                        <span>Kapatılabilir</span>
                                    </label>
                                </div>

                                <div>
                                    <label className="block text-[12px] font-semibold text-[#c7cdd3] mb-1.5">
                                        Kapatma Davranışı
                                    </label>
                                    <select
                                        disabled={!form.is_dismissible}
                                        value={form.dismiss_mode}
                                        onChange={(e) => setForm({ ...form, dismiss_mode: e.target.value })}
                                        className={`${INPUT_CLASS} disabled:opacity-50`}
                                    >
                                        {meta.dismiss_modes.map((opt) => (
                                            <option key={opt.value} value={opt.value}>{opt.label}</option>
                                        ))}
                                    </select>
                                </div>

                                <div>
                                    <label className="block text-[12px] font-semibold text-[#c7cdd3] mb-1.5">
                                        Günlük Gösterim Limiti
                                    </label>
                                    <input
                                        type="number"
                                        min="0"
                                        max="1000"
                                        value={form.daily_limit}
                                        onChange={(e) => setForm({ ...form, daily_limit: e.target.value })}
                                        placeholder="Boş = Sınırsız"
                                        className={INPUT_CLASS}
                                    />
                                </div>

                                <div>
                                    <label className="block text-[12px] font-semibold text-[#c7cdd3] mb-1.5">
                                        Öncelik Sırası
                                    </label>
                                    <input
                                        type="number"
                                        min="-999"
                                        max="999"
                                        value={form.priority}
                                        onChange={(e) => setForm({ ...form, priority: e.target.value })}
                                        className={INPUT_CLASS}
                                    />
                                </div>
                            </div>

                            {/* Scheduling & Timing */}
                            <div className="grid grid-cols-1 md:grid-cols-4 gap-4 pt-2 border-t border-[#2a343c]">
                                <div>
                                    <label className="block text-[12px] font-semibold text-[#c7cdd3] mb-1.5">
                                        Başlangıç Tarihi
                                    </label>
                                    <input
                                        type="datetime-local"
                                        value={form.starts_at}
                                        onChange={(e) => setForm({ ...form, starts_at: e.target.value })}
                                        className={INPUT_CLASS}
                                    />
                                </div>
                                <div>
                                    <label className="block text-[12px] font-semibold text-[#c7cdd3] mb-1.5">
                                        Bitiş Tarihi
                                    </label>
                                    <input
                                        type="datetime-local"
                                        value={form.ends_at}
                                        onChange={(e) => setForm({ ...form, ends_at: e.target.value })}
                                        className={INPUT_CLASS}
                                    />
                                </div>
                                <div>
                                    <label className="block text-[12px] font-semibold text-[#c7cdd3] mb-1.5">
                                        Gecikme (sn)
                                    </label>
                                    <input
                                        type="number"
                                        min="0"
                                        max="300"
                                        value={form.delay_seconds}
                                        onChange={(e) => setForm({ ...form, delay_seconds: e.target.value })}
                                        className={INPUT_CLASS}
                                    />
                                </div>
                                <div>
                                    <label className="block text-[12px] font-semibold text-[#c7cdd3] mb-1.5">
                                        Oto-Gizle (sn, 0=kapalı)
                                    </label>
                                    <input
                                        type="number"
                                        min="0"
                                        max="3600"
                                        disabled={!form.is_dismissible}
                                        value={form.auto_hide_seconds}
                                        onChange={(e) => setForm({ ...form, auto_hide_seconds: e.target.value })}
                                        className={`${INPUT_CLASS} disabled:opacity-50`}
                                    />
                                </div>
                            </div>

                            {/* Audience & Page Targeting */}
                            <div className="grid grid-cols-1 md:grid-cols-2 gap-4 pt-2 border-t border-[#2a343c]">
                                <div className="space-y-3">
                                    <div>
                                        <label className="block text-[12px] font-semibold text-[#c7cdd3] mb-1.5">
                                            Hedef Kitle
                                        </label>
                                        <select
                                            value={form.audience_type}
                                            onChange={(e) => setForm({ ...form, audience_type: e.target.value, audience_target_id: '' })}
                                            className={INPUT_CLASS}
                                        >
                                            {meta.audience_types.map((opt) => (
                                                <option key={opt.value} value={opt.value}>{opt.label}</option>
                                            ))}
                                        </select>
                                    </div>
                                    {form.audience_type === 'vip_plan' && (
                                        <div>
                                            <label className="block text-[12px] font-semibold text-[#c7cdd3] mb-1.5">
                                                VIP Planı Seçin
                                            </label>
                                            <select
                                                required
                                                value={form.audience_target_id}
                                                onChange={(e) => setForm({ ...form, audience_target_id: e.target.value })}
                                                className={INPUT_CLASS}
                                            >
                                                <option value="">Plan seçin...</option>
                                                {meta.vip_plans.map((p) => (
                                                    <option key={p.id} value={p.id}>{p.name}</option>
                                                ))}
                                            </select>
                                        </div>
                                    )}
                                    {form.audience_type === 'role' && (
                                        <div>
                                            <label className="block text-[12px] font-semibold text-[#c7cdd3] mb-1.5">
                                                Rol Seçin
                                            </label>
                                            <select
                                                required
                                                value={form.audience_target_id}
                                                onChange={(e) => setForm({ ...form, audience_target_id: e.target.value })}
                                                className={INPUT_CLASS}
                                            >
                                                <option value="">Rol seçin...</option>
                                                {meta.roles.map((r) => (
                                                    <option key={r.id} value={r.id}>{r.name}</option>
                                                ))}
                                            </select>
                                        </div>
                                    )}
                                </div>

                                <div className="space-y-3">
                                    <div>
                                        <label className="block text-[12px] font-semibold text-[#c7cdd3] mb-1.5">
                                            Sayfa Hedefleme
                                        </label>
                                        <select
                                            value={form.page_targeting}
                                            onChange={(e) => setForm({ ...form, page_targeting: e.target.value })}
                                            className={INPUT_CLASS}
                                        >
                                            {meta.page_targeting_types.map((opt) => (
                                                <option key={opt.value} value={opt.value}>{opt.label}</option>
                                            ))}
                                        </select>
                                    </div>
                                    {(form.page_targeting === 'specific' || form.page_targeting === 'exclude') && (
                                        <div>
                                            <label className="block text-[12px] font-semibold text-[#c7cdd3] mb-1.5">
                                                URL Yolları (her satıra bir yol, * joker destekli)
                                            </label>
                                            <textarea
                                                rows={2}
                                                value={form.page_patterns}
                                                onChange={(e) => setForm({ ...form, page_patterns: e.target.value })}
                                                placeholder="/movies&#10;/vip*"
                                                className={INPUT_CLASS}
                                            />
                                        </div>
                                    )}
                                </div>
                            </div>

                            {/* Action Button */}
                            <div className="grid grid-cols-1 md:grid-cols-3 gap-4 pt-2 border-t border-[#2a343c]">
                                <div>
                                    <label className="block text-[12px] font-semibold text-[#c7cdd3] mb-1.5">
                                        Aksiyon Butonu Metni
                                    </label>
                                    <input
                                        type="text"
                                        value={form.action_text}
                                        onChange={(e) => setForm({ ...form, action_text: e.target.value })}
                                        placeholder="Örn: Detayları Gör"
                                        className={INPUT_CLASS}
                                    />
                                </div>
                                <div>
                                    <label className="block text-[12px] font-semibold text-[#c7cdd3] mb-1.5">
                                        Aksiyon Linki (URL veya Yol)
                                    </label>
                                    <input
                                        type="text"
                                        value={form.action_url}
                                        onChange={(e) => setForm({ ...form, action_url: e.target.value })}
                                        placeholder="Örn: /vip veya https://..."
                                        className={INPUT_CLASS}
                                    />
                                </div>
                                <div className="flex items-end pb-2">
                                    <label className="flex items-center gap-2 text-[13px] font-medium text-[#f9f8ff] cursor-pointer">
                                        <input
                                            type="checkbox"
                                            checked={form.action_new_tab}
                                            onChange={(e) => setForm({ ...form, action_new_tab: e.target.checked })}
                                            className="accent-[#f5c518] size-4"
                                        />
                                        <span>Yeni sekmede aç</span>
                                    </label>
                                </div>
                            </div>

                            {/* Footer */}
                            <div className="pt-4 border-t border-[#2a343c] flex items-center justify-end gap-2.5">
                                <button
                                    type="button"
                                    disabled={saving}
                                    onClick={() => setModalOpen(false)}
                                    className="px-4 py-2.5 rounded-[12px] bg-[#1f2830] hover:bg-[#2a343c] text-[#c7cdd3] text-[13px] font-medium cursor-pointer"
                                >
                                    İptal
                                </button>
                                <button
                                    type="submit"
                                    disabled={saving}
                                    className="px-5 py-2.5 rounded-[12px] bg-[#f5c518] hover:brightness-105 text-[#0e1518] text-[13px] font-bold disabled:opacity-50 cursor-pointer"
                                >
                                    {saving ? 'Kaydediliyor...' : editingId ? 'Değişiklikleri Kaydet' : 'Uyarıyı Yayınla'}
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            )}
        </AdminLayout>
    );
}
