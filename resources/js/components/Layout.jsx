import React, { useCallback, useEffect, useRef, useState } from 'react';
import { Link, NavLink, useLocation, useNavigate } from 'react-router-dom';
import { posterThumbUrl } from '../lib/posterUrl';
import VipMemberBadge from './VipMemberBadge';
import {
    ShieldCheck,
    Menu,
    X,
    LogIn,
    UserPlus,
    Home,
    Heart,
    CalendarClock,
    AudioWaveform,
    Subtitles,
    Crown,
    User,
    Film,
    Tv,
    TreePine,
    LogOut,
    MessageSquare,
    LifeBuoy,
    Gauge,
    PlusCircle,
    Ticket,
    FolderArchive,
    ListChecks,
    BookOpen,
    ChevronDown,
    Download,
    Trash2,
    Loader2,
    BarChart3,
} from 'lucide-react';
import { useApp } from '../context/AppContext';
import { useDownloadList } from '../context/DownloadListContext';
import { useMediaCache } from '../context/MediaCacheContext';
import { usePermission } from '../hooks/usePermission';
import { api } from '../lib/api';
import { usePolling } from '../lib/usePolling';
import { NoticeCard, SiteNoticeOverlays, useSiteNotices } from './SiteNoticeManager';
import { SocialPlatformIcon, getSocialPlatformMeta } from './SocialPlatformIcon';

const NAV_SECTIONS = [
    {
        id: 'discover',
        label: 'Keşfet',
        items: [
            { to: '/', label: 'Ana Sayfa', icon: Home, end: true },
            { to: '/movies', label: 'Filmler', icon: Film },
            { to: '/series', label: 'Diziler', icon: Tv },
            { to: '/documentaries', label: 'Belgeseller', icon: TreePine },
            { to: '/coming-soon', label: 'Yakında', icon: CalendarClock },
        ],
    },
    {
        id: 'library',
        label: 'Kütüphanem',
        requiresAuth: true,
        collapsible: true,
        items: [
            { to: '/favorites', label: 'Favoriler', icon: Heart },
            { to: '/lists', label: 'Listelerim', icon: ListChecks },
            { to: '/download-list', label: 'İndirme Listesi', icon: FolderArchive },
            { to: '/my-torrents', label: 'Aktif Torrentlerim', icon: Download, requiresTorrent: true },
        ],
    },
    {
        id: 'tools-community',
        label: 'Araçlar & Topluluk',
        requiresAuth: true,
        collapsible: true,
        items: [
            { to: '/converter', label: 'Ses Dönüştürücü', icon: AudioWaveform, requiresAuth: true },
            { to: '/subtitle-converter', label: 'Altyazı Dönüştürücü', icon: Subtitles, requiresAuth: true },
            { to: '/audio-requests', label: 'Ses İstek', icon: PlusCircle, requiresAuth: true },
            { to: '/comments', label: 'Son Yorumlar', icon: MessageSquare, requiresAuth: true },
        ],
    },
    {
        id: 'account',
        label: 'Hesabım',
        requiresAuth: true,
        collapsible: true,
        items: [
            { to: '/profil', label: 'Profilim', icon: User },
            { to: '/limits', label: 'Limitlerim', icon: Gauge },
            { to: '/vip', label: 'VIP Paketler', icon: Crown },
            { to: '/invitations', label: 'Davetiyelerim', icon: Ticket },
        ],
    },
    {
        id: 'support-help',
        label: 'Yardım & Destek',
        collapsible: true,
        items: [
            { to: '/support', label: 'Destek Merkezi', icon: LifeBuoy, requiresAuth: true },
            { to: '/knowledge-base', label: 'Bilgi Bankası', icon: BookOpen },
            { to: '/statistics', label: 'İstatistikler', icon: BarChart3 },
        ],
    },
];

function isNavItemActive(pathname, item) {
    if (item.end) {
        return pathname === item.to;
    }
    return pathname === item.to || pathname.startsWith(`${item.to}/`);
}

export default function Layout({ children }) {
    const { user, authLoading, logout, notify, categoryFilter, setCategoryFilter, siteLogo, siteBrandName, siteBrandTagline, siteLogoHeight, siteVisibilityMode } = useApp();
    const isHomeOnlyGuest = !user && siteVisibilityMode === 'home_only';
    const hasBrandText = Boolean(siteBrandName || siteBrandTagline);
    const {
        items: downloadListItems,
        summary: downloadListSummary,
        removeItem: removeDownloadListItem,
        clearList: clearDownloadList,
        checkout: checkoutDownloadList,
    } = useDownloadList();
    const { isAdmin } = usePermission();
    const { socialChannels = [], torrentEnabled = true } = useMediaCache() || {};
    const {
        blockTopNotices,
        fixedBottomNotices,
        floatingNotices,
        activePopup,
        dismissNotice,
    } = useSiteNotices();
    const [recommended, setRecommended] = useState([]);
    const [mobileOpen, setMobileOpen] = useState(false);
    const [catMenuOpen, setCatMenuOpen] = useState(false);
    const [profileMenuOpen, setProfileMenuOpen] = useState(false);
    const [notifOpen, setNotifOpen] = useState(false);
    const [downloadListOpen, setDownloadListOpen] = useState(false);
    const [downloadListDownloading, setDownloadListDownloading] = useState(false);
    const [downloadListRemovingId, setDownloadListRemovingId] = useState(null);
    const [inbox, setInbox] = useState({ data: [], unread_count: 0, total_count: 0 });
    const [searchQuery, setSearchQuery] = useState('');
    const [searchResults, setSearchResults] = useState([]);
    const [searchLoading, setSearchLoading] = useState(false);
    const [searchOpen, setSearchOpen] = useState(false);
    const [mobileSearchOpen, setMobileSearchOpen] = useState(false);
    const [supportUnread, setSupportUnread] = useState(0);
    const [activeTorrentCount, setActiveTorrentCount] = useState(0);
    const searchBoxRef = useRef(null);
    const searchInputRef = useRef(null);
    const mobileSearchBtnRef = useRef(null);
    const catBoxRef = useRef(null);
    const notifBoxRef = useRef(null);
    const downloadListBoxRef = useRef(null);
    const profileBoxRef = useRef(null);

    useEffect(() => {
        api.get('/media')
            .then((res) => {
                const list = Array.isArray(res.data) ? res.data : [];
                const top = [...list]
                    .sort((a, b) => Number(b.imdb_rating || 0) - Number(a.imdb_rating || 0))
                    .slice(0, 3);
                setRecommended(top);
            })
            .catch(() => { });
    }, []);

    const location = useLocation();
    const navigate = useNavigate();

    const [openSections, setOpenSections] = useState(() => {
        const initial = {};
        for (const section of NAV_SECTIONS) {
            if (section.collapsible && section.items.some((item) => isNavItemActive(location.pathname, item))) {
                initial[section.id] = true;
            }
        }
        return initial;
    });

    useEffect(() => {
        const activeSection = NAV_SECTIONS.find(
            (section) => section.collapsible && section.items.some((item) => isNavItemActive(location.pathname, item)),
        );
        if (activeSection) {
            setOpenSections((prev) => (prev[activeSection.id] ? prev : { ...prev, [activeSection.id]: true }));
        }
    }, [location.pathname]);

    const toggleSection = (sectionId) => {
        setOpenSections((prev) => ({ ...prev, [sectionId]: !prev[sectionId] }));
    };

    const categoryLabel =
        categoryFilter === 'movie'
            ? 'Filmler'
            : categoryFilter === 'series'
                ? 'Diziler'
                : categoryFilter === 'documentary'
                    ? 'Belgeseller'
                    : 'Tümü';

    const handleSearchChange = (e) => {
        const val = e.target.value;
        setSearchQuery(val);
        setSearchOpen(Boolean(val.trim()));
    };

    useEffect(() => {
        setSearchOpen(false);
    }, [location.pathname]);

    const refreshSupportUnread = useCallback(async () => {
        if (!user) {
            setSupportUnread(0);
            return;
        }
        try {
            const res = await api.get('/support/unread-count');
            setSupportUnread(Number(res.count || 0));
        } catch {
            // ignore transient polling errors
        }
    }, [user]);

    useEffect(() => {
        refreshSupportUnread();
    }, [refreshSupportUnread, location.pathname]);

    usePolling(refreshSupportUnread, 15000, Boolean(user));

    const refreshActiveTorrentCount = useCallback(async () => {
        if (!user || !torrentEnabled) {
            setActiveTorrentCount(0);
            return;
        }
        try {
            const res = await api.get('/torrents/active-count');
            setActiveTorrentCount(Number(res.count || 0));
        } catch {
            try {
                const res = await api.get('/torrents/my');
                const list = Array.isArray(res.torrents) ? res.torrents : [];
                setActiveTorrentCount(list.filter((t) => t.status === 'queued' || t.status === 'downloading').length);
            } catch {
                // ignore transient polling errors
            }
        }
    }, [user, torrentEnabled]);

    useEffect(() => {
        refreshActiveTorrentCount();
    }, [refreshActiveTorrentCount, location.pathname]);

    useEffect(() => {
        const handleChanged = () => refreshActiveTorrentCount();
        const handleCount = (e) => {
            if (typeof e?.detail === 'number') {
                setActiveTorrentCount(e.detail);
            }
        };
        window.addEventListener('tsi:torrents-changed', handleChanged);
        window.addEventListener('tsi:torrents-count', handleCount);
        return () => {
            window.removeEventListener('tsi:torrents-changed', handleChanged);
            window.removeEventListener('tsi:torrents-count', handleCount);
        };
    }, [refreshActiveTorrentCount]);

    usePolling(refreshActiveTorrentCount, 15000, Boolean(user && torrentEnabled));

    const refreshInbox = useCallback(async () => {
        if (!user?.id) {
            setInbox({ data: [], unread_count: 0, total_count: 0 });
            return;
        }
        try {
            setInbox(await api.get('/notifications?filter=unread'));
        } catch {
            // Keep the last successful refresh visible.
        }
    }, [user?.id]);

    useEffect(() => {
        refreshInbox();
    }, [refreshInbox]);

    useEffect(() => {
        const onUpdated = () => refreshInbox();
        window.addEventListener('notifications:updated', onUpdated);
        return () => window.removeEventListener('notifications:updated', onUpdated);
    }, [refreshInbox]);

    usePolling(refreshInbox, 15000, Boolean(user) && !notifOpen);

    const closeNotifDropdown = useCallback(() => {
        setNotifOpen(false);
        refreshInbox();
    }, [refreshInbox]);

    const openNotifDropdown = useCallback(() => {
        setCatMenuOpen(false);
        setProfileMenuOpen(false);
        setDownloadListOpen(false);
        setNotifOpen(true);
        refreshInbox();
    }, [refreshInbox]);

    const handleQuickDownload = async () => {
        if (downloadListDownloading || downloadListItems.length === 0) return;

        const canZip = downloadListSummary.can_zip_download !== false;
        const fileCountExceeded =
            downloadListSummary.max_zip_file_count !== null &&
            downloadListSummary.max_zip_file_count !== undefined &&
            downloadListSummary.total_files > downloadListSummary.max_zip_file_count;
        const sizeExceeded =
            downloadListSummary.max_zip_size_mb !== null &&
            downloadListSummary.max_zip_size_mb !== undefined &&
            downloadListSummary.total_bytes > downloadListSummary.max_zip_size_mb * 1024 * 1024;

        if (!canZip) {
            notify(downloadListSummary.zip_denial_message || 'Mevcut paketinizde toplu ZIP indirme yetkisi bulunmuyor.', 'error');
            return;
        }
        if (fileCountExceeded) {
            notify(`Toplu ZIP paketi en fazla ${downloadListSummary.max_zip_file_count} dosya içerebilir.`, 'error');
            return;
        }
        if (sizeExceeded) {
            notify(`Toplu ZIP paketi en fazla ${downloadListSummary.max_zip_size_mb} MB olabilir.`, 'error');
            return;
        }
        if (downloadListSummary.has_sufficient_quota === false) {
            notify('İndirme kotanız yetersiz.', 'error');
            return;
        }

        setDownloadListDownloading(true);
        try {
            const res = await checkoutDownloadList();
            setDownloadListOpen(false);
            notify(`${res.archive_name || 'ZIP paketi'} indiriliyor...`);
            if (res.download_url) {
                const a = document.createElement('a');
                a.href = res.download_url;
                a.download = res.archive_name || 'TSI_Indirme_Listesi.zip';
                document.body.appendChild(a);
                a.click();
                a.remove();
            }
        } catch (error) {
            notify(error.message || 'ZIP indirme başlatılamadı.', 'error');
        } finally {
            setDownloadListDownloading(false);
        }
    };

    const readNotification = async (id = null) => {
        try {
            await api.post(id ? '/notifications/' + id + '/read' : '/notifications/read-all');
            await refreshInbox();
        } catch {
            // The destination stays available if marking the notification fails.
        }
    };

    useEffect(() => {
        const onClickOutside = (e) => {
            if (
                searchBoxRef.current &&
                !searchBoxRef.current.contains(e.target) &&
                !mobileSearchBtnRef.current?.contains(e.target)
            ) {
                setSearchOpen(false);
                setMobileSearchOpen(false);
            }
            if (catMenuOpen && catBoxRef.current && !catBoxRef.current.contains(e.target)) {
                setCatMenuOpen(false);
            }
            if (notifOpen && notifBoxRef.current && !notifBoxRef.current.contains(e.target)) {
                closeNotifDropdown();
            }
            if (downloadListOpen && downloadListBoxRef.current && !downloadListBoxRef.current.contains(e.target)) {
                setDownloadListOpen(false);
            }
            if (profileMenuOpen && profileBoxRef.current && !profileBoxRef.current.contains(e.target)) {
                setProfileMenuOpen(false);
            }
        };
        const onKeyDown = (e) => {
            if (e.key === 'Escape') {
                setSearchOpen(false);
                setMobileSearchOpen(false);
                if (catMenuOpen) setCatMenuOpen(false);
                if (notifOpen) closeNotifDropdown();
                if (downloadListOpen) setDownloadListOpen(false);
                if (profileMenuOpen) setProfileMenuOpen(false);
            }
        };
        document.addEventListener('mousedown', onClickOutside);
        document.addEventListener('keydown', onKeyDown);
        return () => {
            document.removeEventListener('mousedown', onClickOutside);
            document.removeEventListener('keydown', onKeyDown);
        };
    }, [catMenuOpen, notifOpen, closeNotifDropdown, downloadListOpen, profileMenuOpen]);

    useEffect(() => {
        const q = searchQuery.trim();
        if (!q) {
            setSearchResults([]);
            setSearchLoading(false);
            return;
        }

        let active = true;
        setSearchLoading(true);
        const timer = setTimeout(() => {
            const params = new URLSearchParams({ status: 'published', search: q });
            api.get(`/media?${params.toString()}`)
                .then((res) => {
                    if (active) setSearchResults(Array.isArray(res.data) ? res.data : []);
                })
                .catch(() => {
                    if (active) setSearchResults([]);
                })
                .finally(() => {
                    if (active) setSearchLoading(false);
                });
        }, 250);

        return () => {
            active = false;
            clearTimeout(timer);
        };
    }, [searchQuery]);

    const sidebarContent = (
        <div className="bg-[#0e1518] flex flex-col gap-[26px] h-full items-start pt-[28px] pb-[24px] px-[24px] w-[260px] shrink-0 overflow-y-auto border-r border-[#2a343c]/40">
            <Link to="/" className="flex gap-[10px] items-center shrink-0 w-full" onClick={() => setMobileOpen(false)}>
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
                {hasBrandText && (
                    <div className="flex flex-col items-start whitespace-nowrap min-w-0">
                        {siteBrandName && (
                            <span className="font-bold leading-[22px] text-[#f9f8ff] text-[19px]">{siteBrandName}</span>
                        )}
                        {siteBrandTagline && (
                            <span className="font-medium leading-[13px] text-[#959ca3] text-[10px]">{siteBrandTagline}</span>
                        )}
                    </div>
                )}
            </Link>

            <nav className="flex flex-col gap-[12px] w-full">
                {NAV_SECTIONS.filter((section) => !section.requiresAuth || user).map((section) => {
                    const visibleItems = section.items.filter((item) => {
                        if (isHomeOnlyGuest && item.to !== '/') {
                            return false;
                        }
                        if (item.requiresTorrent && !torrentEnabled) return false;
                        return !item.requiresAuth || user;
                    });
                    if (visibleItems.length === 0) return null;
                    const isCollapsible = Boolean(section.collapsible);
                    const isOpen = !isCollapsible || Boolean(openSections[section.id]);
                    const hasActiveChild = visibleItems.some((item) => isNavItemActive(location.pathname, item));
                    const sectionBadge = section.id === 'support-help'
                        ? supportUnread
                        : section.id === 'library'
                            ? activeTorrentCount
                            : 0;

                    return (
                    <div key={section.id} className="flex flex-col gap-[4px] w-full">
                        {isCollapsible ? (
                            <button
                                type="button"
                                onClick={() => toggleSection(section.id)}
                                aria-expanded={isOpen}
                                className={`flex items-center justify-between px-[12px] py-[6px] rounded-[8px] w-[212px] transition-colors ${
                                    hasActiveChild
                                        ? 'text-[#f9f8ff] bg-[#161e24]/70'
                                        : 'text-[#959ca3]/75 hover:bg-[#161e24] hover:text-[#f9f8ff]'
                                }`}
                            >
                                <span className="text-[11px] font-semibold uppercase tracking-wider">
                                    {section.label}
                                </span>
                                <span className="flex items-center gap-[6px]">
                                    {!isOpen && sectionBadge > 0 && (
                                        <span className="bg-[#f5c518] text-[#0e1518] text-[10px] font-bold px-1.5 py-0.5 rounded-full leading-none">
                                            {sectionBadge}
                                        </span>
                                    )}
                                    <ChevronDown
                                        className={`size-[14px] shrink-0 transition-transform duration-200 ${isOpen ? 'rotate-180' : ''}`}
                                    />
                                </span>
                            </button>
                        ) : (
                            <span className="px-[12px] mb-[2px] text-[10px] font-semibold uppercase tracking-wider text-[#959ca3]/60">
                                {section.label}
                            </span>
                        )}
                        {isOpen && visibleItems.map((item) => {
                            const Icon = item.icon;
                            return (
                                <NavLink
                                    key={item.to}
                                    to={item.to}
                                    end={item.end}
                                    onClick={() => setMobileOpen(false)}
                                    className={({ isActive }) =>
                                        `flex gap-[14px] h-[38px] items-center px-[12px] rounded-[10px] w-[212px] transition-colors ${isActive
                                            ? 'bg-[#1a2329] text-[#f9f8ff] font-semibold'
                                            : 'text-[#959ca3] hover:bg-[#161e24] hover:text-[#f9f8ff] font-medium'
                                        }`
                                    }
                                >
                                    {({ isActive }) => (
                                        <>
                                            <Icon
                                                className={`size-[18px] shrink-0 ${isActive ? 'text-[#f5c518]' : 'text-[#959ca3]'
                                                    }`}
                                            />
                                            <span className="text-[14px] whitespace-nowrap">{item.label}</span>
                                            {item.to === '/support' && supportUnread > 0 && (
                                                <span className="ml-auto bg-[#f5c518] text-[#0e1518] text-[10px] font-bold px-1.5 py-0.5 rounded-full leading-none">
                                                    {supportUnread}
                                                </span>
                                            )}
                                            {item.to === '/my-torrents' && activeTorrentCount > 0 && (
                                                <span className="ml-auto bg-[#f5c518] text-[#0e1518] text-[10px] font-bold px-1.5 py-0.5 rounded-full leading-none">
                                                    {activeTorrentCount}
                                                </span>
                                            )}
                                        </>
                                    )}
                                </NavLink>
                            );
                        })}
                    </div>
                    );
                })}
                {isAdmin && (
                    <Link
                        to="/admin"
                        onClick={() => setMobileOpen(false)}
                        className="flex gap-[14px] h-[40px] items-center px-[12px] rounded-[10px] w-[212px] text-[#f5c518] bg-[#f5c518]/10 hover:bg-[#f5c518]/20 border border-[#f5c518]/25 font-semibold transition-colors"
                    >
                        <ShieldCheck className="size-[18px] shrink-0" />
                        <span className="text-[14px] whitespace-nowrap">Yönetim Paneli</span>
                    </Link>
                )}
                {!authLoading && !user && (
                    <div className="flex flex-col gap-[8px] pt-[8px] border-t border-[#2a343c]/50 w-[212px]">
                        <Link
                            to="/login"
                            onClick={() => setMobileOpen(false)}
                            className="flex gap-[10px] h-[40px] items-center justify-center px-[12px] rounded-[10px] w-full bg-[#1f2830] hover:bg-[#263038] text-[#f9f8ff] font-medium text-[14px] transition-colors"
                        >
                            <LogIn className="size-[16px] text-[#f5c518] shrink-0" />
                            <span>Giriş Yap</span>
                        </Link>
                        <Link
                            to="/register"
                            onClick={() => setMobileOpen(false)}
                            className="flex gap-[10px] h-[40px] items-center justify-center px-[12px] rounded-[10px] w-full bg-[#f5c518] hover:brightness-105 text-[#0e1518] font-bold text-[14px] transition-all"
                        >
                            <UserPlus className="size-[16px] shrink-0" />
                            <span>Kayıt Ol</span>
                        </Link>
                    </div>
                )}
            </nav>

            {!isHomeOnlyGuest && (
            <div className="flex flex-col gap-[12px] w-full">
                <p className="font-semibold text-[#959ca3] text-[14px]">Önerilenler</p>
                <div className="flex flex-col gap-[12px]">
                    {recommended.map((item) => (
                        <Link
                            key={item.id}
                            to={`/${item.type === 'series' ? 'series' : 'movie'}/${item.slug}`}
                            onClick={() => setMobileOpen(false)}
                            className="group relative h-[108px] w-[212px] rounded-[14px] overflow-hidden shrink-0 border border-[#2a343c]/50 hover:border-[#f5c518]/50 transition-colors"
                        >
                            <img
                                src={posterThumbUrl(item.backdrop_url || item.poster_url) || '/assets/images/56ca3981c8fc24a9.png'}
                                alt={item.title}
                                className="absolute inset-0 size-full object-cover transition-transform duration-300 group-hover:scale-105"
                            />
                            <div className="absolute inset-0 bg-gradient-to-b from-[#0d141a66] via-[#0d141a99] to-[#0d141ae6]" />
                            <p className="absolute left-[12px] top-[10px] right-[12px] font-semibold text-[#f9f8ff] group-hover:text-[#f5c518] text-[12px] truncate transition-colors">
                                {item.title}
                            </p>
                            {item.primary_format && (
                                <div className="absolute left-[12px] bottom-[12px] bg-[#0d141ac7] backdrop-blur-sm border border-[#ffffff26] px-[8px] py-[3px] rounded-[8px]">
                                    <span className="font-medium text-[#f9f8ff] text-[10px] whitespace-nowrap">
                                        {item.primary_format}
                                    </span>
                                </div>
                            )}
                            {item.imdb_rating && (
                                <span className="absolute right-[12px] bottom-[14px] font-semibold text-[#f5c518] text-[11px]">
                                    ★ {Number(item.imdb_rating).toFixed(1)}
                                </span>
                            )}
                        </Link>
                    ))}
                </div>
            </div>
            )}

            {socialChannels.length > 0 && (
                <div className="mt-auto pt-4 border-t border-[#2a343c]/50 w-full flex flex-col gap-2.5">
                    <p className="text-[11px] font-semibold uppercase tracking-wider text-[#959ca3]/75">
                        Sosyal Kanallar
                    </p>
                    <div className="flex flex-wrap items-center gap-2">
                        {socialChannels.map((channel, index) => {
                            const meta = getSocialPlatformMeta(channel.platform);
                            const title = channel.label || meta.name;
                            return (
                                <a
                                    key={channel.id || `${channel.platform}-${index}`}
                                    href={channel.url}
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    title={title}
                                    aria-label={title}
                                    className={`size-9 rounded-[10px] bg-[#161e24] border border-[#2a343c] text-[#959ca3] flex items-center justify-center transition-colors ${meta.hoverClass}`}
                                >
                                    <SocialPlatformIcon platform={channel.platform} className="size-4" />
                                </a>
                            );
                        })}
                    </div>
                </div>
            )}
        </div>
    );

    return (
        <div className="min-h-screen bg-[#0e1518] text-[#f9f8ff] flex">
            {/* Desktop Sidebar */}
            <aside className="hidden lg:block sticky top-0 h-screen">
                {sidebarContent}
            </aside>

            {/* Mobile Drawer */}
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

            {/* Main Content */}
            <main className="flex-1 min-w-0 w-full overflow-x-clip flex flex-col gap-4 lg:gap-5 px-3.5 sm:px-[16px] lg:pl-[20px] lg:pr-[32px] py-4 lg:py-5">
                {/* TopBar */}
                <header className="flex flex-wrap md:flex-nowrap gap-1.5 sm:gap-2 md:gap-[16px] min-h-[42px] md:min-h-[46px] items-center w-full relative z-30">
                    <button
                        onClick={() => setMobileOpen(true)}
                        aria-label="Menüyü Aç"
                        className="lg:hidden bg-[#1f2830] size-[40px] sm:size-[42px] md:size-[46px] rounded-[12px] md:rounded-[14px] flex items-center justify-center shrink-0"
                    >
                        <Menu className="size-5 text-[#f9f8ff]" />
                    </button>

                    <Link to="/" className="lg:hidden min-w-0 flex-1 md:flex-none flex items-center justify-start overflow-hidden" aria-label="Ana Sayfa">
                        <img
                            src={siteLogo}
                            alt={siteBrandName || 'Site Logosu'}
                            style={{
                                height: `${Math.min(siteLogoHeight, 36)}px`,
                                width: 'auto',
                            }}
                            className="object-contain object-left max-w-[125px] sm:max-w-[150px] w-auto"
                        />
                    </Link>

                    {/* Category Dropdown (desktop/tablet; mobile uses sidebar navigation) */}
                    <div ref={catBoxRef} className="hidden md:block relative shrink-0">
                        <button
                            onClick={() => {
                                setProfileMenuOpen(false);
                                setDownloadListOpen(false);
                                if (notifOpen) closeNotifDropdown();
                                setCatMenuOpen((v) => !v);
                            }}
                            className="bg-[#1f2830] flex gap-[16px] items-center px-[18px] h-[46px] rounded-[14px] hover:bg-[#263038] transition-colors cursor-pointer"
                        >
                            <span className="font-medium text-[#f9f8ff] text-[13px] md:text-[14px] whitespace-nowrap">
                                {categoryLabel}
                            </span>
                            <img src="/assets/images/6770fa641923b6e7.svg" alt="" className="size-[13px] md:size-[14px]" />
                        </button>
                        {catMenuOpen && (
                            <div className="absolute left-0 mt-2 w-40 bg-[#1f2830] border border-[#2a343c] rounded-[14px] py-1.5 shadow-xl z-40">
                                {[
                                    { value: 'all', label: 'Tümü' },
                                    { value: 'movie', label: 'Filmler' },
                                    { value: 'series', label: 'Diziler' },
                                    { value: 'documentary', label: 'Belgeseller' },
                                ].map((opt) => (
                                    <button
                                        key={opt.value}
                                        onClick={() => {
                                            setCategoryFilter(opt.value);
                                            setCatMenuOpen(false);
                                            if (opt.value === 'movie') navigate('/movies');
                                            else if (opt.value === 'series') navigate('/series');
                                            else if (opt.value === 'documentary') navigate('/documentaries');
                                            else navigate('/');
                                        }}
                                        className={`w-full text-left px-4 py-2 text-[13px] hover:bg-[#263038] transition-colors ${categoryFilter === opt.value
                                                ? 'text-[#f5c518] font-semibold'
                                                : 'text-[#f9f8ff]'
                                            }`}
                                    >
                                        {opt.label}
                                    </button>
                                ))}
                            </div>
                        )}
                    </div>

                    {/* Search Input */}
                    {!isHomeOnlyGuest && (
                    <>
                    <div
                        ref={searchBoxRef}
                        onBlur={(e) => {
                            if (
                                !e.currentTarget.contains(e.relatedTarget) &&
                                !mobileSearchBtnRef.current?.contains(e.relatedTarget)
                            ) {
                                setSearchOpen(false);
                                setMobileSearchOpen(false);
                            }
                        }}
                        className={`relative order-last md:order-none w-full md:w-auto md:flex-1 min-w-0 ${mobileSearchOpen ? 'block' : 'hidden md:block'}`}
                    >
                        <div className="bg-[#1f2830] flex gap-[12px] items-center min-w-0 px-3.5 md:px-[18px] h-[42px] md:h-[46px] rounded-[14px] border border-transparent focus-within:border-[#f5c518]/40 transition-colors">
                            <img src="/assets/images/dfdcd832d4f2ea0a.svg" alt="" className="size-[18px] shrink-0" />
                            <input
                                ref={searchInputRef}
                                type="text"
                                value={searchQuery}
                                onChange={handleSearchChange}
                                onFocus={() => {
                                    if (searchQuery.trim()) setSearchOpen(true);
                                }}
                                onKeyDown={(e) => {
                                    if (e.key === 'Enter' && searchResults.length > 0) {
                                        const first = searchResults[0];
                                        setSearchOpen(false);
                                        setMobileSearchOpen(false);
                                        navigate(`/${first.type === 'series' ? 'series' : 'movie'}/${first.slug}`);
                                    }
                                }}
                                placeholder="Başlık veya IMDb ID ara..."
                                className="flex-1 min-w-0 bg-transparent text-[14px] text-[#f9f8ff] placeholder-[#959ca3] outline-none"
                            />
                            {searchQuery && (
                                <button
                                    onClick={() => {
                                        setSearchQuery('');
                                        setSearchResults([]);
                                        setSearchOpen(false);
                                    }}
                                    className="text-[#959ca3] hover:text-[#f9f8ff] text-xs cursor-pointer"
                                >
                                    Temizle
                                </button>
                            )}
                        </div>

                        {searchOpen && searchQuery.trim() && (
                            <div className="absolute left-0 right-0 mt-2 bg-[#161e24] border border-[#2a343c] rounded-[14px] shadow-2xl overflow-hidden z-50">
                                {searchLoading ? (
                                    <div className="px-4 py-4 text-[13px] text-[#959ca3]">Aranıyor...</div>
                                ) : searchResults.length === 0 ? (
                                    <div className="px-4 py-4 text-[13px] text-[#959ca3]">Sonuç bulunamadı.</div>
                                ) : (
                                    <div className="max-h-[380px] overflow-y-auto divide-y divide-[#2a343c]/50">
                                        {searchResults.map((item) => (
                                            <Link
                                                key={item.id}
                                                to={`/${item.type === 'series' ? 'series' : 'movie'}/${item.slug}`}
                                                onClick={() => {
                                                    setSearchOpen(false);
                                                    setMobileSearchOpen(false);
                                                }}
                                                className="flex items-center gap-3 px-3.5 py-2.5 hover:bg-[#1f2830] transition-colors"
                                            >
                                                <img
                                                    src={posterThumbUrl(item.poster_url || item.backdrop_url) || '/assets/images/56ca3981c8fc24a9.png'}
                                                    alt={item.title}
                                                    className="w-[36px] h-[52px] rounded-[6px] object-cover shrink-0 bg-[#0e1518]"
                                                />
                                                <div className="min-w-0 flex-1">
                                                    <p className="text-[13px] font-semibold text-[#f9f8ff] truncate">
                                                        {item.title}
                                                    </p>
                                                    <p className="text-[11px] text-[#959ca3] truncate mt-0.5">
                                                        {item.type === 'series' ? 'Dizi' : item.type === 'documentary' ? 'Belgesel' : 'Film'}
                                                        {item.release_year ? ` • ${item.release_year}` : ''}
                                                        {item.imdb_id ? ` • ${item.imdb_id}` : ''}
                                                    </p>
                                                </div>
                                                {item.imdb_rating && (
                                                    <span className="text-[11px] font-semibold text-[#f5c518] shrink-0">
                                                        ★ {Number(item.imdb_rating).toFixed(1)}
                                                    </span>
                                                )}
                                            </Link>
                                        ))}
                                    </div>
                                )}
                            </div>
                        )}
                    </div>

                    <button
                        ref={mobileSearchBtnRef}
                        type="button"
                        onClick={() => {
                            if (mobileSearchOpen) {
                                setMobileSearchOpen(false);
                                setSearchOpen(false);
                            } else {
                                setMobileSearchOpen(true);
                                setTimeout(() => searchInputRef.current?.focus(), 0);
                            }
                        }}
                        aria-label="Ara"
                        aria-expanded={mobileSearchOpen}
                        className="md:hidden bg-[#1f2830] hover:bg-[#263038] flex items-center justify-center rounded-[12px] size-[40px] sm:size-[42px] cursor-pointer shrink-0"
                    >
                        <img src="/assets/images/dfdcd832d4f2ea0a.svg" alt="" className="size-[18px]" />
                    </button>
                    </>
                    )}

                    {user && (
                        <div ref={downloadListBoxRef} className="static sm:relative shrink-0">
                            <button
                                type="button"
                                onClick={() => {
                                    if (downloadListOpen) {
                                        setDownloadListOpen(false);
                                    } else {
                                        setCatMenuOpen(false);
                                        setProfileMenuOpen(false);
                                        if (notifOpen) closeNotifDropdown();
                                        setDownloadListOpen(true);
                                    }
                                }}
                                aria-label="İndirme Listesi"
                                title="İndirme Listesi"
                                aria-expanded={downloadListOpen}
                                className="bg-[#1f2830] hover:bg-[#263038] flex items-center justify-center rounded-[12px] md:rounded-[14px] size-[40px] sm:size-[42px] md:size-[46px] cursor-pointer relative"
                            >
                                <FolderArchive className="size-[18px] text-[#f9f8ff]" />
                                {downloadListSummary?.total_items > 0 && (
                                    <span className="absolute -top-1 -right-1 min-w-[18px] h-[18px] px-1 rounded-full bg-[#f5c518] text-[#0e1518] text-[10px] font-extrabold flex items-center justify-center">
                                        {downloadListSummary.total_items}
                                    </span>
                                )}
                            </button>
                            {downloadListOpen && (
                                <div className="absolute left-0 right-0 top-[50px] sm:top-auto sm:left-auto sm:right-0 sm:mt-2 w-full sm:w-80 bg-[#161e24] border border-[#2a343c] rounded-[16px] p-4 shadow-2xl z-40">
                                    <div className="flex justify-between items-center gap-2 mb-2">
                                        <p className="font-semibold text-[13px] text-[#f9f8ff]">İndirme Listem</p>
                                        {downloadListItems.length > 0 && (
                                            <button
                                                type="button"
                                                onClick={() => clearDownloadList()}
                                                className="text-[11px] text-[#959ca3] hover:text-red-400 cursor-pointer transition-colors"
                                            >
                                                Listeyi Temizle
                                            </button>
                                        )}
                                    </div>
                                    <div className="flex flex-col gap-2 max-h-72 overflow-y-auto text-[12px] text-[#959ca3]">
                                        {downloadListItems.length === 0 && <p>İndirme listenizde henüz öğe yok.</p>}
                                        {downloadListItems.map((item) => (
                                            <div
                                                key={item.id}
                                                className="bg-[#1f2830] p-2.5 rounded-[10px] flex items-center justify-between gap-2"
                                            >
                                                <Link
                                                    to={`/${item.media_type === 'series' ? 'series' : 'movie'}/${item.media_slug}`}
                                                    onClick={() => setDownloadListOpen(false)}
                                                    className="min-w-0 flex-1 group"
                                                >
                                                    <div className="flex items-center gap-1.5 min-w-0">
                                                        <span className="bg-[#263038] px-1.5 py-0.5 rounded-[6px] font-bold text-[#f5c518] text-[10px] shrink-0">
                                                            {item.item_type === 'season'
                                                                ? `S${item.season_number}`
                                                                : item.episode_code || (item.media_type === 'series' ? 'Bölüm' : 'Film')}
                                                        </span>
                                                        <span className="text-[#f9f8ff] group-hover:text-[#f5c518] font-medium truncate transition-colors">
                                                            {item.media_title}
                                                        </span>
                                                    </div>
                                                    <span className="block text-[11px] text-[#959ca3] truncate mt-0.5">
                                                        {item.audio_count} ses • {item.total_size_text}
                                                    </span>
                                                </Link>
                                                <button
                                                    type="button"
                                                    aria-label="Listeden kaldır"
                                                    disabled={downloadListRemovingId === item.id}
                                                    onClick={async () => {
                                                        setDownloadListRemovingId(item.id);
                                                        await removeDownloadListItem(item.id);
                                                        setDownloadListRemovingId(null);
                                                    }}
                                                    className="p-1.5 rounded-[8px] text-[#959ca3] hover:text-red-400 hover:bg-[#263038] cursor-pointer transition-colors disabled:opacity-50 shrink-0"
                                                >
                                                    {downloadListRemovingId === item.id ? (
                                                        <Loader2 className="size-3.5 animate-spin" />
                                                    ) : (
                                                        <Trash2 className="size-3.5" />
                                                    )}
                                                </button>
                                            </div>
                                        ))}
                                    </div>
                                    {downloadListItems.length > 0 && (
                                        <div className="mt-3 pt-2.5 border-t border-[#2a343c] flex flex-col gap-2">
                                            <div className="flex items-center justify-between text-[11px] text-[#959ca3]">
                                                <span>
                                                    {downloadListSummary.total_files} dosya • {downloadListSummary.total_size_text}
                                                </span>
                                                {downloadListSummary.required_quota > 0 && (
                                                    <span>
                                                        Kota: <strong className="text-[#f9f8ff]">{downloadListSummary.required_quota}</strong>
                                                    </span>
                                                )}
                                            </div>
                                            <button
                                                type="button"
                                                onClick={handleQuickDownload}
                                                disabled={downloadListDownloading}
                                                className="w-full py-2 px-3 rounded-[10px] bg-[#f5c518] text-[#0e1518] font-bold text-[12px] inline-flex items-center justify-center gap-1.5 hover:brightness-105 transition cursor-pointer disabled:opacity-60"
                                            >
                                                {downloadListDownloading ? (
                                                    <Loader2 className="size-3.5 animate-spin" />
                                                ) : (
                                                    <Download className="size-3.5" />
                                                )}
                                                {downloadListDownloading ? 'Hazırlanıyor...' : 'Hızlı İndir (ZIP)'}
                                            </button>
                                        </div>
                                    )}
                                    <div className="mt-3 pt-2.5 border-t border-[#2a343c] flex items-center justify-between gap-2">
                                        <Link
                                            to="/download-list"
                                            onClick={() => setDownloadListOpen(false)}
                                            className="text-[12px] font-medium text-[#f5c518] hover:underline"
                                        >
                                            İndirme Listesine Git →
                                        </Link>
                                        {downloadListSummary?.total_items > 0 && (
                                            <span className="text-[11px] text-[#959ca3]">
                                                {downloadListSummary.total_items} içerik
                                            </span>
                                        )}
                                    </div>
                                </div>
                            )}
                        </div>
                    )}

                    {user && (
                        <div ref={notifBoxRef} className="static sm:relative shrink-0">
                            <button
                                onClick={() => {
                                    if (notifOpen) {
                                        closeNotifDropdown();
                                    } else {
                                        openNotifDropdown();
                                    }
                                }}
                                aria-label={inbox.unread_count ? 'Bildirimler, ' + inbox.unread_count + ' okunmamış' : 'Bildirimler'}
                                aria-expanded={notifOpen}
                                className="bg-[#1f2830] hover:bg-[#263038] flex items-center justify-center rounded-[12px] md:rounded-[14px] size-[40px] sm:size-[42px] md:size-[46px] cursor-pointer relative"
                            >
                                <img src="/assets/images/e94229b96cb30cd3.svg" alt="" className="size-[18px]" />
                                {inbox.unread_count > 0 && <span className="absolute top-2.5 right-2.5 size-2 rounded-full bg-[#f5c518]" />}
                            </button>
                            {notifOpen && (
                                <div className="absolute left-0 right-0 top-[50px] sm:top-auto sm:left-auto sm:right-0 sm:mt-2 w-full sm:w-80 bg-[#161e24] border border-[#2a343c] rounded-[16px] p-4 shadow-2xl z-40">
                                    <div className="flex justify-between items-center gap-2 mb-2">
                                        <p className="font-semibold text-[13px] text-[#f9f8ff]">Bildirimler</p>
                                        {inbox.unread_count > 0 && (
                                            <button onClick={() => readNotification()} className="text-[11px] text-[#f5c518] cursor-pointer">
                                                Tümünü okundu işaretle
                                            </button>
                                        )}
                                    </div>
                                    <div className="flex flex-col gap-2 max-h-72 overflow-y-auto text-[12px] text-[#959ca3]">
                                        {inbox.data.length === 0 && <p>Okunmamış bildiriminiz yok.</p>}
                                        {inbox.data.map((item) => {
                                            const data = item.data || {};
                                            const url = typeof data.url === 'string' && data.url.trim() ? data.url : null;
                                            const expired = data.expires_at && Date.parse(data.expires_at) <= Date.now();
                                            const open = () => {
                                                if (!item.read_at) readNotification(item.id);
                                                closeNotifDropdown();
                                            };
                                            const content = (
                                                <>
                                                    <span className={item.read_at ? 'text-[#f9f8ff]' : 'text-[#f5c518] font-semibold'}>{data.title}</span>
                                                    <span className="block break-words [overflow-wrap:anywhere] mt-0.5">{data.message}</span>
                                                </>
                                            );
                                            const itemClass = 'block bg-[#1f2830] p-2.5 rounded-[10px]';
                                            if (expired) {
                                                return <button type="button" key={item.id} onClick={() => readNotification(item.id)} className={itemClass + ' text-left'}>{content}<span>Paketin süresi doldu.</span></button>;
                                            }
                                            if (!url) {
                                                return <button type="button" key={item.id} className={itemClass + ' w-full text-left cursor-pointer hover:bg-[#263038] transition-colors'} onClick={open}>{content}</button>;
                                            }
                                            const handleApiNotification = () => {
                                                open();
                                                window.location.assign(url);
                                            };

                                            return url.startsWith('/api/')
                                                ? <button type="button" key={item.id} className={itemClass + ' w-full text-left cursor-pointer hover:bg-[#263038] transition-colors'} onClick={handleApiNotification}>{content}</button>
                                                : <Link key={item.id} className={itemClass} to={url} onClick={open}>{content}</Link>;
                                        })}
                                    </div>
                                    <div className="mt-3 pt-2.5 border-t border-[#2a343c] flex items-center justify-between gap-2">
                                        <Link
                                            to="/notifications"
                                            onClick={closeNotifDropdown}
                                            className="text-[12px] font-medium text-[#f5c518] hover:underline"
                                        >
                                            Tüm Bildirimleri Gör →
                                        </Link>
                                        {Number(inbox.total_count ?? inbox.data.length) > 0 && (
                                            <span className="text-[11px] text-[#959ca3]">
                                                {inbox.total_count ?? inbox.data.length} bildirim
                                            </span>
                                        )}
                                    </div>
                                </div>
                            )}
                        </div>
                    )}

                    {/* Profile Pill or Auth Buttons */}
                    {user ? (
                        <div ref={profileBoxRef} className="relative shrink-0">
                            <button
                                onClick={() => {
                                    setCatMenuOpen(false);
                                    setDownloadListOpen(false);
                                    if (notifOpen) closeNotifDropdown();
                                    setProfileMenuOpen((v) => !v);
                                }}
                                className="bg-[#1f2830] hover:bg-[#263038] flex gap-1.5 sm:gap-[10px] items-center pl-1 sm:pl-[8px] pr-2 sm:pr-[14px] h-[40px] sm:h-auto sm:py-[6px] rounded-[24px] transition-colors cursor-pointer"
                            >
                                <img
                                    src={user.avatar_url || '/assets/images/d504ae5316acbd04.png'}
                                    alt={user.name}
                                    className="size-[30px] sm:size-[34px] rounded-full object-cover shrink-0"
                                />
                                <div className="hidden sm:flex flex-col items-start whitespace-nowrap">
                                    <span className="font-semibold text-[#f9f8ff] text-[13px] leading-tight">
                                        {user.name}
                                    </span>
                                    {user.role === 'admin' ? (
                                        <span className="font-medium text-[#f5c518] text-[11px] leading-tight">
                                            Yönetici (Admin)
                                        </span>
                                    ) : user.vip_plan_ref?.member_badge?.enabled ? (
                                        <VipMemberBadge
                                            badge={user.vip_plan_ref.member_badge}
                                            fallbackText={user.vip_plan_ref?.name || user.vip_plan}
                                            size="sm"
                                            className="mt-0.5"
                                        />
                                    ) : (
                                        <span className="font-medium text-[#f5c518] text-[11px] leading-tight">
                                            {user.vip_plan}
                                        </span>
                                    )}
                                </div>
                                <img src="/assets/images/6770fa641923b6e7.svg" alt="" className="size-[12px] sm:size-[14px] shrink-0" />
                            </button>
                            {profileMenuOpen && (
                                <div className="absolute right-0 mt-2 w-52 max-w-[calc(100vw-28px)] bg-[#161e24] border border-[#2a343c] rounded-[16px] py-2 shadow-2xl z-40">
                                    <Link
                                        to="/profil"
                                        onClick={() => setProfileMenuOpen(false)}
                                        className="block px-4 py-2 text-[13px] text-[#f9f8ff] hover:bg-[#1f2830]"
                                    >
                                        Profilim
                                    </Link>
                                    <Link
                                        to="/vip"
                                        onClick={() => setProfileMenuOpen(false)}
                                        className="block px-4 py-2 text-[13px] text-[#f5c518] hover:bg-[#1f2830]"
                                    >
                                        VIP Üyelik Yönetimi
                                    </Link>
                                    {isAdmin && (
                                        <Link
                                            to="/admin"
                                            onClick={() => setProfileMenuOpen(false)}
                                            className="block px-4 py-2 text-[13px] text-[#f9f8ff] hover:bg-[#1f2830] border-t border-[#2a343c] mt-1 pt-2"
                                        >
                                            Yönetim Paneli (Admin)
                                        </Link>
                                    )}
                                    <button
                                        onClick={async () => {
                                            setProfileMenuOpen(false);
                                            await logout();
                                            navigate('/');
                                        }}
                                        className="w-full text-left px-4 py-2 text-[13px] text-[#ef4444] hover:bg-[#1f2830] flex items-center gap-2 border-t border-[#2a343c] mt-1 pt-2 cursor-pointer"
                                    >
                                        <LogOut className="size-3.5" />
                                        Çıkış Yap
                                    </button>
                                </div>
                            )}
                        </div>
                    ) : authLoading ? (
                        <div className="h-[40px] sm:h-[42px] md:h-[46px] w-[104px] sm:w-[140px] rounded-[24px] bg-[#1f2830]/60 animate-pulse shrink-0" />
                    ) : (
                        <div className="flex items-center gap-1.5 md:gap-2 shrink-0">
                            <Link
                                to="/login"
                                className="bg-[#1f2830] hover:bg-[#263038] text-[#f9f8ff] font-medium text-[13px] px-2.5 sm:px-3 md:px-4 h-[40px] sm:h-[42px] md:h-[46px] rounded-[12px] md:rounded-[14px] flex items-center gap-1.5 transition-colors whitespace-nowrap"
                            >
                                <LogIn className="size-4 text-[#f5c518]" />
                                <span className="hidden sm:inline">Giriş Yap</span>
                            </Link>
                            <Link
                                to="/register"
                                className="bg-[#f5c518] hover:brightness-105 text-[#0e1518] font-bold text-[12px] md:text-[13px] px-2.5 sm:px-3 md:px-4 h-[40px] sm:h-[42px] md:h-[46px] rounded-[12px] md:rounded-[14px] flex items-center transition-all whitespace-nowrap"
                            >
                                Kayıt Ol
                            </Link>
                        </div>
                    )}
                </header>

                {blockTopNotices.length > 0 && (
                    <div className="mb-5 flex flex-col gap-2.5">
                        {blockTopNotices.map((notice) => (
                            <NoticeCard
                                key={notice.id}
                                notice={notice}
                                variant="block_top"
                                onDismiss={dismissNotice}
                            />
                        ))}
                    </div>
                )}

                {children}
            </main>

            <SiteNoticeOverlays
                fixedBottomNotices={fixedBottomNotices}
                floatingNotices={floatingNotices}
                activePopup={activePopup}
                onDismiss={dismissNotice}
            />
        </div>
    );
}
