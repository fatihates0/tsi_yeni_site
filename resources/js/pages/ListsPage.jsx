import React, { useCallback, useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import {
    Bell,
    BellOff,
    Check,
    Edit3,
    Film,
    ListChecks,
    Plus,
    Trash2,
    Volume2,
    X,
} from 'lucide-react';
import AudioPackCard from '../components/AudioPackCard';
import { api } from '../lib/api';
import { useApp } from '../context/AppContext';

export default function ListsPage() {
    const { user, authLoading, notify } = useApp();

    const [lists, setLists] = useState([]);
    const [activeListId, setActiveListId] = useState(null);
    const [activeList, setActiveList] = useState(null);
    const [items, setItems] = useState([]);
    const [typeFilter, setTypeFilter] = useState('all');

    const [loadingLists, setLoadingLists] = useState(true);
    const [loadingItems, setLoadingItems] = useState(false);

    const [showCreateForm, setShowCreateForm] = useState(false);
    const [newListName, setNewListName] = useState('');
    const [creating, setCreating] = useState(false);

    const [editingName, setEditingName] = useState(false);
    const [renameValue, setRenameValue] = useState('');
    const [savingEdit, setSavingEdit] = useState(false);

    const [confirmDeleteId, setConfirmDeleteId] = useState(null);
    const [deleting, setDeleting] = useState(false);
    const [removingMediaId, setRemovingMediaId] = useState(null);

    const fetchLists = useCallback(async (preferredId = null) => {
        if (authLoading) return;
        if (!user?.id) {
            setLists([]);
            setLoadingLists(false);
            return;
        }
        setLoadingLists(true);
        try {
            const res = await api.get('/lists');
            const rows = res.data || [];
            setLists(rows);
            setActiveListId((prev) => {
                if (preferredId && rows.some((l) => l.id === preferredId)) return preferredId;
                if (prev && rows.some((l) => l.id === prev)) return prev;
                return rows[0]?.id ?? null;
            });
        } catch (err) {
            notify(err.message || 'Listeler yüklenemedi.', 'error');
        } finally {
            setLoadingLists(false);
        }
    }, [authLoading, user?.id, notify]);

    const fetchListDetail = useCallback(async (listId) => {
        if (!listId || !user?.id) {
            setActiveList(null);
            setItems([]);
            return;
        }
        setLoadingItems(true);
        try {
            const res = await api.get(`/lists/${listId}`);
            setActiveList(res.data || null);
            setItems(res.items || []);
            setRenameValue(res.data?.name || '');
            setEditingName(false);
            setConfirmDeleteId(null);
        } catch (err) {
            notify(err.message || 'Liste içeriği yüklenemedi.', 'error');
        } finally {
            setLoadingItems(false);
        }
    }, [user?.id, notify]);

    useEffect(() => {
        fetchLists();
    }, [fetchLists]);

    useEffect(() => {
        if (activeListId) {
            fetchListDetail(activeListId);
        } else {
            setActiveList(null);
            setItems([]);
        }
    }, [activeListId, fetchListDetail]);

    const handleCreateList = async (e) => {
        e.preventDefault();
        const trimmed = newListName.trim();
        if (!trimmed) {
            notify('Lütfen bir liste adı girin.', 'error');
            return;
        }
        setCreating(true);
        try {
            const res = await api.post('/lists', { name: trimmed });
            setNewListName('');
            setShowCreateForm(false);
            notify(res.message || 'Liste oluşturuldu.');
            await fetchLists(res.data?.id);
        } catch (err) {
            notify(err.message || 'Liste oluşturulamadı.', 'error');
        } finally {
            setCreating(false);
        }
    };

    const handleRenameSubmit = async (e) => {
        e.preventDefault();
        if (!activeList) return;
        const trimmed = renameValue.trim();
        if (!trimmed) {
            notify('Liste adı boş olamaz.', 'error');
            return;
        }
        setSavingEdit(true);
        try {
            const res = await api.put(`/lists/${activeList.id}`, { name: trimmed });
            setActiveList(res.data);
            setLists((prev) => prev.map((l) => (l.id === res.data.id ? res.data : l)));
            setEditingName(false);
            notify('Liste adı güncellendi.');
        } catch (err) {
            notify(err.message || 'Liste adı güncellenemedi.', 'error');
        } finally {
            setSavingEdit(false);
        }
    };

    const handleToggleNotifications = async (list) => {
        try {
            const res = await api.put(`/lists/${list.id}`, {
                notifications_enabled: !list.notifications_enabled,
            });
            setLists((prev) => prev.map((l) => (l.id === res.data.id ? res.data : l)));
            if (activeList?.id === res.data.id) {
                setActiveList(res.data);
            }
            notify(
                res.data.notifications_enabled
                    ? 'Bu liste için ses bildirimleri açıldı.'
                    : 'Bu liste için ses bildirimleri kapatıldı.',
            );
        } catch (err) {
            notify(err.message || 'Bildirim ayarı güncellenemedi.', 'error');
        }
    };

    const handleDeleteList = async (id) => {
        setDeleting(true);
        try {
            await api.delete(`/lists/${id}`);
            notify('Liste silindi.');
            setConfirmDeleteId(null);
            await fetchLists();
        } catch (err) {
            notify(err.message || 'Liste silinemedi.', 'error');
        } finally {
            setDeleting(false);
        }
    };

    const handleRemoveItem = async (mediaId) => {
        if (!activeList) return;
        setRemovingMediaId(mediaId);
        try {
            await api.delete(`/lists/${activeList.id}/items/${mediaId}`);
            setItems((prev) => prev.filter((item) => item.id !== mediaId));
            setLists((prev) =>
                prev.map((l) =>
                    l.id === activeList.id
                        ? { ...l, items_count: Math.max(0, (l.items_count || 0) - 1) }
                        : l,
                ),
            );
            notify('İçerik listeden çıkarıldı.');
        } catch (err) {
            notify(err.message || 'İçerik çıkarılamadı.', 'error');
        } finally {
            setRemovingMediaId(null);
        }
    };

    if (!authLoading && !user) {
        return (
            <div className="bg-[#161e24] border border-[#2a343c] rounded-[20px] p-10 text-center flex flex-col items-center gap-4">
                <div className="size-12 rounded-[16px] bg-[#1f2830] text-[#f5c518] flex items-center justify-center">
                    <ListChecks className="size-6" />
                </div>
                <h1 className="text-[20px] font-bold text-[#f9f8ff]">Kişisel İçerik Listelerim</h1>
                <p className="text-[13px] text-[#959ca3] max-w-md">
                    Kendi izleme ve takip listelerinizi oluşturmak, yeni ses dosyalarından haberdar olmak için giriş yapın.
                </p>
                <Link
                    to="/login"
                    className="px-5 py-2.5 rounded-[12px] bg-[#f5c518] hover:bg-[#ffd54a] text-[#0e1518] font-semibold text-[13px] transition-colors"
                >
                    Giriş Yap
                </Link>
            </div>
        );
    }

    const filteredItems = items.filter((item) => {
        if (typeFilter === 'movie') return item.type === 'movie';
        if (typeFilter === 'series') return item.type === 'series';
        return true;
    });

    return (
        <div className="flex flex-col gap-[22px] w-full">
            {/* Page Header */}
            <div className="flex flex-wrap items-center justify-between gap-3">
                <div className="flex items-center gap-3 flex-wrap">
                    <h1 className="font-bold text-[#f9f8ff] text-[20px] sm:text-[26px]">Listelerim</h1>
                    <div className="bg-[#1f2830] px-[12px] py-[4px] rounded-[12px]">
                        <span className="font-semibold text-[#f5c518] text-[13px]">{lists.length} liste</span>
                    </div>
                </div>
                <button
                    type="button"
                    onClick={() => setShowCreateForm((v) => !v)}
                    className="inline-flex items-center gap-2 px-4 py-2.5 rounded-[12px] bg-[#f5c518] hover:bg-[#ffd54a] text-[#0e1518] font-semibold text-[13px] cursor-pointer transition-colors"
                >
                    <Plus className="size-4" />
                    <span>Yeni Liste Oluştur</span>
                </button>
            </div>

            {/* Create List Inline Panel */}
            {showCreateForm && (
                <form
                    onSubmit={handleCreateList}
                    className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-4 flex flex-col sm:flex-row gap-3 items-stretch sm:items-center"
                >
                    <input
                        type="text"
                        value={newListName}
                        onChange={(e) => setNewListName(e.target.value)}
                        maxLength={100}
                        autoFocus
                        placeholder="Örn: Takip Ettiğim Diziler, Yılbaşında İzleyeceğim Filmler..."
                        className="flex-1 bg-[#0e1518] border border-[#2a343c] focus:border-[#f5c518] rounded-[12px] px-4 py-2.5 text-[13px] text-[#f9f8ff] placeholder-[#7b848c] outline-none transition-colors"
                    />
                    <div className="flex gap-2">
                        <button
                            type="submit"
                            disabled={creating || !newListName.trim()}
                            className="px-4 py-2.5 rounded-[12px] bg-[#f5c518] hover:bg-[#ffd54a] disabled:opacity-50 text-[#0e1518] font-semibold text-[13px] cursor-pointer transition-colors"
                        >
                            {creating ? 'Oluşturuluyor...' : 'Oluştur'}
                        </button>
                        <button
                            type="button"
                            onClick={() => {
                                setShowCreateForm(false);
                                setNewListName('');
                            }}
                            className="px-3.5 py-2.5 rounded-[12px] bg-[#1f2830] hover:bg-[#263038] text-[#d1d5db] text-[13px] cursor-pointer transition-colors"
                        >
                            Vazgeç
                        </button>
                    </div>
                </form>
            )}

            {/* Main Content */}
            {loadingLists ? (
                <div className="grid grid-cols-1 lg:grid-cols-[280px_1fr] gap-5">
                    <div className="h-64 rounded-[18px] bg-[#161e24] animate-pulse" />
                    <div className="h-64 rounded-[18px] bg-[#161e24] animate-pulse" />
                </div>
            ) : lists.length === 0 ? (
                <div className="bg-[#161e24] border border-[#2a343c] rounded-[20px] p-10 text-center flex flex-col items-center gap-3">
                    <div className="size-12 rounded-[16px] bg-[#1f2830] text-[#959ca3] flex items-center justify-center">
                        <ListChecks className="size-6" />
                    </div>
                    <p className="text-[16px] font-semibold text-[#f9f8ff]">Henüz kişisel listeniz bulunmuyor</p>
                    <p className="text-[13px] text-[#959ca3] max-w-lg">
                        Film ve dizileri kategorize etmek için kendi listelerinizi oluşturun. Listelerinize eklediğiniz içeriklere yeni ses dosyası eklendiğinde otomatik bildirim alırsınız.
                    </p>
                    <button
                        type="button"
                        onClick={() => setShowCreateForm(true)}
                        className="mt-2 inline-flex items-center gap-2 px-4 py-2.5 rounded-[12px] bg-[#f5c518] hover:bg-[#ffd54a] text-[#0e1518] font-semibold text-[13px] cursor-pointer transition-colors"
                    >
                        <Plus className="size-4" />
                        <span>İlk Listemi Oluştur</span>
                    </button>
                </div>
            ) : (
                <div className="grid grid-cols-1 lg:grid-cols-[290px_1fr] gap-5 items-start">
                    {/* Sidebar: List Selector */}
                    <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-3 flex flex-col gap-1.5">
                        <div className="px-2 py-1 text-[11px] font-semibold uppercase tracking-wider text-[#7b848c]">
                            Listeleriniz
                        </div>
                        {lists.map((list) => {
                            const selected = list.id === activeListId;
                            return (
                                <button
                                    key={list.id}
                                    type="button"
                                    onClick={() => setActiveListId(list.id)}
                                    className={`w-full flex items-center justify-between gap-2.5 px-3 py-2.5 rounded-[12px] text-left cursor-pointer transition-colors ${
                                        selected
                                            ? 'bg-[#f5c518] text-[#0e1518]'
                                            : 'text-[#f9f8ff] hover:bg-[#1f2830]'
                                    }`}
                                >
                                    <div className="min-w-0 flex-1">
                                        <div className="text-[13px] font-semibold truncate">{list.name}</div>
                                        <div className={`text-[11px] flex items-center gap-1.5 ${selected ? 'text-[#0e1518]/75' : 'text-[#959ca3]'}`}>
                                            <span>{list.items_count} içerik</span>
                                            {list.new_audio_count > 0 && (
                                                <span
                                                    className={`inline-flex items-center gap-1 px-1.5 py-0.5 rounded-[6px] text-[10px] font-bold ${
                                                        selected
                                                            ? 'bg-[#0e1518]/15 text-[#0e1518]'
                                                            : 'bg-emerald-500/20 text-emerald-300'
                                                    }`}
                                                >
                                                    <Volume2 className="size-2.5" />
                                                    {list.new_audio_count} yeni ses
                                                </span>
                                            )}
                                        </div>
                                    </div>
                                    <span
                                        className={`shrink-0 ${
                                            selected
                                                ? 'text-[#0e1518]/80'
                                                : list.notifications_enabled
                                                    ? 'text-emerald-400'
                                                    : 'text-[#7b848c]'
                                        }`}
                                        title={list.notifications_enabled ? 'Bildirimler açık' : 'Bildirimler kapalı'}
                                    >
                                        {list.notifications_enabled ? (
                                            <Bell className="size-3.5" />
                                        ) : (
                                            <BellOff className="size-3.5" />
                                        )}
                                    </span>
                                </button>
                            );
                        })}
                    </div>

                    {/* Right Panel: Active List Details & Items */}
                    {activeList && (
                        <div className="flex flex-col gap-4 min-w-0">
                            <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-4 sm:p-5 flex flex-col gap-4">
                                <div className="flex flex-wrap items-center justify-between gap-3">
                                    {editingName ? (
                                        <form onSubmit={handleRenameSubmit} className="flex items-center gap-2 flex-1 min-w-[220px]">
                                            <input
                                                type="text"
                                                value={renameValue}
                                                onChange={(e) => setRenameValue(e.target.value)}
                                                maxLength={100}
                                                autoFocus
                                                className="flex-1 bg-[#0e1518] border border-[#f5c518] rounded-[10px] px-3 py-1.5 text-[15px] font-semibold text-[#f9f8ff] outline-none"
                                            />
                                            <button
                                                type="submit"
                                                disabled={savingEdit}
                                                className="p-2 rounded-[10px] bg-[#f5c518] text-[#0e1518] cursor-pointer"
                                                title="Kaydet"
                                            >
                                                <Check className="size-4" />
                                            </button>
                                            <button
                                                type="button"
                                                onClick={() => {
                                                    setEditingName(false);
                                                    setRenameValue(activeList.name);
                                                }}
                                                className="p-2 rounded-[10px] bg-[#1f2830] text-[#d1d5db] cursor-pointer"
                                                title="Vazgeç"
                                            >
                                                <X className="size-4" />
                                            </button>
                                        </form>
                                    ) : (
                                        <div className="flex items-center gap-2.5 min-w-0">
                                            <h2 className="text-[18px] sm:text-[20px] font-bold text-[#f9f8ff] truncate">
                                                {activeList.name}
                                            </h2>
                                            <button
                                                type="button"
                                                onClick={() => setEditingName(true)}
                                                className="p-1.5 rounded-[8px] bg-[#1f2830] hover:bg-[#263038] text-[#959ca3] hover:text-[#f9f8ff] cursor-pointer transition-colors"
                                                title="Liste adını değiştir"
                                            >
                                                <Edit3 className="size-3.5" />
                                            </button>
                                        </div>
                                    )}

                                    <div className="flex items-center gap-2 flex-wrap">
                                        <button
                                            type="button"
                                            onClick={() => handleToggleNotifications(activeList)}
                                            className={`inline-flex items-center gap-1.5 px-3 py-2 rounded-[12px] text-[12px] font-semibold cursor-pointer transition-colors ${
                                                activeList.notifications_enabled
                                                    ? 'bg-emerald-500/15 text-emerald-300 border border-emerald-500/30 hover:bg-emerald-500/25'
                                                    : 'bg-[#1f2830] text-[#959ca3] border border-[#2a343c] hover:text-[#f9f8ff]'
                                            }`}
                                        >
                                            {activeList.notifications_enabled ? (
                                                <>
                                                    <Bell className="size-3.5" />
                                                    <span>Bildirimler Açık</span>
                                                </>
                                            ) : (
                                                <>
                                                    <BellOff className="size-3.5" />
                                                    <span>Bildirimler Kapalı</span>
                                                </>
                                            )}
                                        </button>

                                        {confirmDeleteId === activeList.id ? (
                                            <div className="inline-flex items-center gap-1.5 bg-red-500/10 border border-red-500/30 rounded-[12px] px-2.5 py-1.5">
                                                <span className="text-[12px] text-red-300">Silinsin mi?</span>
                                                <button
                                                    type="button"
                                                    disabled={deleting}
                                                    onClick={() => handleDeleteList(activeList.id)}
                                                    className="px-2.5 py-1 rounded-[8px] bg-red-500 text-white text-[11px] font-semibold hover:bg-red-600 cursor-pointer disabled:opacity-50"
                                                >
                                                    Evet
                                                </button>
                                                <button
                                                    type="button"
                                                    onClick={() => setConfirmDeleteId(null)}
                                                    className="px-2 py-1 rounded-[8px] bg-[#1f2830] text-[#c7cdd3] text-[11px] cursor-pointer"
                                                >
                                                    İptal
                                                </button>
                                            </div>
                                        ) : (
                                            <button
                                                type="button"
                                                onClick={() => setConfirmDeleteId(activeList.id)}
                                                className="inline-flex items-center gap-1.5 px-3 py-2 rounded-[12px] bg-[#1f2830] hover:bg-red-500/20 text-[#959ca3] hover:text-red-300 text-[12px] font-medium cursor-pointer transition-colors"
                                                title="Listeyi sil"
                                            >
                                                <Trash2 className="size-3.5" />
                                                <span className="hidden sm:inline">Listeyi Sil</span>
                                            </button>
                                        )}
                                    </div>
                                </div>

                                {/* Filter Tabs */}
                                <div className="flex items-center justify-between flex-wrap gap-2 pt-1 border-t border-[#2a343c]/60">
                                    <div className="flex items-center gap-2">
                                        {[
                                            { id: 'all', label: `Tümü (${items.length})` },
                                            { id: 'movie', label: `Filmler (${items.filter((i) => i.type === 'movie').length})` },
                                            { id: 'series', label: `Diziler (${items.filter((i) => i.type === 'series').length})` },
                                        ].map((tab) => (
                                            <button
                                                key={tab.id}
                                                type="button"
                                                onClick={() => setTypeFilter(tab.id)}
                                                className={`px-3.5 py-1.5 rounded-[10px] text-[12px] font-semibold cursor-pointer transition-colors ${
                                                    typeFilter === tab.id
                                                        ? 'bg-[#f9f8ff] text-[#0e1518]'
                                                        : 'bg-[#1f2830] text-[#d1d5db] hover:bg-[#263038]'
                                                }`}
                                            >
                                                {tab.label}
                                            </button>
                                        ))}
                                    </div>
                                </div>
                            </div>

                            {/* Items Grid */}
                            {loadingItems ? (
                                <div className="grid grid-cols-2 sm:grid-cols-3 md:grid-cols-4 xl:grid-cols-5 gap-3 sm:gap-4">
                                    {Array.from({ length: 4 }).map((_, i) => (
                                        <div key={i} className="aspect-[188/300] rounded-[16px] bg-[#161e24] animate-pulse" />
                                    ))}
                                </div>
                            ) : filteredItems.length === 0 ? (
                                <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-10 text-center flex flex-col items-center gap-2.5">
                                    <Film className="size-8 text-[#7b848c]" />
                                    <p className="text-[14px] font-semibold text-[#f9f8ff]">
                                        {items.length === 0 ? 'Bu listede henüz içerik yok' : 'Bu filtrede içerik bulunamadı'}
                                    </p>
                                    <p className="text-[12px] text-[#959ca3] max-w-md">
                                        Film veya dizi detay sayfalarındaki “Listeye Ekle” butonunu kullanarak içerikleri bu listeye ekleyebilirsiniz.
                                    </p>
                                </div>
                            ) : (
                                <div className="grid grid-cols-2 sm:grid-cols-3 md:grid-cols-4 xl:grid-cols-5 gap-3 sm:gap-4">
                                    {filteredItems.map((item) => (
                                        <div key={item.id} className="relative group">
                                            <AudioPackCard item={item} />
                                            {item.unread_new_tracks_count > 0 && (
                                                <div
                                                    className="pointer-events-none absolute top-2.5 left-2.5 z-20 inline-flex items-center gap-1.5 px-2.5 py-1 rounded-[9px] bg-emerald-500 text-[#0e1518] text-[11px] font-bold shadow-lg"
                                                    title={`${item.unread_new_tracks_count} yeni ses dosyası eklendi`}
                                                >
                                                    <Volume2 className="size-3 shrink-0" />
                                                    <span>+{item.unread_new_tracks_count} Yeni Ses</span>
                                                </div>
                                            )}
                                            <button
                                                type="button"
                                                disabled={removingMediaId === item.id}
                                                onClick={() => handleRemoveItem(item.id)}
                                                className="absolute top-2.5 right-2.5 z-20 size-7 rounded-[9px] bg-black/75 hover:bg-red-600 text-white flex items-center justify-center opacity-100 sm:opacity-0 sm:group-hover:opacity-100 transition-all cursor-pointer disabled:opacity-50"
                                                title="Listeden çıkar"
                                                aria-label="Listeden çıkar"
                                            >
                                                <X className="size-3.5" />
                                            </button>
                                        </div>
                                    ))}
                                </div>
                            )}
                        </div>
                    )}
                </div>
            )}
        </div>
    );
}
