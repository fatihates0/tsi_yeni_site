import React, { useCallback, useEffect, useState } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import {
    Bell,
    Check,
    CheckCheck,
    Trash2,
    ExternalLink,
    Clock,
    Inbox,
} from 'lucide-react';
import { api } from '../lib/api';
import { useApp } from '../context/AppContext';

function formatDate(iso) {
    if (!iso) return '';
    return new Date(iso).toLocaleString('tr-TR', {
        day: 'numeric',
        month: 'short',
        year: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
    });
}

function emitNotificationsUpdated() {
    window.dispatchEvent(new Event('notifications:updated'));
}

export default function NotificationsPage() {
    const { user, authLoading, notify } = useApp();
    const navigate = useNavigate();

    const [items, setItems] = useState([]);
    const [meta, setMeta] = useState({ current_page: 1, last_page: 1, total: 0 });
    const [unreadCount, setUnreadCount] = useState(0);
    const [totalCount, setTotalCount] = useState(0);
    const [filter, setFilter] = useState('all'); // 'all' | 'unread'
    const [page, setPage] = useState(1);
    const [loading, setLoading] = useState(true);
    const [busyId, setBusyId] = useState(null);
    const [bulkBusy, setBulkBusy] = useState(false);
    const [confirmClearAll, setConfirmClearAll] = useState(false);

    const loadNotifications = useCallback(async (targetPage = page, targetFilter = filter) => {
        if (authLoading) return;
        if (!user?.id) {
            setItems([]);
            setLoading(false);
            return;
        }
        setLoading(true);
        try {
            const params = new URLSearchParams({
                per_page: '20',
                page: String(targetPage),
            });
            if (targetFilter === 'unread') {
                params.set('filter', 'unread');
            }
            const res = await api.get(`/notifications?${params.toString()}`);
            setItems(res.data || []);
            setMeta(res.meta || { current_page: 1, last_page: 1, total: 0 });
            setUnreadCount(Number(res.unread_count ?? 0));
            setTotalCount(Number(res.total_count ?? res.meta?.total ?? 0));
        } catch (err) {
            notify(err.message || 'Bildirimler yüklenemedi.', 'error');
        } finally {
            setLoading(false);
        }
    }, [authLoading, user?.id, page, filter, notify]);

    useEffect(() => {
        loadNotifications(page, filter);
    }, [loadNotifications, page, filter]);

    const handleMarkRead = async (id) => {
        setBusyId(id);
        try {
            await api.post(`/notifications/${id}/read`);
            emitNotificationsUpdated();
            await loadNotifications(page, filter);
        } catch (err) {
            notify(err.message || 'Bildirim okundu olarak işaretlenemedi.', 'error');
        } finally {
            setBusyId(null);
        }
    };

    const handleMarkAllRead = async () => {
        setBulkBusy(true);
        try {
            await api.post('/notifications/read-all');
            emitNotificationsUpdated();
            notify('Tüm bildirimler okundu olarak işaretlendi.');
            await loadNotifications(1, filter);
            setPage(1);
        } catch (err) {
            notify(err.message || 'İşlem başarısız.', 'error');
        } finally {
            setBulkBusy(false);
        }
    };

    const handleDeleteOne = async (id) => {
        setBusyId(id);
        try {
            await api.delete(`/notifications/${id}`);
            emitNotificationsUpdated();
            const nextPage = items.length === 1 && page > 1 ? page - 1 : page;
            if (nextPage !== page) setPage(nextPage);
            await loadNotifications(nextPage, filter);
        } catch (err) {
            notify(err.message || 'Bildirim silinemedi.', 'error');
        } finally {
            setBusyId(null);
        }
    };

    const handleClear = async (scope) => {
        setBulkBusy(true);
        try {
            const url = scope === 'read' ? '/notifications?scope=read' : '/notifications';
            const res = await api.delete(url);
            setConfirmClearAll(false);
            emitNotificationsUpdated();
            notify(res?.message || 'Bildirimler temizlendi.');
            setPage(1);
            await loadNotifications(1, filter);
        } catch (err) {
            notify(err.message || 'Bildirimler temizlenemedi.', 'error');
        } finally {
            setBulkBusy(false);
        }
    };

    const handleOpenNotification = async (item) => {
        const expired = item.data?.expires_at && Date.parse(item.data.expires_at) <= Date.now();
        if (!item.read_at) {
            api.post(`/notifications/${item.id}/read`)
                .then(() => {
                    emitNotificationsUpdated();
                    loadNotifications(page, filter);
                })
                .catch(() => {});
        }
        if (expired || !item.data?.url) return;

        const match = item.data.url.match(/^\/api\/season-archives\/([0-9a-f-]+)\/download$/i);
        if (match) {
            try {
                const statusRes = await api.get(`/season-archives/${match[1]}`);
                if (statusRes?.status && statusRes.status !== 'ready') {
                    notify('Bu paketlenmiş ZIP dosyası henüz indirmeye hazır değil.', 'error');
                    return;
                }
            } catch (err) {
                notify(err.message || 'Bu paketlenmiş ZIP dosyası süresi dolmuş veya silinmiş.', 'error');
                return;
            }
            window.location.assign(item.data.url);
            return;
        }

        if (item.data.url.startsWith('/api/')) {
            window.location.assign(item.data.url);
            return;
        }

        navigate(item.data.url);
    };

    if (authLoading) {
        return (
            <div className="max-w-5xl mx-auto px-4 sm:px-6 py-10 text-center text-[13px] text-[#959ca3]">
                Yükleniyor...
            </div>
        );
    }

    if (!user) {
        return (
            <div className="max-w-3xl mx-auto px-4 sm:px-6 py-14 text-center">
                <div className="bg-[#161e24] border border-[#2a343c] rounded-[22px] p-8 flex flex-col items-center gap-4">
                    <Bell className="size-10 text-[#f5c518]" />
                    <h1 className="text-[22px] font-bold text-[#f9f8ff]">Bildirimler</h1>
                    <p className="text-[14px] text-[#959ca3]">
                        Bildirimlerinizi görüntülemek ve yönetmek için giriş yapmalısınız.
                    </p>
                    <Link
                        to="/login"
                        className="mt-1 px-5 py-2.5 rounded-[12px] bg-[#f5c518] text-[#0e1518] text-[13px] font-semibold hover:brightness-105 transition"
                    >
                        Giriş Yap
                    </Link>
                </div>
            </div>
        );
    }

    const readCount = Math.max(0, totalCount - unreadCount);

    return (
        <div className="max-w-5xl mx-auto px-4 sm:px-6 py-8 sm:py-10 flex flex-col gap-6">
            {/* Header */}
            <div className="bg-[#161e24] border border-[#2a343c] rounded-[22px] p-5 sm:p-6 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
                <div className="flex items-start gap-3.5">
                    <div className="size-11 rounded-[14px] bg-[#f5c518]/15 text-[#f5c518] flex items-center justify-center shrink-0">
                        <Bell className="size-5" />
                    </div>
                    <div>
                        <h1 className="text-[20px] sm:text-[22px] font-bold text-[#f9f8ff] leading-tight">
                            Bildirimlerim
                        </h1>
                        <p className="text-[13px] text-[#959ca3] mt-1">
                            Toplam <span className="text-[#f9f8ff] font-medium">{totalCount}</span> bildirim
                            {unreadCount > 0 && (
                                <>
                                    {' '}•{' '}
                                    <span className="text-[#f5c518] font-medium">{unreadCount} okunmamış</span>
                                </>
                            )}
                        </p>
                    </div>
                </div>

                {/* Bulk actions */}
                <div className="flex flex-wrap items-center gap-2">
                    {unreadCount > 0 && (
                        <button
                            type="button"
                            disabled={bulkBusy}
                            onClick={handleMarkAllRead}
                            className="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-[12px] bg-[#1f2830] hover:bg-[#263038] border border-[#2a343c] text-[12px] font-medium text-[#f5c518] transition cursor-pointer disabled:opacity-50"
                        >
                            <CheckCheck className="size-4" />
                            Tümünü Okundu İşaretle
                        </button>
                    )}

                    {readCount > 0 && (
                        <button
                            type="button"
                            disabled={bulkBusy}
                            onClick={() => handleClear('read')}
                            className="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-[12px] bg-[#1f2830] hover:bg-[#263038] border border-[#2a343c] text-[12px] font-medium text-[#c7cdd3] transition cursor-pointer disabled:opacity-50"
                        >
                            <Trash2 className="size-3.5" />
                            Okunanları Temizle
                        </button>
                    )}

                    {totalCount > 0 && !confirmClearAll && (
                        <button
                            type="button"
                            disabled={bulkBusy}
                            onClick={() => setConfirmClearAll(true)}
                            className="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-[12px] bg-red-500/10 hover:bg-red-500/20 border border-red-500/25 text-[12px] font-medium text-red-400 transition cursor-pointer disabled:opacity-50"
                        >
                            <Trash2 className="size-3.5" />
                            Tümünü Temizle
                        </button>
                    )}

                    {confirmClearAll && (
                        <div className="inline-flex items-center gap-1.5 bg-red-500/10 border border-red-500/30 rounded-[12px] px-2.5 py-1.5">
                            <span className="text-[12px] text-red-300">Emin misiniz?</span>
                            <button
                                type="button"
                                disabled={bulkBusy}
                                onClick={() => handleClear('all')}
                                className="px-2.5 py-1 rounded-[8px] bg-red-500 text-white text-[11px] font-semibold hover:bg-red-600 cursor-pointer disabled:opacity-50"
                            >
                                Evet, Sil
                            </button>
                            <button
                                type="button"
                                disabled={bulkBusy}
                                onClick={() => setConfirmClearAll(false)}
                                className="px-2 py-1 rounded-[8px] bg-[#1f2830] text-[#c7cdd3] text-[11px] hover:bg-[#263038] cursor-pointer"
                            >
                                Vazgeç
                            </button>
                        </div>
                    )}
                </div>
            </div>

            {/* Filter tabs */}
            <div className="flex items-center gap-2">
                <button
                    type="button"
                    onClick={() => {
                        setFilter('all');
                        setPage(1);
                    }}
                    className={`px-4 py-2 rounded-[12px] text-[13px] font-medium transition cursor-pointer ${
                        filter === 'all'
                            ? 'bg-[#f5c518] text-[#0e1518]'
                            : 'bg-[#161e24] text-[#959ca3] border border-[#2a343c] hover:text-[#f9f8ff]'
                    }`}
                >
                    Tümü ({totalCount})
                </button>
                <button
                    type="button"
                    onClick={() => {
                        setFilter('unread');
                        setPage(1);
                    }}
                    className={`px-4 py-2 rounded-[12px] text-[13px] font-medium transition cursor-pointer ${
                        filter === 'unread'
                            ? 'bg-[#f5c518] text-[#0e1518]'
                            : 'bg-[#161e24] text-[#959ca3] border border-[#2a343c] hover:text-[#f9f8ff]'
                    }`}
                >
                    Okunmamış ({unreadCount})
                </button>
            </div>

            {/* List */}
            <div className="bg-[#161e24] border border-[#2a343c] rounded-[22px] overflow-hidden">
                {loading ? (
                    <div className="p-10 text-center text-[13px] text-[#959ca3]">
                        Bildirimler yükleniyor...
                    </div>
                ) : items.length === 0 ? (
                    <div className="p-12 text-center flex flex-col items-center gap-3">
                        <div className="size-12 rounded-[16px] bg-[#1f2830] text-[#959ca3] flex items-center justify-center">
                            <Inbox className="size-6" />
                        </div>
                        <p className="text-[15px] font-semibold text-[#f9f8ff]">
                            {filter === 'unread' ? 'Okunmamış bildiriminiz yok' : 'Henüz bildiriminiz yok'}
                        </p>
                        <p className="text-[13px] text-[#959ca3] max-w-md">
                            {filter === 'unread'
                                ? 'Tüm bildirimlerinizi okudunuz.'
                                : 'Sezon ZIP paketlemeleri, ses talepleri ve sistem güncellemeleri burada listelenir.'}
                        </p>
                    </div>
                ) : (
                    <div className="divide-y divide-[#2a343c]/70">
                        {items.map((item) => {
                            const isUnread = !item.read_at;
                            const expired = item.data?.expires_at && Date.parse(item.data.expires_at) <= Date.now();
                            const isBusy = busyId === item.id;

                            return (
                                <div
                                    key={item.id}
                                    className={`p-4 sm:p-5 flex flex-col sm:flex-row sm:items-center justify-between gap-3 transition-colors ${
                                        isUnread ? 'bg-[#1a242b]' : 'hover:bg-[#1a232a]/60'
                                    }`}
                                >
                                    <button
                                        type="button"
                                        onClick={() => handleOpenNotification(item)}
                                        className="flex items-start gap-3.5 text-left min-w-0 flex-1 cursor-pointer group"
                                    >
                                        <span
                                            className={`mt-1.5 size-2.5 rounded-full shrink-0 ${
                                                isUnread ? 'bg-[#f5c518]' : 'bg-[#2a343c]'
                                            }`}
                                        />
                                        <div className="min-w-0 flex-1">
                                            <div className="flex flex-wrap items-center gap-2">
                                                <span
                                                    className={`text-[14px] font-semibold group-hover:underline ${
                                                        isUnread ? 'text-[#f5c518]' : 'text-[#f9f8ff]'
                                                    }`}
                                                >
                                                    {item.data?.title || 'Bildirim'}
                                                </span>
                                                {expired && (
                                                    <span className="px-2 py-0.5 rounded-[6px] bg-red-500/15 text-red-400 text-[11px] font-medium">
                                                        Süresi Doldu
                                                    </span>
                                                )}
                                            </div>
                                            {item.data?.message && (
                                                <p className="text-[13px] text-[#959ca3] mt-1 break-words [overflow-wrap:anywhere]">
                                                    {item.data.message}
                                                </p>
                                            )}
                                            <div className="flex items-center gap-3 mt-2 text-[11px] text-[#7b848c]">
                                                <span className="inline-flex items-center gap-1">
                                                    <Clock className="size-3" />
                                                    {formatDate(item.created_at)}
                                                </span>
                                                {item.data?.url && !expired && (
                                                    <span className="inline-flex items-center gap-1 text-[#959ca3] group-hover:text-[#f5c518]">
                                                        <ExternalLink className="size-3" />
                                                        Aç
                                                    </span>
                                                )}
                                            </div>
                                        </div>
                                    </button>

                                    <div className="flex items-center gap-2 shrink-0 self-end sm:self-center">
                                        {isUnread && (
                                            <button
                                                type="button"
                                                disabled={isBusy}
                                                onClick={() => handleMarkRead(item.id)}
                                                title="Okundu işaretle"
                                                className="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-[10px] bg-[#1f2830] hover:bg-[#263038] border border-[#2a343c] text-[12px] text-[#f5c518] cursor-pointer disabled:opacity-50"
                                            >
                                                <Check className="size-3.5" />
                                                <span className="hidden md:inline">Okundu</span>
                                            </button>
                                        )}
                                        <button
                                            type="button"
                                            disabled={isBusy}
                                            onClick={() => handleDeleteOne(item.id)}
                                            title="Bildirimi sil"
                                            aria-label="Bildirimi sil"
                                            className="inline-flex items-center justify-center p-2 rounded-[10px] bg-[#1f2830] hover:bg-red-500/15 border border-[#2a343c] hover:border-red-500/30 text-[#959ca3] hover:text-red-400 transition cursor-pointer disabled:opacity-50"
                                        >
                                            <Trash2 className="size-4" />
                                        </button>
                                    </div>
                                </div>
                            );
                        })}
                    </div>
                )}
            </div>

            {/* Pagination */}
            {meta.last_page > 1 && (
                <div className="flex items-center justify-between gap-3">
                    <span className="text-[12px] text-[#959ca3]">
                        Sayfa {meta.current_page} / {meta.last_page}
                    </span>
                    <div className="flex items-center gap-2">
                        <button
                            type="button"
                            disabled={meta.current_page <= 1}
                            onClick={() => setPage((p) => Math.max(1, p - 1))}
                            className="px-3.5 py-1.5 rounded-[10px] bg-[#161e24] border border-[#2a343c] text-[12px] text-[#f9f8ff] hover:bg-[#1f2830] disabled:opacity-40 cursor-pointer"
                        >
                            Önceki
                        </button>
                        <button
                            type="button"
                            disabled={meta.current_page >= meta.last_page}
                            onClick={() => setPage((p) => Math.min(meta.last_page, p + 1))}
                            className="px-3.5 py-1.5 rounded-[10px] bg-[#161e24] border border-[#2a343c] text-[12px] text-[#f9f8ff] hover:bg-[#1f2830] disabled:opacity-40 cursor-pointer"
                        >
                            Sonraki
                        </button>
                    </div>
                </div>
            )}
        </div>
    );
}
