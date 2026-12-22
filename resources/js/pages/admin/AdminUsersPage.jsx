import React, { useEffect, useState } from 'react';
import { Crown, X, Clock, ShieldCheck, Search, ChevronLeft, ChevronRight, Ban, CheckCircle, Trash2, Sparkles, Sliders, CalendarDays, Eye, EyeOff, UserCheck, Ticket, Save } from 'lucide-react';
import AdminLayout from './AdminLayout';
import { api } from '../../lib/api';
import { useApp } from '../../context/AppContext';
import { usePermission } from '../../hooks/usePermission';

const STATUS_BADGE = {
    active: { label: 'Aktif', cls: 'bg-emerald-500/15 text-emerald-400' },
    expired: { label: 'Süresi Doldu', cls: 'bg-red-500/15 text-red-400' },
    revoked: { label: 'İptal Edildi', cls: 'bg-orange-500/15 text-orange-400' },
    none: { label: 'Paketsiz', cls: 'bg-[#1f2830] text-[#959ca3]' },
};

const PRICING_CYCLE_OPTIONS = [
    { key: '1', label: '1 Aylık', months: 1 },
    { key: '3', label: '3 Aylık', months: 3 },
    { key: '6', label: '6 Aylık', months: 6 },
    { key: '12', label: '12 Aylık', months: 12 },
    { key: 'lifetime', label: 'Lifetime (Süresiz)', months: null },
];

const getPlanPricingCycles = (plan) => {
    if (!plan) return [];
    const raw = plan.pricing_options && typeof plan.pricing_options === 'object' ? plan.pricing_options : null;
    if (raw) {
        return PRICING_CYCLE_OPTIONS
            .filter((opt) => raw[opt.key] !== null && raw[opt.key] !== undefined)
            .map((opt) => ({ ...opt, price: Number(raw[opt.key]) }));
    }
    const fallback = [];
    if (plan.monthly_price !== null && plan.monthly_price !== undefined) {
        fallback.push({ key: '1', label: '1 Aylık', months: 1, price: Number(plan.monthly_price) });
    }
    if (plan.yearly_price !== null && plan.yearly_price !== undefined && Number(plan.yearly_price) > 0) {
        fallback.push({ key: '12', label: '12 Aylık', months: 12, price: Number(plan.yearly_price) });
    }
    if (plan.is_lifetime) {
        fallback.push({ key: 'lifetime', label: 'Lifetime (Süresiz)', months: null, price: Number(plan.yearly_price ?? 0) });
    }
    return fallback;
};

const addMonthsToDateStr = (startStr, months) => {
    const parts = startStr ? startStr.split('-').map(Number) : null;
    const d = parts && parts.length === 3 ? new Date(parts[0], parts[1] - 1, parts[2]) : new Date();
    const targetMonth = d.getMonth() + months;
    const day = d.getDate();
    d.setDate(1);
    d.setMonth(targetMonth);
    const maxDay = new Date(d.getFullYear(), d.getMonth() + 1, 0).getDate();
    d.setDate(Math.min(day, maxDay));
    const yyyy = d.getFullYear();
    const mm = String(d.getMonth() + 1).padStart(2, '0');
    const dd = String(d.getDate()).padStart(2, '0');
    return `${yyyy}-${mm}-${dd}`;
};

const HISTORY_ACTION_LABELS = {
    assigned: 'Paket Atandı',
    upgraded: 'Paket Yükseltildi',
    downgraded: 'Paket Düşürüldü',
    extended: 'Süre Uzatıldı',
    shortened: 'Süre Kısaltıldı',
    revoked: 'Paket Kaldırıldı',
    expired: 'Süresi Doldu',
    override_updated: 'Özel Limit / Bonus',
    installment_paid: 'Taksit Ödendi',
    installment_completed: 'Taksit Tamamlandı',
};

const QUOTA_LIMIT_GROUPS = [
    {
        title: 'Dönüştürme',
        fields: [
            { key: 'daily_convert_limit', label: 'Günlük Dönüştürme', min: 0 },
            { key: 'weekly_convert_limit', label: 'Haftalık Dönüştürme', min: 0 },
            { key: 'monthly_convert_limit', label: 'Aylık Dönüştürme', min: 0 },
        ],
    },
    {
        title: 'Talep',
        fields: [
            { key: 'daily_request_limit', label: 'Günlük Talep', min: 0 },
            { key: 'weekly_request_limit', label: 'Haftalık Talep', min: 0 },
            { key: 'monthly_request_limit', label: 'Aylık Talep', min: 0 },
        ],
    },
    {
        title: 'İndirme',
        fields: [
            { key: 'daily_download_limit', label: 'Günlük İndirme', min: 0 },
            { key: 'weekly_download_limit', label: 'Haftalık İndirme', min: 0 },
            { key: 'monthly_download_limit', label: 'Aylık İndirme', min: 0 },
        ],
    },
    {
        title: 'ZIP Dosya İndirme',
        fields: [
            { key: 'daily_zip_download_limit', label: 'Günlük ZIP İndirme', min: 0 },
            { key: 'weekly_zip_download_limit', label: 'Haftalık ZIP İndirme', min: 0 },
            { key: 'monthly_zip_download_limit', label: 'Aylık ZIP İndirme', min: 0 },
        ],
    },
];

const TECHNICAL_LIMIT_FIELDS = [
    { key: 'concurrent_convert_limit', label: 'Eşzamanlı İş', min: 1 },
    { key: 'max_file_size_mb', label: 'Maks. Boyut (MB)', min: 1 },
    { key: 'min_bitrate_kbps', label: 'Min. Bitrate (kbps)', min: 0 },
    { key: 'max_bitrate_kbps', label: 'Maks. Bitrate (kbps)', min: 0 },
    { key: 'priority_level', label: 'Öncelik Seviyesi', min: 0 },
];

const LIMIT_FIELDS = [
    ...QUOTA_LIMIT_GROUPS.flatMap((g) => g.fields),
    ...TECHNICAL_LIMIT_FIELDS,
];

const EMPTY_LIMIT_OVERRIDES = Object.fromEntries(
    LIMIT_FIELDS.map((f) => [f.key, { mode: 'inherit', value: '' }])
);

export default function AdminUsersPage() {
    const { user: currentUser, notify } = useApp();
    const { hasPermission, hasAnyPermission } = usePermission();
    const canManageVip = hasAnyPermission(['vip.users.assign', 'vip.users.overrides', 'vip.installments.manage']);
    const canManageInvitations = hasPermission('invitations.balance.manage');
    const canEditUsers = hasPermission('users.edit');
    const canBanUsers = hasPermission('users.ban');
    const canDeleteUsers = hasPermission('users.delete');
    const [users, setUsers] = useState([]);
    const [plans, setPlans] = useState([]);
    const [search, setSearch] = useState('');
    const [debouncedSearch, setDebouncedSearch] = useState('');
    const [page, setPage] = useState(1);
    const [pagination, setPagination] = useState({ current_page: 1, last_page: 1, total: 0, from: 0, to: 0 });
    const [loadingUsers, setLoadingUsers] = useState(false);
    const [selectedUser, setSelectedUser] = useState(null);
    const [vipDetail, setVipDetail] = useState(null);
    const [vipTab, setVipTab] = useState('plan'); // plan | limits | history
    const [confirmRemoveVip, setConfirmRemoveVip] = useState(false);
    const [assignForm, setAssignForm] = useState({
        vip_plan_id: '',
        billing_cycle: '',
        starts_at: '',
        expires_at: '',
        transfer_mode: 'keep_usage',
        note: '',
        is_installment: false,
        installment_total: '',
        installment_remaining: '',
        installment_target_plan_id: '',
        installment_target_cycle: '',
        installment_amount: '',
        installment_first_due_date: '',
    });
    const [installmentEditOpen, setInstallmentEditOpen] = useState(false);
    const [installmentEditRemaining, setInstallmentEditRemaining] = useState('');
    const [scheduleEdits, setScheduleEdits] = useState({});
    const [savingRowId, setSavingRowId] = useState(null);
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
    const [detailTarget, setDetailTarget] = useState(null);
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

    const openDetailModal = async (u) => {
        setDetailTarget(u);
        setDetailData(null);
        setDetailLoading(true);
        setShowDetailPassword(false);
        setInviteForm({ action: 'grant', amount: 1, reason: '' });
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
        api.get('/admin/vip-plans')
            .then((pRes) => setPlans((pRes.data || []).filter((p) => p.slug !== 'standart-uye')))
            .catch(() => {});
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

    const syncFormsFromDetail = (res) => {
        const usr = res.user;
        const custom = usr.vip_custom_limits || {};
        const inst = res.vip_summary?.installment;
        const firstAmount = inst?.schedule?.find((s) => s.amount !== null && s.amount !== undefined)?.amount;
        const isStandartBaseline = usr.vip_plan_ref?.slug === 'standart-uye';
        setAssignForm({
            vip_plan_id: isStandartBaseline ? '' : (usr.vip_plan_id || ''),
            billing_cycle: res.vip_summary?.billing_cycle || usr.vip_billing_cycle || '',
            starts_at: usr.vip_starts_at ? usr.vip_starts_at.slice(0, 10) : new Date().toISOString().slice(0, 10),
            expires_at: usr.vip_expires_at ? usr.vip_expires_at.slice(0, 10) : '',
            transfer_mode: 'keep_usage',
            note: '',
            is_installment: Boolean(inst?.is_active),
            installment_total: inst?.total ?? (usr.vip_installment_total ?? ''),
            installment_remaining: inst?.remaining ?? (usr.vip_installment_remaining ?? ''),
            installment_target_plan_id: inst?.target_plan_id ?? (usr.vip_installment_target_plan_id ?? ''),
            installment_target_cycle: inst?.target_cycle ?? (usr.vip_installment_target_cycle ?? ''),
            installment_amount: firstAmount !== undefined && firstAmount !== null ? String(firstAmount) : '',
            installment_first_due_date: inst?.next_due_date || '',
        });
        setInstallmentEditOpen(false);
        setInstallmentEditRemaining(inst?.remaining !== undefined && inst?.remaining !== null ? String(inst.remaining) : '');
        const nextEdits = {};
        for (const row of inst?.schedule || []) {
            nextEdits[row.id] = {
                due_date: row.due_date || '',
                amount: row.amount !== null && row.amount !== undefined ? String(row.amount) : '',
                note: row.note || '',
            };
        }
        setScheduleEdits(nextEdits);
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
    };

    const openVipModal = async (u) => {
        setSelectedUser(u);
        setVipDetail(null);
        setVipTab('plan');
        setConfirmRemoveVip(false);
        try {
            const res = await api.get(`/admin/users/${u.id}/vip`);
            setVipDetail(res);
            syncFormsFromDetail(res);
        } catch (err) {
            notify(err.message, 'error');
        }
    };

    const refreshModal = async (userId) => {
        const res = await api.get(`/admin/users/${userId}/vip`);
        setVipDetail(res);
        setSelectedUser(res.user);
        setUsers((prev) => prev.map((u) => (u.id === userId ? res.user : u)));
        syncFormsFromDetail(res);
    };

    const handleRemoveVip = async () => {
        if (!selectedUser) return;
        setSaving(true);
        try {
            const res = await api.post(`/admin/users/${selectedUser.id}/vip/assign`, {
                vip_plan_id: null,
            });
            notify(res.message);
            setConfirmRemoveVip(false);
            await refreshModal(selectedUser.id);
        } catch (err) {
            notify(err.message, 'error');
        } finally {
            setSaving(false);
        }
    };

    const handleAssign = async (e) => {
        e.preventDefault();
        if (!selectedUser) return;
        setSaving(true);
        try {
            const isInstallment = Boolean(assignForm.is_installment && assignForm.vip_plan_id);
            const payload = {
                vip_plan_id: assignForm.vip_plan_id ? Number(assignForm.vip_plan_id) : null,
                billing_cycle: isInstallment ? null : (assignForm.billing_cycle || null),
                starts_at: assignForm.starts_at || null,
                expires_at: (! isInstallment && assignForm.billing_cycle === 'lifetime') ? null : (assignForm.expires_at || null),
                transfer_mode: assignForm.transfer_mode,
                note: assignForm.note || null,
                is_installment: isInstallment,
            };
            if (isInstallment) {
                payload.installment_total = assignForm.installment_total !== '' ? Number(assignForm.installment_total) : null;
                payload.installment_remaining = assignForm.installment_remaining !== '' ? Number(assignForm.installment_remaining) : null;
                payload.installment_target_plan_id = assignForm.installment_target_plan_id ? Number(assignForm.installment_target_plan_id) : null;
                payload.installment_target_cycle = assignForm.installment_target_cycle || null;
                if (assignForm.installment_amount !== '') {
                    payload.installment_amount = Number(assignForm.installment_amount);
                }
                if (assignForm.installment_first_due_date) {
                    payload.installment_first_due_date = assignForm.installment_first_due_date;
                }
            }
            const res = await api.post(`/admin/users/${selectedUser.id}/vip/assign`, payload);
            notify(res.message);
            await refreshModal(selectedUser.id);
        } catch (err) {
            notify(err.message, 'error');
        } finally {
            setSaving(false);
        }
    };

    const handlePayInstallment = async (installmentId = null) => {
        if (!selectedUser) return;
        setSaving(true);
        try {
            const payload = installmentId ? { installment_id: installmentId } : { count: 1 };
            const res = await api.post(`/admin/users/${selectedUser.id}/vip/installment/pay`, payload);
            notify(res.message);
            await refreshModal(selectedUser.id);
        } catch (err) {
            notify(err.message, 'error');
        } finally {
            setSaving(false);
        }
    };

    const handleSaveInstallmentRow = async (installmentId) => {
        if (!selectedUser) return;
        const rowEdit = scheduleEdits[installmentId];
        if (!rowEdit) return;
        setSavingRowId(installmentId);
        try {
            const res = await api.put(`/admin/users/${selectedUser.id}/vip/installments/${installmentId}`, {
                due_date: rowEdit.due_date || null,
                amount: rowEdit.amount !== '' ? Number(rowEdit.amount) : null,
                note: rowEdit.note || null,
            });
            notify(res.message);
            await refreshModal(selectedUser.id);
        } catch (err) {
            notify(err.message, 'error');
        } finally {
            setSavingRowId(null);
        }
    };

    const handleUpdateInstallmentRemaining = async (e) => {
        e.preventDefault();
        if (!selectedUser) return;
        setSaving(true);
        try {
            const res = await api.put(`/admin/users/${selectedUser.id}/vip/installment`, {
                remaining: installmentEditRemaining === '' ? 0 : Number(installmentEditRemaining),
            });
            notify(res.message);
            setInstallmentEditOpen(false);
            await refreshModal(selectedUser.id);
        } catch (err) {
            notify(err.message, 'error');
        } finally {
            setSaving(false);
        }
    };

    const handleExtend = (days) => {
        setAssignForm((prev) => {
            const parseLocalDate = (str) => {
                if (!str) return null;
                const [y, m, d] = str.split('-').map(Number);
                return y && m && d ? new Date(y, m - 1, d) : null;
            };
            const base = parseLocalDate(prev.expires_at) || new Date();
            base.setDate(base.getDate() + days);
            const minDate = parseLocalDate(prev.starts_at);
            if (minDate && base < minDate) {
                base.setTime(minDate.getTime());
            }
            const yyyy = base.getFullYear();
            const mm = String(base.getMonth() + 1).padStart(2, '0');
            const dd = String(base.getDate()).padStart(2, '0');
            return { ...prev, billing_cycle: '', expires_at: `${yyyy}-${mm}-${dd}` };
        });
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
                                        <button
                                            type="button"
                                            onClick={() => openDetailModal(u)}
                                            className="flex items-center gap-3 text-left group cursor-pointer"
                                        >
                                            <img
                                                src={u.avatar_url || '/assets/figma/d504ae5316acbd04.png'}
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

            {selectedUser && (() => {
                const isStandartBaseline = selectedUser.vip_plan_ref?.slug === 'standart-uye';
                const modalStatusKey = isStandartBaseline ? 'none' : (selectedUser.vip_status || 'none');
                const modalStatus = STATUS_BADGE[modalStatusKey] || STATUS_BADGE.none;
                const activePlanName = vipDetail?.vip_summary?.plan?.name || (!isStandartBaseline ? selectedUser.vip_plan_ref?.name : null) || null;
                const hasAssignedVip = Boolean(vipDetail?.vip_summary?.plan) || (Boolean(selectedUser.vip_plan_id) && !isStandartBaseline && modalStatusKey === 'active');
                const activeOverrideCount = LIMIT_FIELDS.filter((f) => {
                    const m = overrideForm.limits?.[f.key]?.mode;
                    return m === 'unlimited' || m === 'custom';
                }).length;
                const hasBonus = Number(overrideForm.vip_bonus_convert) > 0
                    || Number(overrideForm.vip_bonus_request) > 0
                    || Number(overrideForm.vip_bonus_download) > 0;

                const setLimitMode = (key, mode) => {
                    setOverrideForm((prev) => ({
                        ...prev,
                        limits: {
                            ...prev.limits,
                            [key]: {
                                mode,
                                value: mode === 'custom' ? (prev.limits?.[key]?.value || '') : '',
                            },
                        },
                    }));
                };

                const renderLimitControl = (f) => {
                    const entry = overrideForm.limits?.[f.key] || { mode: 'inherit', value: '' };
                    const planLimit = vipDetail?.vip_summary?.limits?.[f.key];
                    const planHint = planLimit === undefined
                        ? null
                        : (planLimit === null ? '∞' : planLimit);

                    return (
                        <div key={f.key} className="bg-[#161e24] border border-[#2a343c] rounded-[12px] p-3 flex flex-col gap-2">
                            <div className="flex items-center justify-between gap-2">
                                <div className="min-w-0">
                                    <div className="text-[12px] font-medium text-[#f9f8ff] truncate">{f.label}</div>
                                    {entry.mode === 'inherit' && planHint !== null && (
                                        <div className="text-[10px] text-[#959ca3]">Etkin değer: {planHint}</div>
                                    )}
                                </div>
                                <div className="inline-flex items-center bg-[#0e1518] border border-[#2a343c] rounded-[8px] p-0.5 text-[10px] font-semibold shrink-0">
                                    <button
                                        type="button"
                                        onClick={() => setLimitMode(f.key, 'inherit')}
                                        className={`px-2 py-1 rounded-[6px] cursor-pointer transition-colors ${
                                            entry.mode === 'inherit'
                                                ? 'bg-[#2a343c] text-[#f9f8ff]'
                                                : 'text-[#959ca3] hover:text-[#f9f8ff]'
                                        }`}
                                    >
                                        Varsayılan
                                    </button>
                                    <button
                                        type="button"
                                        onClick={() => setLimitMode(f.key, 'unlimited')}
                                        className={`px-2 py-1 rounded-[6px] cursor-pointer transition-colors ${
                                            entry.mode === 'unlimited'
                                                ? 'bg-[#f5c518] text-[#0e1518]'
                                                : 'text-[#959ca3] hover:text-[#f9f8ff]'
                                        }`}
                                        title="Sınırsız (∞)"
                                    >
                                        ∞ Sınırsız
                                    </button>
                                    <button
                                        type="button"
                                        onClick={() => setLimitMode(f.key, 'custom')}
                                        className={`px-2 py-1 rounded-[6px] cursor-pointer transition-colors ${
                                            entry.mode === 'custom'
                                                ? 'bg-emerald-500/20 text-emerald-300'
                                                : 'text-[#959ca3] hover:text-[#f9f8ff]'
                                        }`}
                                    >
                                        Özel
                                    </button>
                                </div>
                            </div>

                            {entry.mode === 'custom' && (
                                <input
                                    type="number"
                                    min={f.min}
                                    placeholder="Özel sayısal değer girin..."
                                    value={entry.value}
                                    onChange={(e) => {
                                        const val = e.target.value;
                                        setOverrideForm((prev) => ({
                                            ...prev,
                                            limits: {
                                                ...prev.limits,
                                                [f.key]: { mode: 'custom', value: val },
                                            },
                                        }));
                                    }}
                                    className={inputCls}
                                />
                            )}
                        </div>
                    );
                };

                return (
                    <div className="fixed inset-0 z-50 bg-black/75 flex items-center justify-center p-4 overflow-y-auto">
                        <div className="bg-[#161e24] border border-[#2a343c] rounded-[22px] w-full max-w-4xl max-h-[90vh] flex flex-col overflow-hidden">
                            {/* Header */}
                            <div className="p-5 sm:p-6 border-b border-[#2a343c] flex flex-col gap-3 shrink-0">
                                <div className="flex flex-wrap items-start justify-between gap-3">
                                    <div className="flex flex-col gap-1 min-w-0">
                                        <div className="flex flex-wrap items-center gap-2">
                                            <h2 className="font-bold text-[19px] text-[#f9f8ff] truncate">{selectedUser.name}</h2>
                                            <span className={`px-2.5 py-0.5 rounded-full text-[11px] font-bold ${modalStatus.cls}`}>
                                                {modalStatus.label}
                                            </span>
                                            {activePlanName ? (
                                                <span className="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full text-[11px] font-semibold bg-[#f5c518]/15 text-[#f5c518]">
                                                    <Crown className="size-3" /> {activePlanName}
                                                </span>
                                            ) : (
                                                <span className="px-2.5 py-0.5 rounded-full text-[11px] bg-[#0e1518] text-[#959ca3]">
                                                    Paketsiz
                                                </span>
                                            )}
                                        </div>
                                        <p className="text-[12px] text-[#959ca3] truncate">{selectedUser.email}</p>
                                    </div>

                                    <div className="flex items-center gap-2">
                                        {hasAssignedVip && !confirmRemoveVip && (
                                            <button
                                                type="button"
                                                disabled={saving}
                                                onClick={() => setConfirmRemoveVip(true)}
                                                className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-[10px] border border-red-500/40 text-red-400 hover:bg-red-500/15 text-[12px] font-semibold cursor-pointer disabled:opacity-50"
                                            >
                                                <Trash2 className="size-3.5" /> Paketi Kaldır
                                            </button>
                                        )}
                                        <button
                                            type="button"
                                            onClick={() => {
                                                setSelectedUser(null);
                                                setConfirmRemoveVip(false);
                                            }}
                                            className="p-1.5 rounded-[10px] text-[#959ca3] hover:text-white hover:bg-[#1f2830] cursor-pointer"
                                            aria-label="Kapat"
                                        >
                                            <X className="size-5" />
                                        </button>
                                    </div>
                                </div>

                                {confirmRemoveVip && (
                                    <div className="flex flex-wrap items-center justify-between gap-3 bg-red-500/10 border border-red-500/30 rounded-[12px] px-4 py-2.5 text-[12px]">
                                        <span className="text-red-200">
                                            <strong>{selectedUser.name}</strong> kullanıcısının VIP paketini kaldırmak istediğinize emin misiniz?
                                        </span>
                                        <div className="flex items-center gap-2">
                                            <button
                                                type="button"
                                                disabled={saving}
                                                onClick={() => setConfirmRemoveVip(false)}
                                                className="px-3 py-1 rounded-[8px] bg-[#1f2830] text-[#f9f8ff] font-semibold cursor-pointer"
                                            >
                                                Vazgeç
                                            </button>
                                            <button
                                                type="button"
                                                disabled={saving}
                                                onClick={handleRemoveVip}
                                                className="px-3 py-1 rounded-[8px] bg-red-500 text-white font-bold hover:brightness-110 disabled:opacity-50 cursor-pointer"
                                            >
                                                {saving ? 'Kaldırılıyor...' : 'Evet, Paketi Kaldır'}
                                            </button>
                                        </div>
                                    </div>
                                )}
                            </div>

                            {/* Body */}
                            <div className="p-5 sm:p-6 overflow-y-auto flex flex-col gap-5">
                                {!vipDetail ? (
                                    <p className="text-[13px] text-[#959ca3]">Yükleniyor...</p>
                                ) : (
                                    <>
                                        {/* Compact KPI Row */}
                                        <div className="grid grid-cols-2 md:grid-cols-4 gap-3">
                                            <div className="bg-[#0e1518] border border-[#2a343c] rounded-[12px] p-3">
                                                <div className="text-[11px] text-[#959ca3]">Aylık Dönüştürme</div>
                                                <div className="text-[18px] font-bold text-[#f5c518] mt-1">
                                                    {fmtUsage(vipDetail.vip_summary.usage.convert.monthly)}
                                                </div>
                                            </div>
                                            <div className="bg-[#0e1518] border border-[#2a343c] rounded-[12px] p-3">
                                                <div className="text-[11px] text-[#959ca3]">Aylık Talep</div>
                                                <div className="text-[18px] font-bold text-[#f5c518] mt-1">
                                                    {fmtUsage(vipDetail.vip_summary.usage.request.monthly)}
                                                </div>
                                            </div>
                                            <div className="bg-[#0e1518] border border-[#2a343c] rounded-[12px] p-3">
                                                <div className="text-[11px] text-[#959ca3]">Aylık İndirme</div>
                                                <div className="text-[18px] font-bold text-[#f5c518] mt-1">
                                                    {fmtUsage(vipDetail.vip_summary.usage.download.monthly)}
                                                </div>
                                            </div>
                                            <div className="bg-[#0e1518] border border-[#2a343c] rounded-[12px] p-3">
                                                <div className="text-[11px] text-[#959ca3]">Kalan Süre / Sezon ZIP</div>
                                                <div className="text-[16px] font-bold text-emerald-400 mt-1">
                                                    {vipDetail.vip_summary.is_lifetime
                                                        ? 'Süresiz'
                                                        : vipDetail.vip_summary.expires_at
                                                            ? `${vipDetail.vip_summary.days_remaining} gün`
                                                            : '—'}
                                                </div>
                                                <div className="text-[11px] text-[#959ca3] mt-0.5">
                                                    ZIP Dosya İndirme: <strong className="text-[#f9f8ff]">{fmtUsage(vipDetail.vip_summary.usage.zip_download?.monthly)}</strong>
                                                </div>
                                            </div>
                                        </div>

                                        {/* 4-Tab Switcher */}
                                        <div className="flex flex-wrap gap-2 border-b border-[#2a343c] pb-3">
                                            <button
                                                type="button"
                                                onClick={() => setVipTab('plan')}
                                                className={`inline-flex items-center gap-1.5 px-3.5 py-2 rounded-[10px] text-[12px] font-semibold cursor-pointer transition-colors ${
                                                    vipTab === 'plan'
                                                        ? 'bg-[#f5c518] text-[#0e1518] font-bold'
                                                        : 'bg-[#0e1518] text-[#959ca3] hover:text-[#f9f8ff]'
                                                }`}
                                            >
                                                <Crown className="size-3.5" /> Paket & Süre
                                            </button>
                                            <button
                                                type="button"
                                                onClick={() => setVipTab('installments')}
                                                className={`inline-flex items-center gap-1.5 px-3.5 py-2 rounded-[10px] text-[12px] font-semibold cursor-pointer transition-colors ${
                                                    vipTab === 'installments'
                                                        ? 'bg-[#f5c518] text-[#0e1518] font-bold'
                                                        : 'bg-[#0e1518] text-[#959ca3] hover:text-[#f9f8ff]'
                                                }`}
                                            >
                                                <CalendarDays className="size-3.5" /> Taksit Planı
                                                {vipDetail.vip_summary?.installment?.is_active && (
                                                    <span className={`px-1.5 py-0.2 rounded-full text-[10px] font-bold ${
                                                        vipTab === 'installments'
                                                            ? 'bg-[#0e1518]/20 text-[#0e1518]'
                                                            : vipDetail.vip_summary.installment.overdue_count > 0
                                                                ? 'bg-red-500/20 text-red-400'
                                                                : 'bg-[#f5c518]/20 text-[#f5c518]'
                                                    }`}>
                                                        {vipDetail.vip_summary.installment.remaining}
                                                    </span>
                                                )}
                                            </button>
                                            <button
                                                type="button"
                                                onClick={() => setVipTab('limits')}
                                                className={`inline-flex items-center gap-1.5 px-3.5 py-2 rounded-[10px] text-[12px] font-semibold cursor-pointer transition-colors ${
                                                    vipTab === 'limits'
                                                        ? 'bg-[#f5c518] text-[#0e1518] font-bold'
                                                        : 'bg-[#0e1518] text-[#959ca3] hover:text-[#f9f8ff]'
                                                }`}
                                            >
                                                <Sliders className="size-3.5" /> Bonus & Özel Limitler
                                                {(activeOverrideCount > 0 || hasBonus) && (
                                                    <span className={`px-1.5 py-0.2 rounded-full text-[10px] font-bold ${
                                                        vipTab === 'limits' ? 'bg-[#0e1518]/20 text-[#0e1518]' : 'bg-[#f5c518]/20 text-[#f5c518]'
                                                    }`}>
                                                        {activeOverrideCount + (hasBonus ? 1 : 0)}
                                                    </span>
                                                )}
                                            </button>
                                            <button
                                                type="button"
                                                onClick={() => setVipTab('history')}
                                                className={`inline-flex items-center gap-1.5 px-3.5 py-2 rounded-[10px] text-[12px] font-semibold cursor-pointer transition-colors ${
                                                    vipTab === 'history'
                                                        ? 'bg-[#f5c518] text-[#0e1518] font-bold'
                                                        : 'bg-[#0e1518] text-[#959ca3] hover:text-[#f9f8ff]'
                                                }`}
                                            >
                                                <Clock className="size-3.5" /> VIP Geçmişi
                                                {(vipDetail.history || []).length > 0 && (
                                                    <span className={`px-1.5 py-0.2 rounded-full text-[10px] font-bold ${
                                                        vipTab === 'history' ? 'bg-[#0e1518]/20 text-[#0e1518]' : 'bg-[#1f2830] text-[#959ca3]'
                                                    }`}>
                                                        {vipDetail.history.length}
                                                    </span>
                                                )}
                                            </button>
                                        </div>

                                        {/* Tab 1: Paket & Süre */}
                                        {vipTab === 'plan' && (() => {
                                            const selectedPlanObj = plans.find((p) => String(p.id) === String(assignForm.vip_plan_id));
                                            const availableCycles = getPlanPricingCycles(selectedPlanObj);
                                            const isLifetimeCycle = assignForm.billing_cycle === 'lifetime';
                                            const rawCycleOverrides =
                                                selectedPlanObj?.cycle_overrides &&
                                                typeof selectedPlanObj.cycle_overrides === 'object' &&
                                                !Array.isArray(selectedPlanObj.cycle_overrides)
                                                    ? selectedPlanObj.cycle_overrides
                                                    : null;
                                            const selectedCycleOverride =
                                                assignForm.billing_cycle && rawCycleOverrides?.[assignForm.billing_cycle]
                                                    ? rawCycleOverrides[assignForm.billing_cycle]
                                                    : null;
                                            const cycleOverrideEntries = selectedCycleOverride
                                                ? Object.entries(selectedCycleOverride).map(([key, val]) => {
                                                      const fieldMeta = LIMIT_FIELDS.find((f) => f.key === key);
                                                      if (fieldMeta) {
                                                          return {
                                                              key,
                                                              label: fieldMeta.label,
                                                              display: val === null ? 'Sınırsız' : String(val),
                                                          };
                                                      }
                                                      if (key === 'allowed_channels') {
                                                          return {
                                                              key,
                                                              label: 'Kanallar',
                                                              display: Array.isArray(val) && val.length > 0 ? val.join(', ') : 'Hepsi',
                                                          };
                                                      }
                                                      if (key === 'queue_name') {
                                                          return {
                                                              key,
                                                              label: 'Kuyruk',
                                                              display: val === 'vip_convert' ? 'VIP Öncelikli' : 'Standart',
                                                          };
                                                      }
                                                      if (key === 'allow_rollover') {
                                                          return {
                                                              key,
                                                              label: 'Hak Devri',
                                                              display: val ? 'Evet' : 'Hayır',
                                                          };
                                                      }
                                                      if (key === 'all_codecs_allowed') {
                                                          return {
                                                              key,
                                                              label: 'Tüm Codecler',
                                                              display: val ? 'Evet' : 'Seçili',
                                                          };
                                                      }
                                                      if (key === 'audio_codec_ids') {
                                                          return {
                                                              key,
                                                              label: 'Özel Codec Sayısı',
                                                              display: Array.isArray(val) ? `${val.length} codec` : 'Varsayılan',
                                                          };
                                                      }
                                                      return { key, label: key, display: String(val ?? 'Sınırsız') };
                                                  })
                                                : [];

                                            const addDaysToDateStr = (dateStr, days) => {
                                                const base = dateStr ? new Date(`${dateStr}T00:00:00`) : new Date();
                                                if (Number.isNaN(base.getTime())) return '';
                                                base.setDate(base.getDate() + days);
                                                const yyyy = base.getFullYear();
                                                const mm = String(base.getMonth() + 1).padStart(2, '0');
                                                const dd = String(base.getDate()).padStart(2, '0');
                                                return `${yyyy}-${mm}-${dd}`;
                                            };

                                            const computeInstallmentExpires = (startsAt, total, remaining) => {
                                                const t = Math.max(0, Number(total) || 0);
                                                const r = Math.max(0, Number(remaining) || 0);
                                                const paid = t > 0 ? Math.max(1, t - r) : 1;
                                                return addDaysToDateStr(startsAt, paid * 30);
                                            };

                                            const handlePlanChange = (newPlanId) => {
                                                const nextPlan = plans.find((p) => String(p.id) === String(newPlanId));
                                                const nextCycles = getPlanPricingCycles(nextPlan);
                                                if (assignForm.is_installment) {
                                                    setAssignForm((prev) => ({
                                                        ...prev,
                                                        vip_plan_id: newPlanId,
                                                        billing_cycle: '',
                                                        expires_at: newPlanId
                                                            ? computeInstallmentExpires(prev.starts_at, prev.installment_total, prev.installment_remaining)
                                                            : '',
                                                    }));
                                                    return;
                                                }
                                                if (!newPlanId || nextCycles.length === 0) {
                                                    setAssignForm((prev) => ({
                                                        ...prev,
                                                        vip_plan_id: newPlanId,
                                                        billing_cycle: '',
                                                        expires_at: newPlanId ? prev.expires_at : '',
                                                    }));
                                                    return;
                                                }
                                                const first = nextCycles[0];
                                                setAssignForm((prev) => ({
                                                    ...prev,
                                                    vip_plan_id: newPlanId,
                                                    billing_cycle: first.key,
                                                    expires_at:
                                                        first.key === 'lifetime'
                                                            ? ''
                                                            : addMonthsToDateStr(prev.starts_at, first.months),
                                                }));
                                            };

                                            const handleCycleChange = (cycleKey) => {
                                                if (!cycleKey) {
                                                    setAssignForm((prev) => ({ ...prev, billing_cycle: '' }));
                                                    return;
                                                }
                                                const cycleObj = availableCycles.find((c) => c.key === cycleKey);
                                                setAssignForm((prev) => ({
                                                    ...prev,
                                                    billing_cycle: cycleKey,
                                                    expires_at:
                                                        cycleKey === 'lifetime'
                                                            ? ''
                                                            : addMonthsToDateStr(prev.starts_at, cycleObj?.months || Number(cycleKey)),
                                                }));
                                            };

                                            const handleStartsAtChange = (newStartsAt) => {
                                                setAssignForm((prev) => {
                                                    if (prev.is_installment) {
                                                        return {
                                                            ...prev,
                                                            starts_at: newStartsAt,
                                                            expires_at: computeInstallmentExpires(newStartsAt, prev.installment_total, prev.installment_remaining),
                                                        };
                                                    }
                                                    if (prev.billing_cycle && prev.billing_cycle !== 'lifetime') {
                                                        const cycleObj = availableCycles.find((c) => c.key === prev.billing_cycle);
                                                        const months = cycleObj?.months || Number(prev.billing_cycle);
                                                        return {
                                                            ...prev,
                                                            starts_at: newStartsAt,
                                                            expires_at: months ? addMonthsToDateStr(newStartsAt, months) : prev.expires_at,
                                                        };
                                                    }
                                                    return { ...prev, starts_at: newStartsAt };
                                                });
                                            };

                                            const activeInstallment = vipDetail.vip_summary?.installment;
                                            const targetPlanObj = plans.find((p) => String(p.id) === String(assignForm.installment_target_plan_id));
                                            const targetCycles = getPlanPricingCycles(targetPlanObj);

                                            return (
                                                <div className="flex flex-col gap-4">
                                                    {activeInstallment?.is_active && (
                                                        <div className="bg-[#161e24] border border-[#f5c518]/40 rounded-[16px] p-4 flex flex-col gap-3">
                                                            <div className="flex flex-wrap items-center justify-between gap-3">
                                                                <div className="flex flex-col gap-1">
                                                                    <div className="flex items-center gap-2">
                                                                        <span className="px-2 py-0.5 rounded bg-[#f5c518]/15 text-[#f5c518] text-[11px] font-bold">
                                                                            Taksit Takibi
                                                                        </span>
                                                                        <span className="text-[13px] font-bold text-[#f9f8ff]">
                                                                            Kalan Taksit: {activeInstallment.remaining} / {activeInstallment.total}
                                                                        </span>
                                                                    </div>
                                                                    <div className="text-[12px] text-[#959ca3]">
                                                                        Hedef Paket:{' '}
                                                                        <strong className="text-[#f9f8ff]">
                                                                            {activeInstallment.target_plan_name || 'Belirtilmedi'}
                                                                        </strong>
                                                                        {activeInstallment.target_cycle && (
                                                                            <span className="ml-1.5 text-[#f5c518]">
                                                                                ({PRICING_CYCLE_OPTIONS.find((c) => c.key === activeInstallment.target_cycle)?.label || activeInstallment.target_cycle})
                                                                            </span>
                                                                        )}
                                                                    </div>
                                                                </div>
                                                                <div className="flex flex-wrap items-center gap-2">
                                                                    <button
                                                                        type="button"
                                                                        disabled={saving}
                                                                        onClick={() => setInstallmentEditOpen((prev) => !prev)}
                                                                        className="px-3 py-2 bg-[#0e1518] border border-[#2a343c] hover:border-[#f5c518]/50 text-[#f9f8ff] font-semibold text-[12px] rounded-[10px] cursor-pointer disabled:opacity-50"
                                                                    >
                                                                        {installmentEditOpen ? 'Vazgeç' : 'Kalanı Düzenle'}
                                                                    </button>
                                                                    <button
                                                                        type="button"
                                                                        disabled={saving}
                                                                        onClick={() => handlePayInstallment()}
                                                                        className="px-4 py-2 bg-[#f5c518] text-[#0e1518] font-bold text-[12px] rounded-[10px] hover:brightness-105 cursor-pointer disabled:opacity-50"
                                                                    >
                                                                        {saving ? 'İşleniyor...' : 'Taksit İşle (+1 Ay Uzat)'}
                                                                    </button>
                                                                </div>
                                                            </div>

                                                            {installmentEditOpen && (
                                                                <form onSubmit={handleUpdateInstallmentRemaining} className="flex flex-wrap items-end gap-2 pt-3 border-t border-[#2a343c]/60">
                                                                    <label className="flex flex-col gap-1 text-[12px]">
                                                                        <span className="text-[#959ca3]">Kalan Taksit Sayısı</span>
                                                                        <input
                                                                            type="number"
                                                                            min="0"
                                                                            max="120"
                                                                            required
                                                                            value={installmentEditRemaining}
                                                                            onChange={(e) => setInstallmentEditRemaining(e.target.value)}
                                                                            className={`${inputCls} w-32`}
                                                                        />
                                                                    </label>
                                                                    <button
                                                                        type="submit"
                                                                        disabled={saving}
                                                                        className="px-4 py-2 bg-emerald-500 text-[#0e1518] font-bold text-[12px] rounded-[10px] hover:brightness-105 cursor-pointer disabled:opacity-50"
                                                                    >
                                                                        Güncelle
                                                                    </button>
                                                                    <span className="text-[11px] text-[#959ca3]">
                                                                        0 yapılırsa hedef pakete otomatik geçilir.
                                                                    </span>
                                                                </form>
                                                            )}
                                                        </div>
                                                    )}

                                                <form onSubmit={handleAssign} className="bg-[#0e1518]/60 border border-[#2a343c] rounded-[16px] p-4 flex flex-col gap-4">
                                                    <div className="flex flex-wrap items-center justify-between gap-2 pb-2 border-b border-[#2a343c]/60">
                                                        <label className="inline-flex items-center gap-2.5 cursor-pointer select-none">
                                                            <input
                                                                type="checkbox"
                                                                checked={Boolean(assignForm.is_installment)}
                                                                onChange={(e) => {
                                                                    const checked = e.target.checked;
                                                                    setAssignForm((prev) => {
                                                                        const nextTotal = checked && prev.installment_total === '' ? '4' : prev.installment_total;
                                                                        const nextRemaining = checked && prev.installment_remaining === '' && nextTotal !== ''
                                                                            ? String(Math.max(0, Number(nextTotal) - 1))
                                                                            : prev.installment_remaining;
                                                                        return {
                                                                            ...prev,
                                                                            is_installment: checked,
                                                                            billing_cycle: checked ? '' : prev.billing_cycle,
                                                                            installment_total: nextTotal,
                                                                            installment_remaining: nextRemaining,
                                                                            expires_at: checked
                                                                                ? computeInstallmentExpires(prev.starts_at, nextTotal, nextRemaining)
                                                                                : prev.expires_at,
                                                                        };
                                                                    });
                                                                }}
                                                                className="size-4 accent-[#f5c518] rounded cursor-pointer"
                                                            />
                                                            <span className="text-[13px] font-semibold text-[#f9f8ff]">
                                                                Taksitli Ödeme
                                                            </span>
                                                        </label>
                                                        {assignForm.is_installment && (
                                                            <span className="text-[11px] text-[#f5c518]">
                                                                Taksit bitince hedef pakete otomatik geçiş yapılır
                                                            </span>
                                                        )}
                                                    </div>

                                                    <div className="grid grid-cols-1 md:grid-cols-2 gap-3 text-[12px]">
                                                        <label className="flex flex-col gap-1">
                                                            <span className="text-[#959ca3]">
                                                                {assignForm.is_installment ? 'Başlangıç Paketi (Taksit Süresince)' : 'VIP Paket'}
                                                            </span>
                                                            <select
                                                                value={assignForm.vip_plan_id}
                                                                onChange={(e) => handlePlanChange(e.target.value)}
                                                                className={inputCls}
                                                            >
                                                                <option value="">VIP Paket Yok (Standart Üye)</option>
                                                                {plans.map((p) => (
                                                                    <option key={p.id} value={p.id}>
                                                                        {p.name} {!p.is_active ? '(Pasif)' : ''}
                                                                    </option>
                                                                ))}
                                                            </select>
                                                        </label>
                                                        <label className="flex flex-col gap-1">
                                                            <span className="text-[#959ca3]">Paket Döngüsü</span>
                                                            {assignForm.is_installment ? (
                                                                <div className={`${inputCls} opacity-75 text-[#f5c518] font-medium flex items-center`}>
                                                                    Taksitli Aylık Döngü (Otomatik)
                                                                </div>
                                                            ) : (
                                                                <select
                                                                    disabled={!assignForm.vip_plan_id || availableCycles.length === 0}
                                                                    value={assignForm.billing_cycle}
                                                                    onChange={(e) => handleCycleChange(e.target.value)}
                                                                    className={`${inputCls} ${(!assignForm.vip_plan_id || availableCycles.length === 0) ? 'opacity-50 cursor-not-allowed' : ''}`}
                                                                >
                                                                    <option value="">
                                                                        {!assignForm.vip_plan_id
                                                                            ? 'Önce paket seçin'
                                                                            : availableCycles.length === 0
                                                                              ? 'Tanımlı döngü yok (Manuel)'
                                                                              : 'Özel / Manuel Tarih'}
                                                                    </option>
                                                                    {availableCycles.map((c) => (
                                                                        <option key={c.key} value={c.key}>
                                                                            {c.label} — ₺{c.price}
                                                                        </option>
                                                                    ))}
                                                                </select>
                                                            )}
                                                        </label>
                                                        <label className="flex flex-col gap-1">
                                                            <span className="text-[#959ca3]">Başlangıç Tarihi</span>
                                                            <input
                                                                type="date"
                                                                value={assignForm.starts_at}
                                                                onChange={(e) => handleStartsAtChange(e.target.value)}
                                                                className={inputCls}
                                                            />
                                                        </label>
                                                        <label className="flex flex-col gap-1">
                                                            <span className="text-[#959ca3] flex items-center justify-between">
                                                                <span>Bitiş Tarihi</span>
                                                                {isLifetimeCycle && (
                                                                    <span className="text-emerald-400 font-semibold text-[11px]">Süresiz (Lifetime)</span>
                                                                )}
                                                            </span>
                                                            {isLifetimeCycle ? (
                                                                <div className={`${inputCls} flex items-center justify-between text-emerald-400 font-semibold bg-emerald-500/10 border-emerald-500/30`}>
                                                                    <span>Süresiz (Lifetime)</span>
                                                                    <button
                                                                        type="button"
                                                                        onClick={() => handleCycleChange('')}
                                                                        className="text-[11px] text-[#959ca3] hover:text-white underline cursor-pointer"
                                                                    >
                                                                        Tarih Gir
                                                                    </button>
                                                                </div>
                                                            ) : (
                                                                <input
                                                                    type="date"
                                                                    value={assignForm.expires_at}
                                                                    min={assignForm.starts_at || undefined}
                                                                    onChange={(e) => setAssignForm({ ...assignForm, billing_cycle: '', expires_at: e.target.value })}
                                                                    className={inputCls}
                                                                />
                                                            )}
                                                        </label>
                                                        <label className="flex flex-col gap-1 md:col-span-2">
                                                            <span className="text-[#959ca3]">Kullanım Aktarımı</span>
                                                            <select
                                                                value={assignForm.transfer_mode}
                                                                onChange={(e) => setAssignForm({ ...assignForm, transfer_mode: e.target.value })}
                                                                className={inputCls}
                                                            >
                                                                <option value="keep_usage">Mevcut kullanımı koru</option>
                                                                <option value="reset">Sayaçları sıfırla</option>
                                                            </select>
                                                        </label>
                                                    </div>

                                                    {assignForm.is_installment && (
                                                        <div className="bg-[#161e24] border border-[#f5c518]/30 rounded-[12px] p-3.5 grid grid-cols-1 md:grid-cols-2 gap-3 text-[12px]">
                                                            <label className="flex flex-col gap-1">
                                                                <span className="text-[#959ca3]">Bitiş / Hedef Paketi (Taksit Bitince)</span>
                                                                <select
                                                                    value={assignForm.installment_target_plan_id}
                                                                    onChange={(e) => {
                                                                        const nextId = e.target.value;
                                                                        const nextPlan = plans.find((p) => String(p.id) === String(nextId));
                                                                        const nextCycles = getPlanPricingCycles(nextPlan);
                                                                        setAssignForm((prev) => ({
                                                                            ...prev,
                                                                            installment_target_plan_id: nextId,
                                                                            installment_target_cycle: nextCycles[0]?.key || '',
                                                                        }));
                                                                    }}
                                                                    className={inputCls}
                                                                >
                                                                    <option value="">Hedef paket seçin</option>
                                                                    {plans.map((p) => (
                                                                        <option key={p.id} value={p.id}>
                                                                            {p.name} {!p.is_active ? '(Pasif)' : ''}
                                                                        </option>
                                                                    ))}
                                                                </select>
                                                            </label>
                                                            <label className="flex flex-col gap-1">
                                                                <span className="text-[#959ca3]">Hedef Paket Döngüsü (Opsiyonel)</span>
                                                                <select
                                                                    disabled={!assignForm.installment_target_plan_id}
                                                                    value={assignForm.installment_target_cycle}
                                                                    onChange={(e) => setAssignForm((prev) => ({ ...prev, installment_target_cycle: e.target.value }))}
                                                                    className={`${inputCls} ${!assignForm.installment_target_plan_id ? 'opacity-50 cursor-not-allowed' : ''}`}
                                                                >
                                                                    <option value="">Varsayılan / Seçilmedi</option>
                                                                    {(targetCycles.length > 0 ? targetCycles : PRICING_CYCLE_OPTIONS).map((c) => (
                                                                        <option key={c.key} value={c.key}>
                                                                            {c.label}{c.price !== undefined ? ` — ₺${c.price}` : ''}
                                                                        </option>
                                                                    ))}
                                                                </select>
                                                            </label>
                                                            <label className="flex flex-col gap-1">
                                                                <span className="text-[#959ca3]">Toplam Taksit</span>
                                                                <input
                                                                    type="number"
                                                                    min="1"
                                                                    max="120"
                                                                    required={assignForm.is_installment}
                                                                    value={assignForm.installment_total}
                                                                    onChange={(e) => {
                                                                        const val = e.target.value;
                                                                        setAssignForm((prev) => {
                                                                            const numVal = Number(val);
                                                                            const shouldAutoRem = prev.installment_remaining === '' || Number(prev.installment_remaining) >= numVal;
                                                                            const nextRemaining = val !== '' && shouldAutoRem
                                                                                ? String(Math.max(0, numVal - 1))
                                                                                : prev.installment_remaining;
                                                                            return {
                                                                                ...prev,
                                                                                installment_total: val,
                                                                                installment_remaining: nextRemaining,
                                                                                expires_at: computeInstallmentExpires(prev.starts_at, val, nextRemaining),
                                                                            };
                                                                        });
                                                                    }}
                                                                    placeholder="Örn: 4"
                                                                    className={inputCls}
                                                                />
                                                            </label>
                                                            <label className="flex flex-col gap-1">
                                                                <span className="text-[#959ca3]">Kalan Taksit</span>
                                                                <input
                                                                    type="number"
                                                                    min="0"
                                                                    max="120"
                                                                    required={assignForm.is_installment}
                                                                    value={assignForm.installment_remaining}
                                                                    onChange={(e) => {
                                                                        const val = e.target.value;
                                                                        setAssignForm((prev) => ({
                                                                            ...prev,
                                                                            installment_remaining: val,
                                                                            expires_at: computeInstallmentExpires(prev.starts_at, prev.installment_total, val),
                                                                        }));
                                                                    }}
                                                                    placeholder="Örn: 3"
                                                                    className={inputCls}
                                                                />
                                                            </label>
                                                            <label className="flex flex-col gap-1">
                                                                <span className="text-[#959ca3]">Taksit Tutarı (₺)</span>
                                                                <input
                                                                    type="number"
                                                                    min="0"
                                                                    value={assignForm.installment_amount}
                                                                    onChange={(e) => setAssignForm((prev) => ({ ...prev, installment_amount: e.target.value }))}
                                                                    placeholder="Opsiyonel (Örn: 500)"
                                                                    className={inputCls}
                                                                />
                                                            </label>
                                                            <label className="flex flex-col gap-1">
                                                                <span className="text-[#959ca3]">İlk Vade Tarihi (Opsiyonel)</span>
                                                                <input
                                                                    type="date"
                                                                    value={assignForm.installment_first_due_date}
                                                                    onChange={(e) => setAssignForm((prev) => ({ ...prev, installment_first_due_date: e.target.value }))}
                                                                    className={inputCls}
                                                                />
                                                            </label>
                                                        </div>
                                                    )}

                                                    {cycleOverrideEntries.length > 0 && (
                                                        <div className="bg-[#161e24] border border-[#f5c518]/30 rounded-[12px] px-3.5 py-2.5 flex flex-col gap-1.5">
                                                            <div className="text-[11px] font-semibold text-[#f5c518]">
                                                                {availableCycles.find((c) => c.key === assignForm.billing_cycle)?.label || assignForm.billing_cycle} Döngüsü Özel Limitleri
                                                            </div>
                                                            <div className="flex flex-wrap gap-1.5 text-[11px]">
                                                                {cycleOverrideEntries.map((item) => (
                                                                    <span
                                                                        key={item.key}
                                                                        className="px-2 py-0.5 rounded-[7px] bg-[#0e1518] border border-[#2a343c] text-[#f9f8ff]"
                                                                    >
                                                                        <span className="text-[#959ca3]">{item.label}:</span>{' '}
                                                                        <strong className="text-[#f5c518]">{item.display}</strong>
                                                                    </span>
                                                                ))}
                                                            </div>
                                                        </div>
                                                    )}

                                                    <div className="flex flex-wrap items-center justify-between gap-3 pt-2 border-t border-[#2a343c]/60">
                                                        <div className="flex flex-wrap items-center gap-1.5 text-[11px]">
                                                            <span className="text-[#959ca3] mr-1">Hızlı Süre:</span>
                                                            <button type="button" onClick={() => handleExtend(7)} className="px-2.5 py-1.5 bg-[#1f2830] hover:bg-[#2a343c] rounded-[8px] font-semibold cursor-pointer">+7 Gün</button>
                                                            <button type="button" onClick={() => handleExtend(30)} className="px-2.5 py-1.5 bg-[#1f2830] hover:bg-[#2a343c] rounded-[8px] font-semibold cursor-pointer">+30 Gün</button>
                                                            <button type="button" onClick={() => handleExtend(90)} className="px-2.5 py-1.5 bg-[#1f2830] hover:bg-[#2a343c] rounded-[8px] font-semibold cursor-pointer">+90 Gün</button>
                                                            <button type="button" onClick={() => handleExtend(-7)} className="px-2.5 py-1.5 bg-red-500/15 hover:bg-red-500/25 text-red-400 rounded-[8px] font-semibold cursor-pointer">-7 Gün</button>
                                                        </div>
                                                        <button
                                                            type="submit"
                                                            disabled={saving}
                                                            className="px-5 py-2 bg-[#f5c518] text-[#0e1518] font-bold text-[12px] rounded-[10px] hover:brightness-105 disabled:opacity-50 cursor-pointer"
                                                        >
                                                            {saving ? 'Kaydediliyor...' : 'Kaydet & Uygula'}
                                                        </button>
                                                    </div>
                                                </form>
                                                </div>
                                            );
                                        })()}

                                        {/* Tab: Taksit Planı */}
                                        {vipTab === 'installments' && (() => {
                                            const inst = vipDetail.vip_summary?.installment;
                                            const schedule = inst?.schedule || [];
                                            return (
                                                <div className="flex flex-col gap-4">
                                                    {!inst?.is_active || schedule.length === 0 ? (
                                                        <div className="bg-[#0e1518]/60 border border-[#2a343c] rounded-[16px] p-8 text-center text-[13px] text-[#959ca3]">
                                                            Bu kullanıcı için aktif bir taksit planı bulunmuyor. <strong className="text-[#f9f8ff]">Paket &amp; Süre</strong> sekmesinden taksitli üyelik tanımlayabilirsiniz.
                                                        </div>
                                                    ) : (
                                                        <>
                                                            {/* Top Summary Bar */}
                                                            <div className="grid grid-cols-2 sm:grid-cols-4 gap-3 text-[12px]">
                                                                <div className="bg-[#0e1518] border border-[#2a343c] rounded-[12px] p-3">
                                                                    <div className="text-[#959ca3] text-[11px]">Ödenen</div>
                                                                    <div className="font-bold text-emerald-400 text-[16px] mt-0.5">
                                                                        {inst.paid ?? (inst.total - inst.remaining)} / {inst.total}
                                                                    </div>
                                                                </div>
                                                                <div className="bg-[#0e1518] border border-[#2a343c] rounded-[12px] p-3">
                                                                    <div className="text-[#959ca3] text-[11px]">Kalan</div>
                                                                    <div className="font-bold text-[#f5c518] text-[16px] mt-0.5">
                                                                        {inst.remaining}
                                                                    </div>
                                                                </div>
                                                                <div className={`bg-[#0e1518] border rounded-[12px] p-3 ${inst.overdue_count > 0 ? 'border-red-500/50 bg-red-500/5' : 'border-[#2a343c]'}`}>
                                                                    <div className="text-[#959ca3] text-[11px]">Geciken</div>
                                                                    <div className={`font-bold text-[16px] mt-0.5 ${inst.overdue_count > 0 ? 'text-red-400' : 'text-[#f9f8ff]'}`}>
                                                                        {inst.overdue_count || 0}
                                                                    </div>
                                                                </div>
                                                                <div className="bg-[#0e1518] border border-[#2a343c] rounded-[12px] p-3">
                                                                    <div className="text-[#959ca3] text-[11px]">Hedef Paket</div>
                                                                    <div className="font-bold text-[#f9f8ff] text-[13px] mt-1 truncate">
                                                                        {inst.target_plan_name || 'Belirtilmedi'}
                                                                    </div>
                                                                </div>
                                                            </div>

                                                            {/* Installment Rows Table */}
                                                            <div className="bg-[#0e1518]/60 border border-[#2a343c] rounded-[16px] overflow-x-auto">
                                                                <table className="w-full text-left border-collapse text-[12px]">
                                                                    <thead>
                                                                        <tr className="border-b border-[#2a343c] text-[#959ca3] text-[11px] uppercase tracking-wider">
                                                                            <th className="py-2.5 px-3">Taksit</th>
                                                                            <th className="py-2.5 px-3">Vade Tarihi</th>
                                                                            <th className="py-2.5 px-3">Tutar (₺)</th>
                                                                            <th className="py-2.5 px-3">Not</th>
                                                                            <th className="py-2.5 px-3">Durum</th>
                                                                            <th className="py-2.5 px-3 text-right">İşlem</th>
                                                                        </tr>
                                                                    </thead>
                                                                    <tbody>
                                                                        {schedule.map((row) => {
                                                                            const edit = scheduleEdits[row.id] || {
                                                                                due_date: row.due_date || '',
                                                                                amount: row.amount !== null && row.amount !== undefined ? String(row.amount) : '',
                                                                                note: row.note || '',
                                                                            };
                                                                            const isPaid = row.status === 'paid';
                                                                            const isOverdue = row.status === 'pending' && Boolean(row.is_overdue);
                                                                            const rowDirty =
                                                                                edit.due_date !== (row.due_date || '') ||
                                                                                edit.amount !== (row.amount !== null && row.amount !== undefined ? String(row.amount) : '') ||
                                                                                edit.note !== (row.note || '');
                                                                            return (
                                                                                <tr key={row.id} className="border-b border-[#2a343c]/50 last:border-b-0">
                                                                                    <td className="py-2.5 px-3 font-bold text-[#f9f8ff] whitespace-nowrap">
                                                                                        {row.installment_number}/{inst.total}
                                                                                    </td>
                                                                                    <td className="py-2 px-3">
                                                                                        <input
                                                                                            type="date"
                                                                                            value={edit.due_date}
                                                                                            disabled={isPaid}
                                                                                            onChange={(e) => setScheduleEdits((prev) => ({
                                                                                                ...prev,
                                                                                                [row.id]: { ...edit, due_date: e.target.value },
                                                                                            }))}
                                                                                            className="bg-[#161e24] border border-[#2a343c] rounded-[8px] px-2 py-1 text-[#f9f8ff] text-[12px] disabled:opacity-60"
                                                                                        />
                                                                                    </td>
                                                                                    <td className="py-2 px-3">
                                                                                        <input
                                                                                            type="number"
                                                                                            min="0"
                                                                                            value={edit.amount}
                                                                                            disabled={isPaid}
                                                                                            placeholder="—"
                                                                                            onChange={(e) => setScheduleEdits((prev) => ({
                                                                                                ...prev,
                                                                                                [row.id]: { ...edit, amount: e.target.value },
                                                                                            }))}
                                                                                            className="w-24 bg-[#161e24] border border-[#2a343c] rounded-[8px] px-2 py-1 text-[#f9f8ff] text-[12px] disabled:opacity-60"
                                                                                        />
                                                                                    </td>
                                                                                    <td className="py-2 px-3">
                                                                                        <input
                                                                                            type="text"
                                                                                            value={edit.note}
                                                                                            placeholder="Not ekle..."
                                                                                            onChange={(e) => setScheduleEdits((prev) => ({
                                                                                                ...prev,
                                                                                                [row.id]: { ...edit, note: e.target.value },
                                                                                            }))}
                                                                                            className="w-36 bg-[#161e24] border border-[#2a343c] rounded-[8px] px-2 py-1 text-[#f9f8ff] text-[12px]"
                                                                                        />
                                                                                    </td>
                                                                                    <td className="py-2.5 px-3 whitespace-nowrap">
                                                                                        {isPaid ? (
                                                                                            <span className="px-2 py-0.5 rounded bg-emerald-500/15 text-emerald-400 font-bold text-[11px]">
                                                                                                Ödendi
                                                                                            </span>
                                                                                        ) : isOverdue ? (
                                                                                            <span className="px-2 py-0.5 rounded bg-red-500/15 text-red-400 font-bold text-[11px]">
                                                                                                Gecikmiş
                                                                                            </span>
                                                                                        ) : (
                                                                                            <span className="px-2 py-0.5 rounded bg-amber-500/15 text-amber-400 font-bold text-[11px]">
                                                                                                Ödenecek
                                                                                            </span>
                                                                                        )}
                                                                                    </td>
                                                                                    <td className="py-2.5 px-3 text-right whitespace-nowrap">
                                                                                        <div className="inline-flex items-center gap-1.5">
                                                                                            {rowDirty && (
                                                                                                <button
                                                                                                    type="button"
                                                                                                    disabled={savingRowId === row.id}
                                                                                                    onClick={() => handleSaveInstallmentRow(row.id)}
                                                                                                    className="px-2.5 py-1 rounded-[8px] bg-[#1f2830] border border-[#2a343c] hover:border-[#f5c518]/50 text-[#f9f8ff] font-semibold text-[11px] cursor-pointer disabled:opacity-50"
                                                                                                >
                                                                                                    {savingRowId === row.id ? '...' : 'Kaydet'}
                                                                                                </button>
                                                                                            )}
                                                                                            {!isPaid && (
                                                                                                <button
                                                                                                    type="button"
                                                                                                    disabled={saving}
                                                                                                    onClick={() => handlePayInstallment(row.id)}
                                                                                                    className="px-2.5 py-1 rounded-[8px] bg-[#f5c518] text-[#0e1518] font-bold text-[11px] hover:brightness-105 cursor-pointer disabled:opacity-50"
                                                                                                >
                                                                                                    Ödendi İşaretle (+1 Ay)
                                                                                                </button>
                                                                                            )}
                                                                                        </div>
                                                                                    </td>
                                                                                </tr>
                                                                            );
                                                                        })}
                                                                    </tbody>
                                                                </table>
                                                            </div>
                                                        </>
                                                    )}
                                                </div>
                                            );
                                        })()}

                                        {/* Tab 2: Bonus & Özel Limitler */}
                                        {vipTab === 'limits' && (
                                            <form onSubmit={handleOverrides} className="flex flex-col gap-4">
                                                {/* Section 1: Bonus Haklar */}
                                                <div className="bg-[#0e1518]/60 border border-[#2a343c] rounded-[16px] p-4 flex flex-col gap-3">
                                                    <h3 className="font-bold text-[13px] flex items-center gap-2 text-[#f5c518]">
                                                        <Sparkles className="size-4" /> Bonus Haklar
                                                    </h3>
                                                    <div className="grid grid-cols-1 sm:grid-cols-3 gap-3 text-[12px]">
                                                        <label className="flex flex-col gap-1">
                                                            <span className="text-[#959ca3]">Bonus Dönüştürme</span>
                                                            <input
                                                                type="number"
                                                                min="0"
                                                                value={overrideForm.vip_bonus_convert}
                                                                onChange={(e) => setOverrideForm({ ...overrideForm, vip_bonus_convert: e.target.value })}
                                                                className={inputCls}
                                                            />
                                                        </label>
                                                        <label className="flex flex-col gap-1">
                                                            <span className="text-[#959ca3]">Bonus Talep</span>
                                                            <input
                                                                type="number"
                                                                min="0"
                                                                value={overrideForm.vip_bonus_request}
                                                                onChange={(e) => setOverrideForm({ ...overrideForm, vip_bonus_request: e.target.value })}
                                                                className={inputCls}
                                                            />
                                                        </label>
                                                        <label className="flex flex-col gap-1">
                                                            <span className="text-[#959ca3]">Bonus İndirme</span>
                                                            <input
                                                                type="number"
                                                                min="0"
                                                                value={overrideForm.vip_bonus_download}
                                                                onChange={(e) => setOverrideForm({ ...overrideForm, vip_bonus_download: e.target.value })}
                                                                className={inputCls}
                                                            />
                                                        </label>
                                                    </div>
                                                </div>

                                                {/* Section 2: Kota Limitleri */}
                                                <div className="bg-[#0e1518]/60 border border-[#2a343c] rounded-[16px] p-4 flex flex-col gap-4">
                                                    <h3 className="font-bold text-[13px] flex items-center gap-2 text-[#f5c518]">
                                                        <ShieldCheck className="size-4" /> Kota Limitleri
                                                    </h3>
                                                    <div className="flex flex-col gap-4">
                                                        {QUOTA_LIMIT_GROUPS.map((group) => (
                                                            <div key={group.title} className="flex flex-col gap-2">
                                                                <div className="text-[11px] font-bold uppercase tracking-wider text-[#959ca3]">
                                                                    {group.title}
                                                                </div>
                                                                <div className="grid grid-cols-1 md:grid-cols-2 gap-2.5">
                                                                    {group.fields.map(renderLimitControl)}
                                                                </div>
                                                            </div>
                                                        ))}
                                                    </div>
                                                </div>

                                                {/* Section 3: Teknik Limitler + Yönetici Notu */}
                                                <div className="bg-[#0e1518]/60 border border-[#2a343c] rounded-[16px] p-4 flex flex-col gap-3">
                                                    <h3 className="font-bold text-[13px] flex items-center gap-2 text-[#f5c518]">
                                                        <Sliders className="size-4" /> Teknik Limitler & Yönetici Notu
                                                    </h3>
                                                    <div className="grid grid-cols-1 md:grid-cols-2 gap-2.5">
                                                        {TECHNICAL_LIMIT_FIELDS.map(renderLimitControl)}
                                                    </div>
                                                    <label className="flex flex-col gap-1 text-[12px] pt-1">
                                                        <span className="text-[#959ca3]">Yönetici Notu</span>
                                                        <input
                                                            value={overrideForm.vip_notes}
                                                            onChange={(e) => setOverrideForm({ ...overrideForm, vip_notes: e.target.value })}
                                                            className={inputCls}
                                                            placeholder="Bu kullanıcı için dahili yönetici notu (opsiyonel)"
                                                        />
                                                    </label>
                                                </div>

                                                <div className="flex justify-end">
                                                    <button
                                                        type="submit"
                                                        disabled={saving}
                                                        className="px-5 py-2 bg-[#f5c518] text-[#0e1518] font-bold text-[12px] rounded-[10px] hover:brightness-105 disabled:opacity-50 cursor-pointer"
                                                    >
                                                        {saving ? 'Kaydediliyor...' : 'Bonus & Limitleri Kaydet'}
                                                    </button>
                                                </div>
                                            </form>
                                        )}

                                        {/* Tab 3: VIP Geçmişi */}
                                        {vipTab === 'history' && (
                                            <div className="bg-[#0e1518]/60 border border-[#2a343c] rounded-[16px] p-4">
                                                {(vipDetail.history || []).length === 0 ? (
                                                    <p className="text-[12px] text-[#959ca3] text-center py-6">
                                                        Henüz VIP işlem kaydı bulunmuyor.
                                                    </p>
                                                ) : (
                                                    <div className="flex flex-col gap-2 max-h-80 overflow-y-auto text-[12px]">
                                                        {vipDetail.history.map((h) => (
                                                            <div key={h.id} className="flex flex-wrap items-center justify-between gap-2 bg-[#161e24] border border-[#2a343c]/60 rounded-[10px] px-3.5 py-2.5">
                                                                <div className="flex flex-col gap-0.5">
                                                                    <div className="flex flex-wrap items-center gap-2">
                                                                        <span className="px-2 py-0.5 rounded bg-[#f5c518]/15 text-[#f5c518] font-bold text-[11px]">
                                                                            {HISTORY_ACTION_LABELS[h.action] || h.action}
                                                                        </span>
                                                                        <span className="text-[#f9f8ff]">
                                                                            {h.previous_plan?.name || 'Paketsiz'} → {h.plan?.name || 'Paketsiz'}
                                                                        </span>
                                                                    </div>
                                                                    {(h.note || h.actor?.name) && (
                                                                        <div className="text-[11px] text-[#959ca3]">
                                                                            {h.actor?.name ? `İşlemi yapan: ${h.actor.name}` : ''}
                                                                            {h.actor?.name && h.note ? ' • ' : ''}
                                                                            {h.note || ''}
                                                                        </div>
                                                                    )}
                                                                </div>
                                                                <span className="text-[11px] text-[#959ca3] whitespace-nowrap">
                                                                    {new Date(h.created_at).toLocaleString('tr-TR')}
                                                                </span>
                                                            </div>
                                                        ))}
                                                    </div>
                                                )}
                                            </div>
                                        )}
                                    </>
                                )}
                            </div>
                        </div>
                    </div>
                );
            })()}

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
                <div className="fixed inset-0 z-50 bg-black/75 flex items-center justify-center p-4">
                    <div className="bg-[#161e24] border border-[#2a343c] rounded-[22px] w-full max-w-2xl p-6 flex flex-col gap-5 max-h-[90vh] overflow-y-auto">
                        <div className="flex items-start justify-between gap-4">
                            <div className="flex items-center gap-3.5">
                                <img
                                    src={(detailData || detailTarget).avatar_url || '/assets/figma/d504ae5316acbd04.png'}
                                    alt=""
                                    className="size-12 rounded-full object-cover border border-[#2a343c]"
                                />
                                <div>
                                    <div className="flex items-center gap-2 flex-wrap">
                                        <h2 className="font-bold text-[18px] text-[#f9f8ff]">
                                            {(detailData || detailTarget).name}
                                        </h2>
                                        <span className="text-[12px] font-mono text-[#959ca3]">
                                            #{(detailData || detailTarget).id}
                                        </span>
                                        {isUserBanned(detailData || detailTarget) && (
                                            <span className="bg-red-500/15 text-red-400 text-[10px] font-bold px-2 py-0.5 rounded-[6px]">
                                                Banlı
                                            </span>
                                        )}
                                    </div>
                                    <p className="text-[12px] text-[#959ca3]">{(detailData || detailTarget).email}</p>
                                </div>
                            </div>
                            <button
                                type="button"
                                onClick={() => { setDetailTarget(null); setDetailData(null); }}
                                className="text-[#959ca3] hover:text-white cursor-pointer"
                            >
                                <X className="size-5" />
                            </button>
                        </div>

                        {detailLoading ? (
                            <div className="py-10 text-center text-[13px] text-[#959ca3]">
                                Üye bilgileri yükleniyor...
                            </div>
                        ) : detailData && (
                            <>
                                {canEditUsers ? (
                                    <form onSubmit={handleUpdateDetail} className="rounded-[14px] bg-[#11191d] border border-[#243038] p-4 flex flex-col gap-3">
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
                                ) : null}

                                <div className="grid grid-cols-1 sm:grid-cols-2 gap-3 text-[13px]">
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
                            </>
                        )}

                        <div className="flex items-center justify-end gap-2 pt-1">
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
        </AdminLayout>
    );
}

const inputCls = 'w-full bg-[#161e24] border border-[#2a343c] rounded-[10px] px-3 py-2 text-[12px] text-[#f9f8ff] outline-none focus:border-[#f5c518]';
