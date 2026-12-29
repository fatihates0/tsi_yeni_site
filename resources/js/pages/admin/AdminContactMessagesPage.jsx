import React, { useCallback, useEffect, useRef, useState } from 'react';
import {
    Mail,
    MailOpen,
    Archive,
    Trash2,
    Search,
    Phone,
    Clock,
    Globe,
    Save,
    Loader2,
    Inbox,
    ArrowLeft,
} from 'lucide-react';
import AdminLayout from './AdminLayout';
import Pagination from '../../components/Pagination';
import { api } from '../../lib/api';
import { useApp } from '../../context/AppContext';
import { usePermission } from '../../hooks/usePermission';
import { usePageParam } from '../../hooks/usePageParam';

const STATUS_TABS = [
    { key: 'all', label: 'Tümü' },
    { key: 'unread', label: 'Okunmamış' },
    { key: 'read', label: 'Okundu' },
    { key: 'archived', label: 'Arşiv' },
];

const STATUS_BADGES = {
    unread: { label: 'Okunmamış', className: 'bg-[#f5c518]/15 text-[#f5c518] border-[#f5c518]/30' },
    read: { label: 'Okundu', className: 'bg-emerald-500/15 text-emerald-300 border-emerald-500/30' },
    archived: { label: 'Arşivlendi', className: 'bg-[#2a343c]/60 text-[#959ca3] border-[#2a343c]' },
};

function formatDate(iso) {
    if (!iso) return '—';
    try {
        return new Date(iso).toLocaleString('tr-TR', {
            day: '2-digit',
            month: '2-digit',
            year: 'numeric',
            hour: '2-digit',
            minute: '2-digit',
        });
    } catch {
        return iso;
    }
}

export default function AdminContactMessagesPage() {
    const { notify } = useApp();
    const { hasPermission } = usePermission();
    const canManage = hasPermission('contact_messages.manage');
    const canDelete = hasPermission('contact_messages.delete');

    const [messages, setMessages] = useState([]);
    const [counts, setCounts] = useState({ all: 0, unread: 0, read: 0, archived: 0 });
    const [loading, setLoading] = useState(true);
    const [statusFilter, setStatusFilter] = useState('all');
    const [search, setSearch] = useState('');
    const [page, setPage] = usePageParam();
    const [meta, setMeta] = useState({ current_page: 1, last_page: 1, total: 0 });
    const prevFilterRef = useRef(`${statusFilter}:${search}`);

    const [activeMessage, setActiveMessage] = useState(null);
    const [loadingDetail, setLoadingDetail] = useState(false);
    const [adminNote, setAdminNote] = useState('');
    const [saving, setSaving] = useState(false);
    const [deletingId, setDeletingId] = useState(null);

    const loadList = useCallback(async ({ silent = false } = {}) => {
        if (!silent) setLoading(true);
        try {
            const params = new URLSearchParams({
                status: statusFilter,
                page: String(page),
            });
            if (search.trim()) params.set('search', search.trim());
            const res = await api.get(`/admin/contact-messages?${params.toString()}`);
            setMessages(res.data || []);
            if (res.counts) setCounts(res.counts);
            if (res.meta) setMeta(res.meta);
        } catch (err) {
            if (!silent) notify(err.message || 'İletişim mesajları yüklenemedi.', 'error');
        } finally {
            if (!silent) setLoading(false);
        }
    }, [statusFilter, search, page, notify]);

    useEffect(() => {
        const key = `${statusFilter}:${search}`;
        if (prevFilterRef.current !== key) {
            prevFilterRef.current = key;
            if (page !== 1) {
                setPage(1);
                return;
            }
        }
        loadList();
    }, [statusFilter, search, page, setPage, loadList]);

    const openDetail = async (item) => {
        setLoadingDetail(true);
        setActiveMessage(item);
        setAdminNote(item.admin_note || '');
        try {
            const res = await api.get(`/admin/contact-messages/${item.id}`);
            if (res?.data) {
                setActiveMessage(res.data);
                setAdminNote(res.data.admin_note || '');
                setMessages((prev) => prev.map((m) => (m.id === res.data.id ? res.data : m)));
                if (item.status === 'unread' && res.data.status !== 'unread') {
                    setCounts((prev) => ({
                        ...prev,
                        unread: Math.max(0, prev.unread - 1),
                        read: prev.read + 1,
                    }));
                }
            }
        } catch (err) {
            notify(err.message || 'Mesaj detayı yüklenemedi.', 'error');
        } finally {
            setLoadingDetail(false);
        }
    };

    const handleUpdate = async (payload, successMsg) => {
        if (!activeMessage || !canManage || saving) return;
        setSaving(true);
        try {
            const res = await api.put(`/admin/contact-messages/${activeMessage.id}`, payload);
            if (res?.data) {
                setActiveMessage(res.data);
                setAdminNote(res.data.admin_note || '');
                await loadList({ silent: true });
            }
            notify(successMsg || 'Mesaj güncellendi.');
        } catch (err) {
            notify(err.message || 'Mesaj güncellenemedi.', 'error');
        } finally {
            setSaving(false);
        }
    };

    const handleDelete = async (id) => {
        if (!canDelete || deletingId) return;
        if (!window.confirm('Bu iletişim mesajını kalıcı olarak silmek istediğinize emin misiniz?')) {
            return;
        }
        setDeletingId(id);
        try {
            await api.delete(`/admin/contact-messages/${id}`);
            notify('İletişim mesajı silindi.');
            if (activeMessage?.id === id) {
                setActiveMessage(null);
            }
            await loadList({ silent: true });
        } catch (err) {
            notify(err.message || 'Mesaj silinemedi.', 'error');
        } finally {
            setDeletingId(null);
        }
    };

    return (
        <AdminLayout
            title="İletişim Mesajları"
            subtitle="Ziyaretçi iletişim formundan gelen mesajları görüntüleyin ve yönetin."
        >
            <div className="flex flex-col gap-5">
                {/* Filter & Search Bar */}
                <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-4 flex flex-col lg:flex-row items-stretch lg:items-center justify-between gap-3">
                    <div className="flex flex-wrap items-center gap-1.5">
                        {STATUS_TABS.map((tab) => {
                            const active = statusFilter === tab.key;
                            const count = counts[tab.key] ?? 0;
                            return (
                                <button
                                    key={tab.key}
                                    type="button"
                                    onClick={() => setStatusFilter(tab.key)}
                                    className={`px-3.5 py-2 rounded-[10px] text-[12.5px] font-medium border transition-colors cursor-pointer flex items-center gap-2 ${
                                        active
                                            ? 'bg-[#f5c518] text-[#0e1518] border-[#f5c518] font-bold'
                                            : 'bg-[#0e1518] text-[#959ca3] border-[#2a343c] hover:text-[#f9f8ff]'
                                    }`}
                                >
                                    <span>{tab.label}</span>
                                    <span
                                        className={`px-1.5 py-0.5 rounded-[6px] text-[11px] font-bold ${
                                            active ? 'bg-[#0e1518]/15 text-[#0e1518]' : 'bg-[#1f2830] text-[#959ca3]'
                                        }`}
                                    >
                                        {count}
                                    </span>
                                </button>
                            );
                        })}
                    </div>

                    <div className="relative w-full lg:w-[300px]">
                        <Search className="size-4 text-[#959ca3] absolute left-3.5 top-1/2 -translate-y-1/2 pointer-events-none" />
                        <input
                            type="text"
                            value={search}
                            onChange={(e) => setSearch(e.target.value)}
                            placeholder="İsim, e-posta, telefon veya mesaj ara..."
                            className="w-full rounded-[10px] bg-[#0e1518] border border-[#2a343c] focus:border-[#f5c518] outline-none pl-10 pr-3.5 py-2 text-[13px] text-[#f9f8ff] placeholder:text-[#959ca3]/60"
                        />
                    </div>
                </div>

                {/* Main Split View */}
                <div className="grid grid-cols-1 lg:grid-cols-12 gap-5 items-start">
                    {/* List Column */}
                    <div
                        className={`lg:col-span-5 flex flex-col gap-3 ${
                            activeMessage ? 'hidden lg:flex' : 'flex'
                        }`}
                    >
                        {loading ? (
                            <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-10 flex items-center justify-center text-[#959ca3] gap-2">
                                <Loader2 className="size-5 animate-spin text-[#f5c518]" />
                                <span>Mesajlar yükleniyor...</span>
                            </div>
                        ) : messages.length === 0 ? (
                            <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-10 flex flex-col items-center justify-center text-center gap-2 text-[#959ca3]">
                                <Inbox className="size-8 text-[#2a343c]" />
                                <p className="text-[14px] font-medium text-[#d5dbe0]">Henüz mesaj bulunmuyor</p>
                                <p className="text-[12.5px]">Seçili filtreye uygun iletişim mesajı yok.</p>
                            </div>
                        ) : (
                            <div className="flex flex-col gap-2.5">
                                {messages.map((item) => {
                                    const isSelected = activeMessage?.id === item.id;
                                    const badge = STATUS_BADGES[item.status] || STATUS_BADGES.read;
                                    const fullName = [item.first_name, item.last_name].filter(Boolean).join(' ');
                                    return (
                                        <button
                                            key={item.id}
                                            type="button"
                                            onClick={() => openDetail(item)}
                                            className={`w-full text-left bg-[#161e24] border rounded-[16px] p-4 transition-all cursor-pointer flex flex-col gap-2 ${
                                                isSelected
                                                    ? 'border-[#f5c518] bg-[#1a2329]'
                                                    : item.status === 'unread'
                                                    ? 'border-[#f5c518]/40 hover:border-[#f5c518]/70'
                                                    : 'border-[#2a343c] hover:border-[#39454f]'
                                            }`}
                                        >
                                            <div className="flex items-start justify-between gap-2">
                                                <div className="flex items-center gap-2 min-w-0">
                                                    {item.status === 'unread' ? (
                                                        <Mail className="size-4 text-[#f5c518] shrink-0" />
                                                    ) : (
                                                        <MailOpen className="size-4 text-[#959ca3] shrink-0" />
                                                    )}
                                                    <span className="font-semibold text-[14px] text-[#f9f8ff] truncate">
                                                        {fullName}
                                                    </span>
                                                </div>
                                                <span
                                                    className={`px-2 py-0.5 rounded-[6px] text-[10.5px] font-medium border shrink-0 ${badge.className}`}
                                                >
                                                    {badge.label}
                                                </span>
                                            </div>
                                            <div className="text-[12px] text-[#959ca3] truncate">{item.email}</div>
                                            <p className="text-[12.5px] text-[#d5dbe0]/85 line-clamp-2 leading-relaxed">
                                                {item.message}
                                            </p>
                                            <div className="flex items-center justify-between text-[11px] text-[#959ca3] pt-1">
                                                <span>{formatDate(item.created_at)}</span>
                                                {item.phone && <span>{item.phone}</span>}
                                            </div>
                                        </button>
                                    );
                                })}

                                <Pagination
                                    currentPage={meta.current_page}
                                    lastPage={meta.last_page}
                                    onPageChange={setPage}
                                />
                            </div>
                        )}
                    </div>

                    {/* Detail Column */}
                    <div
                        className={`lg:col-span-7 ${
                            activeMessage ? 'block' : 'hidden lg:block'
                        }`}
                    >
                        {!activeMessage ? (
                            <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-12 flex flex-col items-center justify-center text-center gap-2 text-[#959ca3]">
                                <MailOpen className="size-9 text-[#2a343c]" />
                                <p className="text-[14px] font-medium text-[#d5dbe0]">Bir mesaj seçin</p>
                                <p className="text-[12.5px]">Detaylarını görmek için soldaki listeden bir iletişim mesajına tıklayın.</p>
                            </div>
                        ) : (
                            <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-5 sm:p-6 flex flex-col gap-5">
                                <div className="flex flex-wrap items-start justify-between gap-3 border-b border-[#2a343c]/80 pb-4">
                                    <div className="flex items-start gap-3">
                                        <button
                                            type="button"
                                            onClick={() => setActiveMessage(null)}
                                            className="lg:hidden size-9 rounded-[10px] bg-[#1f2830] border border-[#2a343c] text-[#f9f8ff] flex items-center justify-center shrink-0"
                                            aria-label="Listeye dön"
                                        >
                                            <ArrowLeft className="size-4" />
                                        </button>
                                        <div>
                                            <h3 className="font-bold text-[18px] text-[#f9f8ff]">
                                                {[activeMessage.first_name, activeMessage.last_name].filter(Boolean).join(' ')}
                                            </h3>
                                            <div className="flex flex-wrap items-center gap-x-4 gap-y-1 text-[12.5px] text-[#959ca3] mt-1">
                                                <a
                                                    href={`mailto:${activeMessage.email}`}
                                                    className="inline-flex items-center gap-1.5 text-[#f5c518] hover:underline"
                                                >
                                                    <Mail className="size-3.5" />
                                                    <span>{activeMessage.email}</span>
                                                </a>
                                                {activeMessage.phone && (
                                                    <a
                                                        href={`tel:${activeMessage.phone}`}
                                                        className="inline-flex items-center gap-1.5 text-[#d5dbe0] hover:underline"
                                                    >
                                                        <Phone className="size-3.5 text-[#959ca3]" />
                                                        <span>{activeMessage.phone}</span>
                                                    </a>
                                                )}
                                            </div>
                                        </div>
                                    </div>

                                    <div className="flex flex-wrap items-center gap-2">
                                        {canManage && activeMessage.status !== 'unread' && (
                                            <button
                                                type="button"
                                                disabled={saving}
                                                onClick={() => handleUpdate({ status: 'unread' }, 'Okunmamış olarak işaretlendi.')}
                                                className="px-3 py-1.5 rounded-[10px] text-[12px] font-medium border border-[#2a343c] bg-[#1f2830] hover:bg-[#263038] text-[#f9f8ff] transition-colors cursor-pointer disabled:opacity-50"
                                            >
                                                Okunmadı Yap
                                            </button>
                                        )}
                                        {canManage && activeMessage.status !== 'archived' && (
                                            <button
                                                type="button"
                                                disabled={saving}
                                                onClick={() => handleUpdate({ status: 'archived' }, 'Mesaj arşivlendi.')}
                                                className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-[10px] text-[12px] font-medium border border-[#2a343c] bg-[#1f2830] hover:bg-[#263038] text-[#f9f8ff] transition-colors cursor-pointer disabled:opacity-50"
                                            >
                                                <Archive className="size-3.5" />
                                                <span>Arşivle</span>
                                            </button>
                                        )}
                                        {canDelete && (
                                            <button
                                                type="button"
                                                disabled={deletingId === activeMessage.id}
                                                onClick={() => handleDelete(activeMessage.id)}
                                                className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-[10px] text-[12px] font-medium border border-[#ef4444]/30 bg-[#ef4444]/10 hover:bg-[#ef4444]/20 text-[#fca5a5] transition-colors cursor-pointer disabled:opacity-50"
                                            >
                                                <Trash2 className="size-3.5" />
                                                <span>Sil</span>
                                            </button>
                                        )}
                                    </div>
                                </div>

                                {/* Meta Info */}
                                <div className="flex flex-wrap items-center gap-x-5 gap-y-2 text-[12px] text-[#959ca3]">
                                    <span className="inline-flex items-center gap-1.5">
                                        <Clock className="size-3.5" />
                                        Gönderim: {formatDate(activeMessage.created_at)}
                                    </span>
                                    {activeMessage.ip_address && (
                                        <span className="inline-flex items-center gap-1.5">
                                            <Globe className="size-3.5" />
                                            IP: {activeMessage.ip_address}
                                        </span>
                                    )}
                                    {activeMessage.read_at && (
                                        <span>
                                            Okunma: {formatDate(activeMessage.read_at)}
                                            {activeMessage.read_by_user?.name ? ` (${activeMessage.read_by_user.name})` : ''}
                                        </span>
                                    )}
                                </div>

                                {/* Message Body */}
                                <div className="bg-[#0e1518] border border-[#2a343c] rounded-[14px] p-4">
                                    {loadingDetail ? (
                                        <div className="flex items-center gap-2 text-[#959ca3] text-[13px]">
                                            <Loader2 className="size-4 animate-spin text-[#f5c518]" />
                                            <span>Yükleniyor...</span>
                                        </div>
                                    ) : (
                                        <p className="text-[13.5px] text-[#f9f8ff] leading-relaxed whitespace-pre-wrap break-words">
                                            {activeMessage.message}
                                        </p>
                                    )}
                                </div>

                                {/* Admin Note */}
                                <div className="flex flex-col gap-2 pt-1">
                                    <label className="text-[12.5px] font-semibold text-[#d5dbe0]">
                                        Yönetici Notu
                                    </label>
                                    <textarea
                                        rows={3}
                                        maxLength={2000}
                                        value={adminNote}
                                        onChange={(e) => setAdminNote(e.target.value)}
                                        disabled={!canManage || saving}
                                        placeholder="Bu mesajla ilgili iç not ekleyebilirsiniz..."
                                        className="w-full rounded-[12px] bg-[#0e1518] border border-[#2a343c] focus:border-[#f5c518] outline-none px-3.5 py-2.5 text-[13px] text-[#f9f8ff] placeholder:text-[#959ca3]/60 resize-y disabled:opacity-60"
                                    />
                                    {canManage && (
                                        <div className="flex justify-end">
                                            <button
                                                type="button"
                                                disabled={saving}
                                                onClick={() => handleUpdate({ admin_note: adminNote }, 'Yönetici notu kaydedildi.')}
                                                className="inline-flex items-center gap-2 px-4 py-2 rounded-[10px] text-[12.5px] font-bold bg-[#f5c518] hover:brightness-105 text-[#0e1518] transition-all cursor-pointer disabled:opacity-50"
                                            >
                                                {saving ? <Loader2 className="size-4 animate-spin" /> : <Save className="size-4" />}
                                                <span>Notu Kaydet</span>
                                            </button>
                                        </div>
                                    )}
                                </div>
                            </div>
                        )}
                    </div>
                </div>
            </div>
        </AdminLayout>
    );
}
