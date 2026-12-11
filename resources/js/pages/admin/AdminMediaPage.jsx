import React, { useEffect, useState } from 'react';
import { Plus, Pencil, Trash2, Layers, X } from 'lucide-react';
import AdminLayout from './AdminLayout';
import { api } from '../../lib/api';
import { useApp } from '../../context/AppContext';

const POSTER_CHOICES = [
    { label: 'How to Train Your Dragon', url: '/assets/figma/84c0ec94d6e945da.png' },
    { label: 'Arcane / Straume', url: '/assets/figma/56ca3981c8fc24a9.png' },
    { label: 'Blade Runner 2049', url: '/assets/figma/6f24cbcc9d079b93.png' },
    { label: 'Dune: Part Two / Martian', url: '/assets/figma/a9350d4af42e4a15.png' },
    { label: 'Lilo & Stitch', url: '/assets/figma/fde3ed706c13a7d9.png' },
    { label: 'Mission: Impossible', url: '/assets/figma/69e383677fb21db2.png' },
    { label: 'Avatar: Fire and Ash', url: '/assets/figma/8b6f1e0273db165d.png' },
];

const EMPTY_FORM = {
    title: '',
    type: 'movie',
    release_year: '2025',
    duration_text: '2s 05dk',
    imdb_rating: 8.1,
    fps: '23.976 FPS',
    primary_format: 'EAC3 5.1',
    file_size_text: '485 MB',
    poster_url: '/assets/figma/84c0ec94d6e945da.png',
    backdrop_url: '/assets/figma/84c0ec94d6e945da.png',
    description: '',
    dubbing_studio: 'İmaj Stüdyoları',
    compatible_releases: 'SparkS, FLUX, FGT',
    status: 'published',
    is_featured: false,
    is_trending: true,
    release_badge: '',
};

export default function AdminMediaPage() {
    const { notify } = useApp();
    const [items, setItems] = useState([]);
    const [search, setSearch] = useState('');
    const [modalOpen, setModalOpen] = useState(false);
    const [editingId, setEditingId] = useState(null);
    const [form, setForm] = useState(EMPTY_FORM);

    const [tracksModalItem, setTracksModalItem] = useState(null);
    const [trackForm, setTrackForm] = useState({
        title: 'EAC3 5.1 (640 kbps)',
        codec: 'EAC3',
        channels: '5.1',
        bitrate: '640 kbps',
        sample_rate: '48 kHz',
        fps: '23.976 FPS',
        source_release: 'BluRay',
        file_size_text: '485 MB',
        file_name: 'yeni_ses_tr.eac3',
        season_number: '',
        episode_number: '',
        episode_code: '',
    });

    const loadMedia = () => {
        const params = search ? `?search=${encodeURIComponent(search)}` : '';
        api.get(`/admin/media${params}`).then((res) => setItems(res.data || []));
    };

    useEffect(() => {
        loadMedia();
    }, [search]);

    const openCreate = () => {
        setEditingId(null);
        setForm(EMPTY_FORM);
        setModalOpen(true);
    };

    const openEdit = (item) => {
        setEditingId(item.id);
        setForm({
            ...EMPTY_FORM,
            ...item,
            release_badge: item.release_badge || '',
        });
        setModalOpen(true);
    };

    const handleSave = async (e) => {
        e.preventDefault();
        try {
            if (editingId) {
                await api.put(`/admin/media/${editingId}`, form);
                notify('Ses paketi güncellendi.');
            } else {
                await api.post('/admin/media', { ...form, genres: ['Aksiyon', 'Popüler'] });
                notify('Yeni ses paketi eklendi.');
            }
            setModalOpen(false);
            loadMedia();
        } catch (err) {
            notify(err.message, 'error');
        }
    };

    const handleDelete = async (id) => {
        if (!confirm('Bu ses paketini silmek istediğinize emin misiniz?')) return;
        try {
            await api.delete(`/admin/media/${id}`);
            notify('Ses paketi silindi.');
            loadMedia();
        } catch (err) {
            notify(err.message, 'error');
        }
    };

    const handleAddTrack = async (e) => {
        e.preventDefault();
        if (!tracksModalItem) return;
        try {
            const payload = {
                ...trackForm,
                season_number: trackForm.season_number ? Number(trackForm.season_number) : null,
                episode_number: trackForm.episode_number ? Number(trackForm.episode_number) : null,
                episode_code: trackForm.episode_code || null,
            };
            const res = await api.post(`/admin/media/${tracksModalItem.id}/tracks`, payload);
            setTracksModalItem((prev) => ({ ...prev, tracks: [...(prev.tracks || []), res.data] }));
            notify('Ses sürümü eklendi.');
            loadMedia();
        } catch (err) {
            notify(err.message, 'error');
        }
    };

    const handleDeleteTrack = async (trackId) => {
        try {
            await api.delete(`/admin/tracks/${trackId}`);
            setTracksModalItem((prev) => ({
                ...prev,
                tracks: (prev.tracks || []).filter((t) => t.id !== trackId),
            }));
            notify('Ses sürümü silindi.');
            loadMedia();
        } catch (err) {
            notify(err.message, 'error');
        }
    };

    return (
        <AdminLayout
            title="Ses Paketleri Yönetimi"
            subtitle="Film ve dizi Türkçe ses paketlerini ekleyin, düzenleyin ve ses sürümlerini yönetin"
        >
            <div className="flex flex-wrap items-center justify-between gap-4">
                <input
                    type="text"
                    value={search}
                    onChange={(e) => setSearch(e.target.value)}
                    placeholder="Ses paketi ara..."
                    className="bg-[#1f2830] border border-[#2a343c] rounded-[14px] px-4 py-2.5 text-[14px] text-[#f9f8ff] placeholder-[#959ca3] outline-none focus:border-[#f5c518] w-full sm:w-80"
                />
                <button
                    onClick={openCreate}
                    className="bg-[#f5c518] hover:brightness-105 text-[#0e1518] font-bold text-[13px] px-5 py-2.5 rounded-[14px] flex items-center gap-2 cursor-pointer"
                >
                    <Plus className="size-4" />
                    Yeni Ses Paketi Ekle
                </button>
            </div>

            <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] overflow-x-auto">
                <table className="w-full text-left border-collapse">
                    <thead>
                        <tr className="border-b border-[#2a343c] text-[12px] text-[#959ca3]">
                            <th className="py-3.5 px-4 font-semibold">Paket</th>
                            <th className="py-3.5 px-4 font-semibold">Tür</th>
                            <th className="py-3.5 px-4 font-semibold">Format / FPS</th>
                            <th className="py-3.5 px-4 font-semibold">Durum</th>
                            <th className="py-3.5 px-4 font-semibold">İndirme</th>
                            <th className="py-3.5 px-4 font-semibold text-right">İşlemler</th>
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-[#2a343c]/60 text-[13px]">
                        {items.map((item) => (
                            <tr key={item.id} className="hover:bg-[#1f2830]/50 transition-colors">
                                <td className="py-3 px-4">
                                    <div className="flex items-center gap-3">
                                        <img src={item.poster_url} alt="" className="size-10 rounded-[8px] object-cover shrink-0" />
                                        <div>
                                            <p className="font-semibold text-[#f9f8ff]">{item.title}</p>
                                            <p className="text-[11px] text-[#959ca3]">{item.release_year} • IMDB {item.imdb_rating}</p>
                                        </div>
                                    </div>
                                </td>
                                <td className="py-3 px-4 text-[#d1d5db]">
                                    {item.type === 'series' ? 'Dizi' : 'Film'}
                                </td>
                                <td className="py-3 px-4">
                                    <span className="text-[#f5c518] font-semibold">{item.primary_format}</span>
                                    <span className="block text-[11px] text-[#959ca3]">{item.fps} • {item.file_size_text}</span>
                                </td>
                                <td className="py-3 px-4">
                                    <span className="px-2.5 py-1 rounded-[8px] text-[11px] font-semibold bg-[#263038] text-[#f9f8ff]">
                                        {item.status === 'published' ? 'Yayında' : item.status === 'coming_soon' ? 'Yakında' : 'Taslak'}
                                    </span>
                                </td>
                                <td className="py-3 px-4 font-semibold text-[#f9f8ff]">
                                    {item.download_count.toLocaleString('tr-TR')}
                                </td>
                                <td className="py-3 px-4">
                                    <div className="flex items-center justify-end gap-2">
                                        <button
                                            onClick={() => setTracksModalItem(item)}
                                            title="Sürümler / Bölümler"
                                            className="bg-[#1f2830] hover:bg-[#263038] p-2 rounded-[10px] text-[#f5c518] cursor-pointer"
                                        >
                                            <Layers className="size-4" />
                                        </button>
                                        <button
                                            onClick={() => openEdit(item)}
                                            title="Düzenle"
                                            className="bg-[#1f2830] hover:bg-[#263038] p-2 rounded-[10px] text-[#f9f8ff] cursor-pointer"
                                        >
                                            <Pencil className="size-4" />
                                        </button>
                                        <button
                                            onClick={() => handleDelete(item.id)}
                                            title="Sil"
                                            className="bg-[#1f2830] hover:bg-[#ef4444]/20 p-2 rounded-[10px] text-[#ef4444] cursor-pointer"
                                        >
                                            <Trash2 className="size-4" />
                                        </button>
                                    </div>
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>

            {/* Create / Edit Media Modal */}
            {modalOpen && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/75 backdrop-blur-sm p-4">
                    <form
                        onSubmit={handleSave}
                        className="bg-[#161e24] border border-[#2a343c] rounded-[22px] p-6 w-full max-w-2xl max-h-[90vh] overflow-y-auto flex flex-col gap-4"
                    >
                        <div className="flex items-center justify-between">
                            <h3 className="font-bold text-[18px] text-[#f9f8ff]">
                                {editingId ? 'Ses Paketini Düzenle' : 'Yeni Ses Paketi Ekle'}
                            </h3>
                            <button type="button" onClick={() => setModalOpen(false)} className="text-[#959ca3] hover:text-[#f9f8ff]">
                                <X className="size-5" />
                            </button>
                        </div>

                        <div className="grid grid-cols-1 sm:grid-cols-2 gap-3 text-[13px]">
                            <input
                                required
                                value={form.title}
                                onChange={(e) => setForm({ ...form, title: e.target.value })}
                                placeholder="Başlık (Örn: Gladiator II (TR))"
                                className="bg-[#1f2830] border border-[#2a343c] rounded-[12px] px-3.5 py-2.5 text-[#f9f8ff] outline-none focus:border-[#f5c518]"
                            />
                            <select
                                value={form.type}
                                onChange={(e) => setForm({ ...form, type: e.target.value })}
                                className="bg-[#1f2830] border border-[#2a343c] rounded-[12px] px-3.5 py-2.5 text-[#f9f8ff] outline-none"
                            >
                                <option value="movie">Film</option>
                                <option value="series">Dizi</option>
                            </select>
                            <input
                                value={form.release_year}
                                onChange={(e) => setForm({ ...form, release_year: e.target.value })}
                                placeholder="Yıl (2025)"
                                className="bg-[#1f2830] border border-[#2a343c] rounded-[12px] px-3.5 py-2.5 text-[#f9f8ff] outline-none"
                            />
                            <input
                                type="number"
                                step="0.1"
                                value={form.imdb_rating}
                                onChange={(e) => setForm({ ...form, imdb_rating: e.target.value })}
                                placeholder="IMDB (8.4)"
                                className="bg-[#1f2830] border border-[#2a343c] rounded-[12px] px-3.5 py-2.5 text-[#f9f8ff] outline-none"
                            />
                            <input
                                value={form.primary_format}
                                onChange={(e) => setForm({ ...form, primary_format: e.target.value })}
                                placeholder="Format (EAC3 5.1)"
                                className="bg-[#1f2830] border border-[#2a343c] rounded-[12px] px-3.5 py-2.5 text-[#f9f8ff] outline-none"
                            />
                            <input
                                value={form.file_size_text}
                                onChange={(e) => setForm({ ...form, file_size_text: e.target.value })}
                                placeholder="Boyut (485 MB)"
                                className="bg-[#1f2830] border border-[#2a343c] rounded-[12px] px-3.5 py-2.5 text-[#f9f8ff] outline-none"
                            />
                            <select
                                value={form.status}
                                onChange={(e) => setForm({ ...form, status: e.target.value })}
                                className="bg-[#1f2830] border border-[#2a343c] rounded-[12px] px-3.5 py-2.5 text-[#f9f8ff] outline-none"
                            >
                                <option value="published">Yayında</option>
                                <option value="coming_soon">Yakında</option>
                                <option value="draft">Taslak</option>
                            </select>
                            <select
                                value={form.poster_url}
                                onChange={(e) => setForm({ ...form, poster_url: e.target.value, backdrop_url: e.target.value })}
                                className="bg-[#1f2830] border border-[#2a343c] rounded-[12px] px-3.5 py-2.5 text-[#f9f8ff] outline-none"
                            >
                                {POSTER_CHOICES.map((p) => (
                                    <option key={p.url} value={p.url}>{p.label}</option>
                                ))}
                            </select>
                        </div>

                        <textarea
                            rows={3}
                            value={form.description}
                            onChange={(e) => setForm({ ...form, description: e.target.value })}
                            placeholder="Paket açıklaması ve senkron notları..."
                            className="bg-[#1f2830] border border-[#2a343c] rounded-[12px] px-3.5 py-2.5 text-[13px] text-[#f9f8ff] outline-none"
                        />

                        <div className="flex gap-6 text-[13px]">
                            <label className="flex items-center gap-2 cursor-pointer">
                                <input
                                    type="checkbox"
                                    checked={form.is_featured}
                                    onChange={(e) => setForm({ ...form, is_featured: e.target.checked })}
                                    className="accent-[#f5c518]"
                                />
                                Öne Çıkan (Hero)
                            </label>
                            <label className="flex items-center gap-2 cursor-pointer">
                                <input
                                    type="checkbox"
                                    checked={form.is_trending}
                                    onChange={(e) => setForm({ ...form, is_trending: e.target.checked })}
                                    className="accent-[#f5c518]"
                                />
                                Popüler Listede Göster
                            </label>
                        </div>

                        <button
                            type="submit"
                            className="bg-[#f5c518] text-[#0e1518] font-bold text-[14px] py-3 rounded-[14px] hover:brightness-105 cursor-pointer"
                        >
                            {editingId ? 'Değişiklikleri Kaydet' : 'Paketi Oluştur'}
                        </button>
                    </form>
                </div>
            )}

            {/* Tracks / Episodes Modal */}
            {tracksModalItem && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/75 backdrop-blur-sm p-4">
                    <div className="bg-[#161e24] border border-[#2a343c] rounded-[22px] p-6 w-full max-w-2xl max-h-[90vh] overflow-y-auto flex flex-col gap-4">
                        <div className="flex items-center justify-between">
                            <h3 className="font-bold text-[18px] text-[#f9f8ff]">
                                {tracksModalItem.title} — Ses Sürümleri ({tracksModalItem.tracks?.length || 0})
                            </h3>
                            <button onClick={() => setTracksModalItem(null)} className="text-[#959ca3] hover:text-[#f9f8ff]">
                                <X className="size-5" />
                            </button>
                        </div>

                        <div className="flex flex-col gap-2 max-h-56 overflow-y-auto">
                            {(tracksModalItem.tracks || []).map((t) => (
                                <div key={t.id} className="bg-[#1f2830] px-4 py-2.5 rounded-[12px] flex items-center justify-between gap-3 text-[12px]">
                                    <div>
                                        <p className="font-semibold text-[#f9f8ff]">
                                            {t.episode_code ? `${t.episode_code} • ` : ''}{t.title}
                                        </p>
                                        <p className="text-[#959ca3]">{t.codec} • {t.bitrate} • {t.file_size_text} • {t.file_name}</p>
                                    </div>
                                    <button
                                        onClick={() => handleDeleteTrack(t.id)}
                                        className="text-[#ef4444] hover:underline cursor-pointer"
                                    >
                                        Sil
                                    </button>
                                </div>
                            ))}
                        </div>

                        <form onSubmit={handleAddTrack} className="border-t border-[#2a343c] pt-4 flex flex-col gap-3">
                            <p className="font-semibold text-[13px] text-[#f5c518]">Yeni Ses Sürümü / Bölüm Ekle</p>
                            <div className="grid grid-cols-2 gap-2 text-[12px]">
                                <input
                                    required
                                    value={trackForm.title}
                                    onChange={(e) => setTrackForm({ ...trackForm, title: e.target.value })}
                                    placeholder="Başlık"
                                    className="bg-[#1f2830] border border-[#2a343c] rounded-[10px] px-3 py-2 text-[#f9f8ff] outline-none"
                                />
                                <input
                                    required
                                    value={trackForm.file_name}
                                    onChange={(e) => setTrackForm({ ...trackForm, file_name: e.target.value })}
                                    placeholder="Dosya Adı"
                                    className="bg-[#1f2830] border border-[#2a343c] rounded-[10px] px-3 py-2 text-[#f9f8ff] outline-none"
                                />
                                <input
                                    value={trackForm.codec}
                                    onChange={(e) => setTrackForm({ ...trackForm, codec: e.target.value })}
                                    placeholder="Codec (EAC3)"
                                    className="bg-[#1f2830] border border-[#2a343c] rounded-[10px] px-3 py-2 text-[#f9f8ff] outline-none"
                                />
                                <input
                                    value={trackForm.file_size_text}
                                    onChange={(e) => setTrackForm({ ...trackForm, file_size_text: e.target.value })}
                                    placeholder="Boyut (485 MB)"
                                    className="bg-[#1f2830] border border-[#2a343c] rounded-[10px] px-3 py-2 text-[#f9f8ff] outline-none"
                                />
                            </div>
                            <button
                                type="submit"
                                className="bg-[#f5c518] text-[#0e1518] font-bold text-[13px] py-2.5 rounded-[12px] cursor-pointer"
                            >
                                Sürümü Ekle
                            </button>
                        </form>
                    </div>
                </div>
            )}
        </AdminLayout>
    );
}
