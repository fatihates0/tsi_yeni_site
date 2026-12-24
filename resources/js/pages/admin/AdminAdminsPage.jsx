import React, { useCallback, useEffect, useMemo, useState } from 'react';
import { useEscapeKey } from '../../hooks/useEscapeKey';
import {
    Shield,
    ShieldCheck,
    UserPlus,
    Search,
    X,
    Edit3,
    KeyRound,
    Power,
    Trash2,
    Crown,
    Lock,
    Check,
    Ban,
    AlertTriangle,
} from 'lucide-react';
import AdminLayout from './AdminLayout';
import { api } from '../../lib/api';
import { useApp } from '../../context/AppContext';
import { usePermission } from '../../hooks/usePermission';

const ADMIN_STATUS_BADGE = {
    active: { label: 'Aktif', cls: 'bg-emerald-500/15 text-emerald-400' },
    suspended: { label: 'Askıda', cls: 'bg-red-500/15 text-red-400' },
};

function normalizeList(res, keys = ['data', 'admins', 'roles', 'items']) {
    if (Array.isArray(res)) return res;
    for (const k of keys) {
        if (Array.isArray(res?.[k])) return res[k];
    }
    if (Array.isArray(res?.data?.data)) return res.data.data;
    return [];
}

function normalizeCatalog(res) {
    const raw = res?.catalog ?? res?.modules ?? res?.data ?? res;
    if (Array.isArray(raw)) {
        // Either [{ module, label, permissions: [...] }] or flat permission list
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

export default function AdminAdminsPage() {
    const { user: currentUser, notify } = useApp();
    const { isSuperAdmin, hierarchyLevel, hasPermission } = usePermission();

    const [admins, setAdmins] = useState([]);
    const [roles, setRoles] = useState([]);
    const [catalog, setCatalog] = useState([]);
    const [loading, setLoading] = useState(true);

    const [search, setSearch] = useState('');
    const [statusFilter, setStatusFilter] = useState('all');
    const [roleFilter, setRoleFilter] = useState('all');

    // Create / Promote modal
    const [createOpen, setCreateOpen] = useState(false);
    const [createMode, setCreateMode] = useState('promote'); // 'promote' | 'create'
    const [userQuery, setUserQuery] = useState('');
    const [userResults, setUserResults] = useState([]);
    const [searchingUsers, setSearchingUsers] = useState(false);
    const [selectedPromoteUser, setSelectedPromoteUser] = useState(null);
    const [createForm, setCreateForm] = useState({
        name: '',
        email: '',
        password: '',
        hierarchy_level: 10,
        is_super_admin: false,
        admin_notes: '',
        role_ids: [],
    });
    const [savingCreate, setSavingCreate] = useState(false);

    // Edit modal
    const [editTarget, setEditTarget] = useState(null);
    const [editForm, setEditForm] = useState({
        hierarchy_level: 10,
        is_super_admin: false,
        admin_notes: '',
        role_ids: [],
    });
    const [savingEdit, setSavingEdit] = useState(false);

    // Direct permission overrides drawer/modal
    const [permTarget, setPermTarget] = useState(null);
    const [permLoading, setPermLoading] = useState(false);
    const [permSaving, setPermSaving] = useState(false);
    const [rolePermKeys, setRolePermKeys] = useState([]);
    const [overrides, setOverrides] = useState({}); // { [key]: { effect: 'inherit'|'allow'|'deny', reason: '', permission_id } }
    const [permSearch, setPermSearch] = useState('');

    // Confirm demote/delete modal
    const [deleteTarget, setDeleteTarget] = useState(null);

    useEscapeKey(createOpen, () => setCreateOpen(false));
    useEscapeKey(Boolean(editTarget), () => setEditTarget(null));
    useEscapeKey(Boolean(permTarget), () => setPermTarget(null));
    useEscapeKey(Boolean(deleteTarget), () => setDeleteTarget(null));
    const [deleting, setDeleting] = useState(false);

    const canCreate = hasPermission('rbac.admins.create');
    const canEdit = hasPermission('rbac.admins.edit');
    const canDelete = hasPermission('rbac.admins.delete');
    const canAssignPerms = hasPermission('rbac.admins.edit');

    const loadData = useCallback(async () => {
        setLoading(true);
        try {
            const [adminsRes, rolesRes, catalogRes] = await Promise.all([
                api.get('/admin/rbac/admins'),
                api.get('/admin/rbac/roles').catch(() => []),
                api.get('/admin/rbac/catalog').catch(() => []),
            ]);
            setAdmins(normalizeList(adminsRes, ['admins', 'data']));
            setRoles(normalizeList(rolesRes, ['roles', 'data']));
            setCatalog(normalizeCatalog(catalogRes));
        } catch (err) {
            notify(err.message || 'Yöneticiler yüklenemedi.', 'error');
        } finally {
            setLoading(false);
        }
    }, [notify]);

    useEffect(() => {
        loadData();
    }, [loadData]);

    // Search regular users for promotion
    useEffect(() => {
        if (!createOpen || createMode !== 'promote') return;
        const q = userQuery.trim();
        if (q.length < 2) {
            setUserResults([]);
            return;
        }
        const timer = setTimeout(async () => {
            setSearchingUsers(true);
            try {
                const res = await api.get(`/admin/users?search=${encodeURIComponent(q)}&per_page=10`);
                const list = normalizeList(res, ['data', 'users']);
                setUserResults(list.filter((u) => u.role !== 'admin'));
            } catch {
                setUserResults([]);
            } finally {
                setSearchingUsers(false);
            }
        }, 300);
        return () => clearTimeout(timer);
    }, [createOpen, createMode, userQuery]);

    const canManageTarget = useCallback(
        (target) => {
            if (!target) return false;
            if (isSuperAdmin) return true;
            if (target.is_super_admin) return false;
            return hierarchyLevel > Number(target.hierarchy_level ?? 0);
        },
        [isSuperAdmin, hierarchyLevel]
    );

    const filteredAdmins = useMemo(() => {
        const q = search.trim().toLowerCase();
        return admins.filter((a) => {
            if (statusFilter !== 'all' && (a.admin_status || 'active') !== statusFilter) {
                return false;
            }
            if (roleFilter !== 'all') {
                const hasRole = (a.roles || []).some((r) => String(r.id) === String(roleFilter));
                if (!hasRole) return false;
            }
            if (!q) return true;
            const roleNames = (a.roles || []).map((r) => r.name?.toLowerCase() || '').join(' ');
            return (
                (a.name || '').toLowerCase().includes(q) ||
                (a.email || '').toLowerCase().includes(q) ||
                String(a.id).includes(q) ||
                roleNames.includes(q)
            );
        });
    }, [admins, search, statusFilter, roleFilter]);

    const openCreateModal = () => {
        setCreateMode('promote');
        setUserQuery('');
        setUserResults([]);
        setSelectedPromoteUser(null);
        setCreateForm({
            name: '',
            email: '',
            password: '',
            hierarchy_level: Math.min(10, Math.max(1, hierarchyLevel - 1 || 10)),
            is_super_admin: false,
            admin_notes: '',
            role_ids: [],
        });
        setCreateOpen(true);
    };

    const toggleFormRole = (setter, roleId) => {
        setter((prev) => {
            const exists = prev.role_ids.includes(roleId);
            return {
                ...prev,
                role_ids: exists
                    ? prev.role_ids.filter((id) => id !== roleId)
                    : [...prev.role_ids, roleId],
            };
        });
    };

    const handleCreateSubmit = async (e) => {
        e.preventDefault();
        if (createMode === 'promote' && !selectedPromoteUser) {
            notify('Lütfen yönetici yapılacak üyeyi seçin.', 'error');
            return;
        }
        if (createMode === 'create' && (!createForm.name.trim() || !createForm.email.trim() || !createForm.password)) {
            notify('Ad, e-posta ve şifre alanları zorunludur.', 'error');
            return;
        }

        setSavingCreate(true);
        try {
            const payload =
                createMode === 'promote'
                    ? {
                          mode: 'promote',
                          user_id: selectedPromoteUser.id,
                          role_ids: createForm.role_ids,
                          hierarchy_level: Number(createForm.hierarchy_level),
                          admin_notes: createForm.admin_notes || null,
                          ...(isSuperAdmin ? { is_super_admin: createForm.is_super_admin } : {}),
                      }
                    : {
                          mode: 'create',
                          name: createForm.name.trim(),
                          email: createForm.email.trim(),
                          password: createForm.password,
                          role_ids: createForm.role_ids,
                          hierarchy_level: Number(createForm.hierarchy_level),
                          admin_notes: createForm.admin_notes || null,
                          ...(isSuperAdmin ? { is_super_admin: createForm.is_super_admin } : {}),
                      };

            await api.post('/admin/rbac/admins', payload);
            notify(createMode === 'promote' ? 'Üye yönetici olarak yükseltildi.' : 'Yeni yönetici oluşturuldu.');
            setCreateOpen(false);
            await loadData();
        } catch (err) {
            notify(err.message || 'Yönetici eklenemedi.', 'error');
        } finally {
            setSavingCreate(false);
        }
    };

    const openEditModal = (admin) => {
        setEditTarget(admin);
        setEditForm({
            hierarchy_level: Number(admin.hierarchy_level ?? 10),
            is_super_admin: Boolean(admin.is_super_admin),
            admin_notes: admin.admin_notes || '',
            role_ids: (admin.roles || []).map((r) => r.id),
        });
    };

    const handleEditSubmit = async (e) => {
        e.preventDefault();
        if (!editTarget) return;
        setSavingEdit(true);
        try {
            const payload = {
                role_ids: editForm.role_ids,
                hierarchy_level: Number(editForm.hierarchy_level),
                admin_notes: editForm.admin_notes || null,
                ...(isSuperAdmin ? { is_super_admin: editForm.is_super_admin } : {}),
            };
            await api.put(`/admin/rbac/admins/${editTarget.id}`, payload);
            notify('Yönetici bilgileri güncellendi.');
            setEditTarget(null);
            await loadData();
        } catch (err) {
            notify(err.message || 'Yönetici güncellenemedi.', 'error');
        } finally {
            setSavingEdit(false);
        }
    };

    const handleToggleStatus = async (admin) => {
        try {
            const res = await api.post(`/admin/rbac/admins/${admin.id}/toggle-status`, {});
            const nextStatus = res?.admin?.admin_status ?? res?.admin_status ?? (admin.admin_status === 'suspended' ? 'active' : 'suspended');
            notify(nextStatus === 'suspended' ? `${admin.name} askıya alındı.` : `${admin.name} aktifleştirildi.`);
            await loadData();
        } catch (err) {
            notify(err.message || 'Durum değiştirilemedi.', 'error');
        }
    };

    const handleDeleteConfirm = async () => {
        if (!deleteTarget) return;
        setDeleting(true);
        try {
            await api.delete(`/admin/rbac/admins/${deleteTarget.id}`);
            notify(`${deleteTarget.name} yöneticilikten çıkarıldı.`);
            setDeleteTarget(null);
            await loadData();
        } catch (err) {
            notify(err.message || 'Yönetici kaldırılamadı.', 'error');
        } finally {
            setDeleting(false);
        }
    };

    const openPermissionsDrawer = async (admin) => {
        setPermTarget(admin);
        setPermSearch('');
        setPermLoading(true);
        try {
            const res = await api.get(`/admin/rbac/admins/${admin.id}/permissions`);
            const inherited = Array.isArray(res?.role_permissions)
                ? res.role_permissions
                : Array.isArray(res?.inherited)
                  ? res.inherited
                  : [];
            setRolePermKeys(inherited);

            const rawOverrides = Array.isArray(res?.overrides)
                ? res.overrides
                : Array.isArray(res?.direct_permissions)
                  ? res.direct_permissions
                  : [];

            const map = {};
            for (const o of rawOverrides) {
                const key = o.permission_key || o.key || o.permission?.key;
                if (key) {
                    map[key] = {
                        effect: o.effect || 'inherit',
                        reason: o.reason || '',
                        permission_id: o.permission_id || o.permission?.id || o.id,
                    };
                }
            }
            setOverrides(map);
        } catch (err) {
            notify(err.message || 'Yetki istisnaları yüklenemedi.', 'error');
            setPermTarget(null);
        } finally {
            setPermLoading(false);
        }
    };

    const setOverrideEffect = (perm, effect) => {
        setOverrides((prev) => ({
            ...prev,
            [perm.key]: {
                effect,
                reason: prev[perm.key]?.reason || '',
                permission_id: perm.id,
            },
        }));
    };

    const setOverrideReason = (perm, reason) => {
        setOverrides((prev) => ({
            ...prev,
            [perm.key]: {
                effect: prev[perm.key]?.effect || 'inherit',
                reason,
                permission_id: perm.id,
            },
        }));
    };

    const handleSaveOverrides = async () => {
        if (!permTarget) return;
        setPermSaving(true);
        try {
            const payloadOverrides = Object.entries(overrides)
                .filter(([, val]) => val.effect === 'allow' || val.effect === 'deny')
                .map(([key, val]) => ({
                    permission_id: val.permission_id,
                    permission_key: key,
                    effect: val.effect,
                    reason: val.reason?.trim() || null,
                }));

            await api.put(`/admin/rbac/admins/${permTarget.id}/permissions`, {
                overrides: payloadOverrides,
            });
            notify('Özel yetki istisnaları kaydedildi.');
            setPermTarget(null);
            await loadData();
        } catch (err) {
            notify(err.message || 'Yetki istisnaları kaydedilemedi.', 'error');
        } finally {
            setPermSaving(false);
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
                        (p.label || '').toLowerCase().includes(q)
                ),
            }))
            .filter((mod) => mod.permissions.length > 0);
    }, [catalog, permSearch]);

    return (
        <AdminLayout
            title="Yönetici Kadrosu"
            subtitle="Yöneticileri, hiyerarşi seviyelerini, atanmış rolleri ve kişiye özel yetki istisnalarını yönetin"
        >
            {/* Top Bar */}
            <div className="flex flex-col lg:flex-row lg:items-center justify-between gap-3">
                <div className="flex flex-col sm:flex-row items-stretch sm:items-center gap-3 flex-1">
                    <div className="relative w-full sm:max-w-xs">
                        <Search className="size-4 text-[#959ca3] absolute left-3.5 top-1/2 -translate-y-1/2 pointer-events-none" />
                        <input
                            type="text"
                            value={search}
                            onChange={(e) => setSearch(e.target.value)}
                            placeholder="Ad, e-posta, ID veya rol ara..."
                            className="w-full bg-[#161e24] border border-[#2a343c] focus:border-[#f5c518] rounded-[12px] pl-10 pr-9 py-2.5 text-[13px] text-[#f9f8ff] placeholder-[#6c757d] outline-none"
                        />
                        {search && (
                            <button
                                type="button"
                                onClick={() => setSearch('')}
                                className="absolute right-3 top-1/2 -translate-y-1/2 text-[#959ca3] hover:text-[#f9f8ff] cursor-pointer"
                            >
                                <X className="size-4" />
                            </button>
                        )}
                    </div>

                    <select
                        value={statusFilter}
                        onChange={(e) => setStatusFilter(e.target.value)}
                        className="bg-[#161e24] border border-[#2a343c] focus:border-[#f5c518] rounded-[12px] px-3.5 py-2.5 text-[13px] text-[#f9f8ff] outline-none cursor-pointer"
                    >
                        <option value="all">Tüm Durumlar</option>
                        <option value="active">Aktif</option>
                        <option value="suspended">Askıda</option>
                    </select>

                    <select
                        value={roleFilter}
                        onChange={(e) => setRoleFilter(e.target.value)}
                        className="bg-[#161e24] border border-[#2a343c] focus:border-[#f5c518] rounded-[12px] px-3.5 py-2.5 text-[13px] text-[#f9f8ff] outline-none cursor-pointer"
                    >
                        <option value="all">Tüm Roller</option>
                        {roles.map((r) => (
                            <option key={r.id} value={r.id}>
                                {r.name}
                            </option>
                        ))}
                    </select>
                </div>

                <div className="flex items-center justify-between sm:justify-end gap-3">
                    <span className="text-[12px] text-[#959ca3]">
                        Toplam <strong className="text-[#f9f8ff]">{filteredAdmins.length}</strong> yönetici
                    </span>
                    {canCreate && (
                        <button
                            type="button"
                            onClick={openCreateModal}
                            className="inline-flex items-center gap-2 bg-[#f5c518] hover:brightness-105 text-[#0e1518] font-bold text-[13px] px-4 py-2.5 rounded-[12px] cursor-pointer transition-all"
                        >
                            <UserPlus className="size-4" />
                            Yönetici Ekle
                        </button>
                    )}
                </div>
            </div>

            {/* Admins Table */}
            <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] overflow-x-auto">
                <table className="w-full text-left border-collapse">
                    <thead>
                        <tr className="border-b border-[#2a343c] text-[12px] text-[#959ca3]">
                            <th className="py-3.5 px-4 font-semibold">Yönetici</th>
                            <th className="py-3.5 px-4 font-semibold">Roller</th>
                            <th className="py-3.5 px-4 font-semibold">Hiyerarşi</th>
                            <th className="py-3.5 px-4 font-semibold">Durum</th>
                            <th className="py-3.5 px-4 font-semibold">Son Giriş</th>
                            <th className="py-3.5 px-4 font-semibold text-right">İşlemler</th>
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-[#2a343c]/60 text-[13px]">
                        {loading ? (
                            <tr>
                                <td colSpan={6} className="py-10 text-center text-[#959ca3]">
                                    Yöneticiler yükleniyor...
                                </td>
                            </tr>
                        ) : filteredAdmins.length === 0 ? (
                            <tr>
                                <td colSpan={6} className="py-10 text-center text-[#959ca3]">
                                    Kriterlere uygun yönetici bulunamadı.
                                </td>
                            </tr>
                        ) : (
                            filteredAdmins.map((admin) => {
                                const statusInfo = ADMIN_STATUS_BADGE[admin.admin_status || 'active'] || ADMIN_STATUS_BADGE.active;
                                const isSelf = currentUser?.id === admin.id;
                                const manageable = canManageTarget(admin);
                                const directCount = Number(admin.direct_permissions_count ?? admin.overrides_count ?? 0);

                                return (
                                    <tr key={admin.id} className="hover:bg-[#1f2830]/50">
                                        <td className="py-3.5 px-4">
                                            <div className="flex items-center gap-3">
                                                <img
                                                    src={admin.avatar_url || '/assets/images/d504ae5316acbd04.png'}
                                                    alt=""
                                                    className="size-9 rounded-full object-cover border border-[#2a343c]"
                                                />
                                                <div className="flex flex-col min-w-0">
                                                    <div className="flex items-center gap-2 flex-wrap">
                                                        <span className="font-semibold text-[#f9f8ff]">{admin.name}</span>
                                                        {admin.is_super_admin && (
                                                            <span className="inline-flex items-center gap-1 bg-[#f5c518]/15 text-[#f5c518] text-[10px] font-bold px-2 py-0.5 rounded-[6px]">
                                                                <Crown className="size-3" /> Süper Yönetici
                                                            </span>
                                                        )}
                                                        {isSelf && (
                                                            <span className="bg-[#1f2830] text-[#959ca3] text-[10px] font-semibold px-2 py-0.5 rounded-[6px]">
                                                                Siz
                                                            </span>
                                                        )}
                                                    </div>
                                                    <span className="text-[12px] text-[#959ca3] truncate">{admin.email}</span>
                                                    {admin.admin_notes && (
                                                        <span className="text-[11px] text-[#6c757d] truncate max-w-[260px]">
                                                            {admin.admin_notes}
                                                        </span>
                                                    )}
                                                </div>
                                            </div>
                                        </td>
                                        <td className="py-3.5 px-4">
                                            <div className="flex flex-wrap gap-1.5">
                                                {(admin.roles || []).length > 0 ? (
                                                    admin.roles.map((r) => (
                                                        <span
                                                            key={r.id}
                                                            className="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-[6px] text-[11px] font-semibold bg-[#1f2830] text-[#f9f8ff] border border-[#2a343c]"
                                                        >
                                                            <span
                                                                className="size-2 rounded-full shrink-0"
                                                                style={{ backgroundColor: r.color || '#f5c518' }}
                                                            />
                                                            {r.name}
                                                        </span>
                                                    ))
                                                ) : (
                                                    <span className="text-[12px] text-[#6c757d]">
                                                        {admin.is_super_admin ? 'Tam Yetki' : 'Rol atanmamış'}
                                                    </span>
                                                )}
                                                {directCount > 0 && (
                                                    <span className="px-2 py-0.5 rounded-[6px] text-[10px] font-bold bg-sky-500/15 text-sky-400">
                                                        +{directCount} istisna
                                                    </span>
                                                )}
                                            </div>
                                        </td>
                                        <td className="py-3.5 px-4">
                                            <span className="inline-flex items-center gap-1 bg-[#1f2830] text-[#f9f8ff] text-[12px] font-bold px-2.5 py-1 rounded-[8px]">
                                                <Shield className="size-3.5 text-[#f5c518]" />
                                                Sv. {admin.is_super_admin ? 100 : admin.hierarchy_level ?? 0}
                                            </span>
                                        </td>
                                        <td className="py-3.5 px-4">
                                            <span className={`text-[11px] font-bold px-2.5 py-1 rounded-[6px] ${statusInfo.cls}`}>
                                                {statusInfo.label}
                                            </span>
                                        </td>
                                        <td className="py-3.5 px-4 text-[12px] text-[#959ca3]">
                                            {admin.last_admin_login_at
                                                ? new Date(admin.last_admin_login_at).toLocaleString('tr-TR')
                                                : '—'}
                                        </td>
                                        <td className="py-3.5 px-4 text-right">
                                            <div className="inline-flex items-center justify-end gap-1.5">
                                                {canEdit && manageable && (
                                                    <button
                                                        type="button"
                                                        onClick={() => openEditModal(admin)}
                                                        title="Rol ve Hiyerarşi Düzenle"
                                                        className="inline-flex items-center gap-1 bg-[#1f2830] hover:bg-[#2a343c] text-[#f9f8ff] font-semibold text-[12px] px-2.5 py-1.5 rounded-[10px] cursor-pointer"
                                                    >
                                                        <Edit3 className="size-3.5" /> Düzenle
                                                    </button>
                                                )}
                                                {canAssignPerms && manageable && (
                                                    <button
                                                        type="button"
                                                        onClick={() => openPermissionsDrawer(admin)}
                                                        title="Kişiye Özel Yetki İstisnaları"
                                                        className="inline-flex items-center gap-1 bg-[#f5c518]/15 hover:bg-[#f5c518]/25 text-[#f5c518] font-semibold text-[12px] px-2.5 py-1.5 rounded-[10px] cursor-pointer"
                                                    >
                                                        <KeyRound className="size-3.5" /> Yetkiler
                                                    </button>
                                                )}
                                                {canEdit && !isSelf && manageable && (
                                                    <button
                                                        type="button"
                                                        onClick={() => handleToggleStatus(admin)}
                                                        title={admin.admin_status === 'suspended' ? 'Aktifleştir' : 'Askıya Al'}
                                                        className={`inline-flex items-center gap-1 font-semibold text-[12px] px-2.5 py-1.5 rounded-[10px] cursor-pointer ${
                                                            admin.admin_status === 'suspended'
                                                                ? 'bg-emerald-500/15 text-emerald-400 hover:bg-emerald-500/25'
                                                                : 'bg-orange-500/15 text-orange-400 hover:bg-orange-500/25'
                                                        }`}
                                                    >
                                                        <Power className="size-3.5" />
                                                        {admin.admin_status === 'suspended' ? 'Aktif Et' : 'Askıya Al'}
                                                    </button>
                                                )}
                                                {canDelete && !isSelf && manageable && (
                                                    <button
                                                        type="button"
                                                        onClick={() => setDeleteTarget(admin)}
                                                        title="Yöneticilikten Çıkar"
                                                        className="inline-flex items-center justify-center bg-red-500/15 text-red-400 hover:bg-red-500/25 p-1.5 rounded-[10px] cursor-pointer"
                                                    >
                                                        <Trash2 className="size-3.5" />
                                                    </button>
                                                )}
                                            </div>
                                        </td>
                                    </tr>
                                );
                            })
                        )}
                    </tbody>
                </table>
            </div>

            {/* Create / Promote Modal */}
            {createOpen && (
                <div className="fixed inset-0 z-50 bg-black/70 backdrop-blur-sm flex items-center justify-center p-4">
                    <div className="bg-[#161e24] border border-[#2a343c] rounded-[24px] max-w-xl w-full max-h-[90vh] flex flex-col overflow-hidden shadow-2xl">
                        <div className="flex items-center justify-between px-6 py-4 border-b border-[#2a343c]">
                            <h3 className="font-bold text-[17px] text-[#f9f8ff]">Yönetici Ekle</h3>
                            <button
                                type="button"
                                onClick={() => setCreateOpen(false)}
                                className="text-[#959ca3] hover:text-[#f9f8ff] cursor-pointer"
                            >
                                <X className="size-5" />
                            </button>
                        </div>

                        <div className="px-6 pt-4 flex gap-2">
                            <button
                                type="button"
                                onClick={() => setCreateMode('promote')}
                                className={`flex-1 py-2 px-3 rounded-[10px] text-[13px] font-semibold cursor-pointer transition-colors ${
                                    createMode === 'promote'
                                        ? 'bg-[#f5c518] text-[#0e1518]'
                                        : 'bg-[#1f2830] text-[#959ca3] hover:text-[#f9f8ff]'
                                }`}
                            >
                                Mevcut Üyeyi Yükselt
                            </button>
                            <button
                                type="button"
                                onClick={() => setCreateMode('create')}
                                className={`flex-1 py-2 px-3 rounded-[10px] text-[13px] font-semibold cursor-pointer transition-colors ${
                                    createMode === 'create'
                                        ? 'bg-[#f5c518] text-[#0e1518]'
                                        : 'bg-[#1f2830] text-[#959ca3] hover:text-[#f9f8ff]'
                                }`}
                            >
                                Yeni Yönetici Oluştur
                            </button>
                        </div>

                        <form onSubmit={handleCreateSubmit} className="p-6 overflow-y-auto flex flex-col gap-4">
                            {createMode === 'promote' ? (
                                <div className="flex flex-col gap-2">
                                    <label className="text-[12px] font-semibold text-[#959ca3]">Üye Ara (Ad veya E-posta)</label>
                                    <input
                                        type="text"
                                        value={userQuery}
                                        onChange={(e) => {
                                            setUserQuery(e.target.value);
                                            setSelectedPromoteUser(null);
                                        }}
                                        placeholder="En az 2 karakter yazın..."
                                        className="w-full bg-[#0e1518] border border-[#2a343c] focus:border-[#f5c518] rounded-[12px] px-3.5 py-2.5 text-[13px] text-[#f9f8ff] outline-none"
                                    />
                                    {searchingUsers && (
                                        <span className="text-[12px] text-[#959ca3]">Üyeler aranıyor...</span>
                                    )}
                                    {selectedPromoteUser ? (
                                        <div className="flex items-center justify-between bg-[#1f2830] border border-[#f5c518]/50 rounded-[12px] px-3.5 py-2.5">
                                            <div className="flex flex-col">
                                                <span className="text-[13px] font-semibold text-[#f9f8ff]">{selectedPromoteUser.name}</span>
                                                <span className="text-[11px] text-[#959ca3]">{selectedPromoteUser.email}</span>
                                            </div>
                                            <button
                                                type="button"
                                                onClick={() => setSelectedPromoteUser(null)}
                                                className="text-[#959ca3] hover:text-[#f9f8ff] cursor-pointer"
                                            >
                                                <X className="size-4" />
                                            </button>
                                        </div>
                                    ) : (
                                        userResults.length > 0 && (
                                            <div className="max-h-40 overflow-y-auto bg-[#0e1518] border border-[#2a343c] rounded-[12px] divide-y divide-[#2a343c]/60">
                                                {userResults.map((u) => (
                                                    <button
                                                        key={u.id}
                                                        type="button"
                                                        onClick={() => setSelectedPromoteUser(u)}
                                                        className="w-full text-left px-3.5 py-2 hover:bg-[#1f2830] flex items-center justify-between cursor-pointer"
                                                    >
                                                        <div>
                                                            <div className="text-[13px] font-medium text-[#f9f8ff]">{u.name}</div>
                                                            <div className="text-[11px] text-[#959ca3]">{u.email}</div>
                                                        </div>
                                                        <span className="text-[11px] text-[#f5c518] font-semibold">Seç</span>
                                                    </button>
                                                ))}
                                            </div>
                                        )
                                    )}
                                </div>
                            ) : (
                                <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                    <div className="flex flex-col gap-1.5">
                                        <label className="text-[12px] font-semibold text-[#959ca3]">Ad Soyad</label>
                                        <input
                                            type="text"
                                            required
                                            value={createForm.name}
                                            onChange={(e) => setCreateForm((p) => ({ ...p, name: e.target.value }))}
                                            className="bg-[#0e1518] border border-[#2a343c] focus:border-[#f5c518] rounded-[12px] px-3.5 py-2.5 text-[13px] text-[#f9f8ff] outline-none"
                                        />
                                    </div>
                                    <div className="flex flex-col gap-1.5">
                                        <label className="text-[12px] font-semibold text-[#959ca3]">E-posta</label>
                                        <input
                                            type="email"
                                            required
                                            value={createForm.email}
                                            onChange={(e) => setCreateForm((p) => ({ ...p, email: e.target.value }))}
                                            className="bg-[#0e1518] border border-[#2a343c] focus:border-[#f5c518] rounded-[12px] px-3.5 py-2.5 text-[13px] text-[#f9f8ff] outline-none"
                                        />
                                    </div>
                                    <div className="flex flex-col gap-1.5 sm:col-span-2">
                                        <label className="text-[12px] font-semibold text-[#959ca3]">Şifre</label>
                                        <input
                                            type="password"
                                            required
                                            minLength={8}
                                            value={createForm.password}
                                            onChange={(e) => setCreateForm((p) => ({ ...p, password: e.target.value }))}
                                            placeholder="En az 8 karakter"
                                            className="bg-[#0e1518] border border-[#2a343c] focus:border-[#f5c518] rounded-[12px] px-3.5 py-2.5 text-[13px] text-[#f9f8ff] outline-none"
                                        />
                                    </div>
                                </div>
                            )}

                            {/* Roles multi-select */}
                            <div className="flex flex-col gap-2">
                                <label className="text-[12px] font-semibold text-[#959ca3]">Atanacak Roller</label>
                                <div className="grid grid-cols-1 sm:grid-cols-2 gap-2 max-h-40 overflow-y-auto p-1">
                                    {roles.map((role) => {
                                        const checked = createForm.role_ids.includes(role.id);
                                        const disabled = !isSuperAdmin && Number(role.hierarchy_level ?? 0) >= hierarchyLevel;
                                        return (
                                            <label
                                                key={role.id}
                                                className={`flex items-center gap-2.5 px-3 py-2 rounded-[10px] border text-[12px] ${
                                                    disabled
                                                        ? 'opacity-40 cursor-not-allowed border-[#2a343c] bg-[#0e1518]'
                                                        : checked
                                                          ? 'border-[#f5c518] bg-[#f5c518]/10 text-[#f9f8ff] cursor-pointer'
                                                          : 'border-[#2a343c] bg-[#0e1518] text-[#959ca3] hover:text-[#f9f8ff] cursor-pointer'
                                                }`}
                                            >
                                                <input
                                                    type="checkbox"
                                                    disabled={disabled}
                                                    checked={checked}
                                                    onChange={() => toggleFormRole(setCreateForm, role.id)}
                                                    className="accent-[#f5c518]"
                                                />
                                                <span
                                                    className="size-2 rounded-full shrink-0"
                                                    style={{ backgroundColor: role.color || '#f5c518' }}
                                                />
                                                <span className="truncate font-medium">{role.name}</span>
                                                <span className="ml-auto text-[10px] text-[#6c757d]">Sv.{role.hierarchy_level}</span>
                                            </label>
                                        );
                                    })}
                                </div>
                            </div>

                            <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                <div className="flex flex-col gap-1.5">
                                    <label className="text-[12px] font-semibold text-[#959ca3]">
                                        Hiyerarşi Seviyesi (1–{isSuperAdmin ? 100 : Math.max(1, hierarchyLevel - 1)})
                                    </label>
                                    <input
                                        type="number"
                                        min={1}
                                        max={isSuperAdmin ? 100 : Math.max(1, hierarchyLevel - 1)}
                                        value={createForm.hierarchy_level}
                                        onChange={(e) => setCreateForm((p) => ({ ...p, hierarchy_level: e.target.value }))}
                                        className="bg-[#0e1518] border border-[#2a343c] focus:border-[#f5c518] rounded-[12px] px-3.5 py-2.5 text-[13px] text-[#f9f8ff] outline-none"
                                    />
                                </div>
                                {isSuperAdmin && (
                                    <label className="flex items-center gap-2.5 self-end pb-2.5 cursor-pointer">
                                        <input
                                            type="checkbox"
                                            checked={createForm.is_super_admin}
                                            onChange={(e) => setCreateForm((p) => ({ ...p, is_super_admin: e.target.checked }))}
                                            className="accent-[#f5c518] size-4"
                                        />
                                        <span className="text-[13px] font-semibold text-[#f5c518]">Süper Yönetici</span>
                                    </label>
                                )}
                            </div>

                            <div className="flex flex-col gap-1.5">
                                <label className="text-[12px] font-semibold text-[#959ca3]">Yönetici Notu (Opsiyonel)</label>
                                <input
                                    type="text"
                                    value={createForm.admin_notes}
                                    onChange={(e) => setCreateForm((p) => ({ ...p, admin_notes: e.target.value }))}
                                    placeholder="Örn: Gece vardiyası moderatörü"
                                    className="bg-[#0e1518] border border-[#2a343c] focus:border-[#f5c518] rounded-[12px] px-3.5 py-2.5 text-[13px] text-[#f9f8ff] outline-none"
                                />
                            </div>

                            <div className="flex items-center justify-end gap-2 pt-2 border-t border-[#2a343c]">
                                <button
                                    type="button"
                                    onClick={() => setCreateOpen(false)}
                                    className="bg-[#1f2830] text-[#f9f8ff] font-medium text-[13px] px-4 py-2.5 rounded-[12px] cursor-pointer"
                                >
                                    İptal
                                </button>
                                <button
                                    type="submit"
                                    disabled={savingCreate}
                                    className="bg-[#f5c518] text-[#0e1518] font-bold text-[13px] px-5 py-2.5 rounded-[12px] cursor-pointer disabled:opacity-50"
                                >
                                    {savingCreate ? 'Kaydediliyor...' : 'Yöneticiyi Kaydet'}
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            )}

            {/* Edit Admin Modal */}
            {editTarget && (
                <div className="fixed inset-0 z-50 bg-black/70 backdrop-blur-sm flex items-center justify-center p-4">
                    <div className="bg-[#161e24] border border-[#2a343c] rounded-[24px] max-w-lg w-full max-h-[90vh] flex flex-col overflow-hidden shadow-2xl">
                        <div className="flex items-center justify-between px-6 py-4 border-b border-[#2a343c]">
                            <div>
                                <h3 className="font-bold text-[17px] text-[#f9f8ff]">Yöneticiyi Düzenle</h3>
                                <p className="text-[12px] text-[#959ca3]">{editTarget.name} • {editTarget.email}</p>
                            </div>
                            <button
                                type="button"
                                onClick={() => setEditTarget(null)}
                                className="text-[#959ca3] hover:text-[#f9f8ff] cursor-pointer"
                            >
                                <X className="size-5" />
                            </button>
                        </div>

                        <form onSubmit={handleEditSubmit} className="p-6 overflow-y-auto flex flex-col gap-4">
                            <div className="flex flex-col gap-2">
                                <label className="text-[12px] font-semibold text-[#959ca3]">Roller</label>
                                <div className="grid grid-cols-1 sm:grid-cols-2 gap-2 max-h-44 overflow-y-auto p-1">
                                    {roles.map((role) => {
                                        const checked = editForm.role_ids.includes(role.id);
                                        const disabled = !isSuperAdmin && Number(role.hierarchy_level ?? 0) >= hierarchyLevel;
                                        return (
                                            <label
                                                key={role.id}
                                                className={`flex items-center gap-2.5 px-3 py-2 rounded-[10px] border text-[12px] ${
                                                    disabled
                                                        ? 'opacity-40 cursor-not-allowed border-[#2a343c] bg-[#0e1518]'
                                                        : checked
                                                          ? 'border-[#f5c518] bg-[#f5c518]/10 text-[#f9f8ff] cursor-pointer'
                                                          : 'border-[#2a343c] bg-[#0e1518] text-[#959ca3] hover:text-[#f9f8ff] cursor-pointer'
                                                }`}
                                            >
                                                <input
                                                    type="checkbox"
                                                    disabled={disabled}
                                                    checked={checked}
                                                    onChange={() => toggleFormRole(setEditForm, role.id)}
                                                    className="accent-[#f5c518]"
                                                />
                                                <span
                                                    className="size-2 rounded-full shrink-0"
                                                    style={{ backgroundColor: role.color || '#f5c518' }}
                                                />
                                                <span className="truncate font-medium">{role.name}</span>
                                                <span className="ml-auto text-[10px] text-[#6c757d]">Sv.{role.hierarchy_level}</span>
                                            </label>
                                        );
                                    })}
                                </div>
                            </div>

                            <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                <div className="flex flex-col gap-1.5">
                                    <label className="text-[12px] font-semibold text-[#959ca3]">
                                        Hiyerarşi Seviyesi
                                    </label>
                                    <input
                                        type="number"
                                        min={1}
                                        max={isSuperAdmin ? 100 : Math.max(1, hierarchyLevel - 1)}
                                        value={editForm.hierarchy_level}
                                        onChange={(e) => setEditForm((p) => ({ ...p, hierarchy_level: e.target.value }))}
                                        className="bg-[#0e1518] border border-[#2a343c] focus:border-[#f5c518] rounded-[12px] px-3.5 py-2.5 text-[13px] text-[#f9f8ff] outline-none"
                                    />
                                </div>
                                {isSuperAdmin && (
                                    <label className="flex items-center gap-2.5 self-end pb-2.5 cursor-pointer">
                                        <input
                                            type="checkbox"
                                            disabled={currentUser?.id === editTarget.id}
                                            checked={editForm.is_super_admin}
                                            onChange={(e) => setEditForm((p) => ({ ...p, is_super_admin: e.target.checked }))}
                                            className="accent-[#f5c518] size-4"
                                        />
                                        <span className="text-[13px] font-semibold text-[#f5c518]">Süper Yönetici</span>
                                    </label>
                                )}
                            </div>

                            <div className="flex flex-col gap-1.5">
                                <label className="text-[12px] font-semibold text-[#959ca3]">Yönetici Notu</label>
                                <textarea
                                    rows={2}
                                    value={editForm.admin_notes}
                                    onChange={(e) => setEditForm((p) => ({ ...p, admin_notes: e.target.value }))}
                                    className="bg-[#0e1518] border border-[#2a343c] focus:border-[#f5c518] rounded-[12px] px-3.5 py-2.5 text-[13px] text-[#f9f8ff] outline-none resize-none"
                                />
                            </div>

                            <div className="flex items-center justify-end gap-2 pt-2 border-t border-[#2a343c]">
                                <button
                                    type="button"
                                    onClick={() => setEditTarget(null)}
                                    className="bg-[#1f2830] text-[#f9f8ff] font-medium text-[13px] px-4 py-2.5 rounded-[12px] cursor-pointer"
                                >
                                    İptal
                                </button>
                                <button
                                    type="submit"
                                    disabled={savingEdit}
                                    className="bg-[#f5c518] text-[#0e1518] font-bold text-[13px] px-5 py-2.5 rounded-[12px] cursor-pointer disabled:opacity-50"
                                >
                                    {savingEdit ? 'Kaydediliyor...' : 'Güncelle'}
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            )}

            {/* Direct Permission Overrides Slide-over */}
            {permTarget && (
                <div className="fixed inset-0 z-50 bg-black/70 backdrop-blur-sm flex justify-end">
                    <div className="bg-[#161e24] border-l border-[#2a343c] w-full max-w-2xl h-full flex flex-col shadow-2xl">
                        <div className="flex items-center justify-between px-6 py-4 border-b border-[#2a343c] shrink-0">
                            <div>
                                <h3 className="font-bold text-[17px] text-[#f9f8ff]">
                                    Kişiye Özel Yetki İstisnaları
                                </h3>
                                <p className="text-[12px] text-[#959ca3]">
                                    {permTarget.name} ({permTarget.email})
                                </p>
                            </div>
                            <button
                                type="button"
                                onClick={() => setPermTarget(null)}
                                className="text-[#959ca3] hover:text-[#f9f8ff] cursor-pointer"
                            >
                                <X className="size-5" />
                            </button>
                        </div>

                        <div className="px-6 py-3 border-b border-[#2a343c] bg-[#0e1518]/60 flex flex-col gap-2 shrink-0">
                            {permTarget.is_super_admin && (
                                <div className="flex items-center gap-2 bg-[#f5c518]/10 border border-[#f5c518]/30 text-[#f5c518] text-[12px] px-3 py-2 rounded-[10px]">
                                    <Crown className="size-4 shrink-0" />
                                    Bu kullanıcı Süper Yönetici olduğu için tüm yetkilere otomatik sahiptir.
                                </div>
                            )}
                            <div className="relative">
                                <Search className="size-4 text-[#959ca3] absolute left-3.5 top-1/2 -translate-y-1/2 pointer-events-none" />
                                <input
                                    type="text"
                                    value={permSearch}
                                    onChange={(e) => setPermSearch(e.target.value)}
                                    placeholder="Yetki adı veya anahtarı ara..."
                                    className="w-full bg-[#161e24] border border-[#2a343c] focus:border-[#f5c518] rounded-[10px] pl-10 pr-4 py-2 text-[13px] text-[#f9f8ff] outline-none"
                                />
                            </div>
                        </div>

                        <div className="flex-1 min-h-0 overflow-y-auto p-6 space-y-5">
                            {permLoading ? (
                                <div className="py-12 text-center text-[#959ca3] text-[13px]">
                                    Yetki matrisi yükleniyor...
                                </div>
                            ) : (
                                filteredCatalog.map((mod) => (
                                    <div key={mod.module} className="bg-[#0e1518] border border-[#2a343c] rounded-[16px] overflow-hidden">
                                        <div className="px-4 py-2.5 bg-[#1a2329] border-b border-[#2a343c] flex items-center justify-between">
                                            <span className="font-bold text-[13px] text-[#f9f8ff]">{mod.label}</span>
                                            <span className="text-[11px] text-[#959ca3] font-mono">{mod.module}</span>
                                        </div>
                                        <div className="divide-y divide-[#2a343c]/60">
                                            {mod.permissions.map((perm) => {
                                                const current = overrides[perm.key] || { effect: 'inherit', reason: '' };
                                                const fromRole = rolePermKeys.includes(perm.key);
                                                const actorHolds = isSuperAdmin || hasPermission(perm.key);

                                                return (
                                                    <div key={perm.key} className="p-3.5 flex flex-col gap-2">
                                                        <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                                                            <div className="flex flex-col min-w-0">
                                                                <div className="flex items-center gap-2 flex-wrap">
                                                                    <span className="text-[13px] font-medium text-[#f9f8ff]">
                                                                        {perm.label || perm.key}
                                                                    </span>
                                                                    {perm.is_sensitive && (
                                                                        <span className="bg-red-500/15 text-red-400 text-[10px] font-bold px-1.5 py-0.5 rounded-[5px]">
                                                                            Hassas
                                                                        </span>
                                                                    )}
                                                                    {fromRole && (
                                                                        <span className="bg-emerald-500/10 text-emerald-400 text-[10px] font-semibold px-1.5 py-0.5 rounded-[5px]">
                                                                            Rolden Geliyor
                                                                        </span>
                                                                    )}
                                                                </div>
                                                                <span className="text-[11px] font-mono text-[#6c757d]">{perm.key}</span>
                                                            </div>

                                                            <div className="inline-flex rounded-[10px] bg-[#161e24] border border-[#2a343c] p-0.5 shrink-0">
                                                                <button
                                                                    type="button"
                                                                    onClick={() => setOverrideEffect(perm, 'inherit')}
                                                                    className={`px-2.5 py-1 rounded-[8px] text-[11px] font-semibold cursor-pointer ${
                                                                        current.effect === 'inherit'
                                                                            ? 'bg-[#2a343c] text-[#f9f8ff]'
                                                                            : 'text-[#959ca3] hover:text-[#f9f8ff]'
                                                                    }`}
                                                                >
                                                                    Varsayılan
                                                                </button>
                                                                <button
                                                                    type="button"
                                                                    disabled={!actorHolds}
                                                                    title={!actorHolds ? 'Sahip olmadığınız bir yetkiyi veremezsiniz' : ''}
                                                                    onClick={() => setOverrideEffect(perm, 'allow')}
                                                                    className={`inline-flex items-center gap-1 px-2.5 py-1 rounded-[8px] text-[11px] font-semibold ${
                                                                        !actorHolds
                                                                            ? 'opacity-35 cursor-not-allowed text-[#6c757d]'
                                                                            : current.effect === 'allow'
                                                                              ? 'bg-emerald-500/20 text-emerald-400 cursor-pointer'
                                                                              : 'text-[#959ca3] hover:text-emerald-400 cursor-pointer'
                                                                    }`}
                                                                >
                                                                    <Check className="size-3" /> İzin Ver
                                                                </button>
                                                                <button
                                                                    type="button"
                                                                    onClick={() => setOverrideEffect(perm, 'deny')}
                                                                    className={`inline-flex items-center gap-1 px-2.5 py-1 rounded-[8px] text-[11px] font-semibold cursor-pointer ${
                                                                        current.effect === 'deny'
                                                                            ? 'bg-red-500/20 text-red-400'
                                                                            : 'text-[#959ca3] hover:text-red-400'
                                                                    }`}
                                                                >
                                                                    <Ban className="size-3" /> Engelle
                                                                </button>
                                                            </div>
                                                        </div>

                                                        {(current.effect === 'allow' || current.effect === 'deny') && (
                                                            <input
                                                                type="text"
                                                                value={current.reason}
                                                                onChange={(e) => setOverrideReason(perm, e.target.value)}
                                                                placeholder="İstisna nedeni (opsiyonel, denetim kaydına işlenir)..."
                                                                className="w-full bg-[#161e24] border border-[#2a343c] focus:border-[#f5c518] rounded-[8px] px-3 py-1.5 text-[12px] text-[#f9f8ff] placeholder-[#6c757d] outline-none"
                                                            />
                                                        )}
                                                    </div>
                                                );
                                            })}
                                        </div>
                                    </div>
                                ))
                            )}
                        </div>

                        <div className="px-6 py-4 border-t border-[#2a343c] flex items-center justify-end gap-2 shrink-0">
                            <button
                                type="button"
                                onClick={() => setPermTarget(null)}
                                className="bg-[#1f2830] text-[#f9f8ff] font-medium text-[13px] px-4 py-2.5 rounded-[12px] cursor-pointer"
                            >
                                Kapat
                            </button>
                            <button
                                type="button"
                                disabled={permSaving || permLoading}
                                onClick={handleSaveOverrides}
                                className="bg-[#f5c518] text-[#0e1518] font-bold text-[13px] px-5 py-2.5 rounded-[12px] cursor-pointer disabled:opacity-50"
                            >
                                {permSaving ? 'Kaydediliyor...' : 'İstisnaları Kaydet'}
                            </button>
                        </div>
                    </div>
                </div>
            )}

            {/* Confirm Demote Modal */}
            {deleteTarget && (
                <div className="fixed inset-0 z-50 bg-black/70 backdrop-blur-sm flex items-center justify-center p-4">
                    <div className="bg-[#161e24] border border-[#2a343c] rounded-[24px] max-w-md w-full p-6 flex flex-col gap-4 shadow-2xl">
                        <div className="flex items-center gap-3 text-red-400">
                            <div className="size-10 rounded-xl bg-red-500/15 flex items-center justify-center shrink-0">
                                <AlertTriangle className="size-5" />
                            </div>
                            <div>
                                <h3 className="font-bold text-[16px] text-[#f9f8ff]">Yöneticilikten Çıkar</h3>
                                <p className="text-[12px] text-[#959ca3]">{deleteTarget.name}</p>
                            </div>
                        </div>
                        <p className="text-[13px] text-[#959ca3] leading-relaxed">
                            Bu kullanıcının yönetici yetkileri, atanmış rolleri ve özel yetki istisnaları kaldırılacak; standart üye (<code className="text-[#f9f8ff]">user</code>) rolüne düşürülecektir.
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
                                {deleting ? 'İşleniyor...' : 'Yöneticilikten Çıkar'}
                            </button>
                        </div>
                    </div>
                </div>
            )}
        </AdminLayout>
    );
}
