import React, { useEffect, useState } from 'react';
import { Bell, BellOff, Check, ListPlus, Plus, X } from 'lucide-react';
import { api } from '../lib/api';
import { useApp } from '../context/AppContext';

export default function MediaListPickerModal({ open, onClose, media, onSaved }) {
    const { notify } = useApp();
    const [lists, setLists] = useState([]);
    const [selectedIds, setSelectedIds] = useState([]);
    const [loading, setLoading] = useState(true);
    const [saving, setSaving] = useState(false);
    const [newName, setNewName] = useState('');
    const [creating, setCreating] = useState(false);

    useEffect(() => {
        if (!open || !media?.id) return;

        let active = true;
        setLoading(true);
        api.get(`/lists?media_item_id=${media.id}`)
            .then((res) => {
                if (!active) return;
                const rows = res.data || [];
                setLists(rows);
                setSelectedIds(rows.filter((l) => l.contains_media).map((l) => l.id));
            })
            .catch((err) => {
                if (active) notify(err.message || 'Listeler yüklenemedi.', 'error');
            })
            .finally(() => {
                if (active) setLoading(false);
            });

        return () => {
            active = false;
        };
    }, [open, media?.id, notify]);

    useEffect(() => {
        if (!open) return;
        const handleKey = (e) => {
            if (e.key === 'Escape') onClose();
        };
        window.addEventListener('keydown', handleKey);
        return () => window.removeEventListener('keydown', handleKey);
    }, [open, onClose]);

    if (!open || !media) return null;

    const toggleList = (id) => {
        setSelectedIds((prev) =>
            prev.includes(id) ? prev.filter((item) => item !== id) : [...prev, id],
        );
    };

    const handleCreateList = async (e) => {
        e.preventDefault();
        const trimmed = newName.trim();
        if (!trimmed) {
            notify('Lütfen bir liste adı girin.', 'error');
            return;
        }
        setCreating(true);
        try {
            const res = await api.post('/lists', {
                name: trimmed,
                media_item_id: media.id,
            });
            const created = res.data;
            setLists((prev) => [...prev, created]);
            setSelectedIds((prev) => (prev.includes(created.id) ? prev : [...prev, created.id]));
            setNewName('');
            notify('Liste oluşturuldu ve içerik eklendi.');
            onSaved?.(selectedIds.length + 1);
        } catch (err) {
            notify(err.message || 'Liste oluşturulamadı.', 'error');
        } finally {
            setCreating(false);
        }
    };

    const handleSave = async () => {
        setSaving(true);
        try {
            const res = await api.put(`/media/${media.id}/lists`, {
                list_ids: selectedIds,
            });
            notify(res.message || 'Liste tercihleriniz güncellendi.');
            onSaved?.(selectedIds.length);
            onClose();
        } catch (err) {
            notify(err.message || 'Listeler güncellenemedi.', 'error');
        } finally {
            setSaving(false);
        }
    };

    return (
        <div
            className="fixed inset-0 z-50 flex items-center justify-center bg-black/70 backdrop-blur-sm p-4"
            onClick={onClose}
        >
            <div
                className="bg-[#161e24] border border-[#2a343c] rounded-[20px] w-full max-w-[460px] shadow-2xl overflow-hidden flex flex-col max-h-[90vh]"
                onClick={(e) => e.stopPropagation()}
            >
                {/* Header */}
                <div className="flex items-center justify-between gap-3 px-5 py-4 border-b border-[#2a343c]">
                    <div className="flex items-center gap-2.5 min-w-0">
                        <div className="size-9 rounded-[12px] bg-[#f5c518]/15 text-[#f5c518] flex items-center justify-center shrink-0">
                            <ListPlus className="size-4" />
                        </div>
                        <div className="min-w-0">
                            <h3 className="text-[15px] font-bold text-[#f9f8ff] truncate">Listeye Ekle</h3>
                            <p className="text-[12px] text-[#959ca3] truncate">{media.title}</p>
                        </div>
                    </div>
                    <button
                        type="button"
                        onClick={onClose}
                        className="size-8 rounded-[10px] bg-[#1f2830] hover:bg-[#263038] text-[#959ca3] hover:text-[#f9f8ff] flex items-center justify-center cursor-pointer transition-colors"
                        aria-label="Kapat"
                    >
                        <X className="size-4" />
                    </button>
                </div>

                {/* Body */}
                <div className="p-5 flex flex-col gap-4 overflow-y-auto">
                    {/* Quick create */}
                    <form onSubmit={handleCreateList} className="flex gap-2">
                        <input
                            type="text"
                            value={newName}
                            onChange={(e) => setNewName(e.target.value)}
                            maxLength={100}
                            placeholder="Yeni liste adı (örn: Takip Ettiklerim)"
                            className="flex-1 min-w-0 bg-[#0e1518] border border-[#2a343c] focus:border-[#f5c518] rounded-[12px] px-3.5 py-2.5 text-[13px] text-[#f9f8ff] placeholder-[#7b848c] outline-none transition-colors"
                        />
                        <button
                            type="submit"
                            disabled={creating || !newName.trim()}
                            className="inline-flex items-center gap-1.5 px-3.5 py-2.5 rounded-[12px] bg-[#f5c518] hover:bg-[#ffd54a] disabled:opacity-50 text-[#0e1518] font-semibold text-[13px] cursor-pointer transition-colors shrink-0"
                        >
                            <Plus className="size-4" />
                            <span>Oluştur</span>
                        </button>
                    </form>

                    {/* Existing lists */}
                    {loading ? (
                        <div className="py-8 text-center text-[13px] text-[#959ca3]">
                            Listeleriniz yükleniyor...
                        </div>
                    ) : lists.length === 0 ? (
                        <div className="py-8 px-4 text-center bg-[#0e1518]/60 border border-[#2a343c] rounded-[14px]">
                            <p className="text-[13px] text-[#d1d5db] font-medium">Henüz hiç listeniz yok.</p>
                            <p className="text-[12px] text-[#959ca3] mt-1">
                                Yukarıdan bir liste adı yazarak ilk listenizi oluşturabilirsiniz.
                            </p>
                        </div>
                    ) : (
                        <div className="flex flex-col gap-2">
                            {lists.map((list) => {
                                const checked = selectedIds.includes(list.id);
                                return (
                                    <button
                                        key={list.id}
                                        type="button"
                                        onClick={() => toggleList(list.id)}
                                        className={`w-full flex items-center justify-between gap-3 px-3.5 py-3 rounded-[14px] border text-left cursor-pointer transition-colors ${
                                            checked
                                                ? 'bg-[#f5c518]/10 border-[#f5c518]/50'
                                                : 'bg-[#0e1518]/60 border-[#2a343c] hover:bg-[#1f2830]/60'
                                        }`}
                                    >
                                        <div className="flex items-center gap-3 min-w-0">
                                            <span
                                                className={`size-5 rounded-[6px] flex items-center justify-center border shrink-0 transition-colors ${
                                                    checked
                                                        ? 'bg-[#f5c518] border-[#f5c518] text-[#0e1518]'
                                                        : 'border-[#3a4650] bg-[#161e24]'
                                                }`}
                                            >
                                                {checked && <Check className="size-3.5 stroke-[3]" />}
                                            </span>
                                            <div className="min-w-0">
                                                <div className="text-[13px] font-semibold text-[#f9f8ff] truncate">
                                                    {list.name}
                                                </div>
                                                <div className="text-[11px] text-[#959ca3]">
                                                    {list.items_count} içerik
                                                </div>
                                            </div>
                                        </div>
                                        <span
                                            className={`shrink-0 inline-flex items-center gap-1 text-[11px] px-2 py-0.5 rounded-[8px] ${
                                                list.notifications_enabled
                                                    ? 'bg-emerald-500/15 text-emerald-300'
                                                    : 'bg-[#1f2830] text-[#7b848c]'
                                            }`}
                                            title={list.notifications_enabled ? 'Yeni ses bildirimleri açık' : 'Bildirimler kapalı'}
                                        >
                                            {list.notifications_enabled ? (
                                                <Bell className="size-3" />
                                            ) : (
                                                <BellOff className="size-3" />
                                            )}
                                        </span>
                                    </button>
                                );
                            })}
                        </div>
                    )}
                </div>

                {/* Footer */}
                <div className="flex items-center justify-end gap-2.5 px-5 py-3.5 border-t border-[#2a343c] bg-[#12191e]">
                    <button
                        type="button"
                        onClick={onClose}
                        className="px-4 py-2 rounded-[12px] bg-[#1f2830] hover:bg-[#263038] text-[#d1d5db] text-[13px] font-medium cursor-pointer transition-colors"
                    >
                        İptal
                    </button>
                    <button
                        type="button"
                        onClick={handleSave}
                        disabled={saving || loading}
                        className="px-5 py-2 rounded-[12px] bg-[#f5c518] hover:bg-[#ffd54a] disabled:opacity-50 text-[#0e1518] text-[13px] font-semibold cursor-pointer transition-colors"
                    >
                        {saving ? 'Kaydediliyor...' : 'Kaydet'}
                    </button>
                </div>
            </div>
        </div>
    );
}
