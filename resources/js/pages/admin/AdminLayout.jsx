import React, { useCallback, useEffect, useState } from 'react';
import { Link, NavLink, useLocation } from 'react-router-dom';
import {
    LayoutDashboard,
    Film,
    CalendarClock,
    Cpu,
    MessageSquare,
    Users,
    HardDrive,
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
    Network,
    Activity,
} from 'lucide-react';
import { useApp } from '../../context/AppContext';
import { usePermission } from '../../hooks/usePermission';
import { api } from '../../lib/api';
import { usePolling } from '../../lib/usePolling';

const ADMIN_NAV = [
    { to: '/admin', label: 'Genel Bakış', icon: LayoutDashboard, end: true, permission: 'dashboard.view' },
    { to: '/admin/media', label: 'İçerikler', icon: Film, permission: 'media.view' },
    { to: '/admin/coming-soon', label: 'Yakında', icon: CalendarClock, permission: 'coming_soon.view' },
    { to: '/admin/sources', label: 'Ses Tanımları', icon: Tags, permission: 'sources.view' },
    { to: '/admin/jobs', label: 'FFmpeg İşleri', icon: Cpu, permission: 'jobs.view' },
    { to: '/admin/support', label: 'Destek Merkezi', icon: MessageSquare, permission: 'support.view' },
    { to: '/admin/audio-requests', label: 'Ses İstekleri', icon: PlusCircle, permission: 'audio_requests.view' },
    { to: '/admin/vip', label: 'VIP Sistemi', icon: Crown, permission: 'vip.view' },
    { to: '/admin/users', label: 'Üyeler', icon: Users, permission: 'users.view' },
    { to: '/admin/storage', label: 'Depolama Sunucuları', icon: HardDrive, permission: 'storage.view' },
    { to: '/admin/gateways', label: 'Gateway Sunucuları', icon: Network, permission: 'gateways.view' },
    { to: '/admin/traffic', label: 'Trafik & İndirmeler', icon: Activity, permission: 'gateways.traffic.view' },
    { to: '/admin/settings', label: 'Sistem Ayarları', icon: Settings, permission: 'settings.view' },
    { to: '/admin/admins', label: 'Yöneticiler', icon: ShieldCheck, permission: 'rbac.admins.view' },
    { to: '/admin/roles', label: 'Roller & Yetkiler', icon: KeyRound, permission: 'rbac.roles.view' },
    { to: '/admin/audit-logs', label: 'Denetim Kayıtları', icon: ScrollText, permission: 'audit_logs.view' },
];

export default function AdminLayout({ children, title, subtitle }) {
    const { user, authLoading } = useApp();
    const { isSuperAdmin, roles, hasPermission, hasAnyPermission } = usePermission();
    const location = useLocation();
    const [mobileOpen, setMobileOpen] = useState(false);
    const [supportUnread, setSupportUnread] = useState(0);
    const [newAudioRequests, setNewAudioRequests] = useState(0);

    const isActiveAdmin = Boolean(user && user.role === 'admin' && user.admin_status !== 'suspended');
    const canPollSupport = isActiveAdmin && hasPermission('support.view');
    const canPollAudioRequests = isActiveAdmin && hasPermission('audio_requests.view');

    const refreshAdminBadges = useCallback(async () => {
        if (!isActiveAdmin || (!canPollSupport && !canPollAudioRequests)) return;
        try {
            const [supportRes, audioRes] = await Promise.all([
                canPollSupport ? api.get('/support/unread-count') : Promise.resolve(null),
                canPollAudioRequests ? api.get('/admin/audio-requests/new-count') : Promise.resolve(null),
            ]);
            if (supportRes) setSupportUnread(Number(supportRes.count || 0));
            if (audioRes) setNewAudioRequests(Number(audioRes.count || 0));
        } catch {
            // ignore transient polling errors
        }
    }, [isActiveAdmin, canPollSupport, canPollAudioRequests]);

    useEffect(() => {
        refreshAdminBadges();
    }, [refreshAdminBadges, location.pathname]);

    usePolling(refreshAdminBadges, 15000, Boolean(canPollSupport || canPollAudioRequests));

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

    const visibleNav = ADMIN_NAV.filter((item) => !item.permission || hasAnyPermission(item.permission));

    const sidebarContent = (
        <div className="bg-[#0e1518] flex flex-col gap-[26px] h-full items-start pt-[28px] pb-[24px] px-[24px] w-[260px] shrink-0 border-r border-[#2a343c]/60 overflow-y-auto">
            <Link to="/admin" className="flex gap-[10px] items-center shrink-0" onClick={() => setMobileOpen(false)}>
                <img src="/assets/figma/8b78a133a3b44fdd.svg" alt="TSI" className="h-[32px] w-[36px]" />
                <div className="flex flex-col items-start whitespace-nowrap">
                    <div className="flex items-center gap-2">
                        <span className="font-bold leading-[22px] text-[#f9f8ff] text-[19px]">TSI</span>
                        <span className="bg-[#f5c518] text-[#0e1518] text-[10px] font-bold px-2 py-0.5 rounded-[6px]">
                            {isSuperAdmin ? 'SUPER ADMIN' : 'ADMIN'}
                        </span>
                    </div>
                    <span className="font-medium leading-[13px] text-[#959ca3] text-[10px]">Yönetim Konsolu</span>
                </div>
            </Link>

            <nav className="flex flex-col gap-[6px] w-full flex-1">
                {visibleNav.map((item) => {
                    const Icon = item.icon;
                    return (
                        <NavLink
                            key={item.to}
                            to={item.to}
                            end={item.end}
                            onClick={() => setMobileOpen(false)}
                            className={({ isActive }) =>
                                `flex gap-[14px] h-[40px] items-center px-[12px] rounded-[10px] w-[212px] transition-colors ${
                                    isActive
                                        ? 'bg-[#1a2329] text-[#f5c518] font-semibold'
                                        : 'text-[#959ca3] hover:bg-[#161e24] hover:text-[#f9f8ff] font-medium'
                                }`
                            }
                        >
                            <Icon className="size-[18px] shrink-0" />
                            <span className="text-[14px] whitespace-nowrap">{item.label}</span>
                            {item.to === '/admin/support' && supportUnread > 0 && (
                                <span className="ml-auto bg-[#f5c518] text-[#0e1518] text-[10px] font-bold px-1.5 py-0.5 rounded-full leading-none">
                                    {supportUnread}
                                </span>
                            )}
                            {item.to === '/admin/audio-requests' && newAudioRequests > 0 && (
                                <span className="ml-auto bg-[#f5c518] text-[#0e1518] text-[10px] font-bold px-1.5 py-0.5 rounded-full leading-none">
                                    {newAudioRequests}
                                </span>
                            )}
                        </NavLink>
                    );
                })}
            </nav>

            <Link
                to="/"
                className="flex gap-[12px] h-[42px] items-center px-[14px] rounded-[12px] w-[212px] bg-[#1f2830] hover:bg-[#263038] text-[#f9f8ff] font-medium text-[13px] transition-colors"
            >
                <ArrowLeft className="size-[16px] text-[#f5c518]" />
                <span>Siteye Dön</span>
            </Link>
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
                    <div className="relative z-10 h-full">
                        {sidebarContent}
                    </div>
                    <button
                        onClick={() => setMobileOpen(false)}
                        className="relative z-10 m-3 size-10 rounded-full bg-[#1f2830] flex items-center justify-center text-[#f9f8ff]"
                    >
                        <X className="size-5" />
                    </button>
                </div>
            )}

            <main className="flex-1 min-w-0 w-full flex flex-col gap-[24px] px-[16px] lg:px-[32px] py-[24px]">
                {/* Admin Header */}
                <header className="flex items-center justify-between gap-4">
                    <div className="flex items-center gap-3">
                        <button
                            onClick={() => setMobileOpen(true)}
                            className="lg:hidden bg-[#1f2830] size-[42px] rounded-[12px] flex items-center justify-center"
                        >
                            <Menu className="size-5 text-[#f9f8ff]" />
                        </button>
                        <div>
                            <h1 className="font-bold text-[24px] text-[#f9f8ff] leading-tight">{title}</h1>
                            {subtitle && <p className="text-[13px] text-[#959ca3]">{subtitle}</p>}
                        </div>
                    </div>

                    <div className="bg-[#1f2830] flex gap-[10px] items-center pl-[8px] pr-[14px] py-[6px] rounded-[24px]">
                        <img
                            src={user?.avatar_url || '/assets/figma/d504ae5316acbd04.png'}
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
        </div>
    );
}
