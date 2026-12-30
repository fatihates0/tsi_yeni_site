import React, { useEffect, useState } from 'react';
import { CalendarClock, Plus, Pencil, Trash2, X, Upload, DownloadCloud, Loader2, CheckCircle, GripVertical } from 'lucide-react';
import AdminLayout from './AdminLayout';
import { api } from '../../lib/api';
import { useApp } from '../../context/AppContext';
import { usePermission } from '../../hooks/usePermission';
import { useEscapeKey } from '../../hooks/useEscapeKey';

const STAGE_OPTIONS = [
    'Sıraya Alındı',
    'Senkron Yapılıyor',
    'İşleniyor',
    'Yakında Yayında',
];

const EMPTY_FORM = {
    title: '',
    type: 'movie',
    release_year: '',
    duration_text: '',
    runtime_minutes: '',
    genres: [],
    imdb_rating: '',
    imdb_id: '',
    director_or_creators: '',
    writers: '',
    cast_list: [],
    release_badge: 'Sıraya Alındı',
    poster_url: '',
    backdrop_url: '',
    description: '',
    is_featured: false,
    status: 'coming_soon',
};

export default function AdminComingSoonPage() {
    const { notify } = useApp();
    const { hasPermission } = usePermission();
    const canManage = hasPermission('coming_soon.manage');
    const [items, setItems] = useState([]);
    const [search, setSearch] = useState('');
    const [loading, setLoading] = useState(false);
    const [modalOpen, setModalOpen] = useState(false);
    useEscapeKey(modalOpen, () => setModalOpen(false));
    const [editingId, setEditingId] = useState(null);
    const [form, setForm] = useState(EMPTY_FORM);
    const [imdbInput, setImdbInput] = useState('');
    const [fetchingImdb, setFetchingImdb] = useState(false);
    const [uploadingPoster, setUploadingPoster] = useState(false);
    const [saving, setSaving] = useState(false);
    const [dragId, setDragId] = useState(null);
    const [dragOverId, setDragOverId] = useState(null);
    const [dragHandleId, setDragHandleId] = useState(null);
    const [customStage, setCustomStage] = useState(false);

    const canReorder = !search.trim() && canManage;

    const handleDrop = async (targetId) => {
        if (!canReorder || dragId === null || dragId === targetId) {
            setDragId(null);
            setDragOverId(null);
            return;
        }
        const prev = items;
        const fromIdx = items.findIndex((i) => i.id === dragId);
        const toIdx = items.findIndex((i) => i.id === targetId);
        if (fromIdx === -1 || toIdx === -1) {
            setDragId(null);
            setDragOverId(null);
            return;
        }
        const next = [...items];
        const [moved] = next.splice(fromIdx, 1);
        next.splice(toIdx, 0, moved);
        setItems(next);
        setDragId(null);
        setDragOverId(null);

        try {
            const res = await api.post('/admin/media/reorder', { ids: next.map((i) => i.id) });
            notify(res.message || 'Sıralama güncellendi.');
        } catch (err) {
            setItems(prev);
            notify(err.message, 'error');
        }
    };

    const loadItems = async (q = search) => {
        setLoading(true);
        try {
            const params = new URLSearchParams({ status: 'coming_soon' });
            if (q.trim()) params.set('search', q.trim());
            const res = await api.get(`/admin/media?${params.toString()}`);
            setItems(res.data || []);
        } catch (err) {
            notify(err.message, 'error');
        } finally {
            setLoading(false);
        }
    };

    useEffect(() => {
        loadItems('');
    }, []);

    const openCreate = () => {
        setEditingId(null);
        setForm(EMPTY_FORM);
        setCustomStage(false);
        setImdbInput('');
        setModalOpen(true);
    };

    const openEdit = (item) => {
        setEditingId(item.id);
        const stage = item.release_badge || '';
        setCustomStage(Boolean(stage && !STAGE_OPTIONS.includes(stage)));
        setForm({
            title: item.title || '',
            type: item.type || 'movie',
            release_year: item.release_year || '',
            duration_text: item.duration_text || '',
            runtime_minutes: item.runtime_minutes ?? '',
            genres: Array.isArray(item.genres) ? item.genres : [],
            imdb_rating: item.imdb_rating ?? '',
            imdb_id: item.imdb_id || '',
            director_or_creators: item.director_or_creators || '',
            writers: item.writers || '',
            cast_list: Array.isArray(item.cast_list) ? item.cast_list : [],
            release_badge: stage,
            poster_url: item.poster_url || '',
            backdrop_url: item.backdrop_url || '',
            description: item.description || '',
            is_featured: Boolean(item.is_featured),
            status: 'coming_soon',
        });
        setImdbInput(item.imdb_id || '');
        setModalOpen(true);
    };

    const handleFetchImdb = async () => {
        if (!imdbInput.trim()) return;
        setFetchingImdb(true);
        try {
            const res = await api.post('/admin/imdb/fetch', { imdb_id: imdbInput.trim() });
            const d = res.data || {};
            setForm((f) => ({
                ...f,
                title: d.title || f.title,
                type: d.type || f.type,
                release_year: d.release_year || f.release_year,
                duration_text: d.duration_text || f.duration_text,
                runtime_minutes: d.runtime_minutes ?? f.runtime_minutes,
                genres: Array.isArray(d.genres) && d.genres.length > 0 ? d.genres : f.genres,
                imdb_rating: d.imdb_rating ?? f.imdb_rating,
                imdb_id: d.imdb_id || imdbInput.trim(),
                director_or_creators: d.director_or_creators || f.director_or_creators,
                writers: d.writers || f.writers,
                cast_list: Array.isArray(d.cast_list) && d.cast_list.length > 0 ? d.cast_list : f.cast_list,
                poster_url: d.poster_url || f.poster_url,
                backdrop_url: d.backdrop_url || d.poster_url || f.backdrop_url,
                description: d.description || f.description,
            }));
            notify('IMDb verileri çekildi.');
        } catch (err) {
            notify(err.message, 'error');
        } finally {
            setFetchingImdb(false);
        }
    };

    const handlePosterUpload = async (e) => {
        const file = e.target.files?.[0];
        if (!file) return;
        setUploadingPoster(true);
        try {
            const fd = new FormData();
            fd.append('image', file);
            const res = await api.upload('/admin/media/upload-poster', fd);
            setForm((f) => ({ ...f, poster_url: res.url || f.poster_url }));
            notify('Poster yüklendi.');
        } catch (err) {
            notify(err.message, 'error');
        } finally {
            setUploadingPoster(false);
            e.target.value = '';
        }
    };

    const handleSave = async (e) => {
        e.preventDefault();
        setSaving(true);
        try {
            const payload = {
                ...form,
                status: 'coming_soon',
                imdb_rating: form.imdb_rating === '' ? null : Number(form.imdb_rating),
                runtime_minutes: form.runtime_minutes === '' || form.runtime_minutes === null ? null : Number(form.runtime_minutes),
            };
            if (editingId) {
                const res = await api.put(`/admin/media/${editingId}`, payload);
                notify(res.message || 'İçerik güncellendi.');
            } else {
                const res = await api.post('/admin/media', payload);
                notify(res.message || 'Yakında içeriği eklendi.');
            }
            setModalOpen(false);
            loadItems(search);
        } catch (err) {
            notify(err.message, 'error');
        } finally {
            setSaving(false);
        }
    };

    const handlePublish = async (item) => {
        if (!window.confirm(`"${item.title}" içeriğini yayına almak istiyor musunuz?`)) return;
        try {
            const payload = { status: 'published' };
            const needsImdbFill = item.imdb_id && (
                !Array.isArray(item.cast_list) || item.cast_list.length === 0 ||
                !Array.isArray(item.genres) || item.genres.length === 0 ||
                !item.duration_text
            );
            if (needsImdbFill) {
                try {
                    const imdbRes = await api.post('/admin/imdb/fetch', { imdb_id: item.imdb_id });
                    const d = imdbRes.data || {};
                    if (!item.duration_text && d.duration_text) payload.duration_text = d.duration_text;
                    if (!item.runtime_minutes && d.runtime_minutes) payload.runtime_minutes = Number(d.runtime_minutes);
                    if ((!Array.isArray(item.genres) || item.genres.length === 0) && Array.isArray(d.genres) && d.genres.length > 0) payload.genres = d.genres;
                    if (!item.director_or_creators && d.director_or_creators) payload.director_or_creators = d.director_or_creators;
                    if (!item.writers && d.writers) payload.writers = d.writers;
                    if ((!Array.isArray(item.cast_list) || item.cast_list.length === 0) && Array.isArray(d.cast_list) && d.cast_list.length > 0) payload.cast_list = d.cast_list;
                    if (!item.description && d.description) payload.description = d.description;
                    if (!item.imdb_rating && d.imdb_rating != null) payload.imdb_rating = Number(d.imdb_rating);
                } catch {
                    // Fallback: still publish even if IMDb enrichment fails
                }
            }
            const res = await api.put(`/admin/media/${item.id}`, payload);
            notify(res?.message || `"${item.title}" yayına alındı.`);
            setItems((prev) => prev.filter((i) => i.id !== item.id));
        } catch (err) {
            notify(err.message, 'error');
        }
    };

    const handleDelete = async (item) => {
        if (!window.confirm(`"${item.title}" içeriğini silmek istiyor musunuz?`)) return;
        const previousItems = items;
        setItems((prev) => prev.filter((i) => i.id !== item.id));
        try {
            await api.delete(`/admin/media/${item.id}`);
            notify('İçerik silindi.');
        } catch (err) {
            setItems(previousItems);
            notify(err.message, 'error');
        }
    };

    const filtered = search.trim()
        ? items.filter((i) =>
              `${i.title} ${i.imdb_id || ''} ${i.release_badge || ''}`
                  .toLowerCase()
                  .includes(search.trim().toLowerCase())
          )
        : items;

    return (
        <AdminLayout
            title="Yakında İçerikleri"
            subtitle="/coming-soon sayfasında görünecek yaklaşan film ve dizileri yönetin"
        >
            <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                <div className="flex flex-col sm:flex-row sm:items-center gap-3 w-full sm:w-auto flex-1">
                    <input
                        type="text"
                        value={search}
                        onChange={(e) => setSearch(e.target.value)}
                        placeholder="Başlık, IMDb ID veya etiket ara..."
                        className="w-full sm:max-w-sm bg-[#161e24] border border-[#2a343c] focus:border-[#f5c518] rounded-[12px] px-4 py-2.5 text-[13px] text-[#f9f8ff] placeholder-[#6c757d] outline-none"
                    />
                    <span className="text-[11px] text-[#959ca3] whitespace-nowrap">
                        {canReorder
                            ? 'Sıralamayı değiştirmek için 6 nokta ikonundan sürükleyip bırakın'
                            : 'Sürükle-bırak sıralama için aramayı temizleyin'}
                    </span>
                </div>
                {canManage && (
                    <button
                        type="button"
                        onClick={openCreate}
                        className="inline-flex items-center gap-2 bg-[#f5c518] hover:brightness-105 text-[#0e1518] font-bold text-[13px] px-4 py-2.5 rounded-[12px] cursor-pointer whitespace-nowrap"
                    >
                        <Plus className="size-4" /> Yakında İçeriği Ekle
                    </button>
                )}
            </div>

            <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] overflow-x-auto">
                <table className="w-full text-left border-collapse">
                    <thead>
                        <tr className="border-b border-[#2a343c] text-[12px] text-[#959ca3]">
                            <th className="py-3.5 pl-4 pr-2 font-semibold w-16">Sıra</th>
                            <th className="py-3.5 px-4 font-semibold">İçerik</th>
                            <th className="py-3.5 px-4 font-semibold">Tür</th>
                            <th className="py-3.5 px-4 font-semibold">Aşama</th>
                            <th className="py-3.5 px-4 font-semibold text-right">İşlem</th>
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-[#2a343c]/60 text-[13px]">
                        {loading ? (
                            <tr>
                                <td colSpan={5} className="py-8 text-center text-[#959ca3]">Yükleniyor...</td>
                            </tr>
                        ) : filtered.length === 0 ? (
                            <tr>
                                <td colSpan={5} className="py-8 text-center text-[#959ca3]">
                                    Yakında listesinde henüz içerik yok.
                                </td>
                            </tr>
                        ) : (
                            filtered.map((item, idx) => (
                                <tr
                                    key={item.id}
                                    draggable={canReorder && dragHandleId === item.id}
                                    onDragStart={(e) => {
                                        if (!canReorder || dragHandleId !== item.id) {
                                            e.preventDefault();
                                            return;
                                        }
                                        setDragId(item.id);
                                    }}
                                    onDragOver={(e) => {
                                        if (!canReorder || dragId === null) return;
                                        e.preventDefault();
                                        if (dragOverId !== item.id) setDragOverId(item.id);
                                    }}
                                    onDragLeave={() => {
                                        if (dragOverId === item.id) setDragOverId(null);
                                    }}
                                    onDrop={(e) => {
                                        e.preventDefault();
                                        handleDrop(item.id);
                                        setDragHandleId(null);
                                    }}
                                    onDragEnd={() => {
                                        setDragId(null);
                                        setDragOverId(null);
                                        setDragHandleId(null);
                                    }}
                                    className={`transition-colors ${
                                        dragId === item.id
                                            ? 'opacity-40 bg-[#1f2830]'
                                            : dragOverId === item.id
                                            ? 'bg-[#f5c518]/10 border-t-2 border-t-[#f5c518]'
                                            : 'hover:bg-[#1f2830]/50'
                                    }`}
                                >
                                    <td className="py-3 pl-4 pr-2">
                                        <div className="flex items-center gap-1.5 text-[#959ca3]">
                                            <span
                                                onMouseDown={() => canReorder && setDragHandleId(item.id)}
                                                onMouseUp={() => setDragHandleId(null)}
                                                title={canReorder ? 'Sürükleyerek sırala' : undefined}
                                                className={`inline-flex items-center p-0.5 rounded select-none ${
                                                    canReorder
                                                        ? 'cursor-grab active:cursor-grabbing text-[#6c757d] hover:text-[#f5c518]'
                                                        : 'opacity-25'
                                                }`}
                                            >
                                                <GripVertical className="size-4" />
                                            </span>
                                            <span className="font-bold text-[12px] text-[#f5c518]">#{idx + 1}</span>
                                        </div>
                                    </td>
                                    <td className="py-3 px-4">
                                        <div className="flex items-center gap-3">
                                            {item.poster_url ? (
                                                <img
                                                    src={item.poster_url}
                                                    alt=""
                                                    className="w-10 h-14 rounded-[8px] object-cover shrink-0 bg-[#0e1518]"
                                                />
                                            ) : (
                                                <div className="w-10 h-14 rounded-[8px] bg-[#1f2830] flex items-center justify-center shrink-0">
                                                    <CalendarClock className="size-4 text-[#959ca3]" />
                                                </div>
                                            )}
                                            <div className="min-w-0">
                                                <p className="font-semibold text-[#f9f8ff] truncate">{item.title}</p>
                                                <p className="text-[11px] text-[#959ca3]">
                                                    {[item.release_year, item.imdb_id].filter(Boolean).join(' • ') || '—'}
                                                </p>
                                            </div>
                                        </div>
                                    </td>
                                    <td className="py-3 px-4 text-[#959ca3]">
                                        {item.type === 'series' ? 'Dizi' : item.type === 'documentary' ? 'Belgesel' : 'Film'}
                                    </td>
                                    <td className="py-3 px-4">
                                        <span className="bg-[#f5c518]/15 text-[#f5c518] text-[11px] font-bold px-2.5 py-1 rounded-[8px]">
                                            {item.release_badge || 'Yakında'}
                                        </span>
                                    </td>
                                    <td className="py-3 px-4 text-right">
                                        {canManage ? (
                                            <div className="inline-flex items-center justify-end gap-1.5">
                                                <button
                                                    type="button"
                                                    onClick={() => handlePublish(item)}
                                                    title="Yayına Al"
                                                    className="inline-flex items-center gap-1 bg-emerald-500/15 hover:bg-emerald-500/25 text-emerald-400 font-semibold text-[11px] px-2.5 py-1.5 rounded-[8px] cursor-pointer"
                                                >
                                                    <CheckCircle className="size-3.5" /> Yayına Al
                                                </button>
                                                <button
                                                    type="button"
                                                    onClick={() => openEdit(item)}
                                                    className="p-1.5 rounded-[8px] bg-[#1f2830] hover:bg-[#2a343c] text-[#f9f8ff] cursor-pointer"
                                                    title="Düzenle"
                                                >
                                                    <Pencil className="size-3.5" />
                                                </button>
                                                <button
                                                    type="button"
                                                    onClick={() => handleDelete(item)}
                                                    className="p-1.5 rounded-[8px] bg-red-500/15 hover:bg-red-500/25 text-red-400 cursor-pointer"
                                                    title="Sil"
                                                >
                                                    <Trash2 className="size-3.5" />
                                                </button>
                                            </div>
                                        ) : (
                                            <span className="text-[11px] text-[#6b747d]">—</span>
                                        )}
                                    </td>
                                </tr>
                            ))
                        )}
                    </tbody>
                </table>
            </div>

            {modalOpen && (
                <div className="fixed inset-0 z-50 bg-black/75 flex items-center justify-center p-4 overflow-y-auto">
                    <form
                        onSubmit={handleSave}
                        className="bg-[#161e24] border border-[#2a343c] rounded-[22px] w-full max-w-2xl max-h-[90vh] overflow-y-auto p-6 flex flex-col gap-4"
                    >
                        <div className="flex items-center justify-between">
                            <h2 className="font-bold text-[19px] text-[#f9f8ff]">
                                {editingId ? 'Yakında İçeriğini Düzenle' : 'Yeni Yakında İçeriği'}
                            </h2>
                            <button type="button" onClick={() => setModalOpen(false)} className="text-[#959ca3] hover:text-white cursor-pointer">
                                <X className="size-5" />
                            </button>
                        </div>

                        <div className="flex gap-2">
                            <input
                                type="text"
                                value={imdbInput}
                                onChange={(e) => setImdbInput(e.target.value)}
                                placeholder="IMDb ID (örn: tt15239678)"
                                className={inputCls}
                            />
                            <button
                                type="button"
                                onClick={handleFetchImdb}
                                disabled={fetchingImdb}
                                className="inline-flex items-center gap-1.5 bg-[#f5c518] text-[#0e1518] font-bold text-[12px] px-4 py-2 rounded-[10px] whitespace-nowrap cursor-pointer disabled:opacity-50"
                            >
                                {fetchingImdb ? <Loader2 className="size-3.5 animate-spin" /> : <DownloadCloud className="size-3.5" />}
                                IMDb'den Çek
                            </button>
                        </div>

                        <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <label className="flex flex-col gap-1 text-[12px]">
                                <span className="text-[#959ca3]">Başlık *</span>
                                <input
                                    type="text"
                                    required
                                    value={form.title}
                                    onChange={(e) => setForm((f) => ({ ...f, title: e.target.value }))}
                                    className={inputCls}
                                />
                            </label>
                            <label className="flex flex-col gap-1 text-[12px]">
                                <span className="text-[#959ca3]">Tür</span>
                                <select
                                    value={form.type}
                                    onChange={(e) => setForm((f) => ({ ...f, type: e.target.value }))}
                                    className={inputCls}
                                >
                                    <option value="movie">Film</option>
                                    <option value="series">Dizi</option>
                                    <option value="documentary">Belgesel</option>
                                </select>
                            </label>
                            <label className="flex flex-col gap-1 text-[12px]">
                                <span className="text-[#959ca3]">Aşama</span>
                                <select
                                    value={customStage ? '__custom__' : (STAGE_OPTIONS.includes(form.release_badge) ? form.release_badge : STAGE_OPTIONS[0])}
                                    onChange={(e) => {
                                        const val = e.target.value;
                                        if (val === '__custom__') {
                                            setCustomStage(true);
                                            setForm((f) => ({
                                                ...f,
                                                release_badge: STAGE_OPTIONS.includes(f.release_badge) ? '' : f.release_badge,
                                            }));
                                        } else {
                                            setCustomStage(false);
                                            setForm((f) => ({ ...f, release_badge: val }));
                                        }
                                    }}
                                    className={inputCls}
                                >
                                    {STAGE_OPTIONS.map((opt) => (
                                        <option key={opt} value={opt}>{opt}</option>
                                    ))}
                                    <option value="__custom__">Özel (manuel yaz)...</option>
                                </select>
                                {customStage && (
                                    <input
                                        type="text"
                                        value={form.release_badge}
                                        onChange={(e) => setForm((f) => ({ ...f, release_badge: e.target.value }))}
                                        placeholder="Özel aşama yazın..."
                                        className={`${inputCls} mt-1`}
                                        autoFocus
                                    />
                                )}
                            </label>
                            <label className="flex flex-col gap-1 text-[12px]">
                                <span className="text-[#959ca3]">Yıl</span>
                                <input
                                    type="text"
                                    value={form.release_year}
                                    onChange={(e) => setForm((f) => ({ ...f, release_year: e.target.value }))}
                                    className={inputCls}
                                />
                            </label>
                            <label className="flex flex-col gap-1 text-[12px]">
                                <span className="text-[#959ca3]">IMDb Puanı</span>
                                <input
                                    type="text"
                                    value={form.imdb_rating}
                                    onChange={(e) => setForm((f) => ({ ...f, imdb_rating: e.target.value }))}
                                    className={inputCls}
                                />
                            </label>
                            <label className="flex flex-col gap-1 text-[12px]">
                                <span className="text-[#959ca3]">IMDb ID</span>
                                <input
                                    type="text"
                                    value={form.imdb_id}
                                    onChange={(e) => setForm((f) => ({ ...f, imdb_id: e.target.value }))}
                                    className={inputCls}
                                />
                            </label>
                        </div>

                        <label className="flex flex-col gap-1 text-[12px]">
                            <span className="text-[#959ca3]">Poster URL</span>
                            <div className="flex gap-2">
                                <input
                                    type="text"
                                    value={form.poster_url}
                                    onChange={(e) => setForm((f) => ({ ...f, poster_url: e.target.value }))}
                                    className={inputCls}
                                />
                                <label className="inline-flex items-center gap-1.5 bg-[#1f2830] hover:bg-[#2a343c] text-[#f9f8ff] font-semibold text-[12px] px-3 py-2 rounded-[10px] whitespace-nowrap cursor-pointer">
                                    <Upload className="size-3.5" /> {uploadingPoster ? '...' : 'Yükle'}
                                    <input
                                        type="file"
                                        accept="image/*"
                                        onChange={handlePosterUpload}
                                        className="hidden"
                                    />
                                </label>
                            </div>
                        </label>

                        <label className="flex flex-col gap-1 text-[12px]">
                            <span className="text-[#959ca3]">Arka Plan (Banner) URL</span>
                            <input
                                type="text"
                                value={form.backdrop_url}
                                onChange={(e) => setForm((f) => ({ ...f, backdrop_url: e.target.value }))}
                                className={inputCls}
                            />
                        </label>

                        <label className="flex flex-col gap-1 text-[12px]">
                            <span className="text-[#959ca3]">Açıklama</span>
                            <textarea
                                rows={3}
                                value={form.description}
                                onChange={(e) => setForm((f) => ({ ...f, description: e.target.value }))}
                                className={inputCls}
                            />
                        </label>

                        <div className="flex items-center justify-end gap-2 pt-2">
                            <button
                                type="button"
                                onClick={() => setModalOpen(false)}
                                className="px-4 py-2 rounded-[10px] bg-[#1f2830] text-[#f9f8ff] text-[12px] font-semibold cursor-pointer"
                            >
                                İptal
                            </button>
                            <button
                                type="submit"
                                disabled={saving}
                                className="px-5 py-2 rounded-[10px] bg-[#f5c518] text-[#0e1518] text-[12px] font-bold hover:brightness-105 cursor-pointer disabled:opacity-50"
                            >
                                {saving ? 'Kaydediliyor...' : 'Kaydet'}
                            </button>
                        </div>
                    </form>
                </div>
            )}
        </AdminLayout>
    );
}

const inputCls = 'w-full bg-[#0e1518] border border-[#2a343c] rounded-[10px] px-3 py-2 text-[12px] text-[#f9f8ff] outline-none focus:border-[#f5c518]';
