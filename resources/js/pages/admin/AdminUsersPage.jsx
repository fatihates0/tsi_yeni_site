import React, { useEffect, useState } from 'react';
import { Crown, X, Clock, ShieldCheck, Search, ChevronLeft, ChevronRight, Ban, CheckCircle, Trash2 } from 'lucide-react';
import AdminLayout from './AdminLayout';
import { api } from '../../lib/api';
import { useApp } from '../../context/AppContext';

const STATUS_BADGE = {
    active: { label: 'Aktif', cls: 'bg-emerald-500/15 text-emerald-400' },
    expired: { label: 'Süresi Doldu', cls: 'bg-red-500/15 text-red-400' },
    revoked: { label: 'Sonlandırıldı', cls: 'bg-orange-500/15 text-orange-400' },
    none: { label: 'Yok', cls: 'bg-[#1f2830] text-[#959ca3]' },
};

const LIMIT_FIELDS = [
    { key: 'daily_convert_limit', label: 'Günlük Dönüştürme', min: 0 },
    { key: 'weekly_convert_limit', label: 'Haftalık Dönüştürme', min: 0 },
    { key: 'monthly_convert_limit', label: 'Aylık Dönüştürme', min: 0 },
    { key: 'concurrent_convert_limit', label: 'Eşzamanlı İş', min: 1 },
    { key: 'daily_request_limit', label: 'Günlük Talep', min: 0 },
    { key: 'weekly_request_limit', label: 'Haftalık Talep', min: 0 },
    { key: 'monthly_request_limit', label: 'Aylık Talep', min: 0 },
    { key: 'daily_download_limit', label: 'Günlük İndirme', min: 0 },
    { key: 'monthly_download_limit', label: 'Aylık İndirme', min: 0 },
    { key: 'monthly_zip_limit', label: 'Aylık Sezon ZIP', min: 0 },
    { key: 'daily_zip_download_limit', label: 'Günlük ZIP İndirme', min: 0 },
    { key: 'monthly_zip_download_limit', label: 'Aylık ZIP İndirme', min: 0 },
    { key: 'max_file_size_mb', label: 'Maks. Boyut (MB)', min: 1 },
    { key: 'min_bitrate_kbps', label: 'Min. Bitrate (kbps)', min: 0 },
    { key: 'max_bitrate_kbps', label: 'Maks. Bitrate (kbps)', min: 0 },
    { key: 'priority_level', label: 'Öncelik Seviyesi', min: 0 },
];

const EMPTY_LIMIT_OVERRIDES = Object.fromEntries(
    LIMIT_FIELDS.map((f) => [f.key, { mode: 'inherit', value: '' }])
);

export default function AdminUsersPage() {
    const { user: currentUser, notify } = useApp();
    const [users, setUsers] = useState([]);
    const [plans, setPlans] = useState([]);
    const [search, setSearch] = useState('');
    const [debouncedSearch, setDebouncedSearch] = useState('');
    const [page, setPage] = useState(1);
    const [pagination, setPagination] = useState({ current_page: 1, last_page: 1, total: 0, from: 0, to: 0 });
    const [loadingUsers, setLoadingUsers] = useState(false);
    const [selectedUser, setSelectedUser] = useState(null);
    const [vipDetail, setVipDetail] = useState(null);
    const [assignForm, setAssignForm] = useState({
        vip_plan_id: '',
        starts_at: '',
        expires_at: '',
        transfer_mode: 'keep_usage',
        note: '',
    });
    const [overrideForm, setOverrideForm] = useState({
        vip_bonus_convert: 0,
        vip_bonus_request: 0,
        vip_bonus_download: 0,
        limits: { ...EMPTY_LIMIT_OVERRIDES },
        vip_notes: '',
    });
    const [saving, setSaving] = useState(false);
    const [banTarget, setBanTarget] = useState(null);
    const [banForm, setBanForm] = useState({ reason: '', permanent: true, banned_until: '' });

    const isUserBanned = (u) => {
        if (!u?.banned_at) return false;
        if (!u.banned_until) return true;
        return new Date(u.banned_until) > new Date();
    };

    const openBanModal = (u) => {
        setBanTarget(u);
        setBanForm({ reason: '', permanent: true, banned_until: '' });
    };

    const handleBan = async (e) => {
        e.preventDefault();
        if (!banTarget) return;
        setSaving(true);
        try {
            const payload = {
                reason: banForm.reason.trim() || null,
                banned_until: banForm.permanent ? null : (banForm.banned_until || null),
            };
            const res = await api.post(`/admin/users/${banTarget.id}/ban`, payload);
            setUsers((prev) => prev.map((u) => (u.id === banTarget.id ? { ...u, ...res.data } : u)));
            notify(res.message);
            setBanTarget(null);
        } catch (err) {
            notify(err.message, 'error');
        } finally {
            setSaving(false);
        }
    };

    const handleUnban = async (u) => {
        if (!window.confirm(`${u.name} kullanıcısının banını kaldırmak istiyor musunuz?`)) return;
        try {
            const res = await api.post(`/admin/users/${u.id}/unban`);
            setUsers((prev) => prev.map((row) => (row.id === u.id ? { ...row, ...res.data } : row)));
            notify(res.message);
        } catch (err) {
            notify(err.message, 'error');
        }
    };

    const handleDelete = async (u) => {
        if (!window.confirm(`${u.name} (${u.email}) kullanıcısını kalıcı olarak silmek istiyor musunuz?`)) return;
        try {
            const res = await api.delete(`/admin/users/${u.id}`);
            setUsers((prev) => prev.filter((row) => row.id !== u.id));
            setPagination((prev) => ({ ...prev, total: Math.max(0, prev.total - 1) }));
            notify(res.message);
        } catch (err) {
            notify(err.message, 'error');
        }
    };

    const loadUsers = async (targetPage = page, targetSearch = debouncedSearch) => {
        setLoadingUsers(true);
        try {
            const params = new URLSearchParams({ page: String(targetPage), per_page: '20' });
            if (targetSearch.trim()) params.set('search', targetSearch.trim());
            const uRes = await api.get(`/admin/users?${params.toString()}`);
            setUsers(uRes.data || []);
            setPagination({
                current_page: uRes.current_page ?? 1,
                last_page: uRes.last_page ?? 1,
                total: uRes.total ?? (uRes.data?.length || 0),
                from: uRes.from ?? 0,
                to: uRes.to ?? 0,
            });
        } catch (err) {
            notify(err.message, 'error');
        } finally {
            setLoadingUsers(false);
        }
    };

    useEffect(() => {
        api.get('/admin/vip-plans').then((pRes) => setPlans(pRes.data || [])).catch(() => {});
    }, []);

    useEffect(() => {
        const timer = setTimeout(() => {
            setPage(1);
            setDebouncedSearch(search);
        }, 300);
        return () => clearTimeout(timer);
    }, [search]);

    useEffect(() => {
        loadUsers(page, debouncedSearch);
    }, [page, debouncedSearch]);

    const updateUser = async (id, patch) => {
        try {
            const res = await api.put(`/admin/users/${id}`, patch);
            setUsers((prev) => prev.map((u) => (u.id === id ? { ...u, ...res.data } : u)));
            notify(res.message);
        } catch (err) {
            notify(err.message, 'error');
        }
    };

    const openVipModal = async (u) => {
        setSelectedUser(u);
        setVipDetail(null);
        try {
            const res = await api.get(`/admin/users/${u.id}/vip`);
            setVipDetail(res);
            const usr = res.user;
            const custom = usr.vip_custom_limits || {};
            setAssignForm({
                vip_plan_id: usr.vip_plan_id || '',
                starts_at: usr.vip_starts_at ? usr.vip_starts_at.slice(0, 10) : new Date().toISOString().slice(0, 10),
                expires_at: usr.vip_expires_at ? usr.vip_expires_at.slice(0, 10) : '',
                transfer_mode: 'keep_usage',
                note: '',
            });
            const limitsState = {};
            for (const f of LIMIT_FIELDS) {
                if (Object.prototype.hasOwnProperty.call(custom, f.key)) {
                    if (custom[f.key] === null) {
                        limitsState[f.key] = { mode: 'unlimited', value: '' };
                    } else {
                        limitsState[f.key] = { mode: 'custom', value: String(custom[f.key]) };
                    }
                } else {
                    limitsState[f.key] = { mode: 'inherit', value: '' };
                }
            }
            setOverrideForm({
                vip_bonus_convert: usr.vip_bonus_convert ?? 0,
                vip_bonus_request: usr.vip_bonus_request ?? 0,
                vip_bonus_download: usr.vip_bonus_download ?? 0,
                limits: limitsState,
                vip_notes: usr.vip_notes || '',
            });
        } catch (err) {
            notify(err.message, 'error');
        }
    };

    const refreshModal = async (userId) => {
        const res = await api.get(`/admin/users/${userId}/vip`);
        setVipDetail(res);
        setUsers((prev) => prev.map((u) => (u.id === userId ? res.user : u)));
    };

    const handleAssign = async (e) => {
        e.preventDefault();
        if (!selectedUser) return;
        setSaving(true);
        try {
            const res = await api.post(`/admin/users/${selectedUser.id}/vip/assign`, {
                vip_plan_id: assignForm.vip_plan_id ? Number(assignForm.vip_plan_id) : null,
                starts_at: assignForm.starts_at || null,
                expires_at: assignForm.expires_at || null,
                transfer_mode: assignForm.transfer_mode,
                note: assignForm.note || null,
            });
            notify(res.message);
            await refreshModal(selectedUser.id);
        } catch (err) {
            notify(err.message, 'error');
        } finally {
            setSaving(false);
        }
    };

    const handleExtend = async (days) => {
        if (!selectedUser) return;
        try {
            const res = await api.post(`/admin/users/${selectedUser.id}/vip/extend`, { days });
            notify(res.message);
            await refreshModal(selectedUser.id);
        } catch (err) {
            notify(err.message, 'error');
        }
    };

    const handleOverrides = async (e) => {
        e.preventDefault();
        if (!selectedUser) return;
        setSaving(true);
        try {
            const existingCustom = vipDetail?.user?.vip_custom_limits || {};
            const customLimits = {};
            const limitKeySet = new Set(LIMIT_FIELDS.map((f) => f.key));
            for (const [k, v] of Object.entries(existingCustom)) {
                if (!limitKeySet.has(k)) {
                    customLimits[k] = v;
                }
            }
            for (const f of LIMIT_FIELDS) {
                const entry = overrideForm.limits?.[f.key];
                if (!entry || entry.mode === 'inherit') continue;
                if (entry.mode === 'unlimited') {
                    customLimits[f.key] = null;
                } else if (entry.value !== '') {
                    customLimits[f.key] = Number(entry.value);
                }
            }
            const res = await api.put(`/admin/users/${selectedUser.id}/vip/overrides`, {
                vip_custom_limits: Object.keys(customLimits).length > 0 ? customLimits : null,
                vip_bonus_convert: Number(overrideForm.vip_bonus_convert) || 0,
                vip_bonus_request: Number(overrideForm.vip_bonus_request) || 0,
                vip_bonus_download: Number(overrideForm.vip_bonus_download) || 0,
                vip_notes: overrideForm.vip_notes || null,
            });
            notify(res.message);
            await refreshModal(selectedUser.id);
        } catch (err) {
            notify(err.message, 'error');
        } finally {
            setSaving(false);
        }
    };

    const fmtUsage = (m) => {
        if (!m) return '—';
        return `${m.used} / ${m.effective_limit === null ? '∞' : m.effective_limit}`;
    };

    return (
        <AdminLayout
            title="Üyeler & VIP Yönetimi"
            subtitle="Kayıtlı kullanıcıların rollerini, VIP paketlerini, sürelerini ve özel limit istisnalarını yönetin"
        >
            <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                <div className="relative w-full sm:max-w-sm">
                    <Search className="size-4 text-[#959ca3] absolute left-3.5 top-1/2 -translate-y-1/2 pointer-events-none" />
                    <input
                        type="text"
                        value={search}
                        onChange={(e) => setSearch(e.target.value)}
                        placeholder="Ad, e-posta, ID veya VIP paketi ara..."
                        className="w-full bg-[#161e24] border border-[#2a343c] focus:border-[#f5c518] rounded-[12px] pl-10 pr-9 py-2.5 text-[13px] text-[#f9f8ff] placeholder-[#6c757d] outline-none"
                    />
                    {search && (
                        <button
                            type="button"
                            onClick={() => setSearch('')}
                            className="absolute right-3 top-1/2 -translate-y-1/2 text-[#959ca3] hover:text-[#f9f8ff] cursor-pointer"
                            aria-label="Aramayı temizle"
                        >
                            <X className="size-4" />
                        </button>
                    )}
                </div>
                <span className="text-[12px] text-[#959ca3]">
                    Toplam <strong className="text-[#f9f8ff]">{pagination.total}</strong> üye
                </span>
            </div>

            <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] overflow-x-auto">
                <table className="w-full text-left border-collapse">
                    <thead>
                        <tr className="border-b border-[#2a343c] text-[12px] text-[#959ca3]">
                            <th className="py-3.5 px-4 font-semibold">Üye</th>
                            <th className="py-3.5 px-4 font-semibold">E-posta</th>
                            <th className="py-3.5 px-4 font-semibold">Rol</th>
                            <th className="py-3.5 px-4 font-semibold">VIP Paket</th>
                            <th className="py-3.5 px-4 font-semibold">Durum / Bitiş</th>
                            <th className="py-3.5 px-4 font-semibold text-right">İşlem</th>
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-[#2a343c]/60 text-[13px]">
                        {loadingUsers ? (
                            <tr>
                                <td colSpan={6} className="py-8 text-center text-[#959ca3]">
                                    Üyeler yükleniyor...
                                </td>
                            </tr>
                        ) : users.length === 0 ? (
                            <tr>
                                <td colSpan={6} className="py-8 text-center text-[#959ca3]">
                                    {debouncedSearch.trim() ? 'Aramanızla eşleşen üye bulunamadı.' : 'Kayıtlı üye bulunmuyor.'}
                                </td>
                            </tr>
                        ) : users.map((u) => {
                            const st = STATUS_BADGE[u.vip_status || 'none'] || STATUS_BADGE.none;
                            return (
                                <tr key={u.id} className="hover:bg-[#1f2830]/50">
                                    <td className="py-3 px-4">
                                        <div className="flex items-center gap-3">
                                            <img
                                                src={u.avatar_url || '/assets/figma/d504ae5316acbd04.png'}
                                                alt=""
                                                className="size-9 rounded-full object-cover"
                                            />
                                            <div className="flex flex-col">
                                                <div className="flex items-center gap-2">
                                                    <span className="font-semibold text-[#f9f8ff]">{u.name}</span>
                                                    {isUserBanned(u) && (
                                                        <span
                                                            className="bg-red-500/15 text-red-400 text-[10px] font-bold px-2 py-0.5 rounded-[6px]"
                                                            title={u.ban_reason || (u.banned_until ? `${new Date(u.banned_until).toLocaleString('tr-TR')} tarihine kadar` : 'Süresiz')}
                                                        >
                                                            Banlı
                                                        </span>
                                                    )}
                                                </div>
                                                {isUserBanned(u) && (u.ban_reason || u.banned_until) && (
                                                    <span className="text-[11px] text-red-400/80">
                                                        {u.banned_until ? `${new Date(u.banned_until).toLocaleDateString('tr-TR')} tarihine kadar` : 'Süresiz'}
                                                        {u.ban_reason ? ` • ${u.ban_reason}` : ''}
                                                    </span>
                                                )}
                                            </div>
                                        </div>
                                    </td>
                                    <td className="py-3 px-4 text-[#959ca3]">{u.email}</td>
                                    <td className="py-3 px-4">
                                        <select
                                            value={u.role}
                                            onChange={(e) => updateUser(u.id, { role: e.target.value })}
                                            className="bg-[#1f2830] border border-[#2a343c] rounded-[10px] px-3 py-1.5 text-[12px] text-[#f9f8ff] outline-none cursor-pointer"
                                        >
                                            <option value="user">Üye</option>
                                            <option value="admin">Yönetici</option>
                                        </select>
                                    </td>
                                    <td className="py-3 px-4">
                                        <span className="font-semibold text-[#f5c518]">
                                            {u.vip_plan_ref?.name || u.vip_plan || 'Standart Üye'}
                                        </span>
                                    </td>
                                    <td className="py-3 px-4">
                                        <div className="flex items-center gap-2">
                                            <span className={`text-[11px] font-bold px-2 py-0.5 rounded-[6px] ${st.cls}`}>
                                                {st.label}
                                            </span>
                                            {u.vip_expires_at && (
                                                <span className="text-[11px] text-[#959ca3]">
                                                    {new Date(u.vip_expires_at).toLocaleDateString('tr-TR')}
                                                </span>
                                            )}
                                        </div>
                                    </td>
                                    <td className="py-3 px-4 text-right">
                                        <div className="inline-flex items-center justify-end gap-2">
                                            <button
                                                onClick={() => openVipModal(u)}
                                                className="inline-flex items-center gap-1.5 bg-[#f5c518] text-[#0e1518] font-bold text-[12px] px-3 py-1.5 rounded-[10px] cursor-pointer hover:brightness-105"
                                            >
                                                <Crown className="size-3.5" /> VIP Yönet
                                            </button>
                                            {currentUser?.id !== u.id && (
                                                <>
                                                    {isUserBanned(u) ? (
                                                        <button
                                                            type="button"
                                                            onClick={() => handleUnban(u)}
                                                            className="inline-flex items-center gap-1.5 bg-emerald-500/15 text-emerald-400 hover:bg-emerald-500/25 font-bold text-[12px] px-3 py-1.5 rounded-[10px] cursor-pointer"
                                                        >
                                                            <CheckCircle className="size-3.5" /> Banı Kaldır
                                                        </button>
                                                    ) : (
                                                        <button
                                                            type="button"
                                                            onClick={() => openBanModal(u)}
                                                            className="inline-flex items-center gap-1.5 bg-red-500/15 text-red-400 hover:bg-red-500/25 font-bold text-[12px] px-3 py-1.5 rounded-[10px] cursor-pointer"
                                                        >
                                                            <Ban className="size-3.5" /> Banla
                                                        </button>
                                                    )}
                                                    <button
                                                        type="button"
                                                        onClick={() => handleDelete(u)}
                                                        title="Üyeyi Sil"
                                                        aria-label={`${u.name} kullanıcısını sil`}
                                                        className="inline-flex items-center justify-center bg-red-500/15 text-red-400 hover:bg-red-500/25 p-1.5 rounded-[10px] cursor-pointer"
                                                    >
                                                        <Trash2 className="size-3.5" />
                                                    </button>
                                                </>
                                            )}
                                        </div>
                                    </td>
                                </tr>
                            );
                        })}
                    </tbody>
                </table>
            </div>

            {pagination.last_page > 1 && (
                <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-3 text-[12px] text-[#959ca3]">
                    <span>
                        {pagination.from || 0}–{pagination.to || 0} / {pagination.total} üye gösteriliyor
                    </span>
                    <div className="flex items-center gap-1.5">
                        <button
                            type="button"
                            disabled={pagination.current_page <= 1 || loadingUsers}
                            onClick={() => setPage((p) => Math.max(1, p - 1))}
                            className="inline-flex items-center gap-1 px-3 py-1.5 rounded-[10px] bg-[#161e24] border border-[#2a343c] text-[#f9f8ff] disabled:opacity-40 disabled:cursor-not-allowed hover:border-[#f5c518] cursor-pointer"
                        >
                            <ChevronLeft className="size-3.5" /> Önceki
                        </button>
                        {Array.from({ length: pagination.last_page }, (_, idx) => idx + 1)
                            .filter((p) => p === 1 || p === pagination.last_page || Math.abs(p - pagination.current_page) <= 1)
                            .reduce((acc, p, i, arr) => {
                                if (i > 0 && p - arr[i - 1] > 1) acc.push(`gap-${p}`);
                                acc.push(p);
                                return acc;
                            }, [])
                            .map((item) =>
                                typeof item === 'string' ? (
                                    <span key={item} className="px-1.5 text-[#6c757d]">…</span>
                                ) : (
                                    <button
                                        key={item}
                                        type="button"
                                        disabled={loadingUsers}
                                        onClick={() => setPage(item)}
                                        className={`min-w-[34px] h-[34px] px-2 rounded-[10px] border text-[12px] font-semibold cursor-pointer ${
                                            item === pagination.current_page
                                                ? 'bg-[#f5c518] border-[#f5c518] text-[#0e1518]'
                                                : 'bg-[#161e24] border-[#2a343c] text-[#f9f8ff] hover:border-[#f5c518]'
                                        }`}
                                    >
                                        {item}
                                    </button>
                                )
                            )}
                        <button
                            type="button"
                            disabled={pagination.current_page >= pagination.last_page || loadingUsers}
                            onClick={() => setPage((p) => Math.min(pagination.last_page, p + 1))}
                            className="inline-flex items-center gap-1 px-3 py-1.5 rounded-[10px] bg-[#161e24] border border-[#2a343c] text-[#f9f8ff] disabled:opacity-40 disabled:cursor-not-allowed hover:border-[#f5c518] cursor-pointer"
                        >
                            Sonraki <ChevronRight className="size-3.5" />
                        </button>
                    </div>
                </div>
            )}

            {selectedUser && (
                <div className="fixed inset-0 z-50 bg-black/75 flex items-center justify-center p-4 overflow-y-auto">
                    <div className="bg-[#161e24] border border-[#2a343c] rounded-[22px] w-full max-w-4xl max-h-[90vh] overflow-y-auto p-6 flex flex-col gap-5">
                        <div className="flex items-center justify-between">
                            <div>
                                <h2 className="font-bold text-[20px]">{selectedUser.name} — VIP Yönetimi</h2>
                                <p className="text-[12px] text-[#959ca3]">{selectedUser.email}</p>
                            </div>
                            <button onClick={() => setSelectedUser(null)} className="text-[#959ca3] hover:text-white cursor-pointer">
                                <X className="size-5" />
                            </button>
                        </div>

                        {!vipDetail ? (
                            <p className="text-[13px] text-[#959ca3]">Yükleniyor...</p>
                        ) : (
                            <>
                                {/* Live usage cards */}
                                <div className="grid grid-cols-2 md:grid-cols-4 gap-3">
                                    <div className="bg-[#0e1518] border border-[#2a343c] rounded-[12px] p-3">
                                        <div className="text-[11px] text-[#959ca3]">Aylık Dönüştürme</div>
                                        <div className="text-[18px] font-bold text-[#f5c518] mt-1">{fmtUsage(vipDetail.vip_summary.usage.convert.monthly)}</div>
                                    </div>
                                    <div className="bg-[#0e1518] border border-[#2a343c] rounded-[12px] p-3">
                                        <div className="text-[11px] text-[#959ca3]">Aylık Talep</div>
                                        <div className="text-[18px] font-bold text-[#f5c518] mt-1">{fmtUsage(vipDetail.vip_summary.usage.request.monthly)}</div>
                                    </div>
                                    <div className="bg-[#0e1518] border border-[#2a343c] rounded-[12px] p-3">
                                        <div className="text-[11px] text-[#959ca3]">Aylık İndirme</div>
                                        <div className="text-[18px] font-bold text-[#f5c518] mt-1">{fmtUsage(vipDetail.vip_summary.usage.download.monthly)}</div>
                                    </div>
                                    <div className="bg-[#0e1518] border border-[#2a343c] rounded-[12px] p-3">
                                        <div className="text-[11px] text-[#959ca3]">Kalan Süre</div>
                                        <div className="text-[18px] font-bold text-emerald-400 mt-1">
                                            {vipDetail.vip_summary.is_lifetime
                                                ? 'Süresiz'
                                                : vipDetail.vip_summary.expires_at
                                                    ? `${vipDetail.vip_summary.days_remaining} gün`
                                                    : '—'}
                                        </div>
                                    </div>
                                </div>

                                {/* Assign / Change plan */}
                                <form onSubmit={handleAssign} className="bg-[#0e1518]/60 border border-[#2a343c] rounded-[16px] p-4 flex flex-col gap-3">
                                    <h3 className="font-bold text-[14px] flex items-center gap-2 text-[#f5c518]">
                                        <Crown className="size-4" /> Paket Atama & Süre Yönetimi
                                    </h3>
                                    <div className="grid grid-cols-1 md:grid-cols-4 gap-3 text-[12px]">
                                        <label className="flex flex-col gap-1">
                                            <span className="text-[#959ca3]">VIP Paket</span>
                                            <select
                                                value={assignForm.vip_plan_id}
                                                onChange={(e) => setAssignForm({ ...assignForm, vip_plan_id: e.target.value })}
                                                className={inputCls}
                                            >
                                                <option value="">VIP Yok / Sonlandır</option>
                                                {plans.map((p) => (
                                                    <option key={p.id} value={p.id}>
                                                        {p.name} {!p.is_active ? '(Pasif)' : ''}
                                                    </option>
                                                ))}
                                            </select>
                                        </label>
                                        <label className="flex flex-col gap-1">
                                            <span className="text-[#959ca3]">Başlangıç Tarihi</span>
                                            <input type="date" value={assignForm.starts_at} onChange={(e) => setAssignForm({ ...assignForm, starts_at: e.target.value })} className={inputCls} />
                                        </label>
                                        <label className="flex flex-col gap-1">
                                            <span className="text-[#959ca3]">Bitiş Tarihi</span>
                                            <input type="date" value={assignForm.expires_at} onChange={(e) => setAssignForm({ ...assignForm, expires_at: e.target.value })} className={inputCls} />
                                        </label>
                                        <label className="flex flex-col gap-1">
                                            <span className="text-[#959ca3]">Kullanım Aktarımı</span>
                                            <select value={assignForm.transfer_mode} onChange={(e) => setAssignForm({ ...assignForm, transfer_mode: e.target.value })} className={inputCls}>
                                                <option value="keep_usage">Mevcut kullanımı koru</option>
                                                <option value="reset">Sayaçları sıfırla</option>
                                            </select>
                                        </label>
                                    </div>
                                    <div className="flex flex-wrap items-center justify-between gap-2 pt-1">
                                        <div className="flex flex-wrap gap-1.5 text-[11px]">
                                            <button type="button" onClick={() => handleExtend(7)} className="px-2.5 py-1.5 bg-[#1f2830] rounded-[8px] cursor-pointer">+7 Gün</button>
                                            <button type="button" onClick={() => handleExtend(30)} className="px-2.5 py-1.5 bg-[#1f2830] rounded-[8px] cursor-pointer">+30 Gün</button>
                                            <button type="button" onClick={() => handleExtend(90)} className="px-2.5 py-1.5 bg-[#1f2830] rounded-[8px] cursor-pointer">+90 Gün</button>
                                            <button type="button" onClick={() => handleExtend(-7)} className="px-2.5 py-1.5 bg-red-500/15 text-red-400 rounded-[8px] cursor-pointer">-7 Gün</button>
                                        </div>
                                        <button type="submit" disabled={saving} className="px-5 py-2 bg-[#f5c518] text-[#0e1518] font-bold text-[12px] rounded-[10px] cursor-pointer">
                                            Kaydet & Uygula
                                        </button>
                                    </div>
                                </form>

                                {/* Overrides & Bonus Credits */}
                                <form onSubmit={handleOverrides} className="bg-[#0e1518]/60 border border-[#2a343c] rounded-[16px] p-4 flex flex-col gap-3">
                                    <h3 className="font-bold text-[14px] flex items-center gap-2 text-[#f5c518]">
                                        <ShieldCheck className="size-4" /> Kullanıcıya Özel Limit İstisnaları & Bonus Haklar
                                    </h3>
                                    <div className="grid grid-cols-2 md:grid-cols-4 gap-3 text-[12px]">
                                        <label className="flex flex-col gap-1"><span className="text-[#959ca3]">Bonus Dönüştürme</span><input type="number" min="0" value={overrideForm.vip_bonus_convert} onChange={(e) => setOverrideForm({ ...overrideForm, vip_bonus_convert: e.target.value })} className={inputCls} /></label>
                                        <label className="flex flex-col gap-1"><span className="text-[#959ca3]">Bonus Talep</span><input type="number" min="0" value={overrideForm.vip_bonus_request} onChange={(e) => setOverrideForm({ ...overrideForm, vip_bonus_request: e.target.value })} className={inputCls} /></label>
                                        <label className="flex flex-col gap-1"><span className="text-[#959ca3]">Bonus İndirme</span><input type="number" min="0" value={overrideForm.vip_bonus_download} onChange={(e) => setOverrideForm({ ...overrideForm, vip_bonus_download: e.target.value })} className={inputCls} /></label>
                                        <label className="flex flex-col gap-1"><span className="text-[#959ca3]">Yönetici Notu</span><input value={overrideForm.vip_notes} onChange={(e) => setOverrideForm({ ...overrideForm, vip_notes: e.target.value })} className={inputCls} placeholder="Opsiyonel" /></label>
                                        {LIMIT_FIELDS.map((f) => {
                                            const entry = overrideForm.limits?.[f.key] || { mode: 'inherit', value: '' };
                                            const isUnlimited = entry.mode === 'unlimited';
                                            return (
                                                <div key={f.key} className="flex flex-col gap-1">
                                                    <div className="flex items-center justify-between gap-1">
                                                        <span className="text-[#959ca3] truncate">{f.label}</span>
                                                        <button
                                                            type="button"
                                                            onClick={() =>
                                                                setOverrideForm((prev) => ({
                                                                    ...prev,
                                                                    limits: {
                                                                        ...prev.limits,
                                                                        [f.key]: isUnlimited
                                                                            ? { mode: 'inherit', value: '' }
                                                                            : { mode: 'unlimited', value: '' },
                                                                    },
                                                                }))
                                                            }
                                                            title={isUnlimited ? 'Paket varsayılanına döndür' : 'Sınırsız (∞) yap'}
                                                            className={`px-1.5 py-0.5 rounded text-[10px] font-bold cursor-pointer shrink-0 ${
                                                                isUnlimited
                                                                    ? 'bg-[#f5c518] text-[#0e1518]'
                                                                    : 'bg-[#1f2830] text-[#959ca3] hover:text-[#f9f8ff]'
                                                            }`}
                                                        >
                                                            ∞
                                                        </button>
                                                    </div>
                                                    <input
                                                        type="number"
                                                        min={f.min}
                                                        disabled={isUnlimited}
                                                        placeholder={isUnlimited ? 'Sınırsız (∞)' : 'Paket varsayılanı'}
                                                        value={isUnlimited ? '' : entry.value}
                                                        onChange={(e) => {
                                                            const val = e.target.value;
                                                            setOverrideForm((prev) => ({
                                                                ...prev,
                                                                limits: {
                                                                    ...prev.limits,
                                                                    [f.key]: val === ''
                                                                        ? { mode: 'inherit', value: '' }
                                                                        : { mode: 'custom', value: val },
                                                                },
                                                            }));
                                                        }}
                                                        className={`${inputCls} ${isUnlimited ? 'opacity-60 cursor-not-allowed' : ''}`}
                                                    />
                                                </div>
                                            );
                                        })}
                                    </div>
                                    <div className="flex justify-end">
                                        <button type="submit" disabled={saving} className="px-5 py-2 bg-[#1f2830] hover:bg-[#2a343c] text-[#f9f8ff] font-semibold text-[12px] rounded-[10px] cursor-pointer">
                                            İstisnaları Kaydet
                                        </button>
                                    </div>
                                </form>

                                {/* History */}
                                <div className="bg-[#0e1518]/60 border border-[#2a343c] rounded-[16px] p-4">
                                    <h3 className="font-bold text-[14px] flex items-center gap-2 mb-2">
                                        <Clock className="size-4 text-[#f5c518]" /> VIP Geçmişi
                                    </h3>
                                    {(vipDetail.history || []).length === 0 ? (
                                        <p className="text-[12px] text-[#959ca3]">Henüz VIP işlem kaydı bulunmuyor.</p>
                                    ) : (
                                        <div className="flex flex-col gap-1.5 max-h-48 overflow-y-auto text-[12px]">
                                            {vipDetail.history.map((h) => (
                                                <div key={h.id} className="flex items-center justify-between bg-[#161e24] rounded-[8px] px-3 py-1.5">
                                                    <div>
                                                        <strong className="text-[#f5c518]">{h.action}</strong>
                                                        <span className="ml-2 text-[#959ca3]">{h.previous_plan?.name || '—'} → {h.plan?.name || 'Yok'}</span>
                                                        {h.note && <span className="ml-2 text-[#959ca3]">({h.note})</span>}
                                                    </div>
                                                    <span className="text-[#959ca3] whitespace-nowrap">{new Date(h.created_at).toLocaleString('tr-TR')}</span>
                                                </div>
                                            ))}
                                        </div>
                                    )}
                                </div>
                            </>
                        )}
                    </div>
                </div>
            )}

            {banTarget && (
                <div className="fixed inset-0 z-50 bg-black/75 flex items-center justify-center p-4">
                    <form onSubmit={handleBan} className="bg-[#161e24] border border-[#2a343c] rounded-[22px] w-full max-w-md p-6 flex flex-col gap-4">
                        <div className="flex items-center justify-between">
                            <div>
                                <h2 className="font-bold text-[18px] text-[#f9f8ff]">Üyeyi Banla</h2>
                                <p className="text-[12px] text-[#959ca3]">{banTarget.name} ({banTarget.email})</p>
                            </div>
                            <button type="button" onClick={() => setBanTarget(null)} className="text-[#959ca3] hover:text-white cursor-pointer">
                                <X className="size-5" />
                            </button>
                        </div>

                        <label className="flex flex-col gap-1.5 text-[12px]">
                            <span className="text-[#959ca3]">Ban Sebebi (opsiyonel)</span>
                            <textarea
                                rows={3}
                                maxLength={500}
                                value={banForm.reason}
                                onChange={(e) => setBanForm((f) => ({ ...f, reason: e.target.value }))}
                                placeholder="Örn: Kurallara aykırı davranış..."
                                className={inputCls}
                            />
                        </label>

                        <label className="flex items-center gap-2 text-[13px] text-[#f9f8ff] cursor-pointer">
                            <input
                                type="checkbox"
                                checked={banForm.permanent}
                                onChange={(e) => setBanForm((f) => ({ ...f, permanent: e.target.checked, banned_until: '' }))}
                                className="accent-[#f5c518]"
                            />
                            Süresiz (kalıcı) ban
                        </label>

                        {!banForm.permanent && (
                            <label className="flex flex-col gap-1.5 text-[12px]">
                                <span className="text-[#959ca3]">Ban Bitiş Tarihi</span>
                                <input
                                    type="datetime-local"
                                    required
                                    value={banForm.banned_until}
                                    onChange={(e) => setBanForm((f) => ({ ...f, banned_until: e.target.value }))}
                                    className={inputCls}
                                />
                            </label>
                        )}

                        <div className="flex items-center justify-end gap-2 pt-2">
                            <button
                                type="button"
                                onClick={() => setBanTarget(null)}
                                className="px-4 py-2 rounded-[10px] bg-[#1f2830] text-[#f9f8ff] text-[12px] font-semibold cursor-pointer"
                            >
                                İptal
                            </button>
                            <button
                                type="submit"
                                disabled={saving}
                                className="px-4 py-2 rounded-[10px] bg-red-500 text-white text-[12px] font-bold hover:brightness-110 disabled:opacity-50 cursor-pointer"
                            >
                                {saving ? 'Kaydediliyor...' : 'Üyeyi Banla'}
                            </button>
                        </div>
                    </form>
                </div>
            )}
        </AdminLayout>
    );
}

const inputCls = 'w-full bg-[#161e24] border border-[#2a343c] rounded-[10px] px-3 py-2 text-[12px] text-[#f9f8ff] outline-none focus:border-[#f5c518]';
