import React, { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { Plus, Pencil, Trash2, X, Upload, Image as ImageIcon, Loader2, Tags, Gauge, Film, AudioWaveform, Disc, ChevronDown, ArrowRight, AlertTriangle } from 'lucide-react';
import AdminLayout from './AdminLayout';
import Pagination from '../../components/Pagination';
import { api } from '../../lib/api';
import { useApp } from '../../context/AppContext';
import { usePermission } from '../../hooks/usePermission';
import { useEscapeKey } from '../../hooks/useEscapeKey';
import { invalidateAdminTaxonomyCache } from './AdminMediaPage';

const EDITION_POSITIONS = [
    { value: 'after_title', label: 'Başlık sonrası', before: 'Titanic.', after: '.1997...' },
    { value: 'after_year', label: 'Yıl / Bölüm sonrası', before: '...1997.', after: '.4239Kbps...' },
    { value: 'after_bitrate', label: 'Bitrate sonrası', before: '...4239Kbps.', after: '.23Fps...' },
    { value: 'after_fps', label: 'FPS sonrası', before: '...23Fps.', after: '.8Ch...' },
    { value: 'after_channels', label: 'Kanal sonrası', before: '...8Ch.', after: '.TrueHD.Atmos...' },
    { value: 'after_codec', label: 'Codec sonrası', before: '...TrueHD.Atmos.', after: '.TVPlus...' },
    { value: 'after_source', label: 'Ses kaynağı sonrası', before: '...TVPlus.', after: '.TR.Audio.TSI...' },
    { value: 'after_tsi', label: 'En sonda', before: '...TR.Audio.TSI.', after: '.thd' },
    { value: 'none', label: 'Dosya isminde gösterme', before: null, after: null },
];

const EMPTY_FORM = {
    name: '',
    file_label: '',
    filename_position: 'after_year',
    matching_keys: '',
    sub_filters: [],
    sort_order: 0,
    is_active: true,
    image: null,
    image_preview: '',
    remove_image: false,
    bg_color: '',
};

export default function AdminSourcesPage() {
    const { notify } = useApp();
    const { hasPermission } = usePermission();
    const [tab, setTab] = useState('audio_sources'); // 'audio_sources' | 'fps_profiles' | 'audio_editions' | 'audio_codecs' | 'source_releases'
    const [sources, setSources] = useState([]);
    const [fpsList, setFpsList] = useState([]);
    const [editions, setEditions] = useState([]);
    const [codecs, setCodecs] = useState([]);
    const [sourceReleases, setSourceReleases] = useState([]);
    const [loading, setLoading] = useState(true);

    const [modalOpen, setModalOpen] = useState(false);
    useEscapeKey(modalOpen, () => setModalOpen(false));
    const [editingItem, setEditingItem] = useState(null);
    const [form, setForm] = useState(EMPTY_FORM);
    const [posMenuOpen, setPosMenuOpen] = useState(false);
    const [subImportOpen, setSubImportOpen] = useState(false);
    const [subImportText, setSubImportText] = useState('');
    const [subSearch, setSubSearch] = useState('');
    const [saving, setSaving] = useState(false);

    const isSources = tab === 'audio_sources';
    const isFps = tab === 'fps_profiles';
    const isCodecs = tab === 'audio_codecs';
    const isEditions = tab === 'audio_editions';
    const isSourceReleases = tab === 'source_releases';
    const endpoint = isSources
        ? '/admin/audio-sources'
        : isFps
        ? '/admin/fps-profiles'
        : isCodecs
        ? '/admin/audio-codecs'
        : isSourceReleases
        ? '/admin/source-releases'
        : '/admin/audio-editions';
    const rows = isSources
        ? sources
        : isFps
        ? fpsList
        : isCodecs
        ? codecs
        : isSourceReleases
        ? sourceReleases
        : editions;

    const [renamePrompt, setRenamePrompt] = useState(null);
    const [editionImpact, setEditionImpact] = useState(null);
    const [editionImpactLoading, setEditionImpactLoading] = useState(false);
    const loadAll = async () => {
        setLoading(true);
        try {
            const [sRes, fRes, eRes, cRes, rRes] = await Promise.all([
                api.get('/admin/audio-sources'),
                api.get('/admin/fps-profiles'),
                api.get('/admin/audio-editions'),
                api.get('/admin/audio-codecs'),
                api.get('/admin/source-releases'),
            ]);
            setSources(sRes.data || []);
            setFpsList(fRes.data || []);
            setEditions(eRes.data || []);
            setCodecs(cRes.data || []);
            setSourceReleases(rRes.data || []);
        } catch (err) {
            notify(err.message, 'error');
        } finally {
            setLoading(false);
        }
    };

    useEffect(() => {
        loadAll();
    }, []);

    const openCreate = () => {
        setEditingItem(null);
        setForm({ ...EMPTY_FORM, sort_order: (rows.length + 1) * 10 });
        setPosMenuOpen(false);
        setSubImportOpen(false);
        setSubImportText('');
        setSubSearch('');
        setModalOpen(true);
    };

    const openEdit = (item) => {
        setEditingItem(item);
        setForm({
            name: item.name || '',
            file_label: item.file_label || '',
            filename_position: item.filename_position || 'after_year',
            matching_keys: Array.isArray(item.matching_keys) ? item.matching_keys.join(', ') : '',
            sub_filters: Array.isArray(item.sub_filters)
                ? item.sub_filters.map((sf) => ({
                      label: sf.label || '',
                      keys: Array.isArray(sf.keys) ? sf.keys.join(', ') : String(sf.keys || ''),
                  }))
                : [],
            sort_order: item.sort_order ?? 0,
            is_active: item.is_active !== false,
            image: null,
            image_preview: item.image_url || '',
            remove_image: false,
            bg_color: item.bg_color || '',
        });
        setPosMenuOpen(false);
        setSubImportOpen(false);
        setSubImportText('');
        setSubSearch('');
        setModalOpen(true);
    };

    const handleImportSubFiltersJson = () => {
        try {
            const parsed = JSON.parse(subImportText);
            if (!Array.isArray(parsed)) {
                notify('JSON bir dizi ([...]) olmalıdır.', 'error');
                return;
            }
            const incoming = parsed
                .filter((item) => item && typeof item === 'object' && String(item.label || '').trim() !== '')
                .map((item) => ({
                    label: String(item.label).trim(),
                    keys: Array.isArray(item.keys)
                        ? item.keys.map((k) => String(k).trim()).filter(Boolean).join(', ')
                        : String(item.keys || '').trim(),
                }));
            if (incoming.length === 0) {
                notify('Geçerli alt filtre bulunamadı.', 'error');
                return;
            }
            setForm((prev) => {
                const existing = [...(prev.sub_filters || [])];
                const byLabel = new Map(existing.map((sf, idx) => [sf.label.trim().toLowerCase(), idx]));
                for (const item of incoming) {
                    const key = item.label.toLowerCase();
                    if (byLabel.has(key)) {
                        existing[byLabel.get(key)] = item;
                    } else {
                        byLabel.set(key, existing.length);
                        existing.push(item);
                    }
                }
                return { ...prev, sub_filters: existing };
            });
            notify(`${incoming.length} alt filtre içe aktarıldı.`);
            setSubImportOpen(false);
            setSubImportText('');
        } catch {
            notify('Geçersiz JSON formatı.', 'error');
        }
    };

    const handleImageChange = (e) => {
        const file = e.target.files?.[0];
        if (!file) return;
        setForm((prev) => ({
            ...prev,
            image: file,
            image_preview: URL.createObjectURL(file),
            remove_image: false,
        }));
    };

    const loadEditionImpactPage = async (editionId, nextName, nextPosition, page = 1) => {
        setEditionImpactLoading(true);
        try {
            const res = await api.post(`/admin/audio-editions/${editionId}/preview-impact`, {
                name: nextName,
                filename_position: nextPosition,
                page,
                per_page: 15,
            });
            setEditionImpact({
                editionId,
                name: nextName,
                filename_position: nextPosition,
                summary: res.summary,
                items: res.items || [],
                meta: res.meta || { current_page: 1, last_page: 1, total: 0, per_page: 15 },
            });
        } catch (err) {
            notify(err.message || 'Etki raporu hazırlanamadı.', 'error');
        } finally {
            setEditionImpactLoading(false);
        }
    };

    const executeSave = async (applyToFiles = false) => {
        setSaving(true);
        try {
            const fd = new FormData();
            fd.append('name', form.name.trim());
            fd.append('matching_keys', form.matching_keys);
            fd.append('sort_order', String(Number(form.sort_order) || 0));
            fd.append('is_active', form.is_active ? '1' : '0');
            if (form.remove_image) fd.append('remove_image', '1');
            if (form.image) fd.append('image', form.image);
            if (isSources) {
                fd.append('bg_color', (form.bg_color || '').trim());
                fd.append('file_label', (form.file_label || '').trim());
                fd.append(
                    'sub_filters',
                    JSON.stringify(
                        (form.sub_filters || [])
                            .filter((sf) => (sf.label || '').trim() !== '')
                            .map((sf) => ({
                                label: sf.label.trim(),
                                keys: sf.keys || '',
                            })),
                    ),
                );
            }
            if (isEditions) {
                fd.append('filename_position', form.filename_position || 'after_year');
                if (applyToFiles) {
                    fd.append('apply_to_files', '1');
                }
            }
            if (editingItem) fd.append('_method', 'PUT');

            const url = editingItem ? `${endpoint}/${editingItem.id}` : endpoint;
            const res = await api.upload(url, fd);
            notify(res.message || 'Kaydedildi.');
            if (isSources && editingItem) {
                const oldLabel = (editingItem.file_label || editingItem.name || '').trim();
                const newLabel = (form.file_label || form.name || '').trim();
                if (oldLabel && newLabel && oldLabel !== newLabel) {
                    setRenamePrompt({ oldLabel, newLabel });
                }
            }
            setEditionImpact(null);
            setModalOpen(false);
            invalidateAdminTaxonomyCache();
            loadAll();
        } catch (err) {
            notify(err.message, 'error');
        } finally {
            setSaving(false);
        }
    };

    const handleSave = async (e) => {
        e.preventDefault();
        if (isEditions && editingItem) {
            const nextName = form.name.trim();
            const nextPos = form.filename_position || 'after_year';
            const prevPos = editingItem.filename_position || 'after_year';
            if (nextName !== editingItem.name || nextPos !== prevPos) {
                await loadEditionImpactPage(editingItem.id, nextName, nextPos, 1);
                return;
            }
        }
        await executeSave(false);
    };

    const handleDelete = async (item) => {
        if (!confirm(`"${item.name}" kaydını silmek istediğinize emin misiniz?`)) return;
        try {
            const res = await api.delete(`${endpoint}/${item.id}`);
            notify(res.message || 'Silindi.');
            invalidateAdminTaxonomyCache();
            loadAll();
        } catch (err) {
            notify(err.message, 'error');
        }
    };

    return (
        <AdminLayout
            title="Ses Tanımları"
            subtitle="Ses kaynaklarını, FPS değerlerini, sürüm/kurgu etiketlerini, codec tanımlarını ve uyumlu sürüm (kaynak) seçeneklerini yönetin"
        >
            {renamePrompt && (
                <div className="bg-[#f5c518]/12 border border-[#f5c518]/40 rounded-[14px] px-4 py-3 flex flex-wrap items-center justify-between gap-3">
                    <div className="text-[13px] text-[#f9f8ff]">
                        Kaynak dosya ismi <strong className="text-[#f5c518]">{renamePrompt.oldLabel}</strong> →{' '}
                        <strong className="text-[#f5c518]">{renamePrompt.newLabel}</strong> olarak güncellendi. Mevcut dosyaları da toplu olarak yeniden adlandırmak ister misiniz?
                    </div>
                    <div className="flex items-center gap-2">
                        <Link
                            to={`/admin/bulk-rename?search=${encodeURIComponent(renamePrompt.oldLabel)}&replace=${encodeURIComponent(renamePrompt.newLabel)}`}
                            className="inline-flex items-center gap-1.5 bg-[#f5c518] hover:brightness-105 text-[#0e1518] font-bold text-[12px] px-3.5 py-2 rounded-[10px]"
                        >
                            Toplu Adlandırmaya Git <ArrowRight className="size-3.5" />
                        </Link>
                        <button
                            type="button"
                            onClick={() => setRenamePrompt(null)}
                            className="text-[#959ca3] hover:text-[#f9f8ff] text-[12px] px-2 py-1 cursor-pointer"
                        >
                            Kapat
                        </button>
                    </div>
                </div>
            )}
            {/* Tabs + Create Button */}
            <div className="flex flex-wrap items-center justify-between gap-4">
                <div className="flex flex-wrap items-center gap-2 bg-[#161e24] border border-[#2a343c] p-1 rounded-[14px]">
                    <button
                        type="button"
                        onClick={() => setTab('audio_sources')}
                        className={`flex items-center gap-2 px-4 py-2 rounded-[10px] text-[13px] font-semibold cursor-pointer transition-colors ${
                            isSources ? 'bg-[#f5c518] text-[#0e1518]' : 'text-[#959ca3] hover:text-[#f9f8ff]'
                        }`}
                    >
                        <Tags className="size-4" />
                        Ses Kaynakları ({sources.length})
                    </button>
                    <button
                        type="button"
                        onClick={() => setTab('fps_profiles')}
                        className={`flex items-center gap-2 px-4 py-2 rounded-[10px] text-[13px] font-semibold cursor-pointer transition-colors ${
                            isFps ? 'bg-[#f5c518] text-[#0e1518]' : 'text-[#959ca3] hover:text-[#f9f8ff]'
                        }`}
                    >
                        <Gauge className="size-4" />
                        FPS Değerleri ({fpsList.length})
                    </button>
                    <button
                        type="button"
                        onClick={() => setTab('audio_editions')}
                        className={`flex items-center gap-2 px-4 py-2 rounded-[10px] text-[13px] font-semibold cursor-pointer transition-colors ${
                            tab === 'audio_editions' ? 'bg-[#f5c518] text-[#0e1518]' : 'text-[#959ca3] hover:text-[#f9f8ff]'
                        }`}
                    >
                        <Film className="size-4" />
                        Sürümler ({editions.length})
                    </button>
                    <button
                        type="button"
                        onClick={() => setTab('audio_codecs')}
                        className={`flex items-center gap-2 px-4 py-2 rounded-[10px] text-[13px] font-semibold cursor-pointer transition-colors ${
                            isCodecs ? 'bg-[#f5c518] text-[#0e1518]' : 'text-[#959ca3] hover:text-[#f9f8ff]'
                        }`}
                    >
                        <AudioWaveform className="size-4" />
                        Codecler ({codecs.length})
                    </button>
                    <button
                        type="button"
                        onClick={() => setTab('source_releases')}
                        className={`flex items-center gap-2 px-4 py-2 rounded-[10px] text-[13px] font-semibold cursor-pointer transition-colors ${
                            isSourceReleases ? 'bg-[#f5c518] text-[#0e1518]' : 'text-[#959ca3] hover:text-[#f9f8ff]'
                        }`}
                    >
                        <Disc className="size-4" />
                        Uyumlu Sürüm (Kaynak) ({sourceReleases.length})
                    </button>
                </div>

                {hasPermission('sources.create') && (
                    <button
                        type="button"
                        onClick={openCreate}
                        className="bg-[#f5c518] hover:brightness-105 text-[#0e1518] font-bold text-[13px] px-5 py-2.5 rounded-[14px] flex items-center gap-2 cursor-pointer"
                    >
                        <Plus className="size-4" />
                        {isSources
                            ? 'Yeni Ses Kaynağı'
                            : isFps
                            ? 'Yeni FPS Değeri'
                            : isCodecs
                            ? 'Yeni Codec'
                            : isSourceReleases
                            ? 'Yeni Uyumlu Sürüm'
                            : 'Yeni Sürüm'}
                    </button>
                )}
            </div>

            {/* Table */}
            <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] overflow-x-auto">
                <table className="w-full text-left border-collapse">
                    <thead>
                        <tr className="border-b border-[#2a343c] text-[12px] text-[#959ca3]">
                            <th className="py-3.5 px-4 font-semibold">Görsel</th>
                            <th className="py-3.5 px-4 font-semibold">Adı</th>
                            <th className="py-3.5 px-4 font-semibold">Eşleşme Anahtar Kelimeleri</th>
                            <th className="py-3.5 px-4 font-semibold">Kayıt Sayısı</th>
                            <th className="py-3.5 px-4 font-semibold">Durum</th>
                            <th className="py-3.5 px-4 font-semibold">Sıra</th>
                            <th className="py-3.5 px-4 font-semibold text-right">İşlemler</th>
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-[#2a343c]/60 text-[13px]">
                        {loading ? (
                            <tr>
                                <td colSpan={7} className="py-8 text-center text-[#959ca3]">
                                    Yükleniyor...
                                </td>
                            </tr>
                        ) : rows.length === 0 ? (
                            <tr>
                                <td colSpan={7} className="py-8 text-center text-[#959ca3]">
                                    Henüz kayıt eklenmemiş.
                                </td>
                            </tr>
                        ) : (
                            rows.map((item) => (
                                <tr key={item.id} className="hover:bg-[#1f2830]/50 transition-colors">
                                    <td className="py-3 px-4">
                                        {item.image_url ? (
                                            <img
                                                src={item.image_url}
                                                alt={item.name}
                                                style={isSources && item.bg_color ? { backgroundColor: item.bg_color } : undefined}
                                                className="h-7 w-auto max-w-[72px] object-contain rounded-[6px] bg-[#0e1518] p-1 border border-[#2a343c]"
                                            />
                                        ) : (
                                            <div className="h-7 w-10 rounded-[6px] bg-[#1f2830] border border-[#2a343c] flex items-center justify-center text-[#6b7280]">
                                                <ImageIcon className="size-3.5" />
                                            </div>
                                        )}
                                    </td>
                                    <td className="py-3 px-4 font-semibold text-[#f9f8ff]">{item.name}</td>
                                    <td className="py-3 px-4">
                                        <div className="flex flex-wrap gap-1.5">
                                            {(item.matching_keys || []).length > 0 ? (
                                                item.matching_keys.map((k, idx) => (
                                                    <span
                                                        key={idx}
                                                        className="px-2 py-0.5 rounded-[6px] bg-[#1f2830] border border-[#2a343c] text-[#d1d5db] text-[11px] font-mono"
                                                    >
                                                        {k}
                                                    </span>
                                                ))
                                            ) : (
                                                <span className="text-[11px] text-[#6b7280]">Tanımlanmadı</span>
                                            )}
                                            {isSources && Array.isArray(item.sub_filters) && item.sub_filters.length > 0 && (
                                                <span
                                                    title={item.sub_filters.map((sf) => sf.label).join(', ')}
                                                    className="px-2 py-0.5 rounded-[6px] bg-[#f5c518]/15 border border-[#f5c518]/30 text-[#f5c518] text-[11px] font-medium"
                                                >
                                                    +{item.sub_filters.length} alt filtre
                                                </span>
                                            )}
                                        </div>
                                    </td>
                                    <td className="py-3 px-4 text-[#959ca3]">{item.audio_tracks_count ?? 0} ses</td>
                                    <td className="py-3 px-4">
                                        <span
                                            className={`px-2.5 py-1 rounded-[8px] text-[11px] font-semibold ${
                                                item.is_active
                                                    ? 'bg-emerald-500/15 text-emerald-400'
                                                    : 'bg-[#263038] text-[#959ca3]'
                                            }`}
                                        >
                                            {item.is_active ? 'Aktif' : 'Pasif'}
                                        </span>
                                    </td>
                                    <td className="py-3 px-4 text-[#959ca3]">{item.sort_order}</td>
                                    <td className="py-3 px-4">
                                        <div className="flex items-center justify-end gap-2">
                                            {hasPermission('sources.edit') && (
                                                <button
                                                    type="button"
                                                    onClick={() => openEdit(item)}
                                                    title="Düzenle"
                                                    className="bg-[#1f2830] hover:bg-[#263038] p-2 rounded-[10px] text-[#f9f8ff] cursor-pointer"
                                                >
                                                    <Pencil className="size-4" />
                                                </button>
                                            )}
                                            {hasPermission('sources.delete') && (
                                                <button
                                                    type="button"
                                                    onClick={() => handleDelete(item)}
                                                    title="Sil"
                                                    className="bg-[#1f2830] hover:bg-[#ef4444]/20 p-2 rounded-[10px] text-[#ef4444] cursor-pointer"
                                                >
                                                    <Trash2 className="size-4" />
                                                </button>
                                            )}
                                        </div>
                                    </td>
                                </tr>
                            ))
                        )}
                    </tbody>
                </table>
            </div>

            {/* Create / Edit Modal */}
            {modalOpen && (
                <div
                    onClick={(e) => {
                        if (e.target === e.currentTarget) setModalOpen(false);
                    }}
                    className="fixed inset-0 z-50 flex items-center justify-center bg-black/75 backdrop-blur-sm p-4"
                >
                    <form
                        onSubmit={handleSave}
                        className={`bg-[#161e24] border border-[#2a343c] rounded-[22px] w-full ${
                            isSources ? 'max-w-2xl' : 'max-w-lg'
                        } max-h-[90vh] flex flex-col overflow-hidden shadow-2xl`}
                    >
                        {/* Sticky Header */}
                        <div className="flex items-center justify-between px-6 py-4 border-b border-[#2a343c] shrink-0">
                            <h3 className="font-bold text-[18px] text-[#f9f8ff]">
                                {editingItem
                                    ? (isSources
                                        ? 'Ses Kaynağını Düzenle'
                                        : isFps
                                        ? 'FPS Değerini Düzenle'
                                        : isCodecs
                                        ? 'Codec Düzenle'
                                        : isSourceReleases
                                        ? 'Uyumlu Sürümü (Kaynak) Düzenle'
                                        : 'Sürümü Düzenle')
                                    : (isSources
                                        ? 'Yeni Ses Kaynağı Ekle'
                                        : isFps
                                        ? 'Yeni FPS Değeri Ekle'
                                        : isCodecs
                                        ? 'Yeni Codec Ekle'
                                        : isSourceReleases
                                        ? 'Yeni Uyumlu Sürüm (Kaynak) Ekle'
                                        : 'Yeni Sürüm Ekle')}
                            </h3>
                            <button
                                type="button"
                                onClick={() => setModalOpen(false)}
                                className="text-[#959ca3] hover:text-[#f9f8ff] p-1 rounded-[8px] hover:bg-[#1f2830] cursor-pointer"
                            >
                                <X className="size-5" />
                            </button>
                        </div>

                        {/* Scrollable Body */}
                        <div className="px-6 py-4 overflow-y-auto flex-1 flex flex-col gap-4">

                        <label className="flex flex-col gap-1 text-[13px]">
                            <span className="text-[11px] font-medium text-[#959ca3]">
                                {isSources
                                    ? 'Kaynak Adı * (Örn: TIVIBU, Netflix)'
                                    : isFps
                                    ? 'FPS Adı * (Örn: 23.976 FPS)'
                                    : isCodecs
                                    ? 'Codec Adı * (Örn: TrueHD Atmos, DTS-HD MA)'
                                    : isSourceReleases
                                    ? 'Uyumlu Sürüm (Kaynak) Adı * (Örn: BluRay, WEB-DL)'
                                    : "Sürüm Adı * (Örn: Extended Cut, Director's Cut)"}
                            </span>
                            <input
                                required
                                value={form.name}
                                onChange={(e) => setForm({ ...form, name: e.target.value })}
                                placeholder={
                                    isSources
                                        ? 'TIVIBU'
                                        : isFps
                                        ? '23.976 FPS'
                                        : isCodecs
                                        ? 'TrueHD Atmos'
                                        : isSourceReleases
                                        ? 'BluRay Remux'
                                        : 'Extended Cut'
                                }
                                className="bg-[#1f2830] border border-[#2a343c] rounded-[12px] px-3.5 py-2 text-[#f9f8ff] outline-none focus:border-[#f5c518]"
                            />
                        </label>

                        {isEditions && (() => {
                            const selectedPos = EDITION_POSITIONS.find((p) => p.value === (form.filename_position || 'after_year')) || EDITION_POSITIONS[1];
                            const renderPosLabel = (opt) => (
                                <span className="truncate">
                                    {opt.label}
                                    {opt.before !== null && (
                                        <>
                                            {' '}(Örn: {opt.before}
                                            <span className="text-[#f5c518] font-bold">SÜRÜM</span>
                                            {opt.after})
                                        </>
                                    )}
                                </span>
                            );
                            return (
                                <div className="flex flex-col gap-1 text-[13px] relative">
                                    <span className="text-[11px] font-medium text-[#959ca3]">
                                        Dosya İsmindeki Konumu
                                    </span>
                                    <button
                                        type="button"
                                        onClick={() => setPosMenuOpen((v) => !v)}
                                        className="bg-[#1f2830] border border-[#2a343c] hover:border-[#f5c518]/60 rounded-[12px] px-3.5 py-2 text-[#f9f8ff] outline-none focus:border-[#f5c518] flex items-center justify-between gap-2 text-left cursor-pointer"
                                    >
                                        {renderPosLabel(selectedPos)}
                                        <ChevronDown className={`size-4 text-[#959ca3] shrink-0 transition-transform ${posMenuOpen ? 'rotate-180' : ''}`} />
                                    </button>
                                    {posMenuOpen && (
                                        <div className="absolute left-0 right-0 top-full mt-1 z-50 bg-[#161e24] border border-[#2a343c] rounded-[12px] shadow-xl overflow-hidden max-h-64 overflow-y-auto">
                                            {EDITION_POSITIONS.map((opt) => {
                                                const active = opt.value === selectedPos.value;
                                                return (
                                                    <button
                                                        key={opt.value}
                                                        type="button"
                                                        onClick={() => {
                                                            setForm({ ...form, filename_position: opt.value });
                                                            setPosMenuOpen(false);
                                                        }}
                                                        className={`w-full text-left px-3.5 py-2 text-[12.5px] flex items-center cursor-pointer transition-colors ${
                                                            active
                                                                ? 'bg-[#2a343c] text-[#f9f8ff]'
                                                                : 'text-[#d1d5db] hover:bg-[#1f2830]'
                                                        }`}
                                                    >
                                                        {renderPosLabel(opt)}
                                                    </button>
                                                );
                                            })}
                                        </div>
                                    )}
                                </div>
                            );
                        })()}
                        {isSources && (
                            <label className="flex flex-col gap-1 text-[13px]">
                                <span className="text-[11px] font-medium text-[#959ca3]">
                                    Dosya İsmi (boş bırakılırsa kaynak adı kullanılır)
                                </span>
                                <input
                                    value={form.file_label}
                                    onChange={(e) => setForm({ ...form, file_label: e.target.value })}
                                    placeholder="Örn: TVPlus"
                                    className="bg-[#1f2830] border border-[#2a343c] rounded-[12px] px-3.5 py-2 font-mono text-[#f9f8ff] outline-none focus:border-[#f5c518]"
                                />
                                <span className="text-[10px] text-[#6b7280]">
                                    Sunucuya ve indirilen dosya adına bu değer yazılır (+ gibi özel karakter içermeyen ad yazabilirsiniz).
                                </span>
                            </label>
                        )}

                        <label className="flex flex-col gap-1 text-[13px]">
                            <span className="text-[11px] font-medium text-[#959ca3]">
                                Eşleşme Anahtar Kelimeleri (virgülle ayırın)
                            </span>
                            <textarea
                                rows={2}
                                value={form.matching_keys}
                                onChange={(e) => setForm({ ...form, matching_keys: e.target.value })}
                                placeholder={
                                    isSources
                                        ? 'tivibu, tivibugo'
                                        : isFps
                                        ? '23.976, 23976, 23.98, 23fps'
                                        : isCodecs
                                        ? 'eac3, e-ac3, ddp, dd+'
                                        : isSourceReleases
                                        ? 'bluray remux, bdremux, remux'
                                        : 'extended, extended.cut, ext.cut'
                                }
                                className="bg-[#1f2830] border border-[#2a343c] rounded-[12px] px-3.5 py-2 text-[13px] font-mono text-[#f9f8ff] outline-none focus:border-[#f5c518]"
                            />
                            <span className="text-[10px] text-[#6b7280]">
                                Dosya adı veya analiz bilgisinde bu anahtarlardan biri geçerse otomatik eşleşir.
                                3 karakter ve altı anahtarlar (nf, tv vb.) sadece tam kelime olarak eşleşir.
                            </span>
                        </label>

                        {isSources && (
                            <div className="flex flex-col gap-2.5 text-[13px] border border-[#2a343c] rounded-[14px] p-3.5 bg-[#0e1518]/60">
                                <div className="flex flex-wrap items-center justify-between gap-2">
                                    <div className="flex items-center gap-2">
                                        <span className="text-[11px] font-semibold text-[#f9f8ff]">
                                            Alt Filtreler / Kanallar
                                        </span>
                                        <span className="px-2 py-0.5 rounded-full bg-[#1f2830] border border-[#2a343c] text-[10px] font-mono text-[#959ca3]">
                                            {(form.sub_filters || []).length}
                                        </span>
                                    </div>
                                    <div className="flex items-center gap-3">
                                        {(form.sub_filters || []).length > 0 && (
                                            <button
                                                type="button"
                                                onClick={() => setForm((prev) => ({ ...prev, sub_filters: [] }))}
                                                className="text-[11px] text-[#ef4444]/80 hover:text-[#ef4444] cursor-pointer"
                                            >
                                                Tümünü Temizle
                                            </button>
                                        )}
                                        <button
                                            type="button"
                                            onClick={() => setSubImportOpen((v) => !v)}
                                            className="text-[11px] font-semibold text-[#959ca3] hover:text-[#f9f8ff] cursor-pointer"
                                        >
                                            {subImportOpen ? 'İçe Aktarmayı Kapat' : "JSON'dan İçe Aktar"}
                                        </button>
                                        <button
                                            type="button"
                                            onClick={() => {
                                                setSubSearch('');
                                                setForm((prev) => ({
                                                    ...prev,
                                                    sub_filters: [{ label: '', keys: '' }, ...(prev.sub_filters || [])],
                                                }));
                                            }}
                                            className="text-[11px] font-semibold text-[#f5c518] hover:underline flex items-center gap-1 cursor-pointer"
                                        >
                                            <Plus className="size-3.5" />
                                            Alt Filtre Ekle
                                        </button>
                                    </div>
                                </div>
                                {subImportOpen && (
                                    <div className="flex flex-col gap-2 p-2.5 rounded-[10px] bg-[#161e24] border border-[#2a343c]">
                                        <textarea
                                            rows={4}
                                            value={subImportText}
                                            onChange={(e) => setSubImportText(e.target.value)}
                                            placeholder='[{"label": "TLC", "keys": ["tlc", "tlc.tv"]}]'
                                            className="bg-[#0e1518] border border-[#2a343c] rounded-[8px] px-2.5 py-2 text-[11.5px] font-mono text-[#f9f8ff] outline-none focus:border-[#f5c518]"
                                        />
                                        <div className="flex items-center justify-end gap-2">
                                            <button
                                                type="button"
                                                onClick={() => {
                                                    setSubImportOpen(false);
                                                    setSubImportText('');
                                                }}
                                                className="px-2.5 py-1 rounded-[8px] text-[11px] text-[#959ca3] hover:text-[#f9f8ff] cursor-pointer"
                                            >
                                                İptal
                                            </button>
                                            <button
                                                type="button"
                                                onClick={handleImportSubFiltersJson}
                                                className="px-3 py-1 rounded-[8px] bg-[#f5c518] text-[#0e1518] text-[11px] font-bold cursor-pointer"
                                            >
                                                İçe Aktar
                                            </button>
                                        </div>
                                    </div>
                                )}
                                {(form.sub_filters || []).length === 0 ? (
                                    <p className="text-[11px] text-[#6b7280]">
                                        Alt filtre yok. Eklerseniz eşleşen alt etiket dosya adında ana kaynağın önünde yer alır (örn: TLC.TV).
                                    </p>
                                ) : (
                                    <>
                                        {(form.sub_filters || []).length > 5 && (
                                            <input
                                                type="text"
                                                value={subSearch}
                                                onChange={(e) => setSubSearch(e.target.value)}
                                                placeholder="Alt filtrelerde ara (örn: TLC, Kanal D)..."
                                                className="bg-[#161e24] border border-[#2a343c] rounded-[10px] px-3 py-1.5 text-[12px] text-[#f9f8ff] outline-none focus:border-[#f5c518]"
                                            />
                                        )}
                                        <div className="max-h-56 overflow-y-auto pr-1 flex flex-col gap-1.5">
                                            {(form.sub_filters || [])
                                                .map((sf, idx) => ({ sf, idx }))
                                                .filter(({ sf }) => {
                                                    const q = subSearch.trim().toLowerCase();
                                                    if (!q) return true;
                                                    return (
                                                        (sf.label || '').toLowerCase().includes(q) ||
                                                        (sf.keys || '').toLowerCase().includes(q)
                                                    );
                                                })
                                                .map(({ sf, idx }) => (
                                                    <div key={idx} className="grid grid-cols-[1fr_1.8fr_auto] gap-2 items-center">
                                                        <input
                                                            value={sf.label}
                                                            onChange={(e) => {
                                                                const next = [...form.sub_filters];
                                                                next[idx] = { ...next[idx], label: e.target.value };
                                                                setForm({ ...form, sub_filters: next });
                                                            }}
                                                            placeholder="Etiket (Örn: TLC)"
                                                            className="bg-[#1f2830] border border-[#2a343c] rounded-[10px] px-2.5 py-1.5 text-[12px] text-[#f9f8ff] outline-none focus:border-[#f5c518]"
                                                        />
                                                        <input
                                                            value={sf.keys}
                                                            onChange={(e) => {
                                                                const next = [...form.sub_filters];
                                                                next[idx] = { ...next[idx], keys: e.target.value };
                                                                setForm({ ...form, sub_filters: next });
                                                            }}
                                                            placeholder="Anahtarlar (Örn: tlc, tlc.tv)"
                                                            className="bg-[#1f2830] border border-[#2a343c] rounded-[10px] px-2.5 py-1.5 text-[12px] font-mono text-[#f9f8ff] outline-none focus:border-[#f5c518]"
                                                        />
                                                        <button
                                                            type="button"
                                                            onClick={() =>
                                                                setForm((prev) => ({
                                                                    ...prev,
                                                                    sub_filters: prev.sub_filters.filter((_, i) => i !== idx),
                                                                }))
                                                            }
                                                            title="Kaldır"
                                                            className="p-1.5 rounded-[8px] text-[#ef4444] hover:bg-[#ef4444]/15 cursor-pointer"
                                                        >
                                                            <X className="size-4" />
                                                        </button>
                                                    </div>
                                                ))}
                                        </div>
                                    </>
                                )}
                            </div>
                        )}

                        <div className="flex flex-col gap-1.5">
                            <span className="text-[11px] font-medium text-[#959ca3]">Özel Görsel / Logo (PNG, JPG, WebP, SVG)</span>
                            <div className="flex items-center gap-3">
                                {form.image_preview ? (
                                    <img
                                        src={form.image_preview}
                                        alt="Önizleme"
                                        style={isSources && form.bg_color ? { backgroundColor: form.bg_color } : undefined}
                                        className="h-12 w-auto max-w-[120px] object-contain rounded-[10px] bg-[#0e1518] p-1.5 border border-[#2a343c]"
                                    />
                                ) : (
                                    <div className="h-12 w-16 rounded-[10px] bg-[#1f2830] border border-dashed border-[#2a343c] flex items-center justify-center text-[#6b7280]">
                                        <ImageIcon className="size-5" />
                                    </div>
                                )}
                                <label className="bg-[#1f2830] hover:bg-[#263038] border border-[#2a343c] rounded-[10px] px-3.5 py-2 text-[12px] font-medium text-[#f9f8ff] flex items-center gap-2 cursor-pointer">
                                    <Upload className="size-3.5 text-[#f5c518]" />
                                    Görsel Seç
                                    <input
                                        type="file"
                                        accept="image/png,image/jpeg,image/webp,image/svg+xml,image/gif"
                                        onChange={handleImageChange}
                                        className="hidden"
                                    />
                                </label>
                                {form.image_preview && (
                                    <button
                                        type="button"
                                        onClick={() =>
                                            setForm((prev) => ({
                                                ...prev,
                                                image: null,
                                                image_preview: '',
                                                remove_image: true,
                                            }))
                                        }
                                        className="text-[11px] text-[#ef4444] hover:underline cursor-pointer"
                                    >
                                        Kaldır
                                    </button>
                                )}
                            </div>
                        </div>

                        {isSources && (
                            <div className="flex flex-col gap-1.5">
                                <span className="text-[11px] font-medium text-[#959ca3]">
                                    Arka Plan Rengi (boş bırakılırsa varsayılan renk kullanılır)
                                </span>
                                <div className="flex items-center gap-2.5">
                                    <input
                                        type="color"
                                        value={/^#[0-9a-fA-F]{6}$/.test(form.bg_color) ? form.bg_color : '#0e1518'}
                                        onChange={(e) => setForm({ ...form, bg_color: e.target.value })}
                                        className="h-9 w-12 rounded-[10px] bg-[#1f2830] border border-[#2a343c] p-0.5 cursor-pointer shrink-0"
                                    />
                                    <input
                                        type="text"
                                        value={form.bg_color}
                                        onChange={(e) => setForm({ ...form, bg_color: e.target.value })}
                                        placeholder="Varsayılan (#0d141a)"
                                        className="flex-1 bg-[#1f2830] border border-[#2a343c] rounded-[12px] px-3 py-2 text-[13px] font-mono text-[#f9f8ff] outline-none focus:border-[#f5c518]"
                                    />
                                    {form.bg_color && (
                                        <button
                                            type="button"
                                            onClick={() => setForm({ ...form, bg_color: '' })}
                                            className="px-3 py-2 rounded-[10px] bg-[#1f2830] hover:bg-[#263038] border border-[#2a343c] text-[11px] font-semibold text-[#d1d5db] cursor-pointer shrink-0"
                                        >
                                            Varsayılan
                                        </button>
                                    )}
                                </div>
                            </div>
                        )}

                        <div className="grid grid-cols-2 gap-3 text-[13px] items-center">
                            <label className="flex flex-col gap-1">
                                <span className="text-[11px] font-medium text-[#959ca3]">Sıralama</span>
                                <input
                                    type="number"
                                    min="0"
                                    value={form.sort_order}
                                    onChange={(e) => setForm({ ...form, sort_order: e.target.value })}
                                    className="bg-[#1f2830] border border-[#2a343c] rounded-[12px] px-3 py-2 text-[#f9f8ff] outline-none focus:border-[#f5c518]"
                                />
                            </label>
                            <label className="flex items-center gap-2 cursor-pointer pt-4">
                                <input
                                    type="checkbox"
                                    checked={form.is_active}
                                    onChange={(e) => setForm({ ...form, is_active: e.target.checked })}
                                    className="accent-[#f5c518]"
                                />
                                <span>Aktif (Otomatik eşleşmeye dahil)</span>
                            </label>
                        </div>

                        </div>

                        {/* Sticky Footer */}
                        <div className="px-6 py-4 border-t border-[#2a343c] bg-[#161e24] shrink-0 flex items-center justify-end gap-2.5">
                            <button
                                type="button"
                                onClick={() => setModalOpen(false)}
                                className="px-4 py-2.5 rounded-[12px] bg-[#1f2830] hover:bg-[#263038] text-[13px] font-semibold text-[#d1d5db] cursor-pointer"
                            >
                                İptal
                            </button>
                            <button
                                type="submit"
                                disabled={saving || editionImpactLoading}
                                className="bg-[#f5c518] hover:brightness-105 disabled:opacity-60 text-[#0e1518] font-bold text-[13px] px-6 py-2.5 rounded-[12px] flex items-center justify-center gap-2 cursor-pointer"
                            >
                                {(saving || editionImpactLoading) && <Loader2 className="size-4 animate-spin" />}
                                {editionImpactLoading
                                    ? 'Rapor Hazırlanıyor...'
                                    : saving
                                    ? 'Kaydediliyor...'
                                    : (editingItem ? 'Güncelle' : 'Ekle')}
                            </button>
                        </div>
                    </form>
                </div>
            )}

            {editionImpact && (
                <div className="fixed inset-0 z-[60] bg-black/75 backdrop-blur-sm flex items-center justify-center p-4">
                    <div className="bg-[#161e24] border border-[#2a343c] rounded-[20px] w-full max-w-4xl max-h-[90vh] flex flex-col overflow-hidden shadow-2xl">
                        <div className="px-6 py-4 border-b border-[#2a343c] flex items-center justify-between gap-3 shrink-0">
                            <div>
                                <h3 className="font-bold text-[17px] text-[#f9f8ff]">
                                    Sürüm Değişikliği Etki Raporu
                                </h3>
                                <p className="text-[12px] text-[#959ca3] mt-0.5">
                                    Onaylamadan önce etkilenecek tüm ses ve altyazı dosyalarını inceleyin.
                                </p>
                            </div>
                            <button
                                type="button"
                                disabled={saving}
                                onClick={() => setEditionImpact(null)}
                                className="text-[#959ca3] hover:text-[#f9f8ff] p-1 rounded-[8px] hover:bg-[#1f2830] cursor-pointer"
                            >
                                <X className="size-5" />
                            </button>
                        </div>

                        <div className="px-6 py-4 overflow-y-auto flex-1 flex flex-col gap-4">
                            <div className="grid grid-cols-2 sm:grid-cols-4 gap-3">
                                <div className="bg-[#0e1518] border border-[#2a343c] rounded-[12px] p-3">
                                    <div className="text-[11px] text-[#959ca3]">Sürüm Adı</div>
                                    <div className="text-[13px] font-semibold text-[#f9f8ff] mt-1 flex items-center gap-1.5 flex-wrap">
                                        <span className="text-[#959ca3] line-through">{editionImpact.summary.old_name}</span>
                                        <ArrowRight className="size-3.5 text-[#f5c518]" />
                                        <span className="text-[#f5c518]">{editionImpact.summary.new_name}</span>
                                    </div>
                                </div>
                                <div className="bg-[#0e1518] border border-[#2a343c] rounded-[12px] p-3">
                                    <div className="text-[11px] text-[#959ca3]">Etkilenen Ses Kaydı</div>
                                    <div className="text-[18px] font-bold text-[#f9f8ff] mt-0.5">
                                        {editionImpact.summary.affected_tracks_count}
                                    </div>
                                </div>
                                <div className="bg-[#0e1518] border border-[#2a343c] rounded-[12px] p-3">
                                    <div className="text-[11px] text-[#959ca3]">Değişecek Dosya</div>
                                    <div className="text-[18px] font-bold text-[#f5c518] mt-0.5">
                                        {editionImpact.summary.total_files}
                                    </div>
                                    <div className="text-[11px] text-[#959ca3]">
                                        {editionImpact.summary.audio_count} ses • {editionImpact.summary.subtitle_count} altyazı
                                    </div>
                                </div>
                                <div className="bg-[#0e1518] border border-[#2a343c] rounded-[12px] p-3">
                                    <div className="text-[11px] text-[#959ca3]">Çakışma</div>
                                    <div className={`text-[18px] font-bold mt-0.5 ${editionImpact.summary.conflict_count > 0 ? 'text-red-400' : 'text-emerald-400'}`}>
                                        {editionImpact.summary.conflict_count}
                                    </div>
                                </div>
                            </div>

                            {editionImpact.summary.conflict_count > 0 && (
                                <div className="bg-amber-500/10 border border-amber-500/30 rounded-[12px] px-4 py-2.5 flex items-center gap-2.5 text-[12px] text-amber-200">
                                    <AlertTriangle className="size-4 text-amber-400 shrink-0" />
                                    <span>
                                        Çakışma tespit edilen {editionImpact.summary.conflict_count} dosya otomatik olarak atlanacak, yalnızca çakışmasız dosyalar yeniden adlandırılacaktır.
                                    </span>
                                </div>
                            )}

                            {editionImpact.items.length === 0 ? (
                                <div className="bg-[#0e1518] border border-[#2a343c] rounded-[14px] p-6 text-center text-[13px] text-[#959ca3]">
                                    Bu değişiklikten dosya adı etkilenecek bir ses veya altyazı dosyası bulunmuyor. Onayladığınızda yalnızca sürüm tanımı ve ilişkili ses etiketi güncellenecektir.
                                </div>
                            ) : (
                                <div className="relative border border-[#2a343c] rounded-[14px] overflow-hidden bg-[#0e1518]">
                                    {editionImpactLoading && (
                                        <div className="absolute inset-0 bg-[#0e1518]/65 flex items-center justify-center z-10">
                                            <Loader2 className="size-5 animate-spin text-[#f5c518]" />
                                        </div>
                                    )}
                                    <div className="overflow-x-auto">
                                        <table className="w-full text-left text-[12px]">
                                            <thead className="bg-[#161e24] text-[#959ca3] border-b border-[#2a343c]">
                                                <tr>
                                                    <th className="px-3.5 py-2.5 font-semibold">Tür</th>
                                                    <th className="px-3.5 py-2.5 font-semibold">İçerik</th>
                                                    <th className="px-3.5 py-2.5 font-semibold">Neydi (Mevcut)</th>
                                                    <th className="px-3.5 py-2.5 font-semibold">Ne Olacak (Yeni)</th>
                                                    <th className="px-3.5 py-2.5 font-semibold">Depo</th>
                                                </tr>
                                            </thead>
                                            <tbody className="divide-y divide-[#2a343c]/60">
                                                {editionImpact.items.map((row) => (
                                                    <tr key={`${row.item_type}-${row.item_id}`} className={row.has_conflict ? 'bg-red-500/5' : ''}>
                                                        <td className="px-3.5 py-2.5 whitespace-nowrap">
                                                            <span
                                                                className={`inline-flex px-2 py-0.5 rounded-[6px] text-[10px] font-bold ${
                                                                    row.item_type === 'audio'
                                                                        ? 'bg-[#f5c518]/15 text-[#f5c518]'
                                                                        : 'bg-sky-500/15 text-sky-300'
                                                                }`}
                                                            >
                                                                {row.item_type === 'audio' ? 'Ses' : 'Altyazı'}
                                                            </span>
                                                        </td>
                                                        <td className="px-3.5 py-2.5 text-[#f9f8ff] font-medium max-w-[180px] truncate" title={row.media_title}>
                                                            {row.media_title}
                                                        </td>
                                                        <td className="px-3.5 py-2.5 font-mono text-[11px] text-[#959ca3] break-all">
                                                            {row.old_file_name}
                                                        </td>
                                                        <td className="px-3.5 py-2.5 font-mono text-[11px] break-all">
                                                            <span className={row.has_conflict ? 'text-red-300' : 'text-emerald-300'}>
                                                                {row.new_file_name}
                                                            </span>
                                                            {row.has_conflict && (
                                                                <p className="text-[10px] text-red-400 font-sans mt-0.5">
                                                                    {row.conflict_reason}
                                                                </p>
                                                            )}
                                                        </td>
                                                        <td className="px-3.5 py-2.5 text-[#959ca3] whitespace-nowrap">
                                                            {row.gateway_name}
                                                        </td>
                                                    </tr>
                                                ))}
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                            )}

                            {editionImpact.meta.last_page > 1 && (
                                <Pagination
                                    page={editionImpact.meta.current_page}
                                    totalPages={editionImpact.meta.last_page}
                                    onPageChange={(nextPage) =>
                                        loadEditionImpactPage(
                                            editionImpact.editionId,
                                            editionImpact.name,
                                            editionImpact.filename_position,
                                            nextPage,
                                        )
                                    }
                                    scrollToTop={false}
                                    compact
                                />
                            )}
                        </div>

                        <div className="px-6 py-4 border-t border-[#2a343c] bg-[#161e24] shrink-0 flex items-center justify-end gap-2.5">
                            <button
                                type="button"
                                disabled={saving}
                                onClick={() => setEditionImpact(null)}
                                className="px-4 py-2.5 rounded-[12px] bg-[#1f2830] hover:bg-[#263038] text-[13px] font-semibold text-[#d1d5db] cursor-pointer disabled:opacity-50"
                            >
                                Vazgeç
                            </button>
                            <button
                                type="button"
                                disabled={saving || editionImpactLoading}
                                onClick={() => executeSave(true)}
                                className="bg-[#f5c518] hover:brightness-105 disabled:opacity-60 text-[#0e1518] font-bold text-[13px] px-6 py-2.5 rounded-[12px] flex items-center justify-center gap-2 cursor-pointer"
                            >
                                {saving && <Loader2 className="size-4 animate-spin" />}
                                {saving ? 'Uygulanıyor...' : 'Onayla ve Güncelle'}
                            </button>
                        </div>
                    </div>
                </div>
            )}
        </AdminLayout>
    );
}
