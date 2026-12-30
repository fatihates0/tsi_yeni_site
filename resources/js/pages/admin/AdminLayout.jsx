import React, { useCallback, useEffect, useState } from 'react';
import { useEscapeKey } from '../../hooks/useEscapeKey';
import { Link, NavLink, useLocation } from 'react-router-dom';
import {
    LayoutDashboard,
    Film,
    CalendarClock,
    Cpu,
    MessageSquare,
    Users,
    Settings,
    Tags,
    Crown,
    ArrowLeft,
    Menu,
    X,
    PlusCircle,
    ShieldCheck,
    KeyRound,
    ScrollText,
    Ticket,
    Network,
    Activity,
    ChevronDown,
    Layers,
    Server,
    Shield,
    Mail,
    Megaphone,
    BookOpen,
    AlertTriangle,
    Copy,
    Trash2,
    FileText,
    FileAudio,
    HardDrive,
    Check,
    ListOrdered,
    Download,
} from 'lucide-react';
import { useApp } from '../../context/AppContext';
import { usePermission } from '../../hooks/usePermission';
import { api } from '../../lib/api';
import { usePolling } from '../../lib/usePolling';

const ADMIN_BADGE_CACHE_TTL_MS = 15000;
let adminBadgeCache = { supportUnread: 0, newAudioRequests: 0, contactUnread: 0, fetchedAt: 0 };

const ADMIN_STANDALONE_NAV = [
    { to: '/admin', label: 'Genel Bakış', icon: LayoutDashboard, end: true, permission: 'dashboard.view' },
    { to: '/admin/media', label: 'İçerikler', icon: Film, permission: 'media.view' },
];

const ADMIN_NAV_GROUPS = [
    {
        id: 'media-ops',
        label: 'Medya & İşlemler',
        icon: Layers,
        items: [
            { to: '/admin/coming-soon', label: 'Yakında', icon: CalendarClock, permission: 'coming_soon.view' },
            { to: '/admin/sources', label: 'Ses Tanımları', icon: Tags, permission: 'sources.view' },
            { to: '/admin/bulk-rename', label: 'Toplu Adlandırma', icon: FileAudio, permission: ['media.tracks.manage', 'sources.edit'] },
            { to: '/admin/jobs', label: 'FFmpeg İşleri', icon: Cpu, permission: 'jobs.view' },
            { to: '/admin/analysis-queue', label: 'Analiz Kuyruğu', icon: ListOrdered, permission: 'jobs.view' },
        ],
    },
    {
        id: 'members',
        label: 'Üyeler & Üyelik',
        icon: Users,
        items: [
            { to: '/admin/users', label: 'Üyeler', icon: Users, permission: 'users.view' },
            { to: '/admin/vip', label: 'VIP Sistemi', icon: Crown, permission: 'vip.view' },
            { to: '/admin/invitations', label: 'Davetiye Sistemi', icon: Ticket, permission: 'invitations.view' },
        ],
    },
    {
        id: 'support-comms',
        label: 'Destek & İletişim',
        icon: MessageSquare,
        items: [
            { to: '/admin/support', label: 'Destek Merkezi', icon: MessageSquare, permission: 'support.view' },
            { to: '/admin/contact-messages', label: 'İletişim Mesajları', icon: Mail, permission: 'contact_messages.view' },
            { to: '/admin/audio-requests', label: 'Ses İstekleri', icon: PlusCircle, permission: 'audio_requests.view' },
            { to: '/admin/knowledge-base', label: 'Bilgi Bankası', icon: BookOpen, permission: 'knowledge_base.view' },
            { to: '/admin/bulk-mail', label: 'Toplu Mail & Bildirim', icon: Mail, permission: 'mail.view' },
            { to: '/admin/notices', label: 'Site Uyarıları', icon: Megaphone, permission: 'notices.view' },
        ],
    },
    {
        id: 'infrastructure',
        label: 'Altyapı & Ağ',
        icon: Server,
        items: [
            { to: '/admin/gateways', label: 'Gateway Sunucuları', icon: Network, permission: 'gateways.view' },
            { to: '/admin/traffic', label: 'Trafik & İndirmeler', icon: Activity, permission: 'gateways.traffic.view' },
            { to: '/admin/downloads', label: 'İndirmeler', icon: Download, permission: 'users.view' },
            { to: '/admin/torrents', label: 'Torrent İndirmeleri', icon: HardDrive, permission: 'users.view' },
        ],
    },
    {
        id: 'security',
        label: 'Yetki & Güvenlik',
        icon: Shield,
        items: [
            { to: '/admin/admins', label: 'Yöneticiler', icon: ShieldCheck, permission: 'rbac.admins.view' },
            { to: '/admin/roles', label: 'Roller & Yetkiler', icon: KeyRound, permission: 'rbac.roles.view' },
            { to: '/admin/audit-logs', label: 'Denetim Kayıtları', icon: ScrollText, permission: 'audit_logs.view' },
        ],
    },
];

const ADMIN_BOTTOM_NAV = [
    { to: '/admin/settings', label: 'Sistem Ayarları', icon: Settings, permission: 'settings.view' },
];

function isNavItemActive(pathname, item) {
    if (item.end) {
        return pathname === item.to;
    }
    return pathname === item.to || pathname.startsWith(`${item.to}/`);
}

function formatFileSize(bytes) {
    if (!Number.isFinite(bytes) || bytes <= 0) return '';
    if (bytes >= 1024 * 1024 * 1024) return `${(bytes / (1024 * 1024 * 1024)).toFixed(2)} GB`;
    if (bytes >= 1024 * 1024) return `${(bytes / (1024 * 1024)).toFixed(2)} MB`;
    if (bytes >= 1024) return `${Math.round(bytes / 1024)} KB`;
    return `${bytes} B`;
}

function formatErrorTime(iso) {
    if (!iso) return '';
    try {
        return new Date(iso).toLocaleTimeString('tr-TR', { hour: '2-digit', minute: '2-digit', second: '2-digit' });
    } catch {
        return '';
    }
}

export default function AdminLayout({ children, title, subtitle }) {
    const { user, authLoading, errorLogs, dismissErrorLog, clearErrorLogs, siteLogo, siteBrandName, siteBrandTagline, siteLogoHeight } = useApp();
    const hasBrandText = Boolean(siteBrandName || siteBrandTagline);
    const { isSuperAdmin, roles, hasPermission, hasAnyPermission } = usePermission();
    const location = useLocation();
    const [mobileOpen, setMobileOpen] = useState(false);
    const [errorsOpen, setErrorsOpen] = useState(false);
    const [copiedErrorId, setCopiedErrorId] = useState(null);
    useEscapeKey(mobileOpen, () => setMobileOpen(false));
    useEscapeKey(errorsOpen, () => setErrorsOpen(false));

    const handleCopyError = (entry) => {
        if (typeof navigator === 'undefined' || !navigator.clipboard) return;
        navigator.clipboard.writeText(JSON.stringify(entry, null, 2)).then(() => {
            setCopiedErrorId(entry.id);
            setTimeout(() => setCopiedErrorId((cur) => (cur === entry.id ? null : cur)), 1500);
        }).catch(() => {});
    };
    const [supportUnread, setSupportUnread] = useState(adminBadgeCache.supportUnread);
    const [newAudioRequests, setNewAudioRequests] = useState(adminBadgeCache.newAudioRequests);
    const [contactUnread, setContactUnread] = useState(adminBadgeCache.contactUnread);
    const [openGroups, setOpenGroups] = useState(() => {
        const initial = {};
        for (const group of ADMIN_NAV_GROUPS) {
            if (group.items.some((item) => isNavItemActive(location.pathname, item))) {
                initial[group.id] = true;
            }
        }
        return initial;
    });

    useEffect(() => {
        const activeGroup = ADMIN_NAV_GROUPS.find((group) =>
            group.items.some((item) => isNavItemActive(location.pathname, item)),
        );
        if (activeGroup) {
            setOpenGroups((prev) => (prev[activeGroup.id] ? prev : { ...prev, [activeGroup.id]: true }));
        }
    }, [location.pathname]);

    const toggleGroup = (groupId) => {
        setOpenGroups((prev) => ({ ...prev, [groupId]: !prev[groupId] }));
    };

    const isActiveAdmin = Boolean(user && user.role === 'admin' && user.admin_status !== 'suspended');
    const canPollSupport = isActiveAdmin && hasPermission('support.view');
    const canPollAudioRequests = isActiveAdmin && hasPermission('audio_requests.view');
    const canPollContactMessages = isActiveAdmin && hasPermission('contact_messages.view');

    const refreshAdminBadges = useCallback(async (force = false) => {
        if (!isActiveAdmin || (!canPollSupport && !canPollAudioRequests && !canPollContactMessages)) return;
        if (!force && Date.now() - adminBadgeCache.fetchedAt < ADMIN_BADGE_CACHE_TTL_MS) return;
        try {
            const [supportRes, audioRes, contactRes] = await Promise.all([
                canPollSupport ? api.get('/support/unread-count') : Promise.resolve(null),
                canPollAudioRequests ? api.get('/admin/audio-requests/new-count') : Promise.resolve(null),
                canPollContactMessages ? api.get('/admin/contact-messages/unread-count') : Promise.resolve(null),
            ]);
            const nextSupport = supportRes ? Number(supportRes.count || 0) : adminBadgeCache.supportUnread;
            const nextAudio = audioRes ? Number(audioRes.count || 0) : adminBadgeCache.newAudioRequests;
            const nextContact = contactRes ? Number(contactRes.count || 0) : adminBadgeCache.contactUnread;
            adminBadgeCache = { supportUnread: nextSupport, newAudioRequests: nextAudio, contactUnread: nextContact, fetchedAt: Date.now() };
            if (supportRes) setSupportUnread(nextSupport);
            if (audioRes) setNewAudioRequests(nextAudio);
            if (contactRes) setContactUnread(nextContact);
        } catch {
            // ignore transient polling errors
        }
    }, [isActiveAdmin, canPollSupport, canPollAudioRequests, canPollContactMessages]);

    useEffect(() => {
        refreshAdminBadges(false);
    }, [refreshAdminBadges]);

    useEffect(() => {
        const handleRefresh = () => refreshAdminBadges(true);
        window.addEventListener('admin:refresh-badges', handleRefresh);
        return () => window.removeEventListener('admin:refresh-badges', handleRefresh);
    }, [refreshAdminBadges]);

    usePolling(() => refreshAdminBadges(true), 30000, Boolean(canPollSupport || canPollAudioRequests || canPollContactMessages));

    if (authLoading) {
        return (
            <div className="min-h-screen bg-[#0e1518] flex items-center justify-center text-[#959ca3]">
                Yetki kontrol ediliyor...
            </div>
        );
    }

    if (!user || user.role !== 'admin' || user.admin_status === 'suspended') {
        const isSuspended = user?.role === 'admin' && user?.admin_status === 'suspended';
        return (
            <div className="min-h-screen bg-[#0e1518] text-[#f9f8ff] flex items-center justify-center p-6">
                <div className="bg-[#161e24] border border-[#2a343c] rounded-[24px] p-8 max-w-md w-full text-center flex flex-col gap-4">
                    <span className="bg-[#f5c518]/15 text-[#f5c518] font-bold text-[12px] px-3 py-1 rounded-[10px] self-center">
                        {isSuspended ? 'HESAP ASKIYA ALINDI (403)' : 'YETKİSİZ ERİŞİM (403)'}
                    </span>
                    <h2 className="font-bold text-[22px]">
                        {isSuspended ? 'Yönetici Erişimi Askıya Alındı' : 'Yönetici Yetkisi Gerekli'}
                    </h2>
                    <p className="text-[13px] text-[#959ca3]">
                        {isSuspended
                            ? `Yönetici hesabınız (${user.name}) şu anda askıya alınmış durumdadır. Detaylar için Süper Yönetici ile iletişime geçin.`
                            : user
                              ? `Mevcut hesabınız (${user.name}) standart 'user' rolündedir. Yönetim paneline erişmek için 'admin' rolüne sahip bir hesapla giriş yapın.`
                              : 'Yönetim paneline erişmek için yönetici hesabıyla giriş yapmalısınız.'}
                    </p>
                    <div className="flex gap-3 justify-center pt-2">
                        <Link
                            to="/login"
                            className="bg-[#f5c518] text-[#0e1518] font-bold text-[13px] px-5 py-2.5 rounded-[12px]"
                        >
                            Giriş Yap
                        </Link>
                        <Link
                            to="/"
                            className="bg-[#1f2830] text-[#f9f8ff] font-medium text-[13px] px-5 py-2.5 rounded-[12px]"
                        >
                            Ana Sayfa
                        </Link>
                    </div>
                </div>
            </div>
        );
    }

    const visibleStandaloneNav = ADMIN_STANDALONE_NAV.filter(
        (item) => !item.permission || hasAnyPermission(item.permission),
    );
    const visibleBottomNav = ADMIN_BOTTOM_NAV.filter(
        (item) => !item.permission || hasAnyPermission(item.permission),
    );
    const visibleNavGroups = ADMIN_NAV_GROUPS.map((group) => ({
        ...group,
        items: group.items.filter((item) => !item.permission || hasAnyPermission(item.permission)),
    })).filter((group) => group.items.length > 0);

    const getItemBadge = (to) => {
        if (to === '/admin/support' && supportUnread > 0) return supportUnread;
        if (to === '/admin/contact-messages' && contactUnread > 0) return contactUnread;
        if (to === '/admin/audio-requests' && newAudioRequests > 0) return newAudioRequests;
        return 0;
    };

    const sidebarContent = (
        <div className="bg-[#0e1518] flex flex-col gap-[22px] h-full items-start pt-[28px] pb-[24px] px-[24px] w-[260px] shrink-0 border-r border-[#2a343c]/60 overflow-y-auto">
            <Link to="/admin" className={hasBrandText ? 'flex gap-[10px] items-center shrink-0 w-full' : 'flex flex-col gap-2 items-start shrink-0 w-full'} onClick={() => setMobileOpen(false)}>
                <img
                    src={siteLogo}
                    alt={siteBrandName || 'Site Logosu'}
                    style={{
                        height: `${siteLogoHeight}px`,
                        width: 'auto',
                        maxWidth: hasBrandText ? '140px' : '212px',
                    }}
                    className="object-contain object-left shrink-0"
                />
                {hasBrandText ? (
                    <div className="flex flex-col items-start whitespace-nowrap min-w-0">
                        <div className="flex items-center gap-2">
                            {siteBrandName && (
                                <span className="font-bold leading-[22px] text-[#f9f8ff] text-[19px]">{siteBrandName}</span>
                            )}
                            <span className="bg-[#f5c518] text-[#0e1518] text-[10px] font-bold px-2 py-0.5 rounded-[6px]">
                                {isSuperAdmin ? 'SUPER ADMIN' : 'ADMIN'}
                            </span>
                        </div>
                        <span className="font-medium leading-[13px] text-[#959ca3] text-[10px]">Yönetim Konsolu</span>
                    </div>
                ) : (
                    <div className="flex items-center gap-2">
                        <span className="bg-[#f5c518] text-[#0e1518] text-[10px] font-bold px-2 py-0.5 rounded-[6px]">
                            {isSuperAdmin ? 'SUPER ADMIN' : 'ADMIN'}
                        </span>
                        <span className="font-medium leading-[13px] text-[#959ca3] text-[10px]">Yönetim Konsolu</span>
                    </div>
                )}
            </Link>

            <nav className="flex flex-col gap-[6px] w-full flex-1">
                {visibleStandaloneNav.map((item) => {
                    const Icon = item.icon;
                    return (
                        <NavLink
                            key={item.to}
                            to={item.to}
                            end={item.end}
                            onClick={() => setMobileOpen(false)}
                            className={({ isActive }) =>
                                `flex gap-[14px] h-[40px] items-center px-[12px] rounded-[10px] w-full transition-colors ${
                                    isActive
                                        ? 'bg-[#1a2329] text-[#f5c518] font-semibold'
                                        : 'text-[#959ca3] hover:bg-[#161e24] hover:text-[#f9f8ff] font-medium'
                                }`
                            }
                        >
                            <Icon className="size-[18px] shrink-0" />
                            <span className="text-[14px] whitespace-nowrap">{item.label}</span>
                        </NavLink>
                    );
                })}

                <div className="h-px bg-[#2a343c]/60 my-[6px] w-full" />

                <div className="flex flex-col gap-[4px] w-full">
                    {visibleNavGroups.map((group) => {
                        const GroupIcon = group.icon;
                        const isOpen = Boolean(openGroups[group.id]);
                        const hasActiveChild = group.items.some((item) => isNavItemActive(location.pathname, item));
                        const groupBadge = group.items.reduce((sum, item) => sum + getItemBadge(item.to), 0);

                        return (
                            <div key={group.id} className="flex flex-col w-full">
                                <button
                                    type="button"
                                    onClick={() => toggleGroup(group.id)}
                                    aria-expanded={isOpen}
                                    className={`flex items-center gap-[12px] h-[40px] px-[12px] rounded-[10px] w-full transition-colors ${
                                        hasActiveChild
                                            ? 'text-[#f9f8ff] bg-[#161e24]/80 font-semibold'
                                            : 'text-[#959ca3] hover:bg-[#161e24] hover:text-[#f9f8ff] font-medium'
                                    }`}
                                >
                                    <GroupIcon
                                        className={`size-[18px] shrink-0 ${hasActiveChild ? 'text-[#f5c518]' : ''}`}
                                    />
                                    <span className="text-[14px] whitespace-nowrap truncate">{group.label}</span>
                                    {!isOpen && groupBadge > 0 && (
                                        <span className="ml-auto bg-[#f5c518] text-[#0e1518] text-[10px] font-bold px-1.5 py-0.5 rounded-full leading-none">
                                            {groupBadge}
                                        </span>
                                    )}
                                    <ChevronDown
                                        className={`size-[16px] shrink-0 transition-transform duration-200 ${
                                            !isOpen && groupBadge > 0 ? '' : 'ml-auto'
                                        } ${isOpen ? 'rotate-180' : ''}`}
                                    />
                                </button>

                                {isOpen && (
                                    <div className="flex flex-col gap-[3px] mt-[4px] mb-[6px] ml-[20px] pl-[10px] border-l border-[#2a343c]">
                                        {group.items.map((item) => {
                                            const Icon = item.icon;
                                            const badge = getItemBadge(item.to);
                                            return (
                                                <NavLink
                                                    key={item.to}
                                                    to={item.to}
                                                    end={item.end}
                                                    onClick={() => setMobileOpen(false)}
                                                    className={({ isActive }) =>
                                                        `flex gap-[10px] h-[36px] items-center px-[10px] rounded-[8px] w-full transition-colors ${
                                                            isActive
                                                                ? 'bg-[#1a2329] text-[#f5c518] font-semibold'
                                                                : 'text-[#959ca3] hover:bg-[#161e24] hover:text-[#f9f8ff] font-medium'
                                                        }`
                                                    }
                                                >
                                                    <Icon className="size-[16px] shrink-0" />
                                                    <span className="text-[13px] whitespace-nowrap truncate">
                                                        {item.label}
                                                    </span>
                                                    {badge > 0 && (
                                                        <span className="ml-auto bg-[#f5c518] text-[#0e1518] text-[10px] font-bold px-1.5 py-0.5 rounded-full leading-none">
                                                            {badge}
                                                        </span>
                                                    )}
                                                </NavLink>
                                            );
                                        })}
                                    </div>
                                )}
                            </div>
                        );
                    })}
                </div>

                {visibleBottomNav.length > 0 && (
                    <>
                        <div className="h-px bg-[#2a343c]/60 my-[6px] w-full" />
                        {visibleBottomNav.map((item) => {
                            const Icon = item.icon;
                            return (
                                <NavLink
                                    key={item.to}
                                    to={item.to}
                                    end={item.end}
                                    onClick={() => setMobileOpen(false)}
                                    className={({ isActive }) =>
                                        `flex gap-[14px] h-[40px] items-center px-[12px] rounded-[10px] w-full transition-colors ${
                                            isActive
                                                ? 'bg-[#1a2329] text-[#f5c518] font-semibold'
                                                : 'text-[#959ca3] hover:bg-[#161e24] hover:text-[#f9f8ff] font-medium'
                                        }`
                                    }
                                >
                                    <Icon className="size-[18px] shrink-0" />
                                    <span className="text-[14px] whitespace-nowrap">{item.label}</span>
                                </NavLink>
                            );
                        })}
                    </>
                )}
            </nav>

            <div className="flex flex-col gap-[8px] w-full shrink-0">
                <button
                    type="button"
                    onClick={() => {
                        setErrorsOpen(true);
                        setMobileOpen(false);
                    }}
                    className={`flex items-center justify-between gap-[10px] h-[38px] px-[14px] rounded-[12px] w-full text-[13px] font-medium transition-colors border ${
                        errorLogs.length > 0
                            ? 'bg-[#2a161b] hover:bg-[#361b22] border-[#ef4444]/40 text-[#fca5a5]'
                            : 'bg-[#161e24] hover:bg-[#1f2830] border-[#2a343c] text-[#959ca3] hover:text-[#f9f8ff]'
                    }`}
                >
                    <span className="flex items-center gap-[10px] min-w-0">
                        <AlertTriangle className={`size-[15px] shrink-0 ${errorLogs.length > 0 ? 'text-[#ef4444]' : 'text-[#959ca3]'}`} />
                        <span className="truncate">Hata Kayıtları</span>
                    </span>
                    {errorLogs.length > 0 && (
                        <span className="bg-[#ef4444] text-[#f9f8ff] text-[10px] font-bold px-1.5 py-0.5 rounded-full leading-none shrink-0">
                            {errorLogs.length}
                        </span>
                    )}
                </button>

                <Link
                    to="/"
                    className="flex gap-[12px] h-[42px] items-center px-[14px] rounded-[12px] w-full bg-[#1f2830] hover:bg-[#263038] text-[#f9f8ff] font-medium text-[13px] transition-colors shrink-0"
                >
                    <ArrowLeft className="size-[16px] text-[#f5c518]" />
                    <span>Siteye Dön</span>
                </Link>
            </div>
        </div>
    );

    return (
        <div className="min-h-screen bg-[#0e1518] text-[#f9f8ff] flex">
            <aside className="hidden lg:block sticky top-0 h-screen">
                {sidebarContent}
            </aside>

            {mobileOpen && (
                <div className="fixed inset-0 z-50 lg:hidden flex">
                    <div className="fixed inset-0 bg-black/70" onClick={() => setMobileOpen(false)} />
                    <div className="relative z-10 h-full max-w-[82vw] overflow-x-hidden">
                        {sidebarContent}
                    </div>
                    <button
                        onClick={() => setMobileOpen(false)}
                        className="relative z-10 m-3 size-10 shrink-0 rounded-full bg-[#1f2830] flex items-center justify-center text-[#f9f8ff]"
                    >
                        <X className="size-5" />
                    </button>
                </div>
            )}

            <main className="flex-1 min-w-0 w-full overflow-x-clip flex flex-col gap-[24px] px-[16px] lg:px-[32px] py-[24px]">
                {/* Admin Header */}
                <header className="flex items-center justify-between gap-3">
                    <div className="flex items-center gap-3 min-w-0">
                        <button
                            onClick={() => setMobileOpen(true)}
                            className="lg:hidden bg-[#1f2830] size-[42px] rounded-[12px] flex items-center justify-center shrink-0"
                        >
                            <Menu className="size-5 text-[#f9f8ff]" />
                        </button>
                        <div className="min-w-0">
                            <h1 className="font-bold text-[19px] sm:text-[24px] text-[#f9f8ff] leading-tight truncate">{title}</h1>
                            {subtitle && <p className="text-[12px] sm:text-[13px] text-[#959ca3] truncate">{subtitle}</p>}
                        </div>
                    </div>

                    <div className="bg-[#1f2830] flex gap-[10px] items-center pl-[8px] pr-[10px] sm:pr-[14px] py-[6px] rounded-[24px] shrink-0">
                        <img
                            src={user?.avatar_url || '/assets/images/d504ae5316acbd04.png'}
                            alt=""
                            className="size-[32px] rounded-full object-cover"
                        />
                        <div className="hidden sm:flex flex-col items-start">
                            <span className="font-semibold text-[#f9f8ff] text-[12px]">{user?.name || 'Yuki R.'}</span>
                            {isSuperAdmin ? (
                                <span className="font-semibold text-[#f5c518] text-[10px]">Süper Yönetici</span>
                            ) : roles?.length > 0 ? (
                                <div className="flex items-center gap-1 flex-wrap">
                                    {roles.slice(0, 2).map((role) => (
                                        <span
                                            key={role.id ?? role.slug ?? role.name}
                                            className="font-medium text-[10px]"
                                            style={{ color: role.color || '#f5c518' }}
                                        >
                                            {role.name}
                                        </span>
                                    ))}
                                </div>
                            ) : (
                                <span className="font-medium text-[#959ca3] text-[10px]">Yönetici</span>
                            )}
                        </div>
                    </div>
                </header>

                {children}
            </main>

            {errorsOpen && (
                <div
                    className="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/80"
                    onClick={() => setErrorsOpen(false)}
                >
                    <div
                        className="bg-[#161e24] border border-[#2a343c] rounded-[20px] w-full max-w-3xl max-h-[85vh] flex flex-col shadow-2xl overflow-hidden"
                        onClick={(e) => e.stopPropagation()}
                    >
                        <div className="flex items-center justify-between gap-3 px-5 py-4 border-b border-[#2a343c] bg-[#12181d]">
                            <div className="flex items-center gap-2.5 min-w-0">
                                <AlertTriangle className="size-4 text-[#ef4444] shrink-0" />
                                <h2 className="text-[15px] font-bold text-[#f9f8ff] truncate">
                                    Hata Kayıtları ({errorLogs.length})
                                </h2>
                            </div>
                            <div className="flex items-center gap-2 shrink-0">
                                {errorLogs.length > 0 && (
                                    <button
                                        type="button"
                                        onClick={clearErrorLogs}
                                        className="inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-[10px] bg-[#2a161b] hover:bg-[#3a1d24] border border-[#ef4444]/30 text-[#fca5a5] text-[11px] font-semibold transition-colors"
                                    >
                                        <Trash2 className="size-3.5" />
                                        Tümünü Temizle
                                    </button>
                                )}
                                <button
                                    type="button"
                                    onClick={() => setErrorsOpen(false)}
                                    className="inline-flex items-center justify-center size-8 rounded-[10px] bg-[#1f2830] hover:bg-[#2a343c] text-[#959ca3] hover:text-[#f9f8ff] transition-colors"
                                    title="Kapat"
                                >
                                    <X className="size-4" />
                                </button>
                            </div>
                        </div>

                        <div className="p-4 flex flex-col gap-2.5 overflow-y-auto flex-1">
                            {errorLogs.length === 0 ? (
                                <div className="py-10 text-center text-[13px] text-[#959ca3]">
                                    Bu oturumda kaydedilmiş bir hata yok.
                                </div>
                            ) : (
                                errorLogs.map((entry) => {
                                    const d = entry.details || {};
                                    const showRawMessage = Boolean(
                                        d.rawMessage &&
                                        d.rawMessage !== entry.message &&
                                        !entry.message.endsWith(d.rawMessage)
                                    );
                                    const validationList = d.validationErrors && typeof d.validationErrors === 'object'
                                        ? Object.entries(d.validationErrors).flatMap(([field, msgs]) =>
                                            (Array.isArray(msgs) ? msgs : [msgs]).map((m) => `${field}: ${m}`)
                                        )
                                        : [];

                                    return (
                                        <div
                                            key={entry.id}
                                            className="bg-[#0e1518] border border-[#ef4444]/25 rounded-[12px] p-3.5 flex flex-col gap-2 text-[12px]"
                                        >
                                            <div className="flex items-start justify-between gap-2">
                                                <div className="flex flex-wrap items-center gap-1.5 min-w-0">
                                                    <span className="text-[11px] font-mono text-[#959ca3] bg-[#1f2830] px-1.5 py-0.5 rounded-[6px]">
                                                        {formatErrorTime(entry.timestamp)}
                                                    </span>
                                                    {d.status !== undefined && d.status !== null && (
                                                        <span className="text-[11px] font-mono font-semibold text-[#fca5a5] bg-[#ef4444]/15 border border-[#ef4444]/30 px-1.5 py-0.5 rounded-[6px]">
                                                            {d.status === 0 ? 'AĞ HATASI' : `HTTP ${d.status}`}
                                                        </span>
                                                    )}
                                                    {d.stage && (
                                                        <span className="text-[11px] font-medium text-[#f5c518] bg-[#f5c518]/10 border border-[#f5c518]/25 px-1.5 py-0.5 rounded-[6px]">
                                                            {d.stage}
                                                        </span>
                                                    )}
                                                    {entry.path && (
                                                        <span className="text-[11px] font-mono text-[#959ca3]">
                                                            {entry.path}
                                                        </span>
                                                    )}
                                                </div>
                                                <div className="flex items-center gap-1 shrink-0">
                                                    <button
                                                        type="button"
                                                        onClick={() => handleCopyError(entry)}
                                                        className="inline-flex items-center gap-1 px-2 py-1 rounded-[8px] bg-[#1f2830] hover:bg-[#2a343c] text-[#959ca3] hover:text-[#f9f8ff] text-[11px] transition-colors"
                                                        title="Hata detayını kopyala"
                                                    >
                                                        {copiedErrorId === entry.id ? (
                                                            <>
                                                                <Check className="size-3 text-[#4ade80]" />
                                                                <span className="text-[#4ade80]">Kopyalandı</span>
                                                            </>
                                                        ) : (
                                                            <>
                                                                <Copy className="size-3" />
                                                                <span>Kopyala</span>
                                                            </>
                                                        )}
                                                    </button>
                                                    <button
                                                        type="button"
                                                        onClick={() => dismissErrorLog(entry.id)}
                                                        className="inline-flex items-center justify-center size-6 rounded-[8px] bg-[#1f2830] hover:bg-[#2a343c] text-[#959ca3] hover:text-[#f9f8ff] transition-colors"
                                                        title="Kayıttan kaldır"
                                                    >
                                                        <X className="size-3.5" />
                                                    </button>
                                                </div>
                                            </div>

                                            <div className="text-[#fca5a5] font-semibold break-words [overflow-wrap:anywhere]">
                                                {entry.message}
                                            </div>

                                            {(d.fileName || d.mediaTitle || d.url || showRawMessage || validationList.length > 0) && (
                                                <div className="flex flex-col gap-1 pt-1.5 border-t border-[#2a343c]/60 text-[11px] text-[#cbd5e1]">
                                                    {d.fileName && (
                                                        <div className="flex items-center gap-1.5 flex-wrap">
                                                            <FileText className="size-3.5 text-[#f5c518] shrink-0" />
                                                            <span className="text-[#959ca3]">Dosya:</span>
                                                            <span className="font-mono text-[#f9f8ff] break-all">{d.fileName}</span>
                                                            {d.fileSize > 0 && (
                                                                <span className="text-[#959ca3]">({formatFileSize(d.fileSize)})</span>
                                                            )}
                                                        </div>
                                                    )}
                                                    {d.mediaTitle && (
                                                        <div className="flex items-center gap-1.5 flex-wrap">
                                                            <span className="text-[#959ca3]">İçerik:</span>
                                                            <span className="text-[#f9f8ff] font-medium">{d.mediaTitle}</span>
                                                            {d.mediaId && <span className="text-[#959ca3] font-mono">#{d.mediaId}</span>}
                                                        </div>
                                                    )}
                                                    {d.url && (
                                                        <div className="flex items-center gap-1.5 flex-wrap font-mono text-[11px]">
                                                            <span className="text-[#959ca3]">İstek:</span>
                                                            <span className="text-[#93c5fd]">{d.method || 'API'}</span>
                                                            <span className="text-[#cbd5e1] break-all">{d.url}</span>
                                                        </div>
                                                    )}
                                                    {showRawMessage && (
                                                        <div className="font-mono text-[11px] text-[#fca5a5]/85 break-words [overflow-wrap:anywhere]">
                                                            <span className="text-[#959ca3]">Ham Mesaj: </span>
                                                            {d.rawMessage}
                                                        </div>
                                                    )}
                                                    {validationList.length > 0 && (
                                                        <ul className="list-disc list-inside text-[#fca5a5]/90 space-y-0.5">
                                                            {validationList.map((v, idx) => (
                                                                <li key={idx} className="break-words [overflow-wrap:anywhere]">{v}</li>
                                                            ))}
                                                        </ul>
                                                    )}
                                                </div>
                                            )}
                                        </div>
                                    );
                                })
                            )}
                        </div>
                    </div>
                </div>
            )}
        </div>
    );
}
