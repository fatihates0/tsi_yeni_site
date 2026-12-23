import React, { useCallback, useEffect, useMemo, useState } from 'react';
import { useEscapeKey } from '../../hooks/useEscapeKey';
import {
    Shield,
    Plus,
    Edit3,
    Trash2,
    Lock,
    Users,
    KeyRound,
    X,
    Search,
    CheckSquare,
    Square,
    AlertTriangle,
} from 'lucide-react';
import AdminLayout from './AdminLayout';
import { api } from '../../lib/api';
import { useApp } from '../../context/AppContext';
import { usePermission } from '../../hooks/usePermission';

const COLOR_PRESETS = [
    '#f5c518',
    '#10b981',
    '#3b82f6',
    '#8b5cf6',
    '#ec4899',
    '#f97316',
    '#ef4444',
    '#06b6d4',
];

function slugify(str) {
    return (str || '')
        .toLowerCase()
        .replace(/ğ/g, 'g')
        .replace(/ü/g, 'u')
        .replace(/ş/g, 's')
        .replace(/ı/g, 'i')
        .replace(/ö/g, 'o')
        .replace(/ç/g, 'c')
        .replace(/[^a-z0-9]+/g, '-')
        .replace(/^-+|-+$/g, '');
}

function normalizeRoles(res) {
    if (Array.isArray(res)) return res;
    if (Array.isArray(res?.roles)) return res.roles;
    if (Array.isArray(res?.data)) return res.data;
    return [];
}

function normalizeCatalog(res) {
    const raw = res?.catalog ?? res?.modules ?? res?.data ?? res;
    if (Array.isArray(raw)) {
        if (raw.length > 0 && Array.isArray(raw[0]?.permissions)) {
            return raw;
        }
        const grouped = {};
        for (const p of raw) {
            const mod = p.module || 'general';
            if (!grouped[mod]) {
                grouped[mod] = { module: mod, label: p.module_label || mod, permissions: [] };
            }
            grouped[mod].permissions.push(p);
        }
        return Object.values(grouped);
    }
    if (raw && typeof raw === 'object') {
        return Object.entries(raw).map(([mod, val]) => {
            if (Array.isArray(val)) {
                return { module: mod, label: mod, permissions: val };
            }
            return {
                module: mod,
                label: val?.label || mod,
                permissions: Array.isArray(val?.permissions) ? val.permissions : [],
            };
        });
    }
    return [];
}

export default function AdminRolesPage() {
    const { notify } = useApp();
    const { isSuperAdmin, hierarchyLevel, hasPermission } = usePermission();

    const [roles, setRoles] = useState([]);
    const [catalog, setCatalog] = useState([]);
    const [loading, setLoading] = useState(true);

    // Create / Edit modal state
    const [modalOpen, setModalOpen] = useState(false);
    const [editingRole, setEditingRole] = useState(null);
    const [slugEditedManually, setSlugEditedManually] = useState(false);
    const [permSearch, setPermSearch] = useState('');
    const [saving, setSaving] = useState(false);
    const [form, setForm] = useState({
        name: '',
        slug: '',
        description: '',
        hierarchy_level: 10,
        color: '#f5c518',
        permission_keys: [],
    });

    // Delete modal
    const [deleteTarget, setDeleteTarget] = useState(null);

    useEscapeKey(modalOpen, () => setModalOpen(false));
    useEscapeKey(Boolean(deleteTarget), () => setDeleteTarget(null));
    const [deleting, setDeleting] = useState(false);

    const canCreate = hasPermission('rbac.roles.create');
    const canEdit = hasPermission('rbac.roles.edit');
    const canDelete = hasPermission('rbac.roles.delete');

    const loadData = useCallback(async () => {
        setLoading(true);
        try {
            const [rolesRes, catalogRes] = await Promise.all([
                api.get('/admin/rbac/roles'),
                api.get('/admin/rbac/catalog'),
            ]);
            setRoles(normalizeRoles(rolesRes));
            setCatalog(normalizeCatalog(catalogRes));
        } catch (err) {
            notify(err.message || 'Roller yüklenemedi.', 'error');
        } finally {
            setLoading(false);
        }
    }, [notify]);

    useEffect(() => {
        loadData();
    }, [loadData]);

    const canManageRole = useCallback(
        (role) => {
            if (isSuperAdmin) return true;
            return hierarchyLevel > Number(role?.hierarchy_level ?? 0);
        },
        [isSuperAdmin, hierarchyLevel]
    );

    const openCreateModal = () => {
        setEditingRole(null);
        setSlugEditedManually(false);
        setPermSearch('');
        setForm({
            name: '',
            slug: '',
            description: '',
            hierarchy_level: Math.min(20, Math.max(1, hierarchyLevel - 1 || 10)),
            color: '#f5c518',
            permission_keys: [],
        });
        setModalOpen(true);
    };

    const openEditModal = (role) => {
        setEditingRole(role);
        setSlugEditedManually(true);
        setPermSearch('');
        const keys = (role.permissions || []).map((p) => (typeof p === 'string' ? p : p.key)).filter(Boolean);
        setForm({
            name: role.name || '',
            slug: role.slug || '',
            description: role.description || '',
            hierarchy_level: Number(role.hierarchy_level ?? 10),
            color: role.color || '#f5c518',
            permission_keys: keys,
        });
        setModalOpen(true);
    };

    const handleNameChange = (value) => {
        setForm((prev) => ({
            ...prev,
            name: value,
            slug: !editingRole && !slugEditedManually ? slugify(value) : prev.slug,
        }));
    };

    const togglePermission = (key) => {
        if (!isSuperAdmin && !hasPermission(key)) return;
        setForm((prev) => {
            const exists = prev.permission_keys.includes(key);
            return {
                ...prev,
                permission_keys: exists
                    ? prev.permission_keys.filter((k) => k !== key)
                    : [...prev.permission_keys, key],
            };
        });
    };

    const toggleModuleAll = (modPermissions) => {
        const selectableKeys = modPermissions
            .map((p) => p.key)
            .filter((k) => isSuperAdmin || hasPermission(k));
        if (selectableKeys.length === 0) return;

        const allSelected = selectableKeys.every((k) => form.permission_keys.includes(k));
        setForm((prev) => {
            if (allSelected) {
                return {
                    ...prev,
                    permission_keys: prev.permission_keys.filter((k) => !selectableKeys.includes(k)),
                };
            }
            const merged = new Set([...prev.permission_keys, ...selectableKeys]);
            return { ...prev, permission_keys: Array.from(merged) };
        });
    };

    const handleSave = async (e) => {
        e.preventDefault();
        if (!form.name.trim()) {
            notify('Rol adı zorunludur.', 'error');
            return;
        }
        setSaving(true);
        try {
            const payload = {
                name: form.name.trim(),
                ...(editingRole?.is_system ? {} : { slug: form.slug.trim() || slugify(form.name) }),
                description: form.description.trim() || null,
                hierarchy_level: Number(form.hierarchy_level),
                color: form.color || '#f5c518',
                permissions: form.permission_keys,
            };

            if (editingRole) {
                await api.put(`/admin/rbac/roles/${editingRole.id}`, payload);
                notify('Rol güncellendi.');
            } else {
                await api.post('/admin/rbac/roles', payload);
                notify('Yeni rol oluşturuldu.');
            }
            setModalOpen(false);
            await loadData();
        } catch (err) {
            notify(err.message || 'Rol kaydedilemedi.', 'error');
        } finally {
            setSaving(false);
        }
    };

    const handleDeleteConfirm = async () => {
        if (!deleteTarget) return;
        setDeleting(true);
        try {
            await api.delete(`/admin/rbac/roles/${deleteTarget.id}`);
            notify(`"${deleteTarget.name}" rolü silindi.`);
            setDeleteTarget(null);
            await loadData();
        } catch (err) {
            notify(err.message || 'Rol silinemedi.', 'error');
        } finally {
            setDeleting(false);
        }
    };

    const filteredCatalog = useMemo(() => {
        const q = permSearch.trim().toLowerCase();
        if (!q) return catalog;
        return catalog
            .map((mod) => ({
                ...mod,
                permissions: mod.permissions.filter(
                    (p) =>
                        (p.key || '').toLowerCase().includes(q) ||
                        (p.label || '').toLowerCase().includes(q) ||
                        (p.page || '').toLowerCase().includes(q)
                ),
            }))
            .filter((mod) => mod.permissions.length > 0);
    }, [catalog, permSearch]);

    return (
        <AdminLayout
            title="Roller & Yetki Matrisi"
            subtitle="Yönetici rollerini tanımlayın ve modül bazlı erişim yetkilerini yapılandırın"
        >
            <div className="flex items-center justify-between gap-3">
                <span className="text-[12px] text-[#959ca3]">
                    Toplam <strong className="text-[#f9f8ff]">{roles.length}</strong> rol tanımlı
                </span>
                {canCreate && (
                    <button
                        type="button"
                        onClick={openCreateModal}
                        className="inline-flex items-center gap-2 bg-[#f5c518] hover:brightness-105 text-[#0e1518] font-bold text-[13px] px-4 py-2.5 rounded-[12px] cursor-pointer transition-all"
                    >
                        <Plus className="size-4" />
                        Yeni Rol Oluştur
                    </button>
                )}
            </div>

            {loading ? (
                <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-12 text-center text-[#959ca3] text-[13px]">
                    Roller yükleniyor...
                </div>
            ) : roles.length === 0 ? (
                <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-12 text-center text-[#959ca3] text-[13px]">
                    Henüz tanımlanmış rol bulunmuyor.
                </div>
            ) : (
                <div className="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-4">
                    {roles.map((role) => {
                        const permCount = role.permissions_count ?? (role.permissions ? role.permissions.length : 0);
                        const adminCount = role.users_count ?? role.admins_count ?? 0;
                        const manageable = canManageRole(role);

                        return (
                            <div
                                key={role.id}
                                className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-5 flex flex-col justify-between gap-4 hover:border-[#3a4650] transition-colors"
                            >
                                <div className="flex flex-col gap-3">
                                    <div className="flex items-start justify-between gap-3">
                                        <div className="flex items-center gap-2.5 min-w-0">
                                            <span
                                                className="size-3.5 rounded-full shrink-0 ring-2 ring-white/10"
                                                style={{ backgroundColor: role.color || '#f5c518' }}
                                            />
                                            <div className="flex flex-col min-w-0">
                                                <h3 className="font-bold text-[16px] text-[#f9f8ff] truncate">
                                                    {role.name}
                                                </h3>
                                                <span className="text-[11px] font-mono text-[#6c757d] truncate">
                                                    {role.slug}
                                                </span>
                                            </div>
                                        </div>

                                        <div className="flex items-center gap-1.5 shrink-0">
                                            {role.is_system && (
                                                <span className="inline-flex items-center gap-1 bg-[#f5c518]/15 text-[#f5c518] text-[10px] font-bold px-2 py-0.5 rounded-[6px]">
                                                    <Lock className="size-3" /> Sistem
                                                </span>
                                            )}
                                            <span className="inline-flex items-center gap-1 bg-[#1f2830] text-[#f9f8ff] text-[11px] font-bold px-2 py-0.5 rounded-[6px]">
                                                <Shield className="size-3 text-[#f5c518]" /> Sv.{role.hierarchy_level}
                                            </span>
                                        </div>
                                    </div>

                                    <p className="text-[13px] text-[#959ca3] line-clamp-2 min-h-[38px]">
                                        {role.description || 'Bu rol için açıklama eklenmemiş.'}
                                    </p>
                                </div>

                                <div className="flex items-center justify-between pt-3 border-t border-[#2a343c]/70">
                                    <div className="flex items-center gap-3 text-[12px] text-[#959ca3]">
                                        <span className="inline-flex items-center gap-1">
                                            <Users className="size-3.5 text-[#6c757d]" />
                                            <strong className="text-[#f9f8ff]">{adminCount}</strong> yönetici
                                        </span>
                                        <span className="inline-flex items-center gap-1">
                                            <KeyRound className="size-3.5 text-[#6c757d]" />
                                            <strong className="text-[#f9f8ff]">{permCount}</strong> yetki
                                        </span>
                                    </div>

                                    <div className="flex items-center gap-1.5">
                                        {canEdit && manageable && (
                                            <button
                                                type="button"
                                                onClick={() => openEditModal(role)}
                                                className="inline-flex items-center gap-1 bg-[#1f2830] hover:bg-[#2a343c] text-[#f9f8ff] font-semibold text-[12px] px-2.5 py-1.5 rounded-[10px] cursor-pointer"
                                            >
                                                <Edit3 className="size-3.5" /> Düzenle
                                            </button>
                                        )}
                                        {canDelete && !role.is_system && manageable && (
                                            <button
                                                type="button"
                                                onClick={() => setDeleteTarget(role)}
                                                title="Rolü Sil"
                                                className="inline-flex items-center justify-center bg-red-500/15 text-red-400 hover:bg-red-500/25 p-1.5 rounded-[10px] cursor-pointer"
                                            >
                                                <Trash2 className="size-3.5" />
                                            </button>
                                        )}
                                    </div>
                                </div>
                            </div>
                        );
                    })}
                </div>
            )}

            {/* Create / Edit Role Modal */}
            {modalOpen && (
                <div className="fixed inset-0 z-50 bg-black/70 backdrop-blur-sm flex items-center justify-center p-4">
                    <div className="bg-[#161e24] border border-[#2a343c] rounded-[24px] max-w-4xl w-full max-h-[92vh] flex flex-col overflow-hidden shadow-2xl">
                        <div className="flex items-center justify-between px-6 py-4 border-b border-[#2a343c]">
                            <div>
                                <h3 className="font-bold text-[17px] text-[#f9f8ff]">
                                    {editingRole ? `Rolü Düzenle: ${editingRole.name}` : 'Yeni Rol Oluştur'}
                                </h3>
                                <p className="text-[12px] text-[#959ca3]">
                                    Seçili yetki sayısı: <strong className="text-[#f5c518]">{form.permission_keys.length}</strong>
                                </p>
                            </div>
                            <button
                                type="button"
                                onClick={() => setModalOpen(false)}
                                className="text-[#959ca3] hover:text-[#f9f8ff] cursor-pointer"
                            >
                                <X className="size-5" />
                            </button>
                        </div>

                        <form onSubmit={handleSave} className="flex-1 overflow-y-auto p-6 flex flex-col gap-5">
                            <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
                                <div className="flex flex-col gap-1.5 lg:col-span-2">
                                    <label className="text-[12px] font-semibold text-[#959ca3]">Rol Adı</label>
                                    <input
                                        type="text"
                                        required
                                        value={form.name}
                                        onChange={(e) => handleNameChange(e.target.value)}
                                        placeholder="Örn: İçerik Moderatörü"
                                        className="bg-[#0e1518] border border-[#2a343c] focus:border-[#f5c518] rounded-[12px] px-3.5 py-2.5 text-[13px] text-[#f9f8ff] outline-none"
                                    />
                                </div>

                                <div className="flex flex-col gap-1.5">
                                    <label className="text-[12px] font-semibold text-[#959ca3]">Slug</label>
                                    <input
                                        type="text"
                                        disabled={Boolean(editingRole?.is_system)}
                                        value={form.slug}
                                        onChange={(e) => {
                                            setSlugEditedManually(true);
                                            setForm((p) => ({ ...p, slug: e.target.value }));
                                        }}
                                        placeholder="icerik-moderatoru"
                                        className="bg-[#0e1518] border border-[#2a343c] focus:border-[#f5c518] rounded-[12px] px-3.5 py-2.5 text-[13px] text-[#f9f8ff] font-mono outline-none disabled:opacity-50"
                                    />
                                </div>

                                <div className="flex flex-col gap-1.5">
                                    <label className="text-[12px] font-semibold text-[#959ca3]">
                                        Hiyerarşi Seviyesi
                                    </label>
                                    <input
                                        type="number"
                                        min={1}
                                        max={isSuperAdmin ? 100 : Math.max(1, hierarchyLevel - 1)}
                                        value={form.hierarchy_level}
                                        onChange={(e) => setForm((p) => ({ ...p, hierarchy_level: e.target.value }))}
                                        className="bg-[#0e1518] border border-[#2a343c] focus:border-[#f5c518] rounded-[12px] px-3.5 py-2.5 text-[13px] text-[#f9f8ff] outline-none"
                                    />
                                </div>
                            </div>

                            <div className="grid grid-cols-1 sm:grid-cols-3 gap-3 items-end">
                                <div className="flex flex-col gap-1.5 sm:col-span-2">
                                    <label className="text-[12px] font-semibold text-[#959ca3]">Açıklama</label>
                                    <input
                                        type="text"
                                        value={form.description}
                                        onChange={(e) => setForm((p) => ({ ...p, description: e.target.value }))}
                                        placeholder="Bu rolün sorumluluk alanını kısaca açıklayın..."
                                        className="bg-[#0e1518] border border-[#2a343c] focus:border-[#f5c518] rounded-[12px] px-3.5 py-2.5 text-[13px] text-[#f9f8ff] outline-none"
                                    />
                                </div>

                                <div className="flex flex-col gap-1.5">
                                    <label className="text-[12px] font-semibold text-[#959ca3]">Rozet Rengi</label>
                                    <div className="flex items-center gap-1.5 bg-[#0e1518] border border-[#2a343c] rounded-[12px] px-3 py-2">
                                        {COLOR_PRESETS.map((c) => (
                                            <button
                                                key={c}
                                                type="button"
                                                onClick={() => setForm((p) => ({ ...p, color: c }))}
                                                className={`size-5 rounded-full cursor-pointer transition-transform ${
                                                    form.color === c ? 'scale-110 ring-2 ring-white' : 'opacity-70 hover:opacity-100'
                                                }`}
                                                style={{ backgroundColor: c }}
                                            />
                                        ))}
                                    </div>
                                </div>
                            </div>

                            {/* Permission Matrix */}
                            <div className="flex flex-col gap-3 pt-2 border-t border-[#2a343c]">
                                <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                                    <h4 className="font-bold text-[14px] text-[#f9f8ff]">Yetki Matrisi</h4>
                                    <div className="relative w-full sm:w-64">
                                        <Search className="size-3.5 text-[#959ca3] absolute left-3 top-1/2 -translate-y-1/2 pointer-events-none" />
                                        <input
                                            type="text"
                                            value={permSearch}
                                            onChange={(e) => setPermSearch(e.target.value)}
                                            placeholder="Yetki filtrele..."
                                            className="w-full bg-[#0e1518] border border-[#2a343c] focus:border-[#f5c518] rounded-[10px] pl-8 pr-3 py-1.5 text-[12px] text-[#f9f8ff] outline-none"
                                        />
                                    </div>
                                </div>

                                <div className="grid grid-cols-1 md:grid-cols-2 gap-3">
                                    {filteredCatalog.map((mod) => {
                                        const selectableKeys = mod.permissions
                                            .map((p) => p.key)
                                            .filter((k) => isSuperAdmin || hasPermission(k));
                                        const allSelected =
                                            selectableKeys.length > 0 &&
                                            selectableKeys.every((k) => form.permission_keys.includes(k));

                                        return (
                                            <div
                                                key={mod.module}
                                                className="bg-[#0e1518] border border-[#2a343c] rounded-[14px] overflow-hidden flex flex-col"
                                            >
                                                <div className="px-3.5 py-2.5 bg-[#1a2329] border-b border-[#2a343c] flex items-center justify-between">
                                                    <span className="font-bold text-[13px] text-[#f9f8ff]">
                                                        {mod.label}
                                                    </span>
                                                    {selectableKeys.length > 0 && (
                                                        <button
                                                            type="button"
                                                            onClick={() => toggleModuleAll(mod.permissions)}
                                                            className="inline-flex items-center gap-1 text-[11px] font-semibold text-[#f5c518] hover:underline cursor-pointer"
                                                        >
                                                            {allSelected ? (
                                                                <>
                                                                    <CheckSquare className="size-3.5" /> Tümünü Kaldır
                                                                </>
                                                            ) : (
                                                                <>
                                                                    <Square className="size-3.5" /> Tümünü Seç
                                                                </>
                                                            )}
                                                        </button>
                                                    )}
                                                </div>

                                                <div className="p-2.5 flex flex-col gap-1.5">
                                                    {mod.permissions.map((perm) => {
                                                        const checked = form.permission_keys.includes(perm.key);
                                                        const allowedToGrant = isSuperAdmin || hasPermission(perm.key);

                                                        return (
                                                            <label
                                                                key={perm.key}
                                                                title={!allowedToGrant ? 'Sahip olmadığınız bir yetkiyi role ekleyemezsiniz' : ''}
                                                                className={`flex items-start gap-2.5 px-2.5 py-1.5 rounded-[8px] transition-colors ${
                                                                    !allowedToGrant
                                                                        ? 'opacity-40 cursor-not-allowed'
                                                                        : checked
                                                                          ? 'bg-[#f5c518]/10 cursor-pointer'
                                                                          : 'hover:bg-[#161e24] cursor-pointer'
                                                                }`}
                                                            >
                                                                <input
                                                                    type="checkbox"
                                                                    disabled={!allowedToGrant}
                                                                    checked={checked}
                                                                    onChange={() => togglePermission(perm.key)}
                                                                    className="accent-[#f5c518] mt-0.5 shrink-0"
                                                                />
                                                                <div className="flex flex-col min-w-0">
                                                                    <div className="flex items-center gap-1.5 flex-wrap">
                                                                        <span className="text-[12px] font-medium text-[#f9f8ff]">
                                                                            {perm.label || perm.key}
                                                                        </span>
                                                                        {perm.is_sensitive && (
                                                                            <span className="bg-red-500/15 text-red-400 text-[9px] font-bold px-1.5 py-0.2 rounded">
                                                                                Hassas
                                                                            </span>
                                                                        )}
                                                                    </div>
                                                                    <span className="text-[10px] font-mono text-[#6c757d]">
                                                                        {perm.key}
                                                                    </span>
                                                                </div>
                                                            </label>
                                                        );
                                                    })}
                                                </div>
                                            </div>
                                        );
                                    })}
                                </div>
                            </div>

                            <div className="flex items-center justify-end gap-2 pt-3 border-t border-[#2a343c]">
                                <button
                                    type="button"
                                    onClick={() => setModalOpen(false)}
                                    className="bg-[#1f2830] text-[#f9f8ff] font-medium text-[13px] px-4 py-2.5 rounded-[12px] cursor-pointer"
                                >
                                    İptal
                                </button>
                                <button
                                    type="submit"
                                    disabled={saving}
                                    className="bg-[#f5c518] text-[#0e1518] font-bold text-[13px] px-5 py-2.5 rounded-[12px] cursor-pointer disabled:opacity-50"
                                >
                                    {saving ? 'Kaydediliyor...' : editingRole ? 'Değişiklikleri Kaydet' : 'Rolü Oluştur'}
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            )}

            {/* Confirm Delete Modal */}
            {deleteTarget && (
                <div className="fixed inset-0 z-50 bg-black/70 backdrop-blur-sm flex items-center justify-center p-4">
                    <div className="bg-[#161e24] border border-[#2a343c] rounded-[24px] max-w-md w-full p-6 flex flex-col gap-4 shadow-2xl">
                        <div className="flex items-center gap-3 text-red-400">
                            <div className="size-10 rounded-xl bg-red-500/15 flex items-center justify-center shrink-0">
                                <AlertTriangle className="size-5" />
                            </div>
                            <div>
                                <h3 className="font-bold text-[16px] text-[#f9f8ff]">Rolü Sil</h3>
                                <p className="text-[12px] text-[#959ca3]">{deleteTarget.name}</p>
                            </div>
                        </div>
                        <p className="text-[13px] text-[#959ca3] leading-relaxed">
                            Bu rol kalıcı olarak silinecek ve bu role sahip yöneticilerden kaldırılacaktır. Devam etmek istiyor musunuz?
                        </p>
                        <div className="flex justify-end gap-2 pt-2">
                            <button
                                type="button"
                                onClick={() => setDeleteTarget(null)}
                                className="bg-[#1f2830] text-[#f9f8ff] font-medium text-[13px] px-4 py-2 rounded-[12px] cursor-pointer"
                            >
                                Vazgeç
                            </button>
                            <button
                                type="button"
                                disabled={deleting}
                                onClick={handleDeleteConfirm}
                                className="bg-red-500 hover:bg-red-600 text-white font-bold text-[13px] px-4 py-2 rounded-[12px] cursor-pointer disabled:opacity-50"
                            >
                                {deleting ? 'Siliniyor...' : 'Rolü Sil'}
                            </button>
                        </div>
                    </div>
                </div>
            )}
        </AdminLayout>
    );
}
