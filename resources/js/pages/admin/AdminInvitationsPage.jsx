import React, { useCallback, useEffect, useState } from 'react';
import {
    Ticket,
    Plus,
    Download,
    Ban,
    ShieldAlert,
    Users,
    Crown,
    Settings,
    ScrollText,
    Search,
    Copy,
    Check,
    Trash2,
    UserCheck,
    UserX,
    Pencil,
    X,
} from 'lucide-react';
import AdminLayout from './AdminLayout';
import { api } from '../../lib/api';
import { useApp } from '../../context/AppContext';
import { usePermission } from '../../hooks/usePermission';
import { useEscapeKey } from '../../hooks/useEscapeKey';

const TABS = [
    { id: 'list', label: 'Davetiyeler & Raporlar', icon: Ticket },
    { id: 'balances', label: 'Hak & Toplu Dağıtım', icon: Users },
    { id: 'rules', label: 'VIP & Grup Kuralları', icon: Crown },
    { id: 'settings', label: 'Ayarlar & Denetim', icon: Settings },
];

export default function AdminInvitationsPage() {
    const { notify } = useApp();
    const { hasPermission } = usePermission();
    const [tab, setTab] = useState('list');

    // List & Reports
    const [reports, setReports] = useState(null);
    const [invitations, setInvitations] = useState([]);
    const [filters, setFilters] = useState({ status: '', source: '', search: '' });
    const [loadingList, setLoadingList] = useState(false);

    // Admin Create Invite Modal
    const [showCreate, setShowCreate] = useState(false);
    const [createForm, setCreateForm] = useState({ max_uses: 1, validity_days: 7, email_constraint: '', note: '' });
    const [createdCode, setCreatedCode] = useState(null);
    const [copied, setCopied] = useState(false);

    // Balances & Bulk Grant
    const [userQuery, setUserQuery] = useState('');
    const [foundUsers, setFoundUsers] = useState([]);
    const [userSearched, setUserSearched] = useState(false);
    const [selectedUser, setSelectedUser] = useState(null);
    const [balanceForm, setBalanceForm] = useState({ action: 'grant', amount: 1, reason: '' });
    const [vipPlans, setVipPlans] = useState([]);
    const [roles, setRoles] = useState([]);
    const [bulkForm, setBulkForm] = useState({ target_type: 'vip_plan', vip_plan_id: '', role_id: '', amount: 1, reason: '' });
    const [bulkPreview, setBulkPreview] = useState(null);
    const [bulkResetForm, setBulkResetForm] = useState({ target_type: 'all_users', vip_plan_id: '', role_id: '', reason: '' });
    const [bulkResetPreview, setBulkResetPreview] = useState(null);
    const [bulkResetting, setBulkResetting] = useState(false);

    // Rules
    const INITIAL_RULE_FORM = {
        name: '',
        target_type: 'vip_plan',
        vip_plan_id: '',
        role_id: '',
        priority: 10,
        initial_grant: 1,
        periodic_grant: 0,
        period_days: 30,
        balance_cap: '',
        active_limit: '',
        reclaim_on_expire: false,
        enabled: true,
    };
    const [rules, setRules] = useState([]);
    const [showRuleModal, setShowRuleModal] = useState(false);
    useEscapeKey(showRuleModal, () => { setShowRuleModal(false); setEditingRule(null); });
    const [editingRule, setEditingRule] = useState(null);
    const [savingRule, setSavingRule] = useState(false);
    const [ruleForm, setRuleForm] = useState(INITIAL_RULE_FORM);

    // Settings & Logs
    const [settingsForm, setSettingsForm] = useState(null);
    const [logsData, setLogsData] = useState({ audit_logs: [], transactions: [] });

    const loadListAndReports = useCallback(async () => {
        setLoadingList(true);
        try {
            const params = new URLSearchParams();
            if (filters.status) params.set('status', filters.status);
            if (filters.source) params.set('source', filters.source);
            if (filters.search) params.set('search', filters.search);

            const [listRes, repRes] = await Promise.all([
                api.get(`/admin/invitations?${params.toString()}`),
                api.get('/admin/invitations/reports'),
            ]);
            setInvitations(listRes.data || []);
            setReports(repRes);
        } catch (err) {
            notify(err.message || 'Davetiyeler yüklenemedi.', 'error');
        } finally {
            setLoadingList(false);
        }
    }, [filters, notify]);

    const loadMeta = useCallback(async () => {
        try {
            const [vipRes, rolesRes] = await Promise.all([
                api.get('/admin/vip-plans').catch(() => ({ plans: [] })),
                api.get('/admin/rbac/roles').catch(() => ({ roles: [] })),
            ]);
            setVipPlans(vipRes.plans || vipRes.data || []);
            setRoles(rolesRes.roles || rolesRes.data || []);
        } catch {
            // Optional metadata
        }
    }, []);

    useEffect(() => {
        loadListAndReports();
        loadMeta();
    }, [loadListAndReports, loadMeta]);

    const loadRules = useCallback(async () => {
        try {
            const res = await api.get('/admin/invitations/rules');
            setRules(res.rules || []);
        } catch (err) {
            notify(err.message || 'Kurallar yüklenemedi.', 'error');
        }
    }, [notify]);

    const loadSettingsAndLogs = useCallback(async () => {
        try {
            const [setRes, logRes] = await Promise.all([
                api.get('/admin/invitations/settings').catch(() => ({ settings: null })),
                api.get('/admin/invitations/logs').catch(() => ({ audit_logs: { data: [] }, transactions: { data: [] } })),
            ]);
            if (setRes.settings) setSettingsForm(setRes.settings);
            setLogsData({
                audit_logs: logRes.audit_logs?.data || [],
                transactions: logRes.transactions?.data || [],
            });
        } catch (err) {
            notify(err.message || 'Ayarlar yüklenemedi.', 'error');
        }
    }, [notify]);

    useEffect(() => {
        if (tab === 'rules') loadRules();
        if (tab === 'settings') loadSettingsAndLogs();
    }, [tab, loadRules, loadSettingsAndLogs]);

    const handleCreateAdminInvite = async (e) => {
        e.preventDefault();
        try {
            const res = await api.post('/admin/invitations', {
                max_uses: Number(createForm.max_uses) || 1,
                validity_days: createForm.validity_days === '' ? null : Number(createForm.validity_days),
                email_constraint: createForm.email_constraint.trim() || null,
                note: createForm.note.trim() || null,
            });
            setCreatedCode(res);
            notify(res.message);
            loadListAndReports();
        } catch (err) {
            notify(err.message || 'Davetiye oluşturulamadı.', 'error');
        }
    };

    const handleRevokeOrBlock = async (id, block = false) => {
        const reason = window.prompt(block ? 'Engelleme gerekçesini yazın:' : 'İptal gerekçesini yazın:');
        if (!reason || reason.trim().length < 3) return;
        try {
            const res = await api.post(`/admin/invitations/${id}/revoke`, { reason: reason.trim(), block });
            notify(res.message);
            loadListAndReports();
        } catch (err) {
            notify(err.message || 'İşlem başarısız.', 'error');
        }
    };

    const handleApproveOrReject = async (userId, approve) => {
        try {
            const res = await api.post(`/admin/invitations/pending-users/${userId}/${approve ? 'approve' : 'reject'}`, {});
            notify(res.message);
            loadListAndReports();
        } catch (err) {
            notify(err.message || 'İşlem başarısız.', 'error');
        }
    };

    const searchUsers = async () => {
        if (!userQuery.trim()) return;
        try {
            const res = await api.get(`/admin/users?search=${encodeURIComponent(userQuery.trim())}`);
            setFoundUsers(res.data || res.users?.data || []);
            setUserSearched(true);
        } catch (err) {
            notify(err.message || 'Kullanıcı araması başarısız.', 'error');
        }
    };

    const selectUserProfile = async (userId) => {
        try {
            const res = await api.get(`/admin/invitations/users/${userId}/profile`);
            setSelectedUser(res.user);
        } catch (err) {
            notify(err.message || 'Kullanıcı detayı alınamadı.', 'error');
        }
    };

    const submitBalanceAction = async (e) => {
        e.preventDefault();
        if (!selectedUser) return;
        try {
            const res = await api.post(`/admin/invitations/users/${selectedUser.id}/balance`, {
                action: balanceForm.action,
                amount: Number(balanceForm.amount) || 1,
                reason: balanceForm.reason.trim() || 'Yönetici tarafından güncellendi',
            });
            notify(res.message);
            setBalanceForm({ action: 'grant', amount: 1, reason: '' });
            selectUserProfile(selectedUser.id);
        } catch (err) {
            notify(err.message || 'Bakiye güncellenemedi.', 'error');
        }
    };

    const handleBulkGrant = async (preview = false) => {
        try {
            const res = await api.post('/admin/invitations/bulk-grant', {
                target_type: bulkForm.target_type,
                vip_plan_id: bulkForm.vip_plan_id ? Number(bulkForm.vip_plan_id) : null,
                role_id: bulkForm.role_id ? Number(bulkForm.role_id) : null,
                amount: Number(bulkForm.amount) || 1,
                reason: bulkForm.reason,
                preview,
            });
            if (preview) {
                setBulkPreview(res);
            } else {
                notify(res.message);
                setBulkPreview(null);
            }
        } catch (err) {
            notify(err.message || 'Toplu işlem başarısız.', 'error');
        }
    };

    const handleBulkReset = async (preview = false) => {
        if (!preview) {
            if (!window.confirm('Seçili hedef gruptaki üyelerin tüm kullanılabilir davetiye hakları sıfırlanacaktır. Onaylıyor musunuz?')) {
                return;
            }
        }
        setBulkResetting(true);
        try {
            const res = await api.post('/admin/invitations/bulk-reset', {
                target_type: bulkResetForm.target_type,
                vip_plan_id: bulkResetForm.vip_plan_id ? Number(bulkResetForm.vip_plan_id) : null,
                role_id: bulkResetForm.role_id ? Number(bulkResetForm.role_id) : null,
                reason: bulkResetForm.reason,
                preview,
            });
            if (preview) {
                setBulkResetPreview(res);
            } else {
                notify(res.message);
                setBulkResetPreview(null);
                setBulkResetForm((f) => ({ ...f, reason: '' }));
                if (selectedUser) {
                    selectUserProfile(selectedUser.id);
                }
            }
        } catch (err) {
            notify(err.message || 'Toplu sıfırlama başarısız.', 'error');
        } finally {
            setBulkResetting(false);
        }
    };

    const openCreateRuleModal = () => {
        setEditingRule(null);
        setRuleForm(INITIAL_RULE_FORM);
        setShowRuleModal(true);
    };

    const openEditRuleModal = (rule) => {
        setEditingRule(rule);
        setRuleForm({
            name: rule.name || '',
            target_type: rule.target_type || 'vip_plan',
            vip_plan_id: rule.vip_plan_id ? String(rule.vip_plan_id) : '',
            role_id: rule.role_id ? String(rule.role_id) : '',
            priority: rule.priority ?? 10,
            initial_grant: rule.initial_grant ?? 0,
            periodic_grant: rule.periodic_grant ?? 0,
            period_days: rule.period_days ?? 30,
            balance_cap: rule.balance_cap !== null && rule.balance_cap !== undefined ? String(rule.balance_cap) : '',
            active_limit: rule.active_limit !== null && rule.active_limit !== undefined ? String(rule.active_limit) : '',
            reclaim_on_expire: Boolean(rule.reclaim_on_expire),
            enabled: rule.enabled !== undefined ? Boolean(rule.enabled) : true,
        });
        setShowRuleModal(true);
    };

    const handleRuleSubmit = async (e) => {
        e.preventDefault();
        setSavingRule(true);
        try {
            const payload = {
                ...ruleForm,
                priority: Number(ruleForm.priority) || 0,
                initial_grant: Number(ruleForm.initial_grant) || 0,
                periodic_grant: Number(ruleForm.periodic_grant) || 0,
                period_days: Math.max(1, Number(ruleForm.period_days) || 30),
                vip_plan_id: ruleForm.target_type === 'vip_plan' ? Number(ruleForm.vip_plan_id) : null,
                role_id: ruleForm.target_type === 'role' ? Number(ruleForm.role_id) : null,
                balance_cap: ruleForm.balance_cap === '' ? null : Number(ruleForm.balance_cap),
                active_limit: ruleForm.active_limit === '' ? null : Number(ruleForm.active_limit),
            };
            const res = editingRule
                ? await api.put(`/admin/invitations/rules/${editingRule.id}`, payload)
                : await api.post('/admin/invitations/rules', payload);
            notify(res.message);
            setShowRuleModal(false);
            setEditingRule(null);
            loadRules();
        } catch (err) {
            notify(err.message || 'Kural kaydedilemedi.', 'error');
        } finally {
            setSavingRule(false);
        }
    };

    const handleRuleDelete = async (rule) => {
        if (!window.confirm(`"${rule.name}" kuralını silmek istiyor musunuz?`)) return;
        try {
            const res = await api.delete(`/admin/invitations/rules/${rule.id}`);
            notify(res.message || 'Kural silindi.');
            loadRules();
        } catch (err) {
            notify(err.message || 'Kural silinemedi.', 'error');
        }
    };

    const handleSaveSettings = async (e) => {
        e.preventDefault();
        try {
            const res = await api.put('/admin/invitations/settings', settingsForm);
            setSettingsForm(res.settings);
            notify(res.message);
            loadSettingsAndLogs();
        } catch (err) {
            notify(err.message || 'Ayarlar kaydedilemedi.', 'error');
        }
    };

    const summary = reports?.summary || {};
    const pendingApprovals = reports?.pending_approvals || [];

    return (
        <AdminLayout title="Davetiye Sistemi" subtitle="Kontrollü üyelik, TSI- kod dağıtımı, bakiye ve davet zinciri yönetimi">
            <div className="flex flex-col gap-6">
                {/* Tab Bar */}
                <div className="flex flex-wrap gap-2 border-b border-[#243038] pb-3">
                    {TABS.map((t) => {
                        const Icon = t.icon;
                        const active = tab === t.id;
                        return (
                            <button
                                key={t.id}
                                type="button"
                                onClick={() => setTab(t.id)}
                                className={`inline-flex items-center gap-2 px-3.5 py-2 rounded-[10px] text-[13px] font-medium cursor-pointer transition-colors ${
                                    active
                                        ? 'bg-[#f5c518] text-[#0e1518] font-bold'
                                        : 'bg-[#141d21] text-[#959ca3] hover:text-[#f9f8ff] border border-[#243038]'
                                }`}
                            >
                                <Icon className="size-4" />
                                {t.label}
                            </button>
                        );
                    })}
                </div>

                {/* TAB 1: LIST & REPORTS */}
                {tab === 'list' && (
                    <div className="flex flex-col gap-5">
                        <div className="grid grid-cols-2 md:grid-cols-5 gap-3">
                            {[
                                { label: 'Toplam Kod', val: summary.total_created ?? 0 },
                                { label: 'Aktif Kod', val: summary.active ?? 0 },
                                { label: 'Davetli Üye', val: summary.invited_users_count ?? 0 },
                                { label: 'Kod Dönüşümü', val: `%${summary.code_conversion_rate ?? 0}` },
                                { label: 'Kapasite Kullanımı', val: `%${summary.capacity_utilization_rate ?? 0}` },
                            ].map((c) => (
                                <div key={c.label} className="rounded-[12px] bg-[#141d21] border border-[#243038] p-3.5">
                                    <div className="text-[11px] text-[#959ca3]">{c.label}</div>
                                    <div className="text-[20px] font-bold text-[#f9f8ff] mt-1">{c.val}</div>
                                </div>
                            ))}
                        </div>

                        {pendingApprovals.length > 0 && (
                            <div className="rounded-[14px] border border-amber-500/30 bg-amber-500/10 p-4">
                                <div className="text-[14px] font-semibold text-amber-300 mb-2">
                                    Yönetici Onayı Bekleyen Kayıtlar ({pendingApprovals.length})
                                </div>
                                <div className="flex flex-col gap-2">
                                    {pendingApprovals.map((u) => (
                                        <div key={u.id} className="flex items-center justify-between bg-[#141d21] rounded-[10px] px-3 py-2 text-[13px]">
                                            <span>{u.name} ({u.email})</span>
                                            <div className="flex gap-2">
                                                <button type="button" onClick={() => handleApproveOrReject(u.id, true)} className="inline-flex items-center gap-1 px-2.5 py-1 rounded bg-emerald-500/20 text-emerald-300 text-[12px] cursor-pointer">
                                                    <UserCheck className="size-3.5" /> Onayla
                                                </button>
                                                <button type="button" onClick={() => handleApproveOrReject(u.id, false)} className="inline-flex items-center gap-1 px-2.5 py-1 rounded bg-rose-500/20 text-rose-300 text-[12px] cursor-pointer">
                                                    <UserX className="size-3.5" /> Reddet
                                                </button>
                                            </div>
                                        </div>
                                    ))}
                                </div>
                            </div>
                        )}

                        <div className="flex flex-wrap items-center justify-between gap-3">
                            <div className="flex flex-wrap items-center gap-2">
                                <input
                                    type="text"
                                    value={filters.search}
                                    onChange={(e) => setFilters((f) => ({ ...f, search: e.target.value }))}
                                    placeholder="Maskeli kod, kullanıcı, e-posta..."
                                    className="bg-[#141d21] border border-[#243038] rounded-[10px] px-3 py-2 text-[13px] text-[#f9f8ff] outline-none"
                                />
                                <select
                                    value={filters.status}
                                    onChange={(e) => setFilters((f) => ({ ...f, status: e.target.value }))}
                                    className="bg-[#141d21] border border-[#243038] rounded-[10px] px-3 py-2 text-[13px] text-[#f9f8ff]"
                                >
                                    <option value="">Tüm Durumlar</option>
                                    <option value="active">Aktif</option>
                                    <option value="partially_used">Kısmen Kullanıldı</option>
                                    <option value="used">Kullanıldı</option>
                                    <option value="expired">Süresi Doldu</option>
                                    <option value="revoked">İptal Edildi</option>
                                    <option value="blocked">Engellendi</option>
                                </select>
                                <select
                                    value={filters.source}
                                    onChange={(e) => setFilters((f) => ({ ...f, source: e.target.value }))}
                                    className="bg-[#141d21] border border-[#243038] rounded-[10px] px-3 py-2 text-[13px] text-[#f9f8ff]"
                                >
                                    <option value="">Tüm Kaynaklar</option>
                                    <option value="user">Kullanıcı</option>
                                    <option value="admin">Yönetici</option>
                                </select>
                            </div>
                            <div className="flex items-center gap-2">
                                {hasPermission('invitations.export') && (
                                    <a
                                        href="/api/admin/invitations/export"
                                        className="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-[10px] bg-[#141d21] border border-[#243038] text-[13px] hover:border-[#f5c518]"
                                    >
                                        <Download className="size-4" />
                                        CSV İndir
                                    </a>
                                )}
                                {hasPermission('invitations.create') && (
                                    <button
                                        type="button"
                                        onClick={() => { setShowCreate((v) => !v); setCreatedCode(null); }}
                                        className="inline-flex items-center gap-1.5 px-4 py-2 rounded-[10px] bg-[#f5c518] text-[#0e1518] font-bold text-[13px] cursor-pointer"
                                    >
                                        <Plus className="size-4" />
                                        Yönetici Davetiyesi Oluştur
                                    </button>
                                )}
                            </div>
                        </div>

                        {showCreate && (
                            <form onSubmit={handleCreateAdminInvite} className="rounded-[14px] bg-[#141d21] border border-[#f5c518]/40 p-4 flex flex-col gap-3">
                                <div className="grid grid-cols-1 sm:grid-cols-4 gap-3">
                                    <input
                                        type="number"
                                        min={1}
                                        value={createForm.max_uses}
                                        onChange={(e) => setCreateForm((f) => ({ ...f, max_uses: e.target.value }))}
                                        placeholder="Kullanım Kapasitesi"
                                        className="bg-[#1b262c] border border-[#2a343c] rounded-[8px] px-3 py-2 text-[13px]"
                                    />
                                    <input
                                        type="number"
                                        min={0}
                                        value={createForm.validity_days}
                                        onChange={(e) => setCreateForm((f) => ({ ...f, validity_days: e.target.value }))}
                                        placeholder="Geçerlilik (gün, 0=süresiz)"
                                        className="bg-[#1b262c] border border-[#2a343c] rounded-[8px] px-3 py-2 text-[13px]"
                                    />
                                    <input
                                        type="email"
                                        value={createForm.email_constraint}
                                        onChange={(e) => setCreateForm((f) => ({ ...f, email_constraint: e.target.value }))}
                                        placeholder="Opsiyonel e-posta kısıtı"
                                        className="bg-[#1b262c] border border-[#2a343c] rounded-[8px] px-3 py-2 text-[13px]"
                                    />
                                    <input
                                        type="text"
                                        value={createForm.note}
                                        onChange={(e) => setCreateForm((f) => ({ ...f, note: e.target.value }))}
                                        placeholder="Not / Gerekçe"
                                        className="bg-[#1b262c] border border-[#2a343c] rounded-[8px] px-3 py-2 text-[13px]"
                                    />
                                </div>
                                <div className="flex justify-end">
                                    <button type="submit" className="px-4 py-2 rounded-[8px] bg-[#f5c518] text-[#0e1518] font-bold text-[13px] cursor-pointer">
                                        TSI Kodu Üret
                                    </button>
                                </div>
                                {createdCode && (
                                    <div className="rounded-[10px] bg-[#0e1518] border border-[#2a343c] p-3 flex items-center justify-between gap-3">
                                        <span className="font-mono text-[13px] text-[#f5c518]">{createdCode.raw_code}</span>
                                        <button
                                            type="button"
                                            onClick={() => {
                                                navigator.clipboard.writeText(createdCode.invite_url);
                                                setCopied(true);
                                                setTimeout(() => setCopied(false), 2000);
                                            }}
                                            className="inline-flex items-center gap-1 text-[12px] text-emerald-300 cursor-pointer"
                                        >
                                            {copied ? <Check className="size-3.5" /> : <Copy className="size-3.5" />}
                                            Bağlantıyı Kopyala
                                        </button>
                                    </div>
                                )}
                            </form>
                        )}

                        <div className="rounded-[14px] bg-[#141d21] border border-[#243038] overflow-x-auto">
                            <table className="w-full text-left text-[13px]">
                                <thead className="bg-[#11191d] text-[#959ca3] text-[12px]">
                                    <tr>
                                        <th className="px-4 py-3">Maskeli Kod</th>
                                        <th className="px-4 py-3">Kaynak</th>
                                        <th className="px-4 py-3">Davet Eden</th>
                                        <th className="px-4 py-3">Durum</th>
                                        <th className="px-4 py-3">Kullanım</th>
                                        <th className="px-4 py-3">Son Geçerlilik</th>
                                        <th className="px-4 py-3 text-right">İşlemler</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-[#1f2a31]">
                                    {loadingList ? (
                                        <tr><td colSpan={7} className="px-4 py-6 text-center text-[#959ca3]">Yükleniyor...</td></tr>
                                    ) : invitations.length === 0 ? (
                                        <tr><td colSpan={7} className="px-4 py-6 text-center text-[#959ca3]">Kayıt bulunamadı.</td></tr>
                                    ) : (
                                        invitations.map((inv) => (
                                            <tr key={inv.id}>
                                                <td className="px-4 py-3 font-mono text-[12px]">{inv.code_masked}</td>
                                                <td className="px-4 py-3">{inv.source}</td>
                                                <td className="px-4 py-3">{inv.inviter?.name || inv.creator?.name || 'Sistem'}</td>
                                                <td className="px-4 py-3">{inv.status}</td>
                                                <td className="px-4 py-3">{inv.used_count} / {inv.max_uses}</td>
                                                <td className="px-4 py-3 text-[#959ca3]">{inv.expires_at ? new Date(inv.expires_at).toLocaleDateString('tr-TR') : 'Süresiz'}</td>
                                                <td className="px-4 py-3 text-right flex justify-end gap-2">
                                                    {['active', 'partially_used'].includes(inv.status) && hasPermission('invitations.revoke') && (
                                                        <>
                                                            <button type="button" onClick={() => handleRevokeOrBlock(inv.id, false)} className="px-2 py-1 rounded bg-rose-500/15 text-rose-300 text-[12px] inline-flex items-center gap-1 cursor-pointer">
                                                                <Ban className="size-3" /> İptal
                                                            </button>
                                                            <button type="button" onClick={() => handleRevokeOrBlock(inv.id, true)} className="px-2 py-1 rounded bg-red-500/20 text-red-300 text-[12px] inline-flex items-center gap-1 cursor-pointer">
                                                                <ShieldAlert className="size-3" /> Engelle
                                                            </button>
                                                        </>
                                                    )}
                                                </td>
                                            </tr>
                                        ))
                                    )}
                                </tbody>
                            </table>
                        </div>
                    </div>
                )}

                {/* TAB 2: BALANCES & BULK GRANT */}
                {tab === 'balances' && (
                    <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
                        <div className="rounded-[14px] bg-[#141d21] border border-[#243038] p-5 flex flex-col gap-4">
                            <h3 className="text-[16px] font-semibold">Kullanıcı Bazlı Hak & Engel Yönetimi</h3>
                            <form
                                onSubmit={(e) => {
                                    e.preventDefault();
                                    searchUsers();
                                }}
                                className="flex gap-2"
                            >
                                <input
                                    type="text"
                                    value={userQuery}
                                    onChange={(e) => {
                                        setUserQuery(e.target.value);
                                        setUserSearched(false);
                                    }}
                                    placeholder="Kullanıcı adı veya e-posta ara..."
                                    className="flex-1 bg-[#1b262c] border border-[#2a343c] rounded-[10px] px-3 py-2 text-[13px]"
                                />
                                <button type="submit" className="px-3.5 py-2 rounded-[10px] bg-[#f5c518] text-[#0e1518] font-bold text-[13px] cursor-pointer">
                                    <Search className="size-4" />
                                </button>
                            </form>
                            {userSearched && foundUsers.length === 0 && (
                                <div className="text-[12px] text-[#959ca3]">Eşleşen üye bulunamadı.</div>
                            )}
                            {foundUsers.length > 0 && (
                                <div className="flex flex-col gap-1.5 max-h-40 overflow-y-auto">
                                    {foundUsers.map((u) => (
                                        <button
                                            key={u.id}
                                            type="button"
                                            onClick={() => selectUserProfile(u.id)}
                                            className={`text-left px-3 py-2 rounded-[8px] text-[13px] cursor-pointer ${
                                                selectedUser?.id === u.id ? 'bg-[#f5c518]/20 border border-[#f5c518]/50' : 'bg-[#1b262c]'
                                            }`}
                                        >
                                            {u.name} ({u.email})
                                        </button>
                                    ))}
                                </div>
                            )}
                            {selectedUser && (
                                <form onSubmit={submitBalanceAction} className="flex flex-col gap-3 border-t border-[#243038] pt-3">
                                    <div className="text-[13px] text-[#959ca3]">
                                        Seçili: <strong className="text-[#f9f8ff]">{selectedUser.name}</strong> — Kullanılabilir: {selectedUser.balance?.available ?? 0}, Rezerve: {selectedUser.balance?.reserved ?? 0}, Kullanılan: {selectedUser.balance?.consumed ?? 0} {selectedUser.balance?.is_blocked ? '(ENGELLİ)' : ''}
                                    </div>
                                    <div className="grid grid-cols-2 gap-2">
                                        <select
                                            value={balanceForm.action}
                                            onChange={(e) => setBalanceForm((f) => ({ ...f, action: e.target.value }))}
                                            className="bg-[#1b262c] border border-[#2a343c] rounded-[8px] px-3 py-2 text-[13px]"
                                        >
                                            <option value="grant">Hak Ekle</option>
                                            <option value="deduct">Hak Azalt</option>
                                            <option value="reset">Kullanılabilir Hakkı Sıfırla</option>
                                            <option value="block">Üretim Yetkisini Engelle</option>
                                            <option value="unblock">Engeli Kaldır</option>
                                        </select>
                                        {['grant', 'deduct'].includes(balanceForm.action) && (
                                            <input
                                                type="number"
                                                min={1}
                                                value={balanceForm.amount}
                                                onChange={(e) => setBalanceForm((f) => ({ ...f, amount: e.target.value }))}
                                                className="bg-[#1b262c] border border-[#2a343c] rounded-[8px] px-3 py-2 text-[13px]"
                                            />
                                        )}
                                    </div>
                                    <input
                                        type="text"
                                        value={balanceForm.reason}
                                        onChange={(e) => setBalanceForm((f) => ({ ...f, reason: e.target.value }))}
                                        placeholder="İşlem gerekçesi (opsiyonel)..."
                                        className="bg-[#1b262c] border border-[#2a343c] rounded-[8px] px-3 py-2 text-[13px]"
                                    />
                                    <button type="submit" className="px-4 py-2 rounded-[8px] bg-[#f5c518] text-[#0e1518] font-bold text-[13px] cursor-pointer">
                                        İşlemi Uygula
                                    </button>
                                </form>
                            )}
                        </div>

                        <div className="rounded-[14px] bg-[#141d21] border border-[#243038] p-5 flex flex-col gap-4">
                            <h3 className="text-[16px] font-semibold">Toplu Hak Dağıtımı</h3>
                            <select
                                value={bulkForm.target_type}
                                onChange={(e) => setBulkForm((f) => ({ ...f, target_type: e.target.value }))}
                                className="bg-[#1b262c] border border-[#2a343c] rounded-[8px] px-3 py-2 text-[13px]"
                            >
                                <option value="vip_plan">VIP Paketine Göre</option>
                                <option value="role">Yönetici/Yetki Rolüne Göre</option>
                                <option value="all_users">Tüm Üyeler</option>
                            </select>
                            {bulkForm.target_type === 'vip_plan' && (
                                <select
                                    value={bulkForm.vip_plan_id}
                                    onChange={(e) => setBulkForm((f) => ({ ...f, vip_plan_id: e.target.value }))}
                                    className="bg-[#1b262c] border border-[#2a343c] rounded-[8px] px-3 py-2 text-[13px]"
                                >
                                    <option value="">VIP Paketi Seçin</option>
                                    {vipPlans.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
                                </select>
                            )}
                            {bulkForm.target_type === 'role' && (
                                <select
                                    value={bulkForm.role_id}
                                    onChange={(e) => setBulkForm((f) => ({ ...f, role_id: e.target.value }))}
                                    className="bg-[#1b262c] border border-[#2a343c] rounded-[8px] px-3 py-2 text-[13px]"
                                >
                                    <option value="">Rol Seçin</option>
                                    {roles.map((r) => <option key={r.id} value={r.id}>{r.name}</option>)}
                                </select>
                            )}
                            <input
                                type="number"
                                min={1}
                                value={bulkForm.amount}
                                onChange={(e) => setBulkForm((f) => ({ ...f, amount: e.target.value }))}
                                placeholder="Kişi başı hak miktarı"
                                className="bg-[#1b262c] border border-[#2a343c] rounded-[8px] px-3 py-2 text-[13px]"
                            />
                            <input
                                type="text"
                                value={bulkForm.reason}
                                onChange={(e) => setBulkForm((f) => ({ ...f, reason: e.target.value }))}
                                placeholder="Toplu dağıtım gerekçesi (zorunlu)..."
                                className="bg-[#1b262c] border border-[#2a343c] rounded-[8px] px-3 py-2 text-[13px]"
                            />
                            <div className="flex gap-2">
                                <button type="button" onClick={() => handleBulkGrant(true)} className="flex-1 py-2 rounded-[8px] bg-[#1b262c] border border-[#2a343c] text-[13px] cursor-pointer">
                                    Önizleme
                                </button>
                                <button type="button" onClick={() => handleBulkGrant(false)} className="flex-1 py-2 rounded-[8px] bg-[#f5c518] text-[#0e1518] font-bold text-[13px] cursor-pointer">
                                    Dağıtımı Başlat
                                </button>
                            </div>
                            {bulkPreview && (
                                <div className="rounded-[10px] bg-[#1b262c] p-3 text-[12px] text-[#959ca3]">
                                    Etkilenecek üye: <strong className="text-[#f9f8ff]">{bulkPreview.target_count}</strong> | Toplam tanımlanacak hak: <strong className="text-[#f5c518]">{bulkPreview.total_to_grant}</strong>
                                </div>
                            )}

                            <div className="border-t border-[#243038] pt-4 mt-2 flex flex-col gap-3">
                                <div>
                                    <h4 className="text-[15px] font-semibold text-red-400">Toplu Hak Sıfırlama</h4>
                                    <p className="text-[12px] text-[#959ca3] mt-0.5">
                                        Tüm üyelerin veya seçili grubun kullanılabilir davetiye haklarını sıfırlar.
                                    </p>
                                </div>
                                <select
                                    value={bulkResetForm.target_type}
                                    onChange={(e) => {
                                        setBulkResetForm((f) => ({ ...f, target_type: e.target.value }));
                                        setBulkResetPreview(null);
                                    }}
                                    className="bg-[#1b262c] border border-[#2a343c] rounded-[8px] px-3 py-2 text-[13px]"
                                >
                                    <option value="all_users">Tüm Üyeler</option>
                                    <option value="vip_plan">VIP Paketine Göre</option>
                                    <option value="role">Yönetici/Yetki Rolüne Göre</option>
                                </select>
                                {bulkResetForm.target_type === 'vip_plan' && (
                                    <select
                                        value={bulkResetForm.vip_plan_id}
                                        onChange={(e) => setBulkResetForm((f) => ({ ...f, vip_plan_id: e.target.value }))}
                                        className="bg-[#1b262c] border border-[#2a343c] rounded-[8px] px-3 py-2 text-[13px]"
                                    >
                                        <option value="">VIP Paketi Seçin</option>
                                        {vipPlans.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
                                    </select>
                                )}
                                {bulkResetForm.target_type === 'role' && (
                                    <select
                                        value={bulkResetForm.role_id}
                                        onChange={(e) => setBulkResetForm((f) => ({ ...f, role_id: e.target.value }))}
                                        className="bg-[#1b262c] border border-[#2a343c] rounded-[8px] px-3 py-2 text-[13px]"
                                    >
                                        <option value="">Rol Seçin</option>
                                        {roles.map((r) => <option key={r.id} value={r.id}>{r.name}</option>)}
                                    </select>
                                )}
                                <input
                                    type="text"
                                    value={bulkResetForm.reason}
                                    onChange={(e) => setBulkResetForm((f) => ({ ...f, reason: e.target.value }))}
                                    placeholder="Sıfırlama gerekçesi (zorunlu)..."
                                    className="bg-[#1b262c] border border-[#2a343c] rounded-[8px] px-3 py-2 text-[13px]"
                                />
                                <div className="flex gap-2">
                                    <button
                                        type="button"
                                        disabled={bulkResetting}
                                        onClick={() => handleBulkReset(true)}
                                        className="flex-1 py-2 rounded-[8px] bg-[#1b262c] border border-[#2a343c] text-[13px] cursor-pointer disabled:opacity-50"
                                    >
                                        Önizleme
                                    </button>
                                    <button
                                        type="button"
                                        disabled={bulkResetting}
                                        onClick={() => handleBulkReset(false)}
                                        className="flex-1 py-2 rounded-[8px] bg-red-500/20 border border-red-500/40 text-red-300 hover:bg-red-500/30 font-bold text-[13px] cursor-pointer disabled:opacity-50"
                                    >
                                        {bulkResetting ? 'Sıfırlanıyor...' : 'Hakları Sıfırla'}
                                    </button>
                                </div>
                                {bulkResetPreview && (
                                    <div className="rounded-[10px] bg-[#1b262c] p-3 text-[12px] text-[#959ca3]">
                                        Etkilenecek üye: <strong className="text-[#f9f8ff]">{bulkResetPreview.target_count}</strong> | Sıfırlanacak toplam hak: <strong className="text-red-400">{bulkResetPreview.total_to_reset}</strong>
                                    </div>
                                )}
                            </div>
                        </div>
                    </div>
                )}

                {/* TAB 4: VIP & GROUP RULES */}
                {tab === 'rules' && (
                    <div className="flex flex-col gap-5">
                        <div className="rounded-[14px] bg-[#141d21] border border-[#243038] p-4 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                            <div>
                                <h3 className="text-[16px] font-semibold text-[#f9f8ff]">VIP & Grup Kuralları</h3>
                                <p className="text-[12px] text-[#959ca3] mt-0.5">
                                    Kullanıcılara VIP paketi veya RBAC rolü atandığında otomatik tanımlanacak başlangıç ve dönemsel davetiye haklarını buradan yönetin.
                                </p>
                            </div>
                            <button
                                type="button"
                                onClick={openCreateRuleModal}
                                className="inline-flex items-center gap-2 bg-[#f5c518] text-[#0e1518] font-bold text-[13px] px-4 py-2.5 rounded-[10px] cursor-pointer hover:brightness-105 shrink-0"
                            >
                                <Plus className="size-4" /> Yeni Kural Oluştur
                            </button>
                        </div>

                        <div className="rounded-[14px] bg-[#141d21] border border-[#243038] overflow-x-auto">
                            <table className="w-full text-left text-[13px]">
                                <thead className="bg-[#11191d] text-[#959ca3] text-[12px]">
                                    <tr>
                                        <th className="px-4 py-3">Kural</th>
                                        <th className="px-4 py-3">Hedef</th>
                                        <th className="px-4 py-3">Öncelik</th>
                                        <th className="px-4 py-3">Başlangıç Hakkı</th>
                                        <th className="px-4 py-3">Dönemsel Hak</th>
                                        <th className="px-4 py-3">Limitler</th>
                                        <th className="px-4 py-3 text-right">İşlem</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-[#1f2a31]">
                                    {rules.length === 0 ? (
                                        <tr>
                                            <td colSpan={7} className="px-4 py-8 text-center text-[#959ca3]">
                                                Henüz tanımlanmış bir kural bulunmuyor. Başlamak için "Yeni Kural Oluştur" butonunu kullanın.
                                            </td>
                                        </tr>
                                    ) : rules.map((r) => (
                                        <tr key={r.id} className="hover:bg-[#1b262c]/40">
                                            <td className="px-4 py-3">
                                                <div className="flex items-center gap-2">
                                                    <span className="font-semibold text-[#f9f8ff]">{r.name}</span>
                                                    <span className={`text-[10px] font-bold px-2 py-0.5 rounded-[6px] ${
                                                        r.enabled ? 'bg-emerald-500/15 text-emerald-400' : 'bg-[#1f2830] text-[#959ca3]'
                                                    }`}>
                                                        {r.enabled ? 'Aktif' : 'Pasif'}
                                                    </span>
                                                </div>
                                            </td>
                                            <td className="px-4 py-3">
                                                <span className="text-[11px] text-[#959ca3] mr-1.5">
                                                    {r.target_type === 'vip_plan' ? 'VIP:' : 'Rol:'}
                                                </span>
                                                <span className="text-[#f9f8ff]">
                                                    {r.vip_plan?.name || r.role?.name || r.target_type}
                                                </span>
                                            </td>
                                            <td className="px-4 py-3">{r.priority}</td>
                                            <td className="px-4 py-3">{r.initial_grant} hak</td>
                                            <td className="px-4 py-3">
                                                {r.periodic_grant > 0 ? `${r.periodic_grant} hak / ${r.period_days} gün` : 'Yok'}
                                            </td>
                                            <td className="px-4 py-3 text-[12px] text-[#959ca3]">
                                                <div>Maks. Bakiye: {r.balance_cap ?? 'Sınırsız'}</div>
                                                <div>Aktif Kod: {r.active_limit ?? 'Varsayılan'}</div>
                                            </td>
                                            <td className="px-4 py-3 text-right">
                                                <div className="inline-flex items-center gap-2">
                                                    <button
                                                        type="button"
                                                        onClick={() => openEditRuleModal(r)}
                                                        className="inline-flex items-center gap-1 px-2.5 py-1 rounded-[8px] bg-[#1b262c] border border-[#2a343c] hover:border-[#f5c518] text-[#f9f8ff] text-[12px] cursor-pointer"
                                                    >
                                                        <Pencil className="size-3.5" /> Düzenle
                                                    </button>
                                                    <button
                                                        type="button"
                                                        onClick={() => handleRuleDelete(r)}
                                                        className="p-1.5 rounded-[8px] bg-rose-500/15 text-rose-400 hover:bg-rose-500/25 cursor-pointer"
                                                        title="Kuralı Sil"
                                                    >
                                                        <Trash2 className="size-3.5" />
                                                    </button>
                                                </div>
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    </div>
                )}

                {showRuleModal && (
                    <div className="fixed inset-0 z-50 bg-black/75 flex items-center justify-center p-4">
                        <form
                            onSubmit={handleRuleSubmit}
                            className="bg-[#141d21] border border-[#243038] rounded-[18px] w-full max-w-2xl p-6 flex flex-col gap-4 max-h-[90vh] overflow-y-auto"
                        >
                            <div className="flex items-start justify-between gap-4 border-b border-[#243038] pb-3">
                                <div>
                                    <h3 className="text-[17px] font-bold text-[#f9f8ff]">
                                        {editingRule ? 'Davetiye Kuralını Düzenle' : 'Yeni Davetiye Kuralı Oluştur'}
                                    </h3>
                                    <p className="text-[12px] text-[#959ca3] mt-0.5">
                                        Seçtiğiniz VIP paketine veya role sahip üyelere otomatik uygulanacak davetiye hakkı kurallarını belirleyin.
                                    </p>
                                </div>
                                <button
                                    type="button"
                                    onClick={() => { setShowRuleModal(false); setEditingRule(null); }}
                                    className="text-[#959ca3] hover:text-white cursor-pointer"
                                >
                                    <X className="size-5" />
                                </button>
                            </div>

                            <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                                <label className="flex flex-col gap-1 sm:col-span-2">
                                    <span className="text-[12px] font-semibold text-[#f9f8ff]">Kural Adı</span>
                                    <input
                                        type="text"
                                        required
                                        maxLength={120}
                                        value={ruleForm.name}
                                        onChange={(e) => setRuleForm((f) => ({ ...f, name: e.target.value }))}
                                        placeholder="Örn: Altın VIP Aylık Davetiye Hakkı"
                                        className="bg-[#1b262c] border border-[#2a343c] focus:border-[#f5c518] outline-none rounded-[10px] px-3 py-2 text-[13px]"
                                    />
                                    <span className="text-[11px] text-[#959ca3]">Yönetim panelinde kuralı kolayca ayırt etmeniz için açıklayıcı bir ad girin.</span>
                                </label>

                                <label className="flex flex-col gap-1">
                                    <span className="text-[12px] font-semibold text-[#f9f8ff]">Hedef Türü (Neye Göre?)</span>
                                    <select
                                        value={ruleForm.target_type}
                                        onChange={(e) => setRuleForm((f) => ({ ...f, target_type: e.target.value, vip_plan_id: '', role_id: '' }))}
                                        className="bg-[#1b262c] border border-[#2a343c] focus:border-[#f5c518] outline-none rounded-[10px] px-3 py-2 text-[13px]"
                                    >
                                        <option value="vip_plan">VIP Paketi</option>
                                        <option value="role">RBAC Rolü</option>
                                    </select>
                                    <span className="text-[11px] text-[#959ca3]">Kuralın VIP paketine mi yoksa yönetici/grup rolüne mi bağlanacağını seçin.</span>
                                </label>

                                {ruleForm.target_type === 'vip_plan' ? (
                                    <label className="flex flex-col gap-1">
                                        <span className="text-[12px] font-semibold text-[#f9f8ff]">Hedef VIP Paketi</span>
                                        <select
                                            required
                                            value={ruleForm.vip_plan_id}
                                            onChange={(e) => setRuleForm((f) => ({ ...f, vip_plan_id: e.target.value }))}
                                            className="bg-[#1b262c] border border-[#2a343c] focus:border-[#f5c518] outline-none rounded-[10px] px-3 py-2 text-[13px]"
                                        >
                                            <option value="">VIP Paketi Seçin</option>
                                            {vipPlans.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
                                        </select>
                                        <span className="text-[11px] text-[#959ca3]">Bu pakete geçen üyelere aşağıdaki haklar tanımlanır.</span>
                                    </label>
                                ) : (
                                    <label className="flex flex-col gap-1">
                                        <span className="text-[12px] font-semibold text-[#f9f8ff]">Hedef RBAC Rolü</span>
                                        <select
                                            required
                                            value={ruleForm.role_id}
                                            onChange={(e) => setRuleForm((f) => ({ ...f, role_id: e.target.value }))}
                                            className="bg-[#1b262c] border border-[#2a343c] focus:border-[#f5c518] outline-none rounded-[10px] px-3 py-2 text-[13px]"
                                        >
                                            <option value="">Rol Seçin</option>
                                            {roles.map((r) => <option key={r.id} value={r.id}>{r.name}</option>)}
                                        </select>
                                        <span className="text-[11px] text-[#959ca3]">Bu role sahip üyelere aşağıdaki haklar tanımlanır.</span>
                                    </label>
                                )}

                                <label className="flex flex-col gap-1">
                                    <span className="text-[12px] font-semibold text-[#f9f8ff]">Başlangıç Hakkı (Adet)</span>
                                    <input
                                        type="number"
                                        min={0}
                                        max={1000}
                                        value={ruleForm.initial_grant}
                                        onChange={(e) => setRuleForm((f) => ({ ...f, initial_grant: Number(e.target.value) }))}
                                        className="bg-[#1b262c] border border-[#2a343c] focus:border-[#f5c518] outline-none rounded-[10px] px-3 py-2 text-[13px]"
                                    />
                                    <span className="text-[11px] text-[#959ca3]">Paket veya rol ilk atandığında tek seferde verilecek davetiye hakkı.</span>
                                </label>

                                <label className="flex flex-col gap-1">
                                    <span className="text-[12px] font-semibold text-[#f9f8ff]">Dönemsel Hak (Adet)</span>
                                    <input
                                        type="number"
                                        min={0}
                                        max={1000}
                                        value={ruleForm.periodic_grant}
                                        onChange={(e) => setRuleForm((f) => ({ ...f, periodic_grant: Number(e.target.value) }))}
                                        className="bg-[#1b262c] border border-[#2a343c] focus:border-[#f5c518] outline-none rounded-[10px] px-3 py-2 text-[13px]"
                                    />
                                    <span className="text-[11px] text-[#959ca3]">Her yenileme döneminde otomatik eklenecek hak (0 = dönemsel ekleme yok).</span>
                                </label>

                                <label className="flex flex-col gap-1">
                                    <span className="text-[12px] font-semibold text-[#f9f8ff]">Yenileme Periyodu (Gün)</span>
                                    <input
                                        type="number"
                                        min={1}
                                        max={365}
                                        value={ruleForm.period_days}
                                        onChange={(e) => setRuleForm((f) => ({ ...f, period_days: Number(e.target.value) }))}
                                        className="bg-[#1b262c] border border-[#2a343c] focus:border-[#f5c518] outline-none rounded-[10px] px-3 py-2 text-[13px]"
                                    />
                                    <span className="text-[11px] text-[#959ca3]">Dönemsel hakkın kaç günde bir tekrar tanımlanacağı (varsayılan: 30).</span>
                                </label>

                                <label className="flex flex-col gap-1">
                                    <span className="text-[12px] font-semibold text-[#f9f8ff]">Kural Önceliği</span>
                                    <input
                                        type="number"
                                        min={0}
                                        max={1000}
                                        value={ruleForm.priority}
                                        onChange={(e) => setRuleForm((f) => ({ ...f, priority: Number(e.target.value) }))}
                                        className="bg-[#1b262c] border border-[#2a343c] focus:border-[#f5c518] outline-none rounded-[10px] px-3 py-2 text-[13px]"
                                    />
                                    <span className="text-[11px] text-[#959ca3]">Üye birden fazla kurala uyarsa daha yüksek öncelikli kural uygulanır.</span>
                                </label>

                                <label className="flex flex-col gap-1">
                                    <span className="text-[12px] font-semibold text-[#f9f8ff]">Maks. Bakiye Sınırı (Opsiyonel)</span>
                                    <input
                                        type="number"
                                        min={0}
                                        max={10000}
                                        value={ruleForm.balance_cap}
                                        onChange={(e) => setRuleForm((f) => ({ ...f, balance_cap: e.target.value }))}
                                        placeholder="Sınırsız"
                                        className="bg-[#1b262c] border border-[#2a343c] focus:border-[#f5c518] outline-none rounded-[10px] px-3 py-2 text-[13px]"
                                    />
                                    <span className="text-[11px] text-[#959ca3]">Üyenin biriktirebileceği en fazla kullanılabilir hak (boş = sınırsız).</span>
                                </label>

                                <label className="flex flex-col gap-1">
                                    <span className="text-[12px] font-semibold text-[#f9f8ff]">Aktif Davetiye Limiti (Opsiyonel)</span>
                                    <input
                                        type="number"
                                        min={1}
                                        max={1000}
                                        value={ruleForm.active_limit}
                                        onChange={(e) => setRuleForm((f) => ({ ...f, active_limit: e.target.value }))}
                                        placeholder="Sistem varsayılanı"
                                        className="bg-[#1b262c] border border-[#2a343c] focus:border-[#f5c518] outline-none rounded-[10px] px-3 py-2 text-[13px]"
                                    />
                                    <span className="text-[11px] text-[#959ca3]">Üyenin aynı anda açık tutabileceği maksimum davetiye kodu sayısı.</span>
                                </label>
                            </div>

                            <div className="flex flex-col gap-2 rounded-[12px] bg-[#1b262c]/60 border border-[#243038] p-3.5 text-[12px]">
                                <label className="flex items-center gap-2 cursor-pointer text-[#f9f8ff]">
                                    <input
                                        type="checkbox"
                                        checked={Boolean(ruleForm.enabled)}
                                        onChange={(e) => setRuleForm((f) => ({ ...f, enabled: e.target.checked }))}
                                        className="accent-[#f5c518]"
                                    />
                                    <span>
                                        <strong>Kural Aktif</strong> — Pasif kurallar otomatik dağıtımlarda uygulanmaz.
                                    </span>
                                </label>
                                <label className="flex items-center gap-2 cursor-pointer text-[#f9f8ff]">
                                    <input
                                        type="checkbox"
                                        checked={Boolean(ruleForm.reclaim_on_expire)}
                                        onChange={(e) => setRuleForm((f) => ({ ...f, reclaim_on_expire: e.target.checked }))}
                                        className="accent-[#f5c518]"
                                    />
                                    <span>
                                        <strong>Süre Dolunca Kullanılmamış Hakları Geri Al</strong> — VIP veya rol süresi bittiğinde kalan kullanılmamış hakları geri çeker.
                                    </span>
                                </label>
                            </div>

                            <div className="flex items-center justify-end gap-2 pt-2 border-t border-[#243038]">
                                <button
                                    type="button"
                                    onClick={() => { setShowRuleModal(false); setEditingRule(null); }}
                                    className="px-4 py-2 rounded-[10px] bg-[#1b262c] border border-[#2a343c] text-[#f9f8ff] text-[13px] font-semibold cursor-pointer"
                                >
                                    İptal
                                </button>
                                <button
                                    type="submit"
                                    disabled={savingRule}
                                    className="px-5 py-2 rounded-[10px] bg-[#f5c518] text-[#0e1518] text-[13px] font-bold cursor-pointer hover:brightness-105 disabled:opacity-50"
                                >
                                    {savingRule ? 'Kaydediliyor...' : (editingRule ? 'Değişiklikleri Kaydet' : 'Kuralı Oluştur')}
                                </button>
                            </div>
                        </form>
                    </div>
                )}

                {/* TAB 5: SETTINGS & LOGS */}
                {tab === 'settings' && (
                    <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
                        {settingsForm && (
                            <form onSubmit={handleSaveSettings} className="rounded-[14px] bg-[#141d21] border border-[#243038] p-5 flex flex-col gap-3">
                                <h3 className="text-[16px] font-semibold">Merkezi Sistem Ayarları</h3>
                                <label className="text-[12px] text-[#959ca3]">Kayıt Modu</label>
                                <select
                                    value={settingsForm.registration_mode}
                                    onChange={(e) => setSettingsForm((s) => ({ ...s, registration_mode: e.target.value }))}
                                    className="bg-[#1b262c] border border-[#2a343c] rounded-[8px] px-3 py-2 text-[13px]"
                                >
                                    <option value="open">Herkese Açık (Davetiye İsteğe Bağlı)</option>
                                    <option value="invite_only">Sadece Davetiye</option>
                                    <option value="closed">Kayıtlar Kapalı</option>
                                </select>
                                <div className="grid grid-cols-2 gap-3">
                                    <div>
                                        <label className="text-[12px] text-[#959ca3]">Geçerlilik (Gün)</label>
                                        <input type="number" min={1} value={settingsForm.default_validity_days} onChange={(e) => setSettingsForm((s) => ({ ...s, default_validity_days: Number(e.target.value) }))} className="w-full bg-[#1b262c] border border-[#2a343c] rounded-[8px] px-3 py-2 text-[13px]" />
                                    </div>
                                    <div>
                                        <label className="text-[12px] text-[#959ca3]">Maks. Aktif Davetiye</label>
                                        <input type="number" min={1} value={settingsForm.max_active_invitations_per_user} onChange={(e) => setSettingsForm((s) => ({ ...s, max_active_invitations_per_user: Number(e.target.value) }))} className="w-full bg-[#1b262c] border border-[#2a343c] rounded-[8px] px-3 py-2 text-[13px]" />
                                    </div>
                                </div>
                                {[
                                    ['generation_enabled', 'Kullanıcı Davetiye Üretimi Aktif'],
                                    ['allow_user_revoke', 'Kullanıcı Kendi Kullanılmamış Davetiyesini İptal Edebilir'],
                                    ['refund_on_revoke', 'İptalde Kullanılmamış Hak İade Edilsin'],
                                    ['refund_on_expire', 'Süre Dolumunda Kullanılmamış Hak İade Edilsin'],
                                    ['require_email_verification', 'E-posta Doğrulaması Zorunlu'],
                                    ['require_admin_approval', 'Kayıt Sonrası Yönetici Onayı Zorunlu'],
                                    ['auto_vip_grant_enabled', 'Otomatik VIP/Grup Hak Dağıtımı Aktif'],
                                ].map(([key, label]) => (
                                    <label key={key} className="flex items-center gap-2 text-[13px] cursor-pointer">
                                        <input
                                            type="checkbox"
                                            checked={Boolean(settingsForm[key])}
                                            onChange={(e) => setSettingsForm((s) => ({ ...s, [key]: e.target.checked }))}
                                        />
                                        {label}
                                    </label>
                                ))}
                                <button type="submit" className="mt-2 py-2.5 rounded-[10px] bg-[#f5c518] text-[#0e1518] font-bold text-[13px] cursor-pointer">
                                    Ayarları Kaydet
                                </button>
                            </form>
                        )}

                        <div className="rounded-[14px] bg-[#141d21] border border-[#243038] p-5 flex flex-col gap-3">
                            <h3 className="text-[16px] font-semibold flex items-center gap-2">
                                <ScrollText className="size-4 text-[#f5c518]" />
                                Son Denetim Kayıtları
                            </h3>
                            <div className="flex flex-col gap-2 max-h-[420px] overflow-y-auto">
                                {logsData.audit_logs.map((log) => (
                                    <div key={log.id} className="rounded-[8px] bg-[#1b262c] p-3 text-[12px]">
                                        <div className="flex justify-between text-[#959ca3]">
                                            <span className="font-mono text-[#f5c518]">{log.action}</span>
                                            <span>{log.created_at ? new Date(log.created_at).toLocaleString('tr-TR') : ''}</span>
                                        </div>
                                        <div className="mt-1">{log.actor_name || 'Sistem'} → {log.target_type} #{log.target_id}</div>
                                        {log.reason && <div className="text-[#959ca3] mt-0.5">Gerekçe: {log.reason}</div>}
                                    </div>
                                ))}
                            </div>
                        </div>
                    </div>
                )}
            </div>
        </AdminLayout>
    );
}
