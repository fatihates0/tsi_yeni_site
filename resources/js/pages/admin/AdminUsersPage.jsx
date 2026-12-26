import React, { useEffect, useRef, useState } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import { Crown, X, Clock, ShieldCheck, Search, Ban, CheckCircle, Trash2, Sparkles, Sliders, CalendarDays, Eye, EyeOff, UserCheck, UserPlus, Ticket, Save, FileText, ExternalLink, Download, Archive, BarChart3, Heart, MessageSquare, FileAudio, Filter, RotateCcw } from 'lucide-react';
import AdminLayout from './AdminLayout';
import Pagination from '../../components/Pagination';
import { usePageParam } from '../../hooks/usePageParam';
import { api } from '../../lib/api';
import { useApp } from '../../context/AppContext';
import { usePermission } from '../../hooks/usePermission';
import { formatJson, getActionBadgeClass, summarizeAuditLog } from '../../lib/auditLogFormat';
import UserVipModal from '../../components/UserVipModal';
import VipMemberBadge from '../../components/VipMemberBadge';
import { useEscapeKey } from '../../hooks/useEscapeKey';

const STATUS_BADGE = {
    active: { label: 'Aktif', cls: 'bg-emerald-500/15 text-emerald-400' },
    expired: { label: 'Süresi Doldu', cls: 'bg-red-500/15 text-red-400' },
    revoked: { label: 'İptal Edildi', cls: 'bg-orange-500/15 text-orange-400' },
    none: { label: 'Paketsiz', cls: 'bg-[#1f2830] text-[#959ca3]' },
};

export default function AdminUsersPage() {
    const { user: currentUser, notify } = useApp();
    const { hasPermission, hasAnyPermission } = usePermission();
    const canManageVip = hasAnyPermission(['vip.users.assign', 'vip.users.overrides', 'vip.installments.manage']);
    const canManageInvitations = hasPermission('invitations.balance.manage');
    const canEditUsers = hasPermission('users.edit');
    const canBanUsers = hasPermission('users.ban');
    const canDeleteUsers = hasPermission('users.delete');
    const canViewAuditLogs = hasPermission('audit_logs.view');
    const [users, setUsers] = useState([]);
    const [plans, setPlans] = useState([]);
    const [search, setSearch] = useState('');
    const [debouncedSearch, setDebouncedSearch] = useState('');
    const [vipPlanFilter, setVipPlanFilter] = useState('');
    const [vipStatusFilter, setVipStatusFilter] = useState('');
    const [accountStatusFilter, setAccountStatusFilter] = useState('');
    const [banStatusFilter, setBanStatusFilter] = useState('');
    const [emailVerifiedFilter, setEmailVerifiedFilter] = useState('');
    const [sortBy, setSortBy] = useState('newest');
    const [showFilters, setShowFilters] = useState(false);
    const [page, setPage] = usePageParam();
    const [searchParams, setSearchParams] = useSearchParams();
    const prevSearchRef = useRef(search);
    const [pagination, setPagination] = useState({ current_page: 1, last_page: 1, total: 0, from: 0, to: 0 });
    const [loadingUsers, setLoadingUsers] = useState(false);
    const [saving, setSaving] = useState(false);
    const [vipModalUser, setVipModalUser] = useState(null);
    const [banTarget, setBanTarget] = useState(null);
    const [banForm, setBanForm] = useState({ reason: '', permanent: true, banned_until: '' });
    const [detailTarget, setDetailTarget] = useState(null);
    const [createOpen, setCreateOpen] = useState(false);
    const [createForm, setCreateForm] = useState({
        name: '',
        email: '',
        password: '',
        account_status: 'active',
        email_verified: true,
    });
    const [showCreatePassword, setShowCreatePassword] = useState(false);
    const [savingCreate, setSavingCreate] = useState(false);

    useEscapeKey(Boolean(banTarget), () => setBanTarget(null));
    useEscapeKey(Boolean(detailTarget), () => setDetailTarget(null));
    useEscapeKey(createOpen, () => setCreateOpen(false));
    const [detailData, setDetailData] = useState(null);
    const [detailLoading, setDetailLoading] = useState(false);
    const [detailForm, setDetailForm] = useState({
        name: '',
        email: '',
        account_status: 'active',
        email_verified: false,
        password: '',
    });
    const [showDetailPassword, setShowDetailPassword] = useState(false);
    const [savingDetail, setSavingDetail] = useState(false);
    const [inviteForm, setInviteForm] = useState({ action: 'grant', amount: 1, reason: '' });
    const [savingInvite, setSavingInvite] = useState(false);
    const [userLogs, setUserLogs] = useState([]);
    const [userLogsLoading, setUserLogsLoading] = useState(false);
    const [userLogsPage, setUserLogsPage] = useState(1);
    const [userLogsPagination, setUserLogsPagination] = useState({ current_page: 1, last_page: 1, total: 0 });
    const [userLogsSearch, setUserLogsSearch] = useState('');
    const [selectedUserLog, setSelectedUserLog] = useState(null);
    const [userDownloads, setUserDownloads] = useState([]);
    const [userDownloadsLoading, setUserDownloadsLoading] = useState(false);
    const [userDownloadsPage, setUserDownloadsPage] = useState(1);
    const [userDownloadsPagination, setUserDownloadsPagination] = useState({ current_page: 1, last_page: 1, total: 0 });
    const [userDownloadsSearch, setUserDownloadsSearch] = useState('');
    const [userDownloadsType, setUserDownloadsType] = useState('all');

    const loadUserDownloads = async (userId, targetPage = 1, targetSearch = '', targetType = 'all') => {
        setUserDownloadsLoading(true);
        try {
            const params = new URLSearchParams({
                page: String(targetPage),
                per_page: '10',
                type: targetType,
            });
            if (targetSearch.trim()) params.set('search', targetSearch.trim());
            const res = await api.get(`/admin/users/${userId}/downloads?${params.toString()}`);
            const paginated = res?.downloads || {};
            setUserDownloads(Array.isArray(paginated.data) ? paginated.data : []);
            setUserDownloadsPagination({
                current_page: Number(paginated.current_page ?? 1),
                last_page: Number(paginated.last_page ?? 1),
                total: Number(paginated.total ?? 0),
            });
        } catch {
            setUserDownloads([]);
        } finally {
            setUserDownloadsLoading(false);
        }
    };

    const loadUserLogs = async (userId, targetPage = 1, targetSearch = '') => {
        setUserLogsLoading(true);
        try {
            const params = new URLSearchParams({ page: String(targetPage), per_page: '10' });
            if (targetSearch.trim()) params.set('search', targetSearch.trim());
            const res = await api.get(`/admin/users/${userId}/audit-logs?${params.toString()}`);
            const paginated = res?.logs || {};
            setUserLogs(Array.isArray(paginated.data) ? paginated.data : []);
            setUserLogsPagination({
                current_page: Number(paginated.current_page ?? 1),
                last_page: Number(paginated.last_page ?? 1),
                total: Number(paginated.total ?? 0),
            });
        } catch {
            setUserLogs([]);
        } finally {
            setUserLogsLoading(false);
        }
    };

    const openDetailModal = async (u) => {
        setDetailTarget(u);
        setDetailData(null);
        setDetailLoading(true);
        setShowDetailPassword(false);
        setInviteForm({ action: 'grant', amount: 1, reason: '' });
        setUserLogs([]);
        setUserLogsPage(1);
        setUserLogsSearch('');
        setSelectedUserLog(null);
        setUserDownloads([]);
        setUserDownloadsPage(1);
        setUserDownloadsSearch('');
        setUserDownloadsType('all');
        try {
            const res = await api.get(`/admin/users/${u.id}`);
            setDetailData(res.user);
            setDetailForm({
                name: res.user.name || '',
                email: res.user.email || '',
                account_status: res.user.account_status || 'active',
                email_verified: Boolean(res.user.email_verified_at),
                password: '',
            });
            loadUserLogs(res.user.id, 1, '');
            loadUserDownloads(res.user.id, 1, '', 'all');
        } catch (err) {
            notify(err.message || 'Üye detayı yüklenemedi.', 'error');
            setDetailTarget(null);
        } finally {
            setDetailLoading(false);
        }
    };

    const handleUpdateDetail = async (e) => {
        e.preventDefault();
        if (!detailData) return;
        setSavingDetail(true);
        try {
            const payload = {
                name: detailForm.name.trim(),
                email: detailForm.email.trim(),
                account_status: detailForm.account_status,
                email_verified: Boolean(detailForm.email_verified),
            };
            if (detailForm.password !== '') {
                payload.password = detailForm.password;
            }
            const res = await api.put(`/admin/users/${detailData.id}`, payload);
            notify(res.message || 'Kullanıcı güncellendi.');
            setUsers((prev) => prev.map((row) => (row.id === detailData.id ? { ...row, ...res.data } : row)));
            const refreshed = await api.get(`/admin/users/${detailData.id}`);
            setDetailData(refreshed.user);
            setDetailForm({
                name: refreshed.user.name || '',
                email: refreshed.user.email || '',
                account_status: refreshed.user.account_status || 'active',
                email_verified: Boolean(refreshed.user.email_verified_at),
                password: '',
            });
            setShowDetailPassword(false);
        } catch (err) {
            notify(err.message || 'Kullanıcı güncellenemedi.', 'error');
        } finally {
            setSavingDetail(false);
        }
    };

    const handleManageUserInvitationBalance = async (e) => {
        e.preventDefault();
        if (!detailData) return;
        setSavingInvite(true);
        try {
            const payload = {
                action: inviteForm.action,
                reason: inviteForm.reason.trim() || 'Üye detayından yönetici işlemi',
            };
            if (['grant', 'deduct'].includes(inviteForm.action)) {
                payload.amount = Math.max(1, Number(inviteForm.amount) || 1);
            }
            const res = await api.post(`/admin/invitations/users/${detailData.id}/balance`, payload);
            notify(res.message || 'Davetiye bakiyesi güncellendi.');
            setDetailData((prev) => (prev ? { ...prev, invitation_balance: res.balance } : prev));
            setInviteForm({ action: 'grant', amount: 1, reason: '' });
        } catch (err) {
            notify(err.message || 'Davetiye bakiyesi güncellenemedi.', 'error');
        } finally {
            setSavingInvite(false);
        }
    };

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

    const loadUsers = async (
        targetPage = page,
        targetSearch = debouncedSearch,
        targetFilters = {
            vipPlan: vipPlanFilter,
            vipStatus: vipStatusFilter,
            accountStatus: accountStatusFilter,
            banStatus: banStatusFilter,
            emailVerified: emailVerifiedFilter,
            sort: sortBy,
        },
    ) => {
        setLoadingUsers(true);
        try {
            const params = new URLSearchParams({ page: String(targetPage), per_page: '20' });
            if (targetSearch.trim()) params.set('search', targetSearch.trim());
            if (targetFilters.vipPlan) params.set('vip_plan_id', targetFilters.vipPlan);
            if (targetFilters.vipStatus) params.set('vip_status', targetFilters.vipStatus);
            if (targetFilters.accountStatus) params.set('account_status', targetFilters.accountStatus);
            if (targetFilters.banStatus) params.set('ban_status', targetFilters.banStatus);
            if (targetFilters.emailVerified) params.set('email_verified', targetFilters.emailVerified);
            if (targetFilters.sort && targetFilters.sort !== 'newest') params.set('sort', targetFilters.sort);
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
        api.get('/admin/vip-plans')
            .then((pRes) => setPlans((pRes.data || []).filter((p) => p.slug !== 'standart-uye')))
            .catch(() => {});
    }, []);

    useEffect(() => {
        const targetUserParam = searchParams.get('user');
        const targetUserId = targetUserParam ? Number.parseInt(targetUserParam, 10) : 0;
        if (Number.isFinite(targetUserId) && targetUserId > 0) {
            const nextParams = new URLSearchParams(searchParams);
            nextParams.delete('user');
            setSearchParams(nextParams, { replace: true });
            openDetailModal({ id: targetUserId, name: 'Yükleniyor...', email: '' });
        }
    }, [searchParams]);

    useEffect(() => {
        const timer = setTimeout(() => {
            if (prevSearchRef.current !== search) {
                prevSearchRef.current = search;
                setPage(1, { replace: true });
            }
            setDebouncedSearch(search);
        }, 300);
        return () => clearTimeout(timer);
    }, [search, setPage]);

    useEffect(() => {
        loadUsers(page, debouncedSearch, {
            vipPlan: vipPlanFilter,
            vipStatus: vipStatusFilter,
            accountStatus: accountStatusFilter,
            banStatus: banStatusFilter,
            emailVerified: emailVerifiedFilter,
            sort: sortBy,
        });
    }, [page, debouncedSearch, vipPlanFilter, vipStatusFilter, accountStatusFilter, banStatusFilter, emailVerifiedFilter, sortBy]);

    const activeFilterCount = [
        vipPlanFilter,
        vipStatusFilter,
        accountStatusFilter,
        banStatusFilter,
        emailVerifiedFilter,
        sortBy !== 'newest' ? sortBy : '',
    ].filter(Boolean).length;

    const hasAnyFilter = Boolean(debouncedSearch.trim() || activeFilterCount > 0);

    const resetAllFilters = () => {
        setSearch('');
        setDebouncedSearch('');
        setVipPlanFilter('');
        setVipStatusFilter('');
        setAccountStatusFilter('');
        setBanStatusFilter('');
        setEmailVerifiedFilter('');
        setSortBy('newest');
        setPage(1, { replace: true });
    };

    const renderVipPlanCell = (u) => {
        const planName = u.vip_plan_ref?.name || u.vip_plan || 'Standart Üye';
        const isStandard = u.vip_plan_ref?.slug === 'standart-uye' || (!u.vip_plan_id && planName === 'Standart Üye');
        const hasMemberBadge = Boolean(u.vip_plan_ref?.member_badge?.enabled);
        const shortBadge = u.vip_plan_ref?.badge;

        return (
            <div className="flex flex-col items-start gap-1">
                <div className="flex flex-wrap items-center gap-1.5">
                    <span className={`font-semibold ${isStandard ? 'text-[#c2c9d0]' : 'text-[#f5c518]'}`}>
                        {planName}
                    </span>
                    {shortBadge && (
                        <span className="bg-[#f5c518]/15 text-[#f5c518] border border-[#f5c518]/30 text-[10px] font-bold px-1.5 py-0.5 rounded-[5px]">
                            {shortBadge}
                        </span>
                    )}
                </div>
                {hasMemberBadge && (
                    <VipMemberBadge
                        badge={u.vip_plan_ref.member_badge}
                        fallbackText={planName}
                        size="sm"
                    />
                )}
            </div>
        );
    };

    const openVipModal = (u) => {
        setVipModalUser(u);
    };

    const openCreateModal = () => {
        setCreateForm({
            name: '',
            email: '',
            password: '',
            account_status: 'active',
            email_verified: true,
        });
        setShowCreatePassword(false);
        setCreateOpen(true);
    };

    const handleCreateUser = async (e) => {
        e.preventDefault();
        setSavingCreate(true);
        try {
            const payload = {
                name: createForm.name.trim(),
                email: createForm.email.trim(),
                password: createForm.password,
                account_status: createForm.account_status,
                email_verified: Boolean(createForm.email_verified),
            };
            const res = await api.post('/admin/users', payload);
            notify(res.message || 'Üye oluşturuldu.');
            setCreateOpen(false);
            await loadUsers(1, debouncedSearch);
            if (page !== 1) setPage(1, { replace: true });
        } catch (err) {
            notify(err.message || 'Üye oluşturulamadı.', 'error');
        } finally {
            setSavingCreate(false);
        }
    };

    return (
        <AdminLayout
            title="Üyeler & VIP Yönetimi"
            subtitle="Kayıtlı üyelerin VIP paketlerini, sürelerini ve özel limit istisnalarını yönetin"
        >
            <div className="space-y-3">
                <div className="flex flex-col lg:flex-row lg:items-center justify-between gap-3">
                    <div className="flex flex-col sm:flex-row sm:items-center gap-2.5 w-full lg:w-auto flex-1">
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
                        <div className="flex items-center gap-2">
                            <button
                                type="button"
                                onClick={() => setShowFilters((v) => !v)}
                                className={`inline-flex items-center gap-2 border rounded-[12px] px-3.5 py-2.5 text-[13px] font-semibold cursor-pointer transition-colors ${
                                    showFilters || activeFilterCount > 0
                                        ? 'bg-[#f5c518]/15 border-[#f5c518]/50 text-[#f5c518]'
                                        : 'bg-[#161e24] border-[#2a343c] text-[#f9f8ff] hover:border-[#3e4c56]'
                                }`}
                            >
                                <Filter className="size-4" />
                                <span>Filtreler</span>
                                {activeFilterCount > 0 && (
                                    <span className="bg-[#f5c518] text-[#0e1518] text-[11px] font-bold px-1.5 py-0.2 rounded-full leading-tight">
                                        {activeFilterCount}
                                    </span>
                                )}
                            </button>
                            {hasAnyFilter && (
                                <button
                                    type="button"
                                    onClick={resetAllFilters}
                                    className="inline-flex items-center gap-1.5 bg-[#161e24] border border-[#2a343c] hover:border-[#f5c518] text-[#959ca3] hover:text-[#f9f8ff] rounded-[12px] px-3 py-2.5 text-[12px] font-semibold cursor-pointer"
                                >
                                    <RotateCcw className="size-3.5" />
                                    <span>Temizle</span>
                                </button>
                            )}
                        </div>
                    </div>
                    <div className="flex items-center justify-between sm:justify-end gap-3 shrink-0">
                        <span className="text-[12px] text-[#959ca3]">
                            Toplam <strong className="text-[#f9f8ff]">{pagination.total}</strong> üye
                        </span>
                        {canEditUsers && (
                            <button
                                type="button"
                                onClick={openCreateModal}
                                className="inline-flex items-center gap-2 bg-[#f5c518] hover:brightness-105 text-[#0e1518] font-bold text-[13px] px-4 py-2.5 rounded-[12px] cursor-pointer transition-all"
                            >
                                <UserPlus className="size-4" />
                                Üye Ekle
                            </button>
                        )}
                    </div>
                </div>

                {showFilters && (
                    <div className="bg-[#161e24] border border-[#2a343c] rounded-[16px] p-4 grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-6 gap-3">
                        <label className="flex flex-col gap-1 text-[11px] font-semibold text-[#959ca3]">
                            VIP Paketi
                            <select
                                value={vipPlanFilter}
                                onChange={(e) => {
                                    setVipPlanFilter(e.target.value);
                                    setPage(1, { replace: true });
                                }}
                                className="w-full bg-[#0e1518] border border-[#2a343c] focus:border-[#f5c518] rounded-[10px] px-3 py-2 text-[13px] font-normal text-[#f9f8ff] outline-none cursor-pointer"
                            >
                                <option value="">Tümü</option>
                                <option value="none">Standart Üye (Paketsiz)</option>
                                {plans.map((p) => (
                                    <option key={p.id} value={String(p.id)}>
                                        {p.name}
                                    </option>
                                ))}
                            </select>
                        </label>

                        <label className="flex flex-col gap-1 text-[11px] font-semibold text-[#959ca3]">
                            VIP Durumu
                            <select
                                value={vipStatusFilter}
                                onChange={(e) => {
                                    setVipStatusFilter(e.target.value);
                                    setPage(1, { replace: true });
                                }}
                                className="w-full bg-[#0e1518] border border-[#2a343c] focus:border-[#f5c518] rounded-[10px] px-3 py-2 text-[13px] font-normal text-[#f9f8ff] outline-none cursor-pointer"
                            >
                                <option value="">Tümü</option>
                                <option value="active">Aktif VIP</option>
                                <option value="expired">Süresi Doldu</option>
                                <option value="revoked">İptal Edildi</option>
                                <option value="none">Paketsiz</option>
                            </select>
                        </label>

                        <label className="flex flex-col gap-1 text-[11px] font-semibold text-[#959ca3]">
                            Hesap Durumu
                            <select
                                value={accountStatusFilter}
                                onChange={(e) => {
                                    setAccountStatusFilter(e.target.value);
                                    setPage(1, { replace: true });
                                }}
                                className="w-full bg-[#0e1518] border border-[#2a343c] focus:border-[#f5c518] rounded-[10px] px-3 py-2 text-[13px] font-normal text-[#f9f8ff] outline-none cursor-pointer"
                            >
                                <option value="">Tümü</option>
                                <option value="active">Aktif</option>
                                <option value="pending_approval">Onay Bekliyor</option>
                                <option value="rejected">Reddedildi</option>
                            </select>
                        </label>

                        <label className="flex flex-col gap-1 text-[11px] font-semibold text-[#959ca3]">
                            Ban Durumu
                            <select
                                value={banStatusFilter}
                                onChange={(e) => {
                                    setBanStatusFilter(e.target.value);
                                    setPage(1, { replace: true });
                                }}
                                className="w-full bg-[#0e1518] border border-[#2a343c] focus:border-[#f5c518] rounded-[10px] px-3 py-2 text-[13px] font-normal text-[#f9f8ff] outline-none cursor-pointer"
                            >
                                <option value="">Tümü</option>
                                <option value="not_banned">Banlı Olmayanlar</option>
                                <option value="banned">Sadece Banlılar</option>
                            </select>
                        </label>

                        <label className="flex flex-col gap-1 text-[11px] font-semibold text-[#959ca3]">
                            E-posta Doğrulama
                            <select
                                value={emailVerifiedFilter}
                                onChange={(e) => {
                                    setEmailVerifiedFilter(e.target.value);
                                    setPage(1, { replace: true });
                                }}
                                className="w-full bg-[#0e1518] border border-[#2a343c] focus:border-[#f5c518] rounded-[10px] px-3 py-2 text-[13px] font-normal text-[#f9f8ff] outline-none cursor-pointer"
                            >
                                <option value="">Tümü</option>
                                <option value="verified">Doğrulanmış</option>
                                <option value="unverified">Doğrulanmamış</option>
                            </select>
                        </label>

                        <label className="flex flex-col gap-1 text-[11px] font-semibold text-[#959ca3]">
                            Sıralama
                            <select
                                value={sortBy}
                                onChange={(e) => {
                                    setSortBy(e.target.value);
                                    setPage(1, { replace: true });
                                }}
                                className="w-full bg-[#0e1518] border border-[#2a343c] focus:border-[#f5c518] rounded-[10px] px-3 py-2 text-[13px] font-normal text-[#f9f8ff] outline-none cursor-pointer"
                            >
                                <option value="newest">En Yeni Kayıt</option>
                                <option value="oldest">En Eski Kayıt</option>
                                <option value="name_asc">Ad (A → Z)</option>
                                <option value="name_desc">Ad (Z → A)</option>
                                <option value="vip_expires_asc">VIP Bitiş (Yaklaşan)</option>
                                <option value="vip_expires_desc">VIP Bitiş (En Uzak)</option>
                            </select>
                        </label>
                    </div>
                )}
            </div>

            <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] overflow-hidden">
                {/* Mobile Card Layout */}
                <div className="md:hidden divide-y divide-[#2a343c]/60">
                    {loadingUsers ? (
                        <div className="py-8 px-4 text-center text-[13px] text-[#959ca3]">
                            Üyeler yükleniyor...
                        </div>
                    ) : users.length === 0 ? (
                        <div className="py-8 px-4 text-center text-[13px] text-[#959ca3]">
                            {hasAnyFilter ? 'Filtre veya aramanızla eşleşen üye bulunamadı.' : 'Kayıtlı üye bulunmuyor.'}
                        </div>
                    ) : users.map((u) => {
                        const effectiveVipStatus = (u.vip_plan_ref?.slug === 'standart-uye' || (!u.vip_plan_id && u.vip_status === 'active')) ? 'none' : (u.vip_status || 'none');
                        const st = STATUS_BADGE[effectiveVipStatus] || STATUS_BADGE.none;
                        return (
                            <div key={u.id} className="p-4 space-y-3">
                                <div className="flex items-start justify-between gap-3">
                                    <button
                                        type="button"
                                        onClick={() => openDetailModal(u)}
                                        className="flex items-center gap-3 text-left min-w-0 flex-1 cursor-pointer"
                                    >
                                        <img
                                            src={u.avatar_url || '/assets/images/d504ae5316acbd04.png'}
                                            alt=""
                                            className="size-10 rounded-full object-cover shrink-0"
                                        />
                                        <div className="min-w-0 flex-1">
                                            <div className="flex flex-wrap items-center gap-1.5">
                                                <span className="font-semibold text-[14px] text-[#f9f8ff] truncate">{u.name}</span>
                                                {isUserBanned(u) && (
                                                    <span className="bg-red-500/15 text-red-400 text-[10px] font-bold px-2 py-0.5 rounded-[6px]">
                                                        Banlı
                                                    </span>
                                                )}
                                            </div>
                                            <p className="text-[12px] text-[#959ca3] truncate">{u.email}</p>
                                            {isUserBanned(u) && (u.ban_reason || u.banned_until) && (
                                                <p className="text-[11px] text-red-400/80 mt-0.5">
                                                    {u.banned_until ? `${new Date(u.banned_until).toLocaleDateString('tr-TR')} tarihine kadar` : 'Süresiz'}
                                                    {u.ban_reason ? ` • ${u.ban_reason}` : ''}
                                                </p>
                                            )}
                                        </div>
                                    </button>
                                </div>

                                <div className="grid grid-cols-2 gap-3 bg-[#0e1518]/60 border border-[#2a343c]/60 rounded-[12px] p-3 text-[12px]">
                                    <div>
                                        <span className="block text-[11px] text-[#959ca3] mb-1">VIP Paket</span>
                                        {renderVipPlanCell(u)}
                                    </div>
                                    <div>
                                        <span className="block text-[11px] text-[#959ca3] mb-1">Durum / Bitiş</span>
                                        <div className="flex flex-wrap items-center gap-1.5">
                                            <span className={`text-[11px] font-bold px-2 py-0.5 rounded-[6px] ${st.cls}`}>
                                                {st.label}
                                            </span>
                                            {u.vip_expires_at && (
                                                <span className="text-[11px] text-[#959ca3]">
                                                    {new Date(u.vip_expires_at).toLocaleDateString('tr-TR')}
                                                </span>
                                            )}
                                        </div>
                                    </div>
                                </div>

                                <div className="flex flex-wrap items-center gap-2">
                                    <button
                                        type="button"
                                        onClick={() => openDetailModal(u)}
                                        className="inline-flex items-center gap-1.5 bg-[#1f2830] border border-[#2a343c] hover:border-[#f5c518] text-[#f9f8ff] font-semibold text-[12px] px-3 py-1.5 rounded-[10px] cursor-pointer"
                                    >
                                        <Eye className="size-3.5" /> Detay
                                    </button>
                                    {canManageVip && (
                                        <button
                                            type="button"
                                            onClick={() => openVipModal(u)}
                                            className="inline-flex items-center gap-1.5 bg-[#f5c518] text-[#0e1518] font-bold text-[12px] px-3 py-1.5 rounded-[10px] cursor-pointer hover:brightness-105"
                                        >
                                            <Crown className="size-3.5" /> VIP Yönet
                                        </button>
                                    )}
                                    {currentUser?.id !== u.id && (
                                        <>
                                            {canBanUsers && (isUserBanned(u) ? (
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
                                            ))}
                                            {canDeleteUsers && (
                                                <button
                                                    type="button"
                                                    onClick={() => handleDelete(u)}
                                                    title="Üyeyi Sil"
                                                    aria-label={`${u.name} kullanıcısını sil`}
                                                    className="inline-flex items-center justify-center bg-red-500/15 text-red-400 hover:bg-red-500/25 p-1.5 rounded-[10px] cursor-pointer ml-auto"
                                                >
                                                    <Trash2 className="size-3.5" />
                                                </button>
                                            )}
                                        </>
                                    )}
                                </div>
                            </div>
                        );
                    })}
                </div>

                {/* Desktop Table Layout */}
                <div className="hidden md:block overflow-x-auto">
                    <table className="w-full text-left border-collapse">
                        <thead>
                            <tr className="border-b border-[#2a343c] text-[12px] text-[#959ca3]">
                                <th className="py-3.5 px-4 font-semibold">Üye</th>
                                <th className="py-3.5 px-4 font-semibold">E-posta</th>
                                <th className="py-3.5 px-4 font-semibold">VIP Paket</th>
                                <th className="py-3.5 px-4 font-semibold">Durum / Bitiş</th>
                                <th className="py-3.5 px-4 font-semibold text-right">İşlem</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-[#2a343c]/60 text-[13px]">
                            {loadingUsers ? (
                                <tr>
                                    <td colSpan={5} className="py-8 text-center text-[#959ca3]">
                                        Üyeler yükleniyor...
                                    </td>
                                </tr>
                            ) : users.length === 0 ? (
                                <tr>
                                    <td colSpan={5} className="py-8 text-center text-[#959ca3]">
                                        {hasAnyFilter ? 'Filtre veya aramanızla eşleşen üye bulunamadı.' : 'Kayıtlı üye bulunmuyor.'}
                                    </td>
                                </tr>
                            ) : users.map((u) => {
                                const effectiveVipStatus = (u.vip_plan_ref?.slug === 'standart-uye' || (!u.vip_plan_id && u.vip_status === 'active')) ? 'none' : (u.vip_status || 'none');
                                const st = STATUS_BADGE[effectiveVipStatus] || STATUS_BADGE.none;
                                return (
                                    <tr key={u.id} className="hover:bg-[#1f2830]/50">
                                        <td className="py-3 px-4">
                                            <button
                                                type="button"
                                                onClick={() => openDetailModal(u)}
                                                className="flex items-center gap-3 text-left group cursor-pointer"
                                            >
                                                <img
                                                    src={u.avatar_url || '/assets/images/d504ae5316acbd04.png'}
                                                    alt=""
                                                    className="size-9 rounded-full object-cover"
                                                />
                                                <div className="flex flex-col">
                                                    <div className="flex items-center gap-2">
                                                        <span className="font-semibold text-[#f9f8ff] group-hover:text-[#f5c518] transition-colors">{u.name}</span>
                                                        {isUserBanned(u) && (
                                                            <span
                                                                className="bg-red-500/15 text-red-400 text-[10px] font-bold px-2 py-0.5 rounded-[6px]"
                                                                title={u.ban_reason || (u.banned_until ? `${new Date(u.banned_until).toLocaleString('tr-TR')} tarihine kadar` : 'Süresiz')}
                                                            >
                                                                Banlı
                                                            </span>
                                                        )}
                                                    </div>
                                                    {u.vip_plan_ref?.member_badge?.enabled && (
                                                        <VipMemberBadge
                                                            badge={u.vip_plan_ref.member_badge}
                                                            fallbackText={u.vip_plan_ref?.name || u.vip_plan}
                                                            size="sm"
                                                            className="mt-1"
                                                        />
                                                    )}
                                                    {isUserBanned(u) && (u.ban_reason || u.banned_until) && (
                                                        <span className="text-[11px] text-red-400/80">
                                                            {u.banned_until ? `${new Date(u.banned_until).toLocaleDateString('tr-TR')} tarihine kadar` : 'Süresiz'}
                                                            {u.ban_reason ? ` • ${u.ban_reason}` : ''}
                                                        </span>
                                                    )}
                                                </div>
                                            </button>
                                        </td>
                                        <td className="py-3 px-4 text-[#959ca3]">{u.email}</td>
                                        <td className="py-3 px-4">
                                            {renderVipPlanCell(u)}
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
                                                    type="button"
                                                    onClick={() => openDetailModal(u)}
                                                    className="inline-flex items-center gap-1.5 bg-[#1f2830] border border-[#2a343c] hover:border-[#f5c518] text-[#f9f8ff] font-semibold text-[12px] px-3 py-1.5 rounded-[10px] cursor-pointer"
                                                >
                                                    <Eye className="size-3.5" /> Detay
                                                </button>
                                                {canManageVip && (
                                                    <button
                                                        onClick={() => openVipModal(u)}
                                                        className="inline-flex items-center gap-1.5 bg-[#f5c518] text-[#0e1518] font-bold text-[12px] px-3 py-1.5 rounded-[10px] cursor-pointer hover:brightness-105"
                                                    >
                                                        <Crown className="size-3.5" /> VIP Yönet
                                                    </button>
                                                )}
                                                {currentUser?.id !== u.id && (
                                                    <>
                                                        {canBanUsers && (isUserBanned(u) ? (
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
                                                        ))}
                                                        {canDeleteUsers && (
                                                            <button
                                                                type="button"
                                                                onClick={() => handleDelete(u)}
                                                                title="Üyeyi Sil"
                                                                aria-label={`${u.name} kullanıcısını sil`}
                                                                className="inline-flex items-center justify-center bg-red-500/15 text-red-400 hover:bg-red-500/25 p-1.5 rounded-[10px] cursor-pointer"
                                                            >
                                                                <Trash2 className="size-3.5" />
                                                            </button>
                                                        )}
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
            </div>

            {pagination.last_page > 1 && (
                <div className="flex flex-col items-center gap-2 text-[12px] text-[#959ca3]">
                    <Pagination
                        page={pagination.current_page}
                        totalPages={pagination.last_page}
                        onPageChange={setPage}
                        disabled={loadingUsers}
                    />
                    <span>
                        {pagination.from || 0}–{pagination.to || 0} / {pagination.total} üye gösteriliyor
                    </span>
                </div>
            )}

            <UserVipModal
                user={vipModalUser}
                plans={plans}
                onClose={() => setVipModalUser(null)}
                onUpdated={(updatedUser) => setUsers((prev) => prev.map((u) => (u.id === updatedUser.id ? updatedUser : u)))}
            />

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

            {detailTarget && (
                <div className="fixed inset-0 z-50 bg-black/75 backdrop-blur-[2px] flex items-center justify-center p-3 sm:p-5">
                    <div className="bg-[#161e24] border border-[#2a343c] rounded-[22px] w-full max-w-5xl flex flex-col max-h-[92vh] overflow-hidden shadow-2xl">
                        {/* Sticky Modal Header */}
                        <div className="flex flex-col md:flex-row md:items-center justify-between gap-3 px-4 sm:px-6 py-4 bg-[#11191d] border-b border-[#243038] shrink-0">
                            <div className="flex items-center justify-between gap-3 min-w-0">
                                <div className="flex items-center gap-3.5 min-w-0">
                                    <img
                                        src={(detailData || detailTarget).avatar_url || '/assets/images/d504ae5316acbd04.png'}
                                        alt=""
                                        className="size-11 sm:size-12 rounded-full object-cover border border-[#2a343c] shrink-0"
                                    />
                                    <div className="min-w-0">
                                        <div className="flex items-center gap-2 flex-wrap">
                                            <h2 className="font-bold text-[16px] sm:text-[18px] text-[#f9f8ff] truncate">
                                                {(detailData || detailTarget).name}
                                            </h2>
                                            <span className="text-[11px] sm:text-[12px] font-mono text-[#959ca3] bg-[#161e24] px-2 py-0.5 rounded-[6px] border border-[#243038]">
                                                #{(detailData || detailTarget).id}
                                            </span>
                                            <span className={`text-[10px] font-bold px-2 py-0.5 rounded-[6px] ${(STATUS_BADGE[(detailData || detailTarget).vip_status || 'none'] || STATUS_BADGE.none).cls}`}>
                                                {(detailData || detailTarget).vip_plan_ref?.name || (detailData || detailTarget).vip_plan || 'Standart Üye'}
                                            </span>
                                            {isUserBanned(detailData || detailTarget) && (
                                                <span className="bg-red-500/15 text-red-400 text-[10px] font-bold px-2 py-0.5 rounded-[6px]">
                                                    Banlı
                                                </span>
                                            )}
                                        </div>
                                        <p className="text-[12px] text-[#959ca3] truncate mt-0.5">{(detailData || detailTarget).email}</p>
                                    </div>
                                </div>
                                <button
                                    type="button"
                                    onClick={() => { setDetailTarget(null); setDetailData(null); }}
                                    className="md:hidden size-8 rounded-[10px] bg-[#161e24] border border-[#2a343c] flex items-center justify-center text-[#959ca3] hover:text-white cursor-pointer shrink-0"
                                >
                                    <X className="size-4" />
                                </button>
                            </div>
                            <div className="flex items-center gap-3 flex-wrap justify-between md:justify-end">
                                {detailData && (
                                    <div className="grid grid-cols-3 md:flex items-center gap-2 w-full md:w-auto">
                                        <div className="px-2.5 sm:px-3 py-1.5 rounded-[10px] bg-[#161e24] border border-[#243038] flex flex-col">
                                            <span className="text-[10px] text-[#959ca3] leading-tight">VIP Paketi</span>
                                            <span className="text-[11px] sm:text-[12px] font-bold text-[#f5c518] leading-tight mt-0.5 truncate">
                                                {detailData.vip_plan_ref?.name || detailData.vip_plan || 'Standart Üye'}
                                            </span>
                                            {detailData.vip_expires_at && detailData.vip_billing_cycle !== 'lifetime' && (
                                                <span className="text-[10px] text-[#959ca3] leading-tight mt-0.5 tabular-nums">
                                                    Bitiş: {new Date(detailData.vip_expires_at).toLocaleDateString('tr-TR')}
                                                </span>
                                            )}
                                        </div>
                                        <div className="px-2.5 sm:px-3 py-1.5 rounded-[10px] bg-[#161e24] border border-[#243038] flex flex-col">
                                            <span className="text-[10px] text-[#959ca3] leading-tight">Kayıt Tarihi</span>
                                            <span className="text-[11px] sm:text-[12px] font-bold text-[#f9f8ff] leading-tight mt-0.5 tabular-nums">
                                                {detailData.created_at ? new Date(detailData.created_at).toLocaleDateString('tr-TR') : '—'}
                                            </span>
                                        </div>
                                        <div className="px-2.5 sm:px-3 py-1.5 rounded-[10px] bg-[#161e24] border border-[#243038] flex flex-col">
                                            <span className="text-[10px] text-[#959ca3] leading-tight">
                                                {detailData.stats?.daily_quota?.label || 'Bugün Kalan Kota'}
                                            </span>
                                            {(() => {
                                                const q = detailData.stats?.daily_quota;
                                                if (q?.limit === 0) {
                                                    return (
                                                        <span className="text-[11px] sm:text-[12px] font-bold text-[#959ca3] leading-tight mt-0.5">
                                                            Kapalı
                                                        </span>
                                                    );
                                                }
                                                if (q?.remaining === null || q?.remaining === undefined) {
                                                    return (
                                                        <span className="text-[11px] sm:text-[12px] font-bold text-emerald-400 leading-tight mt-0.5 tabular-nums">
                                                            Sınırsız
                                                        </span>
                                                    );
                                                }
                                                return (
                                                    <span className={`text-[11px] sm:text-[12px] font-bold leading-tight mt-0.5 tabular-nums ${q.remaining > 0 ? 'text-emerald-400' : 'text-red-400'}`}>
                                                        {q.remaining}{q.limit !== null ? ` / ${q.limit}` : ''}
                                                    </span>
                                                );
                                            })()}
                                        </div>
                                    </div>
                                )}
                                <button
                                    type="button"
                                    onClick={() => { setDetailTarget(null); setDetailData(null); }}
                                    className="hidden md:flex size-8 rounded-[10px] bg-[#161e24] border border-[#2a343c] items-center justify-center text-[#959ca3] hover:text-white cursor-pointer shrink-0"
                                >
                                    <X className="size-4" />
                                </button>
                            </div>
                        </div>

                        {/* Scrollable Modal Body */}
                        <div className="p-6 flex flex-col gap-5 overflow-y-auto flex-1">
                        {detailLoading ? (
                            <div className="py-12 text-center text-[13px] text-[#959ca3]">
                                Üye bilgileri yükleniyor...
                            </div>
                        ) : detailData && (
                            <>
                                <div className="grid grid-cols-1 lg:grid-cols-12 gap-4 items-start">
                                    {canEditUsers && (
                                        <form onSubmit={handleUpdateDetail} className="lg:col-span-7 rounded-[14px] bg-[#11191d] border border-[#243038] p-4 flex flex-col gap-3">
                                        <div className="text-[14px] font-semibold text-[#f9f8ff]">Hesap Bilgilerini Düzenle</div>
                                        <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                            <label className="flex flex-col gap-1 text-[12px]">
                                                <span className="text-[#959ca3]">Ad Soyad</span>
                                                <input
                                                    type="text"
                                                    required
                                                    minLength={2}
                                                    maxLength={255}
                                                    value={detailForm.name}
                                                    onChange={(e) => setDetailForm((f) => ({ ...f, name: e.target.value }))}
                                                    className={inputCls}
                                                />
                                            </label>
                                            <label className="flex flex-col gap-1 text-[12px]">
                                                <span className="text-[#959ca3]">E-posta</span>
                                                <input
                                                    type="email"
                                                    required
                                                    maxLength={255}
                                                    value={detailForm.email}
                                                    onChange={(e) => setDetailForm((f) => ({ ...f, email: e.target.value }))}
                                                    className={inputCls}
                                                />
                                            </label>
                                            <label className="flex flex-col gap-1 text-[12px]">
                                                <span className="text-[#959ca3]">Hesap Durumu</span>
                                                <select
                                                    value={detailForm.account_status}
                                                    onChange={(e) => setDetailForm((f) => ({ ...f, account_status: e.target.value }))}
                                                    className={inputCls}
                                                >
                                                    <option value="active">Aktif</option>
                                                    <option value="pending_approval">Onay Bekliyor</option>
                                                    <option value="rejected">Reddedildi</option>
                                                </select>
                                            </label>
                                            <label className="flex flex-col gap-1 text-[12px]">
                                                <span className="text-[#959ca3]">Yeni Şifre (opsiyonel)</span>
                                                <div className="relative">
                                                    <input
                                                        type={showDetailPassword ? 'text' : 'password'}
                                                        minLength={6}
                                                        maxLength={255}
                                                        autoComplete="new-password"
                                                        value={detailForm.password}
                                                        onChange={(e) => setDetailForm((f) => ({ ...f, password: e.target.value }))}
                                                        placeholder="Değiştirmek istemiyorsanız boş bırakın"
                                                        className={`${inputCls} pr-9`}
                                                    />
                                                    <button
                                                        type="button"
                                                        onClick={() => setShowDetailPassword((v) => !v)}
                                                        className="absolute right-2.5 top-1/2 -translate-y-1/2 text-[#959ca3] hover:text-[#f9f8ff] cursor-pointer"
                                                        aria-label={showDetailPassword ? 'Şifreyi gizle' : 'Şifreyi göster'}
                                                    >
                                                        {showDetailPassword ? <EyeOff className="size-3.5" /> : <Eye className="size-3.5" />}
                                                    </button>
                                                </div>
                                            </label>
                                        </div>
                                        <div className="flex items-center justify-between gap-3 flex-wrap pt-1">
                                            <label className="flex items-center gap-2 text-[12px] text-[#f9f8ff] cursor-pointer">
                                                <input
                                                    type="checkbox"
                                                    checked={detailForm.email_verified}
                                                    onChange={(e) => setDetailForm((f) => ({ ...f, email_verified: e.target.checked }))}
                                                    className="accent-[#f5c518]"
                                                />
                                                E-posta doğrulandı
                                            </label>
                                            <button
                                                type="submit"
                                                disabled={savingDetail}
                                                className="inline-flex items-center gap-1.5 px-4 py-2 rounded-[10px] bg-[#f5c518] text-[#0e1518] text-[12px] font-bold cursor-pointer hover:brightness-105 disabled:opacity-50"
                                            >
                                                <Save className="size-3.5" />
                                                {savingDetail ? 'Kaydediliyor...' : 'Bilgileri Güncelle'}
                                            </button>
                                        </div>
                                    </form>
                                    )}

                                <div className={`${canEditUsers ? 'lg:col-span-5' : 'lg:col-span-12'} grid grid-cols-1 sm:grid-cols-2 gap-3 text-[13px]`}>
                                    <div className="rounded-[12px] bg-[#11191d] border border-[#243038] p-3.5 flex flex-col gap-1">
                                        <span className="text-[11px] text-[#959ca3]">Hesap Durumu</span>
                                        <span className="font-semibold text-[#f9f8ff]">
                                            {detailData.account_status === 'active'
                                                ? 'Aktif'
                                                : detailData.account_status === 'pending_approval'
                                                    ? 'Onay Bekliyor'
                                                    : detailData.account_status === 'rejected'
                                                        ? 'Reddedildi'
                                                        : (detailData.account_status || 'Aktif')}
                                        </span>
                                    </div>
                                    <div className="rounded-[12px] bg-[#11191d] border border-[#243038] p-3.5 flex flex-col gap-1">
                                        <span className="text-[11px] text-[#959ca3]">Kayıt Tarihi</span>
                                        <span className="font-semibold text-[#f9f8ff]">
                                            {detailData.created_at ? new Date(detailData.created_at).toLocaleString('tr-TR') : '—'}
                                        </span>
                                    </div>
                                    <div className="rounded-[12px] bg-[#11191d] border border-[#243038] p-3.5 flex flex-col gap-1">
                                        <span className="text-[11px] text-[#959ca3]">E-posta Doğrulaması</span>
                                        <span className={`font-semibold ${detailData.email_verified_at ? 'text-emerald-400' : 'text-amber-400'}`}>
                                            {detailData.email_verified_at
                                                ? `Doğrulandı (${new Date(detailData.email_verified_at).toLocaleDateString('tr-TR')})`
                                                : 'Doğrulanmadı'}
                                        </span>
                                    </div>
                                    <div className="rounded-[12px] bg-[#11191d] border border-[#243038] p-3.5 flex flex-col gap-1">
                                        <span className="text-[11px] text-[#959ca3]">Rol & Yetki</span>
                                        <div className="flex items-center gap-1.5 flex-wrap">
                                            <span className="font-semibold text-[#f9f8ff]">
                                                {detailData.role === 'admin' ? 'Yönetici' : 'Üye'}
                                            </span>
                                            {detailData.is_super_admin && (
                                                <span className="bg-[#f5c518]/15 text-[#f5c518] text-[10px] font-bold px-2 py-0.5 rounded-[6px]">
                                                    Süper Admin
                                                </span>
                                            )}
                                            {(detailData.roles || []).map((r) => (
                                                <span key={r.id} className="bg-[#1f2830] text-[#959ca3] text-[10px] px-2 py-0.5 rounded-[6px]">
                                                    {r.name}
                                                </span>
                                            ))}
                                        </div>
                                    </div>
                                    <div className="rounded-[12px] bg-[#11191d] border border-[#243038] p-3.5 flex flex-col gap-1 sm:col-span-2">
                                        <span className="text-[11px] text-[#959ca3]">VIP Paketi</span>
                                        <div className="flex items-center justify-between gap-2 flex-wrap">
                                            <span className="font-semibold text-[#f5c518]">
                                                {detailData.vip_plan_ref?.name || detailData.vip_plan || 'Standart Üye'}
                                            </span>
                                            <div className="flex items-center gap-2 text-[12px]">
                                                <span className={`font-bold px-2 py-0.5 rounded-[6px] ${(STATUS_BADGE[detailData.vip_status || 'none'] || STATUS_BADGE.none).cls}`}>
                                                    {(STATUS_BADGE[detailData.vip_status || 'none'] || STATUS_BADGE.none).label}
                                                </span>
                                                {detailData.vip_expires_at && (
                                                    <span className="text-[#959ca3]">
                                                        Bitiş: {new Date(detailData.vip_expires_at).toLocaleDateString('tr-TR')}
                                                    </span>
                                                )}
                                            </div>
                                        </div>
                                    </div>
                                    {isUserBanned(detailData) && (
                                        <div className="rounded-[12px] bg-red-500/10 border border-red-500/30 p-3.5 flex flex-col gap-1 sm:col-span-2">
                                            <span className="text-[11px] text-red-300 font-semibold">Ban Bilgisi</span>
                                            <span className="text-[12px] text-red-200">
                                                Süre: {detailData.banned_until ? new Date(detailData.banned_until).toLocaleString('tr-TR') : 'Süresiz'}
                                                {detailData.ban_reason ? ` • Gerekçe: ${detailData.ban_reason}` : ''}
                                            </span>
                                        </div>
                                    )}
                                </div>
                                </div>

                                {/* Kullanıcı İstatistikleri (Davet Bilgileri Üzerinde) */}
                                <div className="rounded-[14px] bg-[#11191d] border border-[#243038] p-4 flex flex-col gap-3">
                                    <div className="flex items-center justify-between gap-2 flex-wrap">
                                        <div className="flex items-center gap-2 text-[14px] font-semibold text-[#f9f8ff]">
                                            <BarChart3 className="size-4 text-[#f5c518]" />
                                            Kullanıcı İstatistikleri
                                        </div>
                                        {detailData.stats?.last_download_at && (
                                            <span className="text-[11px] text-[#959ca3]">
                                                Son İndirme: <strong className="text-[#f9f8ff]">{new Date(detailData.stats.last_download_at).toLocaleString('tr-TR')}</strong>
                                            </span>
                                        )}
                                    </div>
                                    <div className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-2.5">
                                        <div className="rounded-[10px] bg-[#0e1518] border border-[#243038] p-3 flex flex-col gap-1">
                                            <span className="text-[11px] text-[#959ca3] flex items-center gap-1">
                                                <Download className="size-3 text-[#f5c518]" /> Toplam İndirme
                                            </span>
                                            <strong className="text-[18px] text-[#f9f8ff] tabular-nums">{detailData.stats?.total_downloads ?? 0}</strong>
                                        </div>
                                        <div className="rounded-[10px] bg-[#0e1518] border border-[#243038] p-3 flex flex-col gap-1">
                                            <span className="text-[11px] text-[#959ca3] flex items-center gap-1">
                                                <FileAudio className="size-3 text-sky-400" /> Tekil Dosya
                                            </span>
                                            <strong className="text-[18px] text-[#f9f8ff] tabular-nums">{detailData.stats?.single_downloads ?? 0}</strong>
                                        </div>
                                        <div className="rounded-[10px] bg-[#0e1518] border border-[#243038] p-3 flex flex-col gap-1">
                                            <span className="text-[11px] text-[#959ca3] flex items-center gap-1">
                                                <Archive className="size-3 text-amber-400" /> ZIP Paketi
                                            </span>
                                            <strong className="text-[18px] text-[#f9f8ff] tabular-nums">{detailData.stats?.zip_downloads ?? 0}</strong>
                                        </div>
                                        <div className="rounded-[10px] bg-[#0e1518] border border-[#243038] p-3 flex flex-col gap-1">
                                            <span className="text-[11px] text-[#959ca3] flex items-center gap-1">
                                                <Heart className="size-3 text-rose-400" /> Favori
                                            </span>
                                            <strong className="text-[18px] text-[#f9f8ff] tabular-nums">{detailData.stats?.favorites_count ?? 0}</strong>
                                        </div>
                                        <div className="rounded-[10px] bg-[#0e1518] border border-[#243038] p-3 flex flex-col gap-1">
                                            <span className="text-[11px] text-[#959ca3] flex items-center gap-1">
                                                <MessageSquare className="size-3 text-emerald-400" /> Yorum
                                            </span>
                                            <strong className="text-[18px] text-[#f9f8ff] tabular-nums">{detailData.stats?.comments_count ?? 0}</strong>
                                        </div>
                                        <div className="rounded-[10px] bg-[#0e1518] border border-[#243038] p-3 flex flex-col gap-1">
                                            <span className="text-[11px] text-[#959ca3] flex items-center gap-1">
                                                <Sparkles className="size-3 text-purple-400" /> Ses İsteği
                                            </span>
                                            <strong className="text-[18px] text-[#f9f8ff] tabular-nums">{detailData.stats?.audio_requests_count ?? 0}</strong>
                                        </div>
                                    </div>
                                </div>

                                <div className="rounded-[14px] bg-[#11191d] border border-[#243038] p-4 flex flex-col gap-3">
                                    <div className="flex items-center gap-2 text-[14px] font-semibold text-[#f9f8ff]">
                                        <Ticket className="size-4 text-[#f5c518]" />
                                        Davet Bilgileri
                                    </div>
                                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-3 text-[13px]">
                                        <div>
                                            <div className="text-[11px] text-[#959ca3] mb-0.5">Davet Eden</div>
                                            {detailData.invited_by ? (
                                                <button
                                                    type="button"
                                                    onClick={() => openDetailModal(detailData.invited_by)}
                                                    className="inline-flex items-center gap-1.5 font-semibold text-[#f5c518] hover:underline cursor-pointer text-left"
                                                >
                                                    <UserCheck className="size-3.5 shrink-0" />
                                                    #{detailData.invited_by.id} {detailData.invited_by.name} ({detailData.invited_by.email})
                                                </button>
                                            ) : (
                                                <span className="text-[#959ca3]">Doğrudan Kayıt / Sistem</span>
                                            )}
                                        </div>
                                        <div>
                                            <div className="text-[11px] text-[#959ca3] mb-0.5">Kullanılan Davetiye Kodu</div>
                                            <span className="font-mono text-[#f9f8ff]">
                                                {detailData.used_invitation?.code_masked || '—'}
                                            </span>
                                            {detailData.used_invitation?.source && (
                                                <span className="ml-2 text-[11px] text-[#959ca3]">
                                                    ({detailData.used_invitation.source})
                                                </span>
                                            )}
                                        </div>
                                        <div>
                                            <div className="text-[11px] text-[#959ca3] mb-0.5">Davet Kullanım Tarihi</div>
                                            <span className="text-[#f9f8ff]">
                                                {detailData.redeemed_at ? new Date(detailData.redeemed_at).toLocaleString('tr-TR') : '—'}
                                            </span>
                                        </div>
                                        <div>
                                            <div className="text-[11px] text-[#959ca3] mb-0.5">Davet Hakkı & Davet Ettikleri</div>
                                            <span className="text-[#f9f8ff]">
                                                Kalan Hak: <strong>{detailData.invitation_balance?.available ?? 0}</strong> • Rezerve: <strong>{detailData.invitation_balance?.reserved ?? 0}</strong> • Kullanılan: <strong>{detailData.invitation_balance?.consumed ?? 0}</strong> • Davet Ettiği: <strong>{detailData.invited_count ?? 0}</strong> üye
                                                {detailData.invitation_balance?.is_blocked && (
                                                    <span className="ml-2 text-[11px] font-bold text-red-400">(ENGELLİ)</span>
                                                )}
                                            </span>
                                        </div>
                                    </div>
                                    {canManageInvitations && (
                                        <form onSubmit={handleManageUserInvitationBalance} className="border-t border-[#243038] pt-3 mt-1 flex flex-col gap-2.5">
                                            <div className="text-[12px] font-semibold text-[#f9f8ff]">Davetiye Hakkı Yönetimi</div>
                                            <div className="grid grid-cols-1 sm:grid-cols-3 gap-2">
                                                <select
                                                    value={inviteForm.action}
                                                    onChange={(e) => setInviteForm((f) => ({ ...f, action: e.target.value }))}
                                                    className={inputCls}
                                                >
                                                    <option value="grant">Hak Ekle</option>
                                                    <option value="deduct">Hak Azalt</option>
                                                    <option value="reset">Hakkı Sıfırla</option>
                                                    <option value="block">Üretimi Engelle</option>
                                                    <option value="unblock">Engeli Kaldır</option>
                                                </select>
                                                {['grant', 'deduct'].includes(inviteForm.action) && (
                                                    <input
                                                        type="number"
                                                        min={1}
                                                        max={10000}
                                                        value={inviteForm.amount}
                                                        onChange={(e) => setInviteForm((f) => ({ ...f, amount: e.target.value }))}
                                                        placeholder="Adet"
                                                        className={inputCls}
                                                    />
                                                )}
                                                <input
                                                    type="text"
                                                    value={inviteForm.reason}
                                                    onChange={(e) => setInviteForm((f) => ({ ...f, reason: e.target.value }))}
                                                    placeholder="Gerekçe (opsiyonel)"
                                                    className={inputCls}
                                                />
                                            </div>
                                            <div className="flex justify-end">
                                                <button
                                                    type="submit"
                                                    disabled={savingInvite}
                                                    className="inline-flex items-center gap-1.5 px-3.5 py-1.5 rounded-[8px] bg-[#f5c518] text-[#0e1518] text-[12px] font-bold cursor-pointer hover:brightness-105 disabled:opacity-50"
                                                >
                                                    <Ticket className="size-3.5" />
                                                    {savingInvite ? 'Kaydediliyor...' : 'Davetiye Hakkını Uygula'}
                                                </button>
                                            </div>
                                        </form>
                                    )}
                                </div>

                                {/* İndirdiği Dosyalar & ZIP Paketleri (Sayfada 10 dosya) */}
                                <div className="rounded-[14px] bg-[#11191d] border border-[#243038] p-4 flex flex-col gap-3">
                                    <div className="flex items-center justify-between gap-2 flex-wrap">
                                        <div className="flex items-center gap-2 text-[14px] font-semibold text-[#f9f8ff]">
                                            <Download className="size-4 text-[#f5c518]" />
                                            İndirdiği Dosyalar &amp; ZIP Paketleri
                                            <span className="text-[11px] font-normal text-[#959ca3]">
                                                ({userDownloadsPagination.total} kayıt)
                                            </span>
                                        </div>
                                        <div className="flex items-center gap-1.5">
                                            {[
                                                { id: 'all', label: 'Tümü' },
                                                { id: 'single', label: 'Tekil Ses' },
                                                { id: 'zip', label: 'ZIP Paketi' },
                                            ].map((tab) => (
                                                <button
                                                    key={tab.id}
                                                    type="button"
                                                    onClick={() => {
                                                        setUserDownloadsType(tab.id);
                                                        setUserDownloadsPage(1);
                                                        loadUserDownloads(detailData.id, 1, userDownloadsSearch, tab.id);
                                                    }}
                                                    className={`px-2.5 py-1 rounded-[8px] text-[11px] font-semibold cursor-pointer transition-colors ${
                                                        userDownloadsType === tab.id
                                                            ? 'bg-[#f5c518] text-[#0e1518]'
                                                            : 'bg-[#161e24] text-[#959ca3] hover:text-[#f9f8ff]'
                                                    }`}
                                                >
                                                    {tab.label}
                                                </button>
                                            ))}
                                        </div>
                                    </div>

                                    <form
                                        onSubmit={(e) => {
                                            e.preventDefault();
                                            setUserDownloadsPage(1);
                                            loadUserDownloads(detailData.id, 1, userDownloadsSearch, userDownloadsType);
                                        }}
                                        className="flex items-center gap-2"
                                    >
                                        <div className="relative flex-1">
                                            <Search className="size-3.5 text-[#959ca3] absolute left-3 top-1/2 -translate-y-1/2 pointer-events-none" />
                                            <input
                                                type="text"
                                                value={userDownloadsSearch}
                                                onChange={(e) => setUserDownloadsSearch(e.target.value)}
                                                placeholder="İçerik, dosya adı, ZIP veya format ara..."
                                                className={`${inputCls} pl-8`}
                                            />
                                        </div>
                                        <button
                                            type="submit"
                                            className="px-3 py-2 rounded-[10px] bg-[#1f2830] hover:bg-[#2a343c] text-[#f9f8ff] text-[12px] font-semibold cursor-pointer"
                                        >
                                            Ara
                                        </button>
                                    </form>

                                    {userDownloadsLoading ? (
                                        <div className="py-6 text-center text-[12px] text-[#959ca3]">
                                            İndirme geçmişi yükleniyor...
                                        </div>
                                    ) : userDownloads.length === 0 ? (
                                        <div className="py-6 text-center text-[12px] text-[#959ca3]">
                                            Bu kullanıcıya ait indirme kaydı bulunamadı.
                                        </div>
                                    ) : (
                                        <div className="flex flex-col divide-y divide-[#243038] border border-[#243038] rounded-[12px] bg-[#0e1518] overflow-hidden">
                                            {userDownloads.map((dl) => {
                                                const isZip = String(dl.format_label || '').startsWith('ZIP') || String(dl.title || '').includes('ZIP');
                                                return (
                                                    <div key={dl.id} className="p-3 flex items-center justify-between gap-3">
                                                        <div className="flex items-center gap-3 min-w-0">
                                                            <div className={`size-9 rounded-[10px] flex items-center justify-center shrink-0 ${isZip ? 'bg-amber-500/15 text-amber-400' : 'bg-sky-500/15 text-sky-400'}`}>
                                                                {isZip ? <Archive className="size-4" /> : <FileAudio className="size-4" />}
                                                            </div>
                                                            <div className="min-w-0">
                                                                <div className="flex items-center gap-2 flex-wrap">
                                                                    <span className="text-[13px] font-semibold text-[#f9f8ff] truncate">
                                                                        {dl.title}
                                                                    </span>
                                                                    <span className={`text-[10px] font-bold px-2 py-0.5 rounded-[6px] ${isZip ? 'bg-amber-500/15 text-amber-300' : 'bg-sky-500/15 text-sky-300'}`}>
                                                                        {isZip ? 'ZIP Paketi' : 'Tekil Dosya'}
                                                                    </span>
                                                                </div>
                                                                <div className="text-[11px] text-[#959ca3] flex items-center gap-2 flex-wrap mt-0.5">
                                                                    {dl.format_label && <span>{dl.format_label}</span>}
                                                                    {dl.audio_track?.file_name && (
                                                                        <span className="font-mono text-[#6c757d] truncate max-w-[340px]">
                                                                            • {dl.audio_track.file_name}
                                                                        </span>
                                                                    )}
                                                                </div>
                                                            </div>
                                                        </div>
                                                        <div className="text-[11px] text-[#959ca3] whitespace-nowrap shrink-0">
                                                            {dl.created_at ? new Date(dl.created_at).toLocaleString('tr-TR') : '—'}
                                                        </div>
                                                    </div>
                                                );
                                            })}
                                        </div>
                                    )}

                                    <Pagination
                                        page={userDownloadsPagination.current_page}
                                        totalPages={userDownloadsPagination.last_page}
                                        onPageChange={(next) => {
                                            setUserDownloadsPage(next);
                                            loadUserDownloads(detailData.id, next, userDownloadsSearch, userDownloadsType);
                                        }}
                                        disabled={userDownloadsLoading}
                                        scrollToTop={false}
                                        compact
                                        className="pt-2"
                                    />
                                </div>

                                <div className="rounded-[14px] bg-[#11191d] border border-[#243038] p-4 flex flex-col gap-3">
                                    <div className="flex items-center justify-between gap-2 flex-wrap">
                                        <div className="flex items-center gap-2 text-[14px] font-semibold text-[#f9f8ff]">
                                            <FileText className="size-4 text-[#f5c518]" />
                                            Kullanıcı Logları
                                            <span className="text-[11px] font-normal text-[#959ca3]">
                                                ({userLogsPagination.total} kayıt)
                                            </span>
                                        </div>
                                        {canViewAuditLogs && (
                                            <Link
                                                to={`/admin/audit-logs?user_id=${detailData.id}`}
                                                onClick={() => { setDetailTarget(null); setDetailData(null); }}
                                                className="inline-flex items-center gap-1 text-[11px] font-semibold text-[#f5c518] hover:underline"
                                            >
                                                Genel Loglarda Aç <ExternalLink className="size-3" />
                                            </Link>
                                        )}
                                    </div>

                                    <form
                                        onSubmit={(e) => {
                                            e.preventDefault();
                                            setUserLogsPage(1);
                                            loadUserLogs(detailData.id, 1, userLogsSearch);
                                        }}
                                        className="flex items-center gap-2"
                                    >
                                        <div className="relative flex-1">
                                            <Search className="size-3.5 text-[#959ca3] absolute left-3 top-1/2 -translate-y-1/2 pointer-events-none" />
                                            <input
                                                type="text"
                                                value={userLogsSearch}
                                                onChange={(e) => setUserLogsSearch(e.target.value)}
                                                placeholder="İşlem, e-posta, IP veya detay ara..."
                                                className={`${inputCls} pl-8`}
                                            />
                                        </div>
                                        <button
                                            type="submit"
                                            className="px-3 py-2 rounded-[10px] bg-[#1f2830] hover:bg-[#2a343c] text-[#f9f8ff] text-[12px] font-semibold cursor-pointer"
                                        >
                                            Ara
                                        </button>
                                    </form>

                                    {userLogsLoading ? (
                                        <div className="py-6 text-center text-[12px] text-[#959ca3]">
                                            Loglar yükleniyor...
                                        </div>
                                    ) : userLogs.length === 0 ? (
                                        <div className="py-6 text-center text-[12px] text-[#959ca3]">
                                            Bu kullanıcıya ait kayıt bulunamadı.
                                        </div>
                                    ) : (
                                        <div className="flex flex-col divide-y divide-[#243038] border border-[#243038] rounded-[12px] bg-[#0e1518] overflow-hidden">
                                            {userLogs.map((log) => {
                                                const summary = summarizeAuditLog(log);
                                                const isExpanded = selectedUserLog?.id === log.id;
                                                return (
                                                    <div key={log.id} className="p-3 flex flex-col gap-2">
                                                        <div className="flex items-start justify-between gap-2">
                                                            <div className="flex flex-col gap-1 min-w-0">
                                                                <div className="flex items-center gap-2 flex-wrap">
                                                                    <span className={`text-[10px] font-bold px-2 py-0.5 rounded-[6px] font-mono ${getActionBadgeClass(log.action)}`}>
                                                                        {log.action}
                                                                    </span>
                                                                    <span className="text-[10px] font-mono text-[#959ca3] bg-[#161e24] px-1.5 py-0.5 rounded">
                                                                        {log.module}
                                                                    </span>
                                                                    <span className="text-[11px] text-[#6c757d]">
                                                                        {log.created_at ? new Date(log.created_at).toLocaleString('tr-TR') : '—'}
                                                                    </span>
                                                                </div>
                                                                {summary && (
                                                                    <div className="text-[12px] text-[#d0d5dd] break-words">
                                                                        {summary}
                                                                    </div>
                                                                )}
                                                                <div className="text-[11px] text-[#6c757d] flex items-center gap-2 flex-wrap">
                                                                    <span>Aktör: <strong className="text-[#959ca3]">{log.actor_name || 'Sistem'}</strong></span>
                                                                    {log.ip_address && <span>• IP: <span className="font-mono">{log.ip_address}</span></span>}
                                                                </div>
                                                            </div>
                                                            <button
                                                                type="button"
                                                                onClick={() => setSelectedUserLog(isExpanded ? null : log)}
                                                                className="shrink-0 inline-flex items-center gap-1 bg-[#161e24] hover:bg-[#1f2830] border border-[#2a343c] text-[#f9f8ff] text-[11px] font-semibold px-2.5 py-1 rounded-[8px] cursor-pointer"
                                                            >
                                                                <Eye className="size-3 text-[#f5c518]" /> {isExpanded ? 'Gizle' : 'Detay'}
                                                            </button>
                                                        </div>
                                                        {isExpanded && (
                                                            <div className="grid grid-cols-1 sm:grid-cols-2 gap-2 pt-2 border-t border-[#243038] text-[11px]">
                                                                <div>
                                                                    <div className="text-red-400 font-semibold mb-1">Eski Değerler</div>
                                                                    <pre className="bg-[#11191d] border border-[#243038] rounded-[8px] p-2 font-mono text-[#f9f8ff] overflow-x-auto max-h-40">
                                                                        {formatJson(log.old_values)}
                                                                    </pre>
                                                                </div>
                                                                <div>
                                                                    <div className="text-emerald-400 font-semibold mb-1">Yeni Değerler</div>
                                                                    <pre className="bg-[#11191d] border border-[#243038] rounded-[8px] p-2 font-mono text-[#f9f8ff] overflow-x-auto max-h-40">
                                                                        {formatJson(log.new_values)}
                                                                    </pre>
                                                                </div>
                                                                {log.metadata && (
                                                                    <div className="sm:col-span-2">
                                                                        <div className="text-[#959ca3] font-semibold mb-1">Meta Veriler</div>
                                                                        <pre className="bg-[#11191d] border border-[#243038] rounded-[8px] p-2 font-mono text-[#959ca3] overflow-x-auto max-h-36">
                                                                            {formatJson(log.metadata)}
                                                                        </pre>
                                                                    </div>
                                                                )}
                                                            </div>
                                                        )}
                                                    </div>
                                                );
                                            })}
                                        </div>
                                    )}

                                    <Pagination
                                        page={userLogsPagination.current_page}
                                        totalPages={userLogsPagination.last_page}
                                        onPageChange={(next) => {
                                            setUserLogsPage(next);
                                            loadUserLogs(detailData.id, next, userLogsSearch);
                                        }}
                                        disabled={userLogsLoading}
                                        scrollToTop={false}
                                        compact
                                        className="pt-2"
                                    />
                                </div>
                            </>
                        )}
                        </div>

                        {/* Sticky Modal Footer */}
                        <div className="flex items-center justify-end gap-2 px-6 py-3.5 bg-[#11191d] border-t border-[#243038] shrink-0">
                            {canManageVip && detailData && (
                                <button
                                    type="button"
                                    onClick={() => {
                                        const target = detailData;
                                        setDetailTarget(null);
                                        setDetailData(null);
                                        openVipModal(target);
                                    }}
                                    className="inline-flex items-center gap-1.5 px-4 py-2 rounded-[10px] bg-[#f5c518] text-[#0e1518] text-[12px] font-bold cursor-pointer hover:brightness-105"
                                >
                                    <Crown className="size-3.5" /> VIP Yönet
                                </button>
                            )}
                            <button
                                type="button"
                                onClick={() => { setDetailTarget(null); setDetailData(null); }}
                                className="px-4 py-2 rounded-[10px] bg-[#1f2830] text-[#f9f8ff] text-[12px] font-semibold cursor-pointer"
                            >
                                Kapat
                            </button>
                        </div>
                    </div>
                </div>
            )}

            {createOpen && (
                <div className="fixed inset-0 z-50 bg-black/70 backdrop-blur-sm flex items-center justify-center p-4">
                    <div className="bg-[#161e24] border border-[#2a343c] rounded-[24px] max-w-xl w-full max-h-[90vh] flex flex-col overflow-hidden shadow-2xl">
                        <div className="flex items-center justify-between px-6 py-4 border-b border-[#2a343c]">
                            <h3 className="font-bold text-[17px] text-[#f9f8ff]">Üye Ekle</h3>
                            <button
                                type="button"
                                onClick={() => setCreateOpen(false)}
                                className="text-[#959ca3] hover:text-[#f9f8ff] cursor-pointer"
                            >
                                <X className="size-5" />
                            </button>
                        </div>

                        <form onSubmit={handleCreateUser} className="p-6 overflow-y-auto flex flex-col gap-4">
                            <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                <div className="flex flex-col gap-1.5">
                                    <label className="text-[12px] font-semibold text-[#959ca3]">Ad Soyad</label>
                                    <input
                                        type="text"
                                        required
                                        minLength={2}
                                        value={createForm.name}
                                        onChange={(e) => setCreateForm((p) => ({ ...p, name: e.target.value }))}
                                        placeholder="Örn: Ahmet Yılmaz"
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
                                        placeholder="ornek@alanadi.com"
                                        className="bg-[#0e1518] border border-[#2a343c] focus:border-[#f5c518] rounded-[12px] px-3.5 py-2.5 text-[13px] text-[#f9f8ff] outline-none"
                                    />
                                </div>
                                <div className="flex flex-col gap-1.5 sm:col-span-2">
                                    <label className="text-[12px] font-semibold text-[#959ca3]">Şifre (min. 6 karakter)</label>
                                    <div className="relative">
                                        <input
                                            type={showCreatePassword ? 'text' : 'password'}
                                            required
                                            minLength={6}
                                            value={createForm.password}
                                            onChange={(e) => setCreateForm((p) => ({ ...p, password: e.target.value }))}
                                            placeholder="••••••••"
                                            className="w-full bg-[#0e1518] border border-[#2a343c] focus:border-[#f5c518] rounded-[12px] pl-3.5 pr-10 py-2.5 text-[13px] text-[#f9f8ff] outline-none"
                                        />
                                        <button
                                            type="button"
                                            onClick={() => setShowCreatePassword((v) => !v)}
                                            className="absolute right-3 top-1/2 -translate-y-1/2 text-[#959ca3] hover:text-[#f9f8ff] cursor-pointer"
                                            aria-label={showCreatePassword ? 'Şifreyi gizle' : 'Şifreyi göster'}
                                        >
                                            {showCreatePassword ? <EyeOff className="size-4" /> : <Eye className="size-4" />}
                                        </button>
                                    </div>
                                </div>
                                <div className="flex flex-col gap-1.5 sm:col-span-2">
                                    <label className="text-[12px] font-semibold text-[#959ca3]">Hesap Durumu</label>
                                    <select
                                        value={createForm.account_status}
                                        onChange={(e) => setCreateForm((p) => ({ ...p, account_status: e.target.value }))}
                                        className="bg-[#0e1518] border border-[#2a343c] focus:border-[#f5c518] rounded-[12px] px-3.5 py-2.5 text-[13px] text-[#f9f8ff] outline-none"
                                    >
                                        <option value="active">Aktif</option>
                                        <option value="pending_approval">Onay Bekliyor</option>
                                        <option value="rejected">Reddedildi</option>
                                    </select>
                                </div>
                            </div>

                            <label className="inline-flex items-center gap-2.5 text-[13px] text-[#f9f8ff] cursor-pointer select-none">
                                <input
                                    type="checkbox"
                                    checked={createForm.email_verified}
                                    onChange={(e) => setCreateForm((p) => ({ ...p, email_verified: e.target.checked }))}
                                    className="size-4 accent-[#f5c518] rounded cursor-pointer"
                                />
                                E-posta adresi doğrulanmış olarak işaretle
                            </label>

                            <div className="flex items-center justify-end gap-2.5 pt-2 border-t border-[#2a343c]">
                                <button
                                    type="button"
                                    onClick={() => setCreateOpen(false)}
                                    className="px-4 py-2.5 rounded-[12px] bg-[#1f2830] hover:bg-[#2a343c] text-[13px] font-semibold text-[#f9f8ff] cursor-pointer"
                                >
                                    İptal
                                </button>
                                <button
                                    type="submit"
                                    disabled={savingCreate}
                                    className="inline-flex items-center gap-2 px-5 py-2.5 rounded-[12px] bg-[#f5c518] hover:brightness-105 text-[#0e1518] text-[13px] font-bold cursor-pointer disabled:opacity-50"
                                >
                                    <UserPlus className="size-4" />
                                    {savingCreate ? 'Oluşturuluyor...' : 'Üye Oluştur'}
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            )}
        </AdminLayout>
    );
}

const inputCls = 'w-full bg-[#161e24] border border-[#2a343c] rounded-[10px] px-3 py-2 text-[12px] text-[#f9f8ff] outline-none focus:border-[#f5c518]';
