import React, { useEffect, useRef, useState } from 'react';
import { Link } from 'react-router-dom';
import {
    CheckCircle2,
    AlertTriangle,
    Download,
    Upload,
    Loader2,
    RefreshCw,
    Copy,
    Terminal,
    Archive,
    LayoutPanelTop,
    FileAudio,
    Plus,
    X,
    RotateCcw,
    Trash2,
    Lock,
    EyeOff,
    Globe,
    SlidersHorizontal,
    Save,
    Sparkles,
    KeyRound,
    Share2,
    ExternalLink,
    Image as ImageIcon,
    Shield,
    Home,
    HardDrive,
    Megaphone,
    Mail,
    Send,
} from 'lucide-react';
import AdminLayout from './AdminLayout';
import AdminTwoFactorPolicyCard from '../../components/AdminTwoFactorPolicyCard';
import { api } from '../../lib/api';
import { useApp } from '../../context/AppContext';
import { useEscapeKey } from '../../hooks/useEscapeKey';
import { usePermission } from '../../hooks/usePermission';
import { DEFAULT_SEO_SETTINGS, formatSeoTitle, applySeoMeta } from '../../lib/seo';
import { SOCIAL_PLATFORMS, SocialPlatformIcon, getSocialPlatformMeta } from '../../components/SocialPlatformIcon';

const DEFAULT_AUDIO_EXTENSION_GROUPS = [
    {
        id: 'ses-uzantilari',
        name: 'Ses Uzantıları',
        extensions: ['ac3', 'eac3', 'ec3', 'dts', 'dtshd', 'thd', 'truehd', 'mka', 'mkv', 'mp4', 'm4a', 'aac', 'flac', 'mp3', 'wav', 'ogg', 'opus', 'mlp'],
        ffprobe_enabled: true,
        locked: true,
    },
    {
        id: 'altyazi-uzantilari',
        name: 'Altyazı Uzantıları',
        extensions: ['srt', 'ass', 'ssa', 'vtt'],
        ffprobe_enabled: false,
        locked: true,
    },
];

const SOURCE_LABELS = {
    local: 'Proje İçi (storage/app/bin)',
    system: 'Sistem PATH',
    missing: 'Kurulu Değil',
};

const SEO_TITLE_FIELDS = [
    {
        key: 'home',
        label: 'Ana Sayfa (Dashboard)',
        route: '/',
        hint: 'Kullanılabilir: {site_name}, {brand_title}',
    },
    {
        key: 'movies',
        label: 'Filmler',
        route: '/movies',
        hint: 'Kullanılabilir: {site_name}',
    },
    {
        key: 'series',
        label: 'Diziler',
        route: '/series',
        hint: 'Kullanılabilir: {site_name}',
    },
    {
        key: 'documentaries',
        label: 'Belgeseller',
        route: '/documentaries',
        hint: 'Kullanılabilir: {site_name}',
    },
    {
        key: 'coming_soon',
        label: 'Yakında Eklenecekler',
        route: '/coming-soon',
        hint: 'Kullanılabilir: {site_name}',
    },
    {
        key: 'comments',
        label: 'Son Yorumlar',
        route: '/comments',
        hint: 'Kullanılabilir: {site_name}',
    },
    {
        key: 'audio_requests',
        label: 'Ses İstekleri',
        route: '/audio-requests',
        hint: 'Kullanılabilir: {site_name}',
    },
    {
        key: 'vip',
        label: 'VIP Planlar',
        route: '/vip',
        hint: 'Kullanılabilir: {site_name}',
    },
    {
        key: 'media_detail',
        label: 'Film / Dizi Detay Sayfası',
        route: '/movie/{slug} • /series/{slug}',
        hint: 'Kullanılabilir: {title}, {year}, {site_name}',
    },
    {
        key: 'actor',
        label: 'Oyuncu Profili',
        route: '/actor/{name}',
        hint: 'Kullanılabilir: {actor}, {site_name}',
    },
    {
        key: 'not_found',
        label: '404 Sayfa Bulunamadı',
        route: 'Bilinmeyen rotalar',
        hint: 'Kullanılabilir: {site_name}',
    },
];

export default function AdminSettingsPage() {
    const { notify, siteLogo, customSiteLogo, setSiteLogo, siteFavicon, customSiteFavicon, setSiteFavicon, siteBrandName, siteBrandTagline, siteLogoHeight, setSiteBranding, siteVisibilityMode, setSiteVisibilityMode } = useApp();
    const { hasPermission } = usePermission();
    const canEditSettings = hasPermission('settings.edit');
    const canUseSystemTools = hasPermission('settings.system_tools');
    const canForcePasswordReset = hasPermission('users.edit') || canUseSystemTools;

    const [activeTab, setActiveTab] = useState('site');

    // Site Settings state
    const [carouselVersion, setCarouselVersion] = useState('v1');
    const [savingCarousel, setSavingCarousel] = useState(false);
    const [torrentEnabled, setTorrentEnabled] = useState(true);
    const [savingTorrentEnabled, setSavingTorrentEnabled] = useState(false);
    const [torrentForm, setTorrentForm] = useState({
        torrentio_base_url: 'https://torrentio.strem.fun',
        search_cache_hours: '6',
        retention_days: '3',
        max_concurrent_per_user: '2',
        allowed_video_extensions: 'mkv, mp4, avi, mov, m4v, wmv, ts, m2ts, webm, flv',
    });
    const [savingTorrentForm, setSavingTorrentForm] = useState(false);
    const [homeItemsLimit, setHomeItemsLimit] = useState('16');
    const [savingHomeLimit, setSavingHomeLimit] = useState(false);
    const [extensionGroups, setExtensionGroups] = useState(DEFAULT_AUDIO_EXTENSION_GROUPS);
    const [groupExtInputs, setGroupExtInputs] = useState({});
    const [savingExtensions, setSavingExtensions] = useState(false);
    const [uploadingLogo, setUploadingLogo] = useState(false);
    const [resettingLogo, setResettingLogo] = useState(false);
    const [uploadingFavicon, setUploadingFavicon] = useState(false);
    const [resettingFavicon, setResettingFavicon] = useState(false);
    const [brandNameInput, setBrandNameInput] = useState(siteBrandName);
    const [brandTaglineInput, setBrandTaglineInput] = useState(siteBrandTagline);
    const [logoHeightInput, setLogoHeightInput] = useState(siteLogoHeight);
    const [savingBranding, setSavingBranding] = useState(false);
    const logoInputRef = useRef(null);
    const faviconInputRef = useRef(null);

    // System Tools state
    const [status, setStatus] = useState(null);
    const [loadingStatus, setLoadingStatus] = useState(false);
    const [installing, setInstalling] = useState(false);
    const [installingSubtitleTools, setInstallingSubtitleTools] = useState(false);
    const [importing, setImporting] = useState(false);
    const [importResult, setImportResult] = useState(null);

    // SEO & Visibility Settings state
    const [savingVisibilityMode, setSavingVisibilityMode] = useState(false);
    const [privateLandingNote, setPrivateLandingNote] = useState('');
    const [savingPrivateLandingNote, setSavingPrivateLandingNote] = useState(false);
    const [contactEmail, setContactEmail] = useState('');
    const [savingContactEmail, setSavingContactEmail] = useState(false);
    const [resendTestEmail, setResendTestEmail] = useState('');
    const [testingResend, setTestingResend] = useState(false);
    const [resendTestResult, setResendTestResult] = useState(null);
    const sitePrivacyMode = siteVisibilityMode !== 'public';
    const [seoSettings, setSeoSettings] = useState(DEFAULT_SEO_SETTINGS);
    const [savingSeo, setSavingSeo] = useState(false);
    const [forcingPasswordReset, setForcingPasswordReset] = useState(false);
    const [forceResetResult, setForceResetResult] = useState(null);
    const [forceResetStats, setForceResetStats] = useState(null);
    const [hoveredResetStat, setHoveredResetStat] = useState(null);
    const [resetStatSearch, setResetStatSearch] = useState('');
    const [resetMediaModalOpen, setResetMediaModalOpen] = useState(false);
    const [resetMediaPassword, setResetMediaPassword] = useState('');
    const [resettingMedia, setResettingMedia] = useState(false);
    const [resetMediaError, setResetMediaError] = useState('');
    const [resetMediaResult, setResetMediaResult] = useState(null);

    useEscapeKey(resetMediaModalOpen, () => {
        if (!resettingMedia) {
            setResetMediaModalOpen(false);
            setResetMediaPassword('');
            setResetMediaError('');
        }
    });

    // Social Channels state
    const [socialChannels, setSocialChannels] = useState([]);
    const [savingSocialChannels, setSavingSocialChannels] = useState(false);

    useEffect(() => {
        api.get('/settings/site')
            .then((res) => {
                const data = res.data || {};
                if (data.carousel_version === 'v2' || data.carousel_version === 'v1') {
                    setCarouselVersion(data.carousel_version);
                }
                if (typeof data.torrent_enabled === 'boolean') {
                    setTorrentEnabled(data.torrent_enabled);
                }
                if (data.torrent_settings && typeof data.torrent_settings === 'object') {
                    const ts = data.torrent_settings;
                    if (typeof ts.enabled === 'boolean') setTorrentEnabled(ts.enabled);
                    setTorrentForm({
                        torrentio_base_url: ts.torrentio_base_url || 'https://torrentio.strem.fun',
                        search_cache_hours: String(ts.search_cache_hours ?? 6),
                        retention_days: String(ts.retention_days ?? 3),
                        max_concurrent_per_user: String(ts.max_concurrent_per_user ?? 2),
                        allowed_video_extensions: Array.isArray(ts.allowed_video_extensions)
                            ? ts.allowed_video_extensions.join(', ')
                            : 'mkv, mp4, avi, mov, m4v, wmv, ts, m2ts, webm, flv',
                    });
                }
                if (Number.isInteger(data.home_items_limit)) {
                    setHomeItemsLimit(String(data.home_items_limit));
                }
                if (Array.isArray(data.audio_extension_groups) && data.audio_extension_groups.length > 0) {
                    setExtensionGroups(data.audio_extension_groups);
                }
                if (data.site_visibility_mode === 'public' || data.site_visibility_mode === 'home_only' || data.site_visibility_mode === 'private') {
                    setSiteVisibilityMode(data.site_visibility_mode);
                } else if (typeof data.site_privacy_mode === 'boolean') {
                    setSiteVisibilityMode(data.site_privacy_mode ? 'home_only' : 'public');
                }
                setPrivateLandingNote(typeof data.private_landing_note === 'string' ? data.private_landing_note : '');
                setContactEmail(typeof data.contact_email === 'string' ? data.contact_email : '');
                if (data.seo_settings && typeof data.seo_settings === 'object') {
                    setSeoSettings({
                        site_name: data.seo_settings.site_name || DEFAULT_SEO_SETTINGS.site_name,
                        brand_title: data.seo_settings.brand_title || DEFAULT_SEO_SETTINGS.brand_title,
                        default_description: data.seo_settings.default_description || DEFAULT_SEO_SETTINGS.default_description,
                        default_keywords: data.seo_settings.default_keywords || DEFAULT_SEO_SETTINGS.default_keywords,
                        titles: {
                            ...DEFAULT_SEO_SETTINGS.titles,
                            ...(data.seo_settings.titles || {}),
                        },
                    });
                }
                if (Array.isArray(data.social_channels)) {
                    setSocialChannels(data.social_channels);
                }
                setSiteLogo(data.site_logo || null);
                setSiteFavicon(data.site_favicon || null);
                if (
                    typeof data.site_brand_name === 'string' ||
                    typeof data.site_brand_tagline === 'string' ||
                    Number.isInteger(data.site_logo_height)
                ) {
                    const nextName = typeof data.site_brand_name === 'string' ? data.site_brand_name : '';
                    const nextTagline = typeof data.site_brand_tagline === 'string' ? data.site_brand_tagline : '';
                    const nextHeight = Number.isInteger(data.site_logo_height) ? data.site_logo_height : 32;
                    setBrandNameInput(nextName);
                    setBrandTaglineInput(nextTagline);
                    setLogoHeightInput(nextHeight);
                    setSiteBranding({ brandName: nextName, brandTagline: nextTagline, logoHeight: nextHeight });
                }
            })
            .catch((err) => {
                notify(err.message || 'Site ayarları yüklenemedi.', 'error');
            });
    }, []);

    const loadStatus = () => {
        setLoadingStatus(true);
        api.get('/admin/system/status')
            .then((res) => setStatus(res.data))
            .catch((err) => notify(err.message, 'error'))
            .finally(() => setLoadingStatus(false));
    };

    const handleLogoUpload = async (e) => {
        const file = e.target.files?.[0];
        if (!file || !canEditSettings || uploadingLogo) return;

        if (file.size > 2 * 1024 * 1024) {
            notify('Logo dosyası en fazla 2 MB olabilir.', 'error');
            if (logoInputRef.current) logoInputRef.current.value = '';
            return;
        }

        const formData = new FormData();
        formData.append('logo', file);

        setUploadingLogo(true);
        try {
            const res = await api.upload('/admin/system/site-logo', formData);
            setSiteLogo(res.data?.site_logo || null);
            notify(res.message || 'Site logosu güncellendi.');
        } catch (err) {
            notify(err.message || 'Logo yüklenemedi.', 'error');
        } finally {
            setUploadingLogo(false);
            if (logoInputRef.current) {
                logoInputRef.current.value = '';
            }
        }
    };

    const handleLogoReset = async () => {
        if (!canEditSettings || resettingLogo || !customSiteLogo) return;
        setResettingLogo(true);
        try {
            const res = await api.delete('/admin/system/site-logo');
            setSiteLogo(res.data?.site_logo || null);
            notify(res.message || 'Site logosu varsayılana döndürüldü.');
        } catch (err) {
            notify(err.message || 'Logo sıfırlanamadı.', 'error');
        } finally {
            setResettingLogo(false);
        }
    };

    const handleFaviconUpload = async (e) => {
        const file = e.target.files?.[0];
        if (!file || !canEditSettings || uploadingFavicon) return;

        if (file.size > 512 * 1024) {
            notify('Favicon dosyası en fazla 512 KB olabilir.', 'error');
            if (faviconInputRef.current) faviconInputRef.current.value = '';
            return;
        }

        const formData = new FormData();
        formData.append('favicon', file);

        setUploadingFavicon(true);
        try {
            const res = await api.upload('/admin/system/site-favicon', formData);
            setSiteFavicon(res.data?.site_favicon || null);
            notify(res.message || 'Site faviconu güncellendi.');
        } catch (err) {
            notify(err.message || 'Favicon yüklenemedi.', 'error');
        } finally {
            setUploadingFavicon(false);
            if (faviconInputRef.current) {
                faviconInputRef.current.value = '';
            }
        }
    };

    const handleFaviconReset = async () => {
        if (!canEditSettings || resettingFavicon || !customSiteFavicon) return;
        setResettingFavicon(true);
        try {
            const res = await api.delete('/admin/system/site-favicon');
            setSiteFavicon(res.data?.site_favicon || null);
            notify(res.message || 'Site faviconu varsayılana döndürüldü.');
        } catch (err) {
            notify(err.message || 'Favicon sıfırlanamadı.', 'error');
        } finally {
            setResettingFavicon(false);
        }
    };

    const handleBrandingSave = async (e) => {
        e.preventDefault();
        if (!canEditSettings || savingBranding) return;
        setSavingBranding(true);
        try {
            const parsedHeight = Number.parseInt(logoHeightInput, 10);
            const clampedHeight = Number.isFinite(parsedHeight)
                ? Math.min(120, Math.max(20, parsedHeight))
                : 32;
            const payload = {
                site_brand_name: brandNameInput.trim(),
                site_brand_tagline: brandTaglineInput.trim(),
                site_logo_height: clampedHeight,
            };
            const res = await api.put('/admin/system/site-settings', payload);
            const nextName = typeof res.data?.site_brand_name === 'string' ? res.data.site_brand_name : payload.site_brand_name;
            const nextTagline = typeof res.data?.site_brand_tagline === 'string' ? res.data.site_brand_tagline : payload.site_brand_tagline;
            const nextHeight = Number.isInteger(res.data?.site_logo_height) ? res.data.site_logo_height : clampedHeight;
            setBrandNameInput(nextName);
            setBrandTaglineInput(nextTagline);
            setLogoHeightInput(nextHeight);
            setSiteBranding({ brandName: nextName, brandTagline: nextTagline, logoHeight: nextHeight });
            notify(res.message || 'Logo ve marka görünümü güncellendi.');
        } catch (err) {
            notify(err.message || 'Marka yazıları kaydedilemedi.', 'error');
        } finally {
            setSavingBranding(false);
        }
    };

    const handleCarouselChange = async (version) => {
        if (version === carouselVersion || savingCarousel) return;
        setSavingCarousel(true);
        try {
            const res = await api.put('/admin/system/site-settings', { carousel_version: version });
            setCarouselVersion(res.data?.carousel_version || version);
            notify(res.message || 'Carousel tasarımı güncellendi.');
        } catch (err) {
            notify(err.message || 'Ayar kaydedilemedi.', 'error');
        } finally {
            setSavingCarousel(false);
        }
    };

    const handleHomeLimitSave = async (e) => {
        e.preventDefault();
        const parsed = Number.parseInt(homeItemsLimit, 10);
        if (!Number.isFinite(parsed) || parsed < 1 || parsed > 100) {
            notify('Lütfen 1 ile 100 arasında bir sayı girin.', 'error');
            return;
        }
        setSavingHomeLimit(true);
        try {
            const res = await api.put('/admin/system/site-settings', { home_items_limit: parsed });
            setHomeItemsLimit(String(res.data?.home_items_limit ?? parsed));
            notify(res.message || 'Ana sayfa içerik sayısı güncellendi.');
        } catch (err) {
            notify(err.message || 'Ayar kaydedilemedi.', 'error');
        } finally {
            setSavingHomeLimit(false);
        }
    };

    const handleGroupNameChange = (groupId, name) => {
        setExtensionGroups((prev) =>
            prev.map((group) =>
                group.id === groupId && !group.locked ? { ...group, name } : group
            )
        );
    };

    const handleAddExtensionsToGroup = (groupId) => {
        const raw = groupExtInputs[groupId] || '';
        const parts = raw
            .split(/[\s,;]+/)
            .map((item) => item.trim().replace(/^\.+/, '').toLowerCase())
            .filter((item) => /^[a-z0-9]{1,16}$/.test(item));

        if (parts.length === 0) {
            notify('Geçerli bir uzantı girin (ör. ac3, flac, srt).', 'error');
            return;
        }

        setExtensionGroups((prev) =>
            prev.map((group) => {
                if (group.id !== groupId) return group;
                const nextExts = [...group.extensions];
                for (const ext of parts) {
                    if (!nextExts.includes(ext)) {
                        nextExts.push(ext);
                    }
                }
                return { ...group, extensions: nextExts };
            })
        );
        setGroupExtInputs((prev) => ({ ...prev, [groupId]: '' }));
    };

    const handleRemoveExtensionFromGroup = (groupId, ext) => {
        setExtensionGroups((prev) =>
            prev.map((group) => {
                if (group.id !== groupId) return group;
                return { ...group, extensions: group.extensions.filter((item) => item !== ext) };
            })
        );
    };

    const handleAddGroup = () => {
        const newId = `grup-${Date.now()}`;
        setExtensionGroups((prev) => [
            ...prev,
            {
                id: newId,
                name: `Ek Grup ${prev.length - 1}`,
                extensions: [],
                ffprobe_enabled: false,
                locked: false,
            },
        ]);
    };

    const handleRemoveGroup = (groupId) => {
        const target = extensionGroups.find((group) => group.id === groupId);
        if (target?.locked) {
            notify('Varsayılan gruplar silinemez.', 'error');
            return;
        }
        setExtensionGroups((prev) => prev.filter((group) => group.id !== groupId));
    };

    const handleSaveExtensionGroups = async () => {
        const invalidCustomGroup = extensionGroups.find(
            (g) => !g.locked && (!g.name.trim() || !Array.isArray(g.extensions) || g.extensions.length === 0)
        );
        if (invalidCustomGroup) {
            notify('Eklenen her özel grubun bir adı ve en az bir uzantısı olmalıdır.', 'error');
            return;
        }

        const hasAnyExtension = extensionGroups.some(
            (g) => Array.isArray(g.extensions) && g.extensions.length > 0
        );
        if (!hasAnyExtension) {
            notify('En az bir grupta geçerli bir dosya uzantısı olmalıdır.', 'error');
            return;
        }

        setSavingExtensions(true);
        try {
            const res = await api.put('/admin/system/site-settings', {
                audio_extension_groups: extensionGroups,
            });
            if (Array.isArray(res.data?.audio_extension_groups)) {
                setExtensionGroups(res.data.audio_extension_groups);
            }
            notify(res.message || 'Uzantı grupları güncellendi.');
        } catch (err) {
            notify(err.message || 'Uzantı grupları kaydedilemedi.', 'error');
        } finally {
            setSavingExtensions(false);
        }
    };

    const handleInstall = async () => {
        setInstalling(true);
        try {
            const res = await api.post('/admin/system/install-ffprobe');
            setStatus(res.status);
            notify(res.message || 'ffprobe ve ffmpeg kuruldu.');
        } catch (err) {
            notify(err.message, 'error');
            loadStatus();
        } finally {
            setInstalling(false);
        }
    };

    const handleInstallSubtitleTools = async () => {
        setInstallingSubtitleTools(true);
        try {
            const res = await api.post('/admin/system/install-subtitle-tools');
            setStatus(res.status);
            notify(res.message || 'Subtitle Edit CLI (seconv) kuruldu.');
        } catch (err) {
            notify(err.message, 'error');
            loadStatus();
        } finally {
            setInstallingSubtitleTools(false);
        }
    };

    const handleImport = async (e) => {
        const file = e.target.files?.[0];
        e.target.value = '';
        if (!file) return;
        setImporting(true);
        setImportResult(null);
        try {
            const fd = new FormData();
            fd.append('file', file);
            const res = await api.upload('/admin/system/import', fd);
            setImportResult(res.data || null);
            notify(res.message || 'Ayarlar içe aktarıldı.');
        } catch (err) {
            notify(err.message, 'error');
        } finally {
            setImporting(false);
        }
    };

    const copyCmd = (cmd) => {
        navigator.clipboard?.writeText(cmd);
        notify('Komut kopyalandı.');
    };

    const handleVisibilityModeChange = async (nextMode) => {
        if (!canEditSettings || savingVisibilityMode || nextMode === siteVisibilityMode) return;
        setSavingVisibilityMode(true);
        try {
            const res = await api.put('/admin/system/site-settings', { site_visibility_mode: nextMode });
            const savedMode = res.data?.site_visibility_mode || nextMode;
            setSiteVisibilityMode(savedMode);
            if (typeof window !== 'undefined') {
                window.__SITE_VISIBILITY_MODE__ = savedMode;
                window.__SITE_PRIVACY_MODE__ = savedMode !== 'public';
            }
            if (savedMode === 'private') {
                notify('Komple gizli mod aktifleştirildi. Üye olmayanlar ve arama motorları yalnızca özel giriş sayfasını görebilir.');
            } else if (savedMode === 'home_only') {
                notify('Sadece anasayfa modu aktifleştirildi. Üye olmayanlar yalnızca ana sayfayı görebilir; diğer sayfalar ve arama motorları gizlendi.');
            } else {
                notify('Site komple açık moda alındı. Halka açık sayfalar ve SEO haritaları aktif.');
            }
        } catch (err) {
            notify(err.message || 'Görünürlük ayarı kaydedilemedi.', 'error');
        } finally {
            setSavingVisibilityMode(false);
        }
    };

    const handleSavePrivateLandingNote = async (e) => {
        e.preventDefault();
        if (!canEditSettings || savingPrivateLandingNote) return;
        setSavingPrivateLandingNote(true);
        try {
            const res = await api.put('/admin/system/site-settings', {
                private_landing_note: privateLandingNote.trim() || null,
            });
            const saved = typeof res.data?.private_landing_note === 'string' ? res.data.private_landing_note : '';
            setPrivateLandingNote(saved);
            notify(saved ? 'Ziyaretçi notu kaydedildi.' : 'Ziyaretçi notu temizlendi.');
        } catch (err) {
            notify(err.message || 'Ziyaretçi notu kaydedilemedi.', 'error');
        } finally {
            setSavingPrivateLandingNote(false);
        }
    };

    const handleSaveContactEmail = async (e) => {
        e.preventDefault();
        if (!canEditSettings || savingContactEmail) return;
        setSavingContactEmail(true);
        try {
            const res = await api.put('/admin/system/site-settings', {
                contact_email: contactEmail.trim() || null,
            });
            const saved = typeof res.data?.contact_email === 'string' ? res.data.contact_email : '';
            setContactEmail(saved);
            notify(saved ? 'Platform iletişim e-posta adresi kaydedildi.' : 'Platform iletişim e-posta adresi temizlendi.');
        } catch (err) {
            notify(err.message || 'İletişim e-posta adresi kaydedilemedi.', 'error');
        } finally {
            setSavingContactEmail(false);
        }
    };

    const handleTestResend = async (e) => {
        if (e) e.preventDefault();
        if (testingResend) return;
        setTestingResend(true);
        try {
            const res = await api.post('/admin/system/test-resend', {
                test_email: resendTestEmail.trim() || null,
            });
            setResendTestResult(res);
            if (res?.ok) {
                notify('Resend yapılandırma ve bağlantı testi başarılı.');
            } else {
                notify('Resend testinde eksik veya hatalı ayar tespit edildi.', 'error');
            }
        } catch (err) {
            notify(err.message || 'Resend testi çalıştırılamadı.', 'error');
        } finally {
            setTestingResend(false);
        }
    };

    const handleToggleTorrent = async (nextVal) => {
        if (!canEditSettings || savingTorrentEnabled || nextVal === torrentEnabled) return;
        setSavingTorrentEnabled(true);
        try {
            const res = await api.put('/admin/system/site-settings', { torrent_enabled: nextVal });
            const saved = typeof res.data?.torrent_enabled === 'boolean' ? res.data.torrent_enabled : nextVal;
            setTorrentEnabled(saved);
            notify(saved ? 'Gateway torrent sistemi aktifleştirildi.' : 'Gateway torrent sistemi devre dışı bırakıldı.');
        } catch (err) {
            notify(err.message || 'Torrent ayarı kaydedilemedi.', 'error');
        } finally {
            setSavingTorrentEnabled(false);
        }
    };

    const handleSaveTorrentSettings = async (e) => {
        e.preventDefault();
        if (!canEditSettings || savingTorrentForm) return;
        setSavingTorrentForm(true);
        try {
            const exts = torrentForm.allowed_video_extensions
                .split(/[\s,;]+/)
                .map((s) => s.trim().replace(/^\./, '').toLowerCase())
                .filter(Boolean);

            const res = await api.put('/admin/system/site-settings', {
                torrent_settings: {
                    enabled: torrentEnabled,
                    torrentio_base_url: torrentForm.torrentio_base_url.trim(),
                    search_cache_hours: Number(torrentForm.search_cache_hours) || 6,
                    retention_days: Number(torrentForm.retention_days) || 3,
                    max_concurrent_per_user: Math.max(0, Number(torrentForm.max_concurrent_per_user) || 0),
                    allowed_video_extensions: exts,
                },
            });
            const saved = res.data?.torrent_settings;
            if (saved) {
                setTorrentEnabled(Boolean(saved.enabled));
                setTorrentForm({
                    torrentio_base_url: saved.torrentio_base_url || 'https://torrentio.strem.fun',
                    search_cache_hours: String(saved.search_cache_hours ?? 6),
                    retention_days: String(saved.retention_days ?? 3),
                    max_concurrent_per_user: String(saved.max_concurrent_per_user ?? 2),
                    allowed_video_extensions: Array.isArray(saved.allowed_video_extensions)
                        ? saved.allowed_video_extensions.join(', ')
                        : torrentForm.allowed_video_extensions,
                });
            }
            notify('Genel torrent ayarları kaydedildi.');
        } catch (err) {
            notify(err.message || 'Torrent ayarları kaydedilemedi.', 'error');
        } finally {
            setSavingTorrentForm(false);
        }
    };

    const handleSeoFieldChange = (field, value) => {
        setSeoSettings((prev) => ({
            ...prev,
            [field]: value,
        }));
    };

    const handleSeoTitleChange = (key, value) => {
        setSeoSettings((prev) => ({
            ...prev,
            titles: {
                ...prev.titles,
                [key]: value,
            },
        }));
    };

    const handleSaveSeo = async (e) => {
        e.preventDefault();
        if (!canEditSettings || savingSeo) return;
        setSavingSeo(true);
        try {
            const res = await api.put('/admin/system/site-settings', {
                seo_settings: seoSettings,
            });
            const saved = res.data?.seo_settings || seoSettings;
            setSeoSettings(saved);
            window.__SEO_SETTINGS__ = saved;
            applySeoMeta({
                title: saved.brand_title,
                description: saved.default_description,
                robots: 'noindex, nofollow',
            });
            notify('SEO ve başlık ayarları kaydedildi.');
        } catch (err) {
            notify(err.message || 'SEO ayarları kaydedilemedi.', 'error');
        } finally {
            setSavingSeo(false);
        }
    };

    const handleResetSeoDefaults = () => {
        setSeoSettings(DEFAULT_SEO_SETTINGS);
        notify('Varsayılan SEO şablonları forma yüklendi. Kaydetmek için "SEO Ayarlarını Kaydet" butonuna basın.');
    };

    const handleAddSocialChannel = (platform = 'telegram') => {
        setSocialChannels((prev) => [
            ...prev,
            {
                id: `${platform}-${Date.now()}`,
                platform,
                label: '',
                url: '',
            },
        ]);
    };

    const handleSocialChannelChange = (index, field, value) => {
        setSocialChannels((prev) =>
            prev.map((item, i) => (i === index ? { ...item, [field]: value } : item))
        );
    };

    const handleRemoveSocialChannel = (index) => {
        setSocialChannels((prev) => prev.filter((_, i) => i !== index));
    };

    const handleSaveSocialChannels = async (e) => {
        e.preventDefault();
        if (!canEditSettings || savingSocialChannels) return;

        for (let i = 0; i < socialChannels.length; i += 1) {
            const url = (socialChannels[i].url || '').trim();
            if (!/^https?:\/\//i.test(url)) {
                notify(`${i + 1}. sıradaki kanal için geçerli bir URL (http:// veya https://) girin.`, 'error');
                return;
            }
        }

        setSavingSocialChannels(true);
        try {
            const payload = socialChannels.map((ch) => ({
                id: ch.id || undefined,
                platform: ch.platform,
                label: (ch.label || '').trim(),
                url: (ch.url || '').trim(),
            }));
            const res = await api.put('/admin/system/site-settings', {
                social_channels: payload,
            });
            setSocialChannels(Array.isArray(res.data?.social_channels) ? res.data.social_channels : payload);
            notify('Sosyal kanallar kaydedildi.');
        } catch (err) {
            notify(err.message || 'Sosyal kanallar kaydedilemedi.', 'error');
        } finally {
            setSavingSocialChannels(false);
        }
    };

    useEffect(() => {
        if (!canForcePasswordReset) return;
        let mounted = true;
        api.get('/admin/users/force-password-reset/stats')
            .then((res) => {
                if (mounted && res?.data) {
                    setForceResetStats(res.data);
                }
            })
            .catch(() => {});
        return () => {
            mounted = false;
        };
    }, [canForcePasswordReset]);

    const handleForcePasswordResetAll = async () => {
        const confirmed = window.confirm(
            'Admin hesapları hariç tüm üyeler için zorunlu şifre sıfırlama aktif edilecek. Üyeler bir sonraki giriş denemelerinde e-posta ile şifre sıfırlama bağlantısı alacaktır. Devam etmek istiyor musunuz?'
        );
        if (!confirmed) return;

        setForcingPasswordReset(true);
        setForceResetResult(null);
        try {
            const res = await api.post('/admin/users/force-password-reset');
            setForceResetResult(res);
            if (res.stats) {
                setForceResetStats(res.stats);
            }
            notify(res.message || 'Zorunlu şifre sıfırlama aktif edildi.');
        } catch (err) {
            notify(err.message || 'İşlem başarısız oldu.', 'error');
        } finally {
            setForcingPasswordReset(false);
        }
    };

    const handleOpenResetMediaModal = () => {
        setResetMediaPassword('');
        setResetMediaError('');
        setResetMediaModalOpen(true);
    };

    const handleResetAllMedia = async (e) => {
        e.preventDefault();
        if (resettingMedia) return;
        if (!resetMediaPassword) {
            setResetMediaError('Lütfen yönetici parolanızı girin.');
            return;
        }
        setResettingMedia(true);
        setResetMediaError('');
        try {
            const res = await api.post('/admin/system/reset-media', { password: resetMediaPassword });
            setResetMediaResult(res);
            setResetMediaModalOpen(false);
            setResetMediaPassword('');
            notify(res.message || 'Tüm içerikler ve gateway dosyaları sıfırlandı.');
        } catch (err) {
            setResetMediaError(err.message || 'İçerikler sıfırlanamadı.');
        } finally {
            setResettingMedia(false);
        }
    };

    const commands = [
        { label: 'Proje İçi Otomatik Kurulum (Önerilen, root gerekmez)', cmd: 'php artisan system:install-ffprobe' },
        { label: 'Altyazı SUP/OCR CLI Otomatik Kurulumu (seconv)', cmd: 'php artisan system:install-subtitle-tools' },
        { label: 'Ubuntu / Debian — SUP → SRT OCR için Tesseract Kurulumu (apt)', cmd: 'sudo apt update && sudo apt install -y tesseract-ocr tesseract-ocr-tur tesseract-ocr-eng' },
        { label: 'AlmaLinux / Rocky / CentOS — SUP → SRT OCR için Tesseract Kurulumu (dnf)', cmd: 'sudo dnf install -y epel-release && sudo dnf install -y tesseract tesseract-langpack-tur tesseract-langpack-eng' },
        { label: 'Ubuntu / Debian (apt)', cmd: 'sudo apt update && sudo apt install -y ffmpeg' },
        { label: 'AlmaLinux / Rocky / CentOS (dnf)', cmd: 'sudo dnf install -y epel-release && sudo dnf install -y ffmpeg' },
    ];

    const previewTitle = (key) => {
        if (key === 'media_detail') {
            return formatSeoTitle(key, { title: 'Inception', year: ' (2010)' }, seoSettings);
        }
        if (key === 'actor') {
            return formatSeoTitle(key, { actor: 'Leonardo DiCaprio' }, seoSettings);
        }
        return formatSeoTitle(key, {}, seoSettings);
    };

    return (
        <AdminLayout
            title="Sistem Ayarları"
            subtitle="Site görünümü, dosya uzantıları, SEO başlık şablonları ve sunucu araçlarını yönetin"
        >
            {/* Clean Tab Bar */}
            <div className="flex items-center gap-2 border-b border-[#2a343c] pb-3">
                <button
                    type="button"
                    onClick={() => setActiveTab('site')}
                    className={`flex items-center gap-2 px-4 py-2 rounded-[12px] text-[13.5px] font-semibold transition-all cursor-pointer ${
                        activeTab === 'site'
                            ? 'bg-[#f5c518] text-[#0e1518]'
                            : 'bg-[#161e24] text-[#959ca3] hover:text-[#f9f8ff] border border-[#2a343c]'
                    }`}
                >
                    <SlidersHorizontal className="size-4" />
                    Site Ayarları
                </button>
                <button
                    type="button"
                    onClick={() => setActiveTab('seo')}
                    className={`flex items-center gap-2 px-4 py-2 rounded-[12px] text-[13.5px] font-semibold transition-all cursor-pointer ${
                        activeTab === 'seo'
                            ? 'bg-[#f5c518] text-[#0e1518]'
                            : 'bg-[#161e24] text-[#959ca3] hover:text-[#f9f8ff] border border-[#2a343c]'
                    }`}
                >
                    <Globe className="size-4" />
                    SEO Ayarları
                </button>
                <button
                    type="button"
                    onClick={() => setActiveTab('social')}
                    className={`flex items-center gap-2 px-4 py-2 rounded-[12px] text-[13.5px] font-semibold transition-all cursor-pointer ${
                        activeTab === 'social'
                            ? 'bg-[#f5c518] text-[#0e1518]'
                            : 'bg-[#161e24] text-[#959ca3] hover:text-[#f9f8ff] border border-[#2a343c]'
                    }`}
                >
                    <Share2 className="size-4" />
                    Sosyal Kanallar
                </button>
                <button
                    type="button"
                    onClick={() => setActiveTab('security')}
                    className={`flex items-center gap-2 px-4 py-2 rounded-[12px] text-[13.5px] font-semibold transition-all cursor-pointer ${
                        activeTab === 'security'
                            ? 'bg-[#f5c518] text-[#0e1518]'
                            : 'bg-[#161e24] text-[#959ca3] hover:text-[#f9f8ff] border border-[#2a343c]'
                    }`}
                >
                    <Shield className="size-4" />
                    Güvenlik &amp; 2FA
                </button>
                <button
                    type="button"
                    onClick={() => setActiveTab('torrents')}
                    className={`flex items-center gap-2 px-4 py-2 rounded-[12px] text-[13.5px] font-semibold transition-all cursor-pointer ${
                        activeTab === 'torrents'
                            ? 'bg-[#f5c518] text-[#0e1518]'
                            : 'bg-[#161e24] text-[#959ca3] hover:text-[#f9f8ff] border border-[#2a343c]'
                    }`}
                >
                    <HardDrive className="size-4" />
                    Torrentler
                </button>
            </div>

            {activeTab === 'site' && (
                <div className="flex flex-col gap-5">
                    {/* Site Görünürlük & Gizlilik Modu */}
                    <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-5 flex flex-col gap-4">
                        <div className="flex flex-wrap items-start justify-between gap-3">
                            <div>
                                <h2 className="font-bold text-[16px] text-[#f9f8ff] flex items-center gap-2">
                                    <Shield className="size-4 text-[#f5c518]" />
                                    Site Görünürlük &amp; Gizlilik Modu
                                </h2>
                                <p className="text-[12.5px] text-[#959ca3] mt-0.5">
                                    Üye olmayan ziyaretçilerin ve Google dahil tüm arama motorlarının siteyi nasıl göreceğini belirleyin.
                                </p>
                            </div>
                            <span
                                className={`px-2.5 py-1 rounded-[8px] text-[11.5px] font-semibold border ${
                                    siteVisibilityMode === 'private'
                                        ? 'bg-[#ef4444]/15 border-[#ef4444]/40 text-[#fca5a5]'
                                        : siteVisibilityMode === 'home_only'
                                            ? 'bg-[#f5c518]/15 border-[#f5c518]/40 text-[#f5c518]'
                                            : 'bg-[#22c55e]/15 border-[#22c55e]/40 text-[#86efac]'
                                }`}
                            >
                                {siteVisibilityMode === 'private'
                                    ? 'Komple Gizli (Özel)'
                                    : siteVisibilityMode === 'home_only'
                                        ? 'Sadece Anasayfa'
                                        : 'Komple Açık'}
                            </span>
                        </div>

                        <div className="grid grid-cols-1 md:grid-cols-3 gap-3">
                            {[
                                {
                                    id: 'public',
                                    title: 'Komple Açık',
                                    badge: 'Varsayılan',
                                    icon: Globe,
                                    desc: 'Tüm halka açık sayfalar ve arama motoru indekslemesi (SEO) açıktır. Üyelik gerektiren sayfalar aynı mantıkla korunmaya devam eder.',
                                    activeClass: 'border-[#22c55e] bg-[#22c55e]/[0.07]',
                                    iconClass: 'text-[#86efac]',
                                },
                                {
                                    id: 'home_only',
                                    title: 'Sadece Anasayfa',
                                    badge: 'Kısmi Gizli',
                                    icon: Home,
                                    desc: 'Ziyaretçiler yalnızca mevcut ana sayfayı, giriş yap ve kayıt ol sayfalarını görebilir. Diğer tüm sayfalar gizlenir, arama motorları engellenir.',
                                    activeClass: 'border-[#f5c518] bg-[#f5c518]/[0.07]',
                                    iconClass: 'text-[#f5c518]',
                                },
                                {
                                    id: 'private',
                                    title: 'Komple Gizli (Özel)',
                                    badge: 'Torrent Tarzı',
                                    icon: EyeOff,
                                    desc: 'Google botları dahil kimse içeriği bilemez. Üye olmayanlar yalnızca temel tanıtım sayfasını, giriş yap ve kayıt ol sayfalarını görebilir.',
                                    activeClass: 'border-[#ef4444] bg-[#ef4444]/[0.08]',
                                    iconClass: 'text-[#f87171]',
                                },
                            ].map((opt) => {
                                const Icon = opt.icon;
                                const isSelected = siteVisibilityMode === opt.id;
                                return (
                                    <button
                                        key={opt.id}
                                        type="button"
                                        disabled={!canEditSettings || savingVisibilityMode}
                                        onClick={() => handleVisibilityModeChange(opt.id)}
                                        className={`text-left rounded-[14px] border p-4 flex flex-col gap-2 transition-all cursor-pointer disabled:opacity-60 ${
                                            isSelected
                                                ? opt.activeClass
                                                : 'border-[#2a343c] bg-[#0e1518]/60 hover:bg-[#1f2830]/60'
                                        }`}
                                    >
                                        <div className="flex items-center justify-between gap-2">
                                            <span className="flex items-center gap-2 font-bold text-[14px] text-[#f9f8ff]">
                                                <Icon className={`size-4 ${isSelected ? opt.iconClass : 'text-[#959ca3]'}`} />
                                                {opt.title}
                                            </span>
                                            <span className="text-[10.5px] font-semibold px-2 py-0.5 rounded-[6px] bg-[#1f2830] text-[#959ca3] border border-[#2a343c]">
                                                {opt.badge}
                                            </span>
                                        </div>
                                        <p className="text-[12px] text-[#959ca3] leading-relaxed">
                                            {opt.desc}
                                        </p>
                                    </button>
                                );
                            })}
                        </div>
                    </div>

                    {/* Özel Mod Ziyaretçi Notu */}
                    <form onSubmit={handleSavePrivateLandingNote} className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-5 flex flex-col gap-4">
                        <div className="flex flex-wrap items-start justify-between gap-3">
                            <div>
                                <h2 className="font-bold text-[16px] text-[#f9f8ff] flex items-center gap-2">
                                    <Megaphone className="size-4 text-[#f5c518]" />
                                    Ziyaretçi Notu (Özel Giriş Sayfası)
                                </h2>
                                <p className="text-[12.5px] text-[#959ca3] mt-0.5">
                                    Komple gizli modda, üye kayıt durumu kartının hemen üzerinde ziyaretçilere gösterilecek isteğe bağlı duyuru veya bilgilendirme notu. Boş bırakırsanız gizlenir.
                                </p>
                            </div>
                            <span
                                className={`px-2.5 py-1 rounded-[8px] text-[11.5px] font-medium border ${
                                    privateLandingNote.trim()
                                        ? 'bg-[#f5c518]/10 border-[#f5c518]/30 text-[#f5c518]'
                                        : 'bg-[#1f2830] border-[#2a343c] text-[#959ca3]'
                                }`}
                            >
                                {privateLandingNote.trim() ? 'Not Aktif' : 'Not Yok'}
                            </span>
                        </div>

                        <div className="flex flex-col gap-2">
                            <textarea
                                rows={3}
                                maxLength={1000}
                                value={privateLandingNote}
                                onChange={(e) => setPrivateLandingNote(e.target.value)}
                                disabled={!canEditSettings || savingPrivateLandingNote}
                                placeholder="Örn: Kayıt alımları yakında açılacaktır. Güncel duyurular için bizi takip edin."
                                className="w-full rounded-[12px] bg-[#0e1518] border border-[#2a343c] focus:border-[#f5c518] outline-none px-3.5 py-2.5 text-[13.5px] text-[#f9f8ff] placeholder:text-[#959ca3]/60 resize-y disabled:opacity-60"
                            />
                            <div className="flex items-center justify-between gap-3">
                                <span className="text-[11.5px] text-[#959ca3]">
                                    {privateLandingNote.length} / 1000 karakter
                                </span>
                                <div className="flex items-center gap-2">
                                    {privateLandingNote.trim() && (
                                        <button
                                            type="button"
                                            disabled={!canEditSettings || savingPrivateLandingNote}
                                            onClick={() => setPrivateLandingNote('')}
                                            className="px-3.5 py-2 rounded-[10px] text-[12.5px] font-medium border border-[#2a343c] bg-[#1f2830] hover:bg-[#263038] text-[#959ca3] hover:text-[#f9f8ff] transition-colors cursor-pointer disabled:opacity-50"
                                        >
                                            Temizle
                                        </button>
                                    )}
                                    <button
                                        type="submit"
                                        disabled={!canEditSettings || savingPrivateLandingNote}
                                        className="inline-flex items-center gap-2 px-4 py-2 rounded-[10px] text-[13px] font-bold bg-[#f5c518] hover:brightness-105 text-[#0e1518] transition-all cursor-pointer disabled:opacity-50"
                                    >
                                        {savingPrivateLandingNote ? <Loader2 className="size-4 animate-spin" /> : <Save className="size-4" />}
                                        {savingPrivateLandingNote ? 'Kaydediliyor...' : 'Notu Kaydet'}
                                    </button>
                                </div>
                            </div>
                        </div>
                    </form>

                    {/* Platform Geneli İletişim E-posta Adresi */}
                    <form onSubmit={handleSaveContactEmail} className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-5 flex flex-col gap-4">
                        <div className="flex flex-wrap items-start justify-between gap-3">
                            <div>
                                <h2 className="font-bold text-[16px] text-[#f9f8ff] flex items-center gap-2">
                                    <Mail className="size-4 text-[#f5c518]" />
                                    Platform İletişim E-posta Adresi
                                </h2>
                                <p className="text-[12.5px] text-[#959ca3] mt-0.5">
                                    Ziyaretçilerin gördüğü sayfanın en altında (İletişim: e-posta) olarak gösterilecek platform geneli iletişim adresi. Boş bırakırsanız gizlenir.
                                </p>
                            </div>
                            <span
                                className={`px-2.5 py-1 rounded-[8px] text-[11.5px] font-medium border ${
                                    contactEmail.trim()
                                        ? 'bg-[#f5c518]/10 border-[#f5c518]/30 text-[#f5c518]'
                                        : 'bg-[#1f2830] border-[#2a343c] text-[#959ca3]'
                                }`}
                            >
                                {contactEmail.trim() ? 'Aktif' : 'Tanımsız'}
                            </span>
                        </div>

                        <div className="flex flex-col sm:flex-row items-stretch sm:items-center gap-2.5">
                            <input
                                type="email"
                                maxLength={150}
                                value={contactEmail}
                                onChange={(e) => setContactEmail(e.target.value)}
                                disabled={!canEditSettings || savingContactEmail}
                                placeholder="Örn: info@turkcesesindir.com"
                                className="flex-1 rounded-[12px] bg-[#0e1518] border border-[#2a343c] focus:border-[#f5c518] outline-none px-3.5 py-2.5 text-[13.5px] text-[#f9f8ff] placeholder:text-[#959ca3]/60 disabled:opacity-60"
                            />
                            <div className="flex items-center gap-2 shrink-0">
                                {contactEmail.trim() && (
                                    <button
                                        type="button"
                                        disabled={!canEditSettings || savingContactEmail}
                                        onClick={() => setContactEmail('')}
                                        className="px-3.5 py-2.5 rounded-[10px] text-[12.5px] font-medium border border-[#2a343c] bg-[#1f2830] hover:bg-[#263038] text-[#959ca3] hover:text-[#f9f8ff] transition-colors cursor-pointer disabled:opacity-50"
                                    >
                                        Temizle
                                    </button>
                                )}
                                <button
                                    type="submit"
                                    disabled={!canEditSettings || savingContactEmail}
                                    className="inline-flex items-center justify-center gap-2 px-4 py-2.5 rounded-[10px] text-[13px] font-bold bg-[#f5c518] hover:brightness-105 text-[#0e1518] transition-all cursor-pointer disabled:opacity-50"
                                >
                                    {savingContactEmail ? <Loader2 className="size-4 animate-spin" /> : <Save className="size-4" />}
                                    {savingContactEmail ? 'Kaydediliyor...' : 'E-postayı Kaydet'}
                                </button>
                            </div>
                        </div>
                    </form>

                    {/* Resend E-posta & Bağlantı Testi */}
                    <form onSubmit={handleTestResend} className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-5 flex flex-col gap-4">
                        <div className="flex flex-wrap items-start justify-between gap-3">
                            <div>
                                <h2 className="font-bold text-[16px] text-[#f9f8ff] flex items-center gap-2">
                                    <Send className="size-4 text-[#f5c518]" />
                                    Resend E-posta & Bağlantı Testi
                                </h2>
                                <p className="text-[12.5px] text-[#959ca3] mt-0.5">
                                    Sunucudaki .env / config ayarlarını, Resend API anahtarını, domain doğrulamasını ve isteğe bağlı test e-postası gönderimini kontrol eder.
                                </p>
                            </div>
                            {resendTestResult && (
                                <span
                                    className={`px-2.5 py-1 rounded-[8px] text-[11.5px] font-medium border ${
                                        resendTestResult.ok
                                            ? 'bg-emerald-500/15 border-emerald-500/30 text-emerald-300'
                                            : 'bg-[#ef4444]/15 border-[#ef4444]/30 text-[#fca5a5]'
                                    }`}
                                >
                                    {resendTestResult.ok ? 'Bağlantı Başarılı' : 'Sorun Tespit Edildi'}
                                </span>
                            )}
                        </div>

                        <div className="flex flex-col sm:flex-row items-stretch sm:items-center gap-2.5">
                            <input
                                type="email"
                                maxLength={150}
                                value={resendTestEmail}
                                onChange={(e) => setResendTestEmail(e.target.value)}
                                disabled={testingResend}
                                placeholder="İsteğe bağlı: Test maili gönderilecek adres (ör. mail@domain.com)"
                                className="flex-1 rounded-[12px] bg-[#0e1518] border border-[#2a343c] focus:border-[#f5c518] outline-none px-3.5 py-2.5 text-[13.5px] text-[#f9f8ff] placeholder:text-[#959ca3]/60 disabled:opacity-60"
                            />
                            <button
                                type="submit"
                                disabled={testingResend}
                                className="inline-flex items-center justify-center gap-2 px-4 py-2.5 rounded-[10px] text-[13px] font-bold bg-[#f5c518] hover:brightness-105 text-[#0e1518] transition-all cursor-pointer disabled:opacity-50 shrink-0"
                            >
                                {testingResend ? <Loader2 className="size-4 animate-spin" /> : <Send className="size-4" />}
                                {testingResend ? 'Test Ediliyor...' : 'Resend Bağlantısını Test Et'}
                            </button>
                        </div>

                        {resendTestResult?.checks && (
                            <div className="flex flex-col gap-2 pt-1">
                                {[
                                    { key: 'mailer', label: 'MAIL_MAILER' },
                                    { key: 'api_key', label: 'RESEND_API_KEY' },
                                    { key: 'from_address', label: 'MAIL_FROM_ADDRESS' },
                                    { key: 'api_connection', label: 'Resend API İletişimi' },
                                    { key: 'domain_verified', label: 'Domain Doğrulama' },
                                    ...(resendTestResult.checks.test_mail ? [{ key: 'test_mail', label: 'Test E-postası' }] : []),
                                ].map(({ key, label }) => {
                                    const item = resendTestResult.checks[key];
                                    if (!item) return null;
                                    return (
                                        <div
                                            key={key}
                                            className={`flex items-start gap-2.5 rounded-[12px] border px-3.5 py-2.5 text-[12.5px] ${
                                                item.ok
                                                    ? 'bg-emerald-500/10 border-emerald-500/25 text-emerald-200'
                                                    : 'bg-[#ef4444]/10 border-[#ef4444]/25 text-[#fca5a5]'
                                            }`}
                                        >
                                            {item.ok ? (
                                                <CheckCircle2 className="size-4 text-emerald-400 shrink-0 mt-0.5" />
                                            ) : (
                                                <AlertTriangle className="size-4 text-[#fca5a5] shrink-0 mt-0.5" />
                                            )}
                                            <div className="min-w-0">
                                                <span className="font-semibold">{label}: </span>
                                                <span className="break-words">{item.message}</span>
                                            </div>
                                        </div>
                                    );
                                })}

                                {resendTestResult.queue && (
                                    <div className="rounded-[12px] bg-[#0e1518] border border-[#2a343c] px-3.5 py-2.5 text-[12px] text-[#959ca3] flex flex-wrap items-center gap-x-4 gap-y-1">
                                        <span>
                                            Kuyruk Sürücüsü: <strong className="text-[#f9f8ff]">{resendTestResult.queue.connection}</strong>
                                        </span>
                                        <span>
                                            Bekleyen Mail İşi (`mail_gonderimi`): <strong className="text-[#f9f8ff]">{resendTestResult.queue.pending_mail_jobs}</strong>
                                        </span>
                                        <span>
                                            Başarısız Mail İşi: <strong className={resendTestResult.queue.failed_mail_jobs > 0 ? 'text-[#fca5a5]' : 'text-[#f9f8ff]'}>{resendTestResult.queue.failed_mail_jobs}</strong>
                                        </span>
                                    </div>
                                )}
                            </div>
                        )}
                    </form>

                    {/* Site Logosu */}
                    <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-5 flex flex-col gap-4">
                        <div className="flex flex-wrap items-start justify-between gap-3">
                            <div>
                                <h2 className="font-bold text-[16px] text-[#f9f8ff] flex items-center gap-2">
                                    <ImageIcon className="size-4 text-[#f5c518]" />
                                    Site Logosu
                                </h2>
                                <p className="text-[12.5px] text-[#959ca3] mt-0.5">
                                    Yan menü, admin paneli ve giriş/kayıt sayfalarında görünen site logosunu yükleyin (PNG, JPG, WebP, GIF, SVG — maks. 2 MB).
                                </p>
                            </div>
                            <span
                                className={`px-2.5 py-1 rounded-[8px] text-[11.5px] font-medium border ${
                                    customSiteLogo
                                        ? 'bg-[#f5c518]/10 border-[#f5c518]/30 text-[#f5c518]'
                                        : 'bg-[#1f2830] border-[#2a343c] text-[#959ca3]'
                                }`}
                            >
                                {customSiteLogo ? 'Özel Logo Aktif' : 'Varsayılan Logo'}
                            </span>
                        </div>

                        <div className="flex flex-wrap items-center gap-4">
                            <div className="bg-[#0e1518] border border-[#2a343c] rounded-[14px] px-5 py-4 flex items-center gap-[10px] w-[260px] shrink-0 overflow-hidden">
                                <img
                                    src={siteLogo}
                                    alt="Aktif Site Logosu"
                                    style={{
                                        height: `${logoHeightInput}px`,
                                        width: 'auto',
                                        maxWidth: brandNameInput.trim() || brandTaglineInput.trim() ? '140px' : '212px',
                                    }}
                                    className="object-contain object-left shrink-0"
                                />
                                {(brandNameInput.trim() || brandTaglineInput.trim()) && (
                                    <div className="flex flex-col min-w-0">
                                        {brandNameInput.trim() && (
                                            <span className="font-bold text-[19px] text-[#f9f8ff] leading-[22px] truncate">
                                                {brandNameInput.trim()}
                                            </span>
                                        )}
                                        {brandTaglineInput.trim() && (
                                            <span className="font-medium text-[10px] text-[#959ca3] leading-[13px] truncate">
                                                {brandTaglineInput.trim()}
                                            </span>
                                        )}
                                    </div>
                                )}
                            </div>

                            {canEditSettings && (
                                <div className="flex flex-wrap items-center gap-2.5">
                                    <input
                                        ref={logoInputRef}
                                        type="file"
                                        accept=".png,.jpg,.jpeg,.webp,.gif,.svg,image/png,image/jpeg,image/webp,image/gif,image/svg+xml"
                                        onChange={handleLogoUpload}
                                        className="hidden"
                                    />
                                    <button
                                        type="button"
                                        onClick={() => logoInputRef.current?.click()}
                                        disabled={uploadingLogo || resettingLogo}
                                        className="bg-[#f5c518] hover:brightness-105 text-[#0e1518] font-bold text-[13px] px-4 py-2.5 rounded-[12px] flex items-center gap-2 cursor-pointer disabled:opacity-60"
                                    >
                                        {uploadingLogo ? (
                                            <Loader2 className="size-4 animate-spin" />
                                        ) : (
                                            <Upload className="size-4" />
                                        )}
                                        {uploadingLogo ? 'Yükleniyor...' : 'Logo Yükle'}
                                    </button>

                                    {customSiteLogo && (
                                        <button
                                            type="button"
                                            onClick={handleLogoReset}
                                            disabled={uploadingLogo || resettingLogo}
                                            className="bg-[#1f2830] hover:bg-[#263038] border border-[#2a343c] text-[#d5dbe0] font-semibold text-[13px] px-4 py-2.5 rounded-[12px] flex items-center gap-2 cursor-pointer disabled:opacity-60"
                                        >
                                            {resettingLogo ? (
                                                <Loader2 className="size-4 animate-spin" />
                                            ) : (
                                                <RotateCcw className="size-4" />
                                            )}
                                            {resettingLogo ? 'Sıfırlanıyor...' : 'Varsayılana Sıfırla'}
                                        </button>
                                    )}
                                </div>
                            )}
                        </div>

                        <form
                            onSubmit={handleBrandingSave}
                            className="border-t border-[#2a343c] pt-4 flex flex-col gap-3"
                        >
                            <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                <div className="flex flex-col gap-1.5">
                                    <label htmlFor="site-brand-name" className="text-[12.5px] font-semibold text-[#f9f8ff]">
                                        Logo Yanı Başlık
                                    </label>
                                    <input
                                        id="site-brand-name"
                                        type="text"
                                        maxLength={40}
                                        value={brandNameInput}
                                        disabled={!canEditSettings}
                                        onChange={(e) => setBrandNameInput(e.target.value)}
                                        placeholder="Boş bırakılırsa gizlenir (örn: TSI)"
                                        className="bg-[#1f2830] border border-[#2a343c] focus:border-[#f5c518]/60 rounded-[10px] px-3 py-2 text-[13.5px] text-[#f9f8ff] outline-none disabled:opacity-60"
                                    />
                                </div>
                                <div className="flex flex-col gap-1.5">
                                    <label htmlFor="site-brand-tagline" className="text-[12.5px] font-semibold text-[#f9f8ff]">
                                        Logo Yanı Alt Yazı
                                    </label>
                                    <input
                                        id="site-brand-tagline"
                                        type="text"
                                        maxLength={80}
                                        value={brandTaglineInput}
                                        disabled={!canEditSettings}
                                        onChange={(e) => setBrandTaglineInput(e.target.value)}
                                        placeholder="Boş bırakılırsa gizlenir (örn: TürkçeSesİndir.com)"
                                        className="bg-[#1f2830] border border-[#2a343c] focus:border-[#f5c518]/60 rounded-[10px] px-3 py-2 text-[13.5px] text-[#f9f8ff] outline-none disabled:opacity-60"
                                    />
                                </div>
                            </div>
                            <div className="flex flex-col gap-1.5">
                                <div className="flex items-center justify-between gap-2">
                                    <label htmlFor="site-logo-height" className="text-[12.5px] font-semibold text-[#f9f8ff]">
                                        Logo Boyutu (Yükseklik)
                                    </label>
                                    <span className="text-[12px] font-mono font-semibold text-[#f5c518]">
                                        {logoHeightInput} px
                                    </span>
                                </div>
                                <div className="flex items-center gap-3">
                                    <input
                                        id="site-logo-height"
                                        type="range"
                                        min={20}
                                        max={120}
                                        step={2}
                                        value={logoHeightInput}
                                        disabled={!canEditSettings}
                                        onChange={(e) => setLogoHeightInput(Number(e.target.value))}
                                        className="flex-1 accent-[#f5c518] cursor-pointer disabled:opacity-60"
                                    />
                                    <input
                                        type="number"
                                        min={20}
                                        max={120}
                                        value={logoHeightInput}
                                        disabled={!canEditSettings}
                                        onChange={(e) => setLogoHeightInput(Number(e.target.value) || 32)}
                                        aria-label="Logo yüksekliği piksel"
                                        className="w-20 bg-[#1f2830] border border-[#2a343c] focus:border-[#f5c518]/60 rounded-[10px] px-2.5 py-1.5 text-[13px] text-[#f9f8ff] outline-none disabled:opacity-60"
                                    />
                                </div>
                            </div>
                            <div className="flex flex-wrap items-center justify-between gap-3">
                                <p className="text-[12px] text-[#959ca3]">
                                    Her iki yazı alanı da boş bırakılırsa yazı gizlenir ve logo geniş alana yayılır.
                                </p>
                                {canEditSettings && (
                                    <button
                                        type="submit"
                                        disabled={savingBranding}
                                        className="bg-[#f5c518] hover:brightness-105 text-[#0e1518] font-bold text-[13px] px-4 py-2 rounded-[10px] cursor-pointer disabled:opacity-60"
                                    >
                                        {savingBranding ? 'Kaydediliyor...' : 'Görünüm Ayarlarını Kaydet'}
                                    </button>
                                )}
                            </div>
                        </form>
                    </div>

                    {/* Site Favicon */}
                    <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-5 flex flex-col gap-4">
                        <div className="flex flex-wrap items-start justify-between gap-3">
                            <div>
                                <h2 className="font-bold text-[16px] text-[#f9f8ff] flex items-center gap-2">
                                    <Globe className="size-4 text-[#f5c518]" />
                                    Site Faviconu
                                </h2>
                                <p className="text-[12.5px] text-[#959ca3] mt-0.5">
                                    Tarayıcı sekmesinde ve yer imlerinde görünen site ikonunu yükleyin (ICO, PNG, SVG, WebP — önerilen 32×32 veya 64×64 px, maks. 512 KB).
                                </p>
                            </div>
                            <span
                                className={`px-2.5 py-1 rounded-[8px] text-[11.5px] font-medium border ${
                                    customSiteFavicon
                                        ? 'bg-[#f5c518]/10 border-[#f5c518]/30 text-[#f5c518]'
                                        : 'bg-[#1f2830] border-[#2a343c] text-[#959ca3]'
                                }`}
                            >
                                {customSiteFavicon ? 'Özel Favicon Aktif' : 'Varsayılan Favicon'}
                            </span>
                        </div>

                        <div className="flex flex-wrap items-center gap-4">
                            <div className="bg-[#0e1518] border border-[#2a343c] rounded-[14px] px-4 py-3 flex items-center gap-3">
                                <div className="size-10 rounded-[10px] bg-[#1f2830] border border-[#2a343c] flex items-center justify-center shrink-0">
                                    <img
                                        src={siteFavicon}
                                        alt="Aktif Favicon"
                                        className="size-6 object-contain"
                                    />
                                </div>
                                <div className="flex flex-col min-w-0">
                                    <span className="text-[12.5px] font-semibold text-[#f9f8ff] truncate">
                                        {brandNameInput.trim() || 'TSI'} — Sekme Önizleme
                                    </span>
                                    <span className="text-[11px] text-[#959ca3] font-mono truncate max-w-[200px]">
                                        {siteFavicon}
                                    </span>
                                </div>
                            </div>

                            {canEditSettings && (
                                <div className="flex flex-wrap items-center gap-2.5">
                                    <input
                                        ref={faviconInputRef}
                                        type="file"
                                        accept=".ico,.png,.svg,.webp,.jpg,.jpeg,.gif,image/x-icon,image/vnd.microsoft.icon,image/png,image/svg+xml,image/webp"
                                        onChange={handleFaviconUpload}
                                        className="hidden"
                                    />
                                    <button
                                        type="button"
                                        onClick={() => faviconInputRef.current?.click()}
                                        disabled={uploadingFavicon || resettingFavicon}
                                        className="bg-[#f5c518] hover:brightness-105 text-[#0e1518] font-bold text-[13px] px-4 py-2.5 rounded-[12px] flex items-center gap-2 cursor-pointer disabled:opacity-60"
                                    >
                                        {uploadingFavicon ? (
                                            <Loader2 className="size-4 animate-spin" />
                                        ) : (
                                            <Upload className="size-4" />
                                        )}
                                        {uploadingFavicon ? 'Yükleniyor...' : 'Favicon Yükle'}
                                    </button>

                                    {customSiteFavicon && (
                                        <button
                                            type="button"
                                            onClick={handleFaviconReset}
                                            disabled={uploadingFavicon || resettingFavicon}
                                            className="bg-[#1f2830] hover:bg-[#263038] border border-[#2a343c] text-[#d5dbe0] font-semibold text-[13px] px-4 py-2.5 rounded-[12px] flex items-center gap-2 cursor-pointer disabled:opacity-60"
                                        >
                                            {resettingFavicon ? (
                                                <Loader2 className="size-4 animate-spin" />
                                            ) : (
                                                <RotateCcw className="size-4" />
                                            )}
                                            {resettingFavicon ? 'Sıfırlanıyor...' : 'Varsayılana Sıfırla'}
                                        </button>
                                    )}
                                </div>
                            )}
                        </div>
                    </div>

                    {/* Görünüm & Ana Sayfa */}
                    <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-5 flex flex-col gap-4">
                        <div>
                            <h2 className="font-bold text-[16px] text-[#f9f8ff] flex items-center gap-2">
                                <LayoutPanelTop className="size-4 text-[#f5c518]" />
                                Ana Sayfa Görünümü
                            </h2>
                            <p className="text-[12.5px] text-[#959ca3] mt-0.5">
                                Vitrin tasarımını ve ana sayfada listelenecek maksimum içerik sayısını belirleyin.
                            </p>
                        </div>

                        <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            {[
                                {
                                    id: 'v1',
                                    title: 'Carousel v1 (Klasik)',
                                    desc: 'Geniş ana kart ve sağda tek dikey "Sıradaki" poster önizlemesi.',
                                },
                                {
                                    id: 'v2',
                                    title: 'Carousel v2 (Katmanlı)',
                                    desc: 'Üst üste binen 3 kart ve sağ üstte sayfa noktaları.',
                                },
                            ].map((opt) => {
                                const active = carouselVersion === opt.id;
                                return (
                                    <button
                                        key={opt.id}
                                        type="button"
                                        onClick={() => handleCarouselChange(opt.id)}
                                        disabled={savingCarousel || !canEditSettings}
                                        className={`text-left p-4 rounded-[14px] border transition-all disabled:opacity-60 ${canEditSettings ? 'cursor-pointer' : 'cursor-not-allowed'} ${
                                            active
                                                ? 'bg-[#f5c518]/10 border-[#f5c518] text-[#f9f8ff]'
                                                : 'bg-[#1f2830] border-[#2a343c] text-[#d5dbe0] hover:border-[#3c4a55]'
                                        }`}
                                    >
                                        <div className="flex items-center justify-between gap-2">
                                            <span className="font-semibold text-[14px]">{opt.title}</span>
                                            {active && (
                                                <span className="bg-[#f5c518] text-[#0e1518] text-[10px] font-bold px-2 py-0.5 rounded-full">
                                                    Aktif
                                                </span>
                                            )}
                                        </div>
                                        <p className="text-[12px] text-[#959ca3] mt-1">{opt.desc}</p>
                                    </button>
                                );
                            })}
                        </div>

                        <form
                            onSubmit={handleHomeLimitSave}
                            className="border-t border-[#2a343c] pt-4 flex flex-wrap items-center justify-between gap-3"
                        >
                            <div>
                                <label htmlFor="home-items-limit" className="font-semibold text-[13.5px] text-[#f9f8ff] block">
                                    Ana Sayfa İçerik Sayısı
                                </label>
                                <p className="text-[12px] text-[#959ca3]">
                                    Listede gösterilecek maksimum içerik adedi (1–100).
                                </p>
                            </div>
                            <div className="flex items-center gap-2">
                                <input
                                    id="home-items-limit"
                                    type="number"
                                    min={1}
                                    max={100}
                                    value={homeItemsLimit}
                                    disabled={!canEditSettings}
                                    onChange={(e) => setHomeItemsLimit(e.target.value)}
                                    className="w-24 bg-[#1f2830] border border-[#2a343c] focus:border-[#f5c518]/60 rounded-[10px] px-3 py-2 text-[13.5px] text-[#f9f8ff] outline-none disabled:opacity-60"
                                />
                                {canEditSettings && (
                                    <button
                                        type="submit"
                                        disabled={savingHomeLimit}
                                        className="bg-[#f5c518] hover:brightness-105 text-[#0e1518] font-bold text-[13px] px-4 py-2 rounded-[10px] cursor-pointer disabled:opacity-60"
                                    >
                                        {savingHomeLimit ? 'Kaydediliyor...' : 'Kaydet'}
                                    </button>
                                )}
                            </div>
                        </form>
                    </div>

                    {/* Uzantı Grupları */}
                    <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-5 flex flex-col gap-4">
                        <div className="flex flex-wrap items-start justify-between gap-3">
                            <div>
                                <h2 className="font-bold text-[16px] text-[#f9f8ff] flex items-center gap-2">
                                    <FileAudio className="size-4 text-[#f5c518]" />
                                    Dosya Uzantı Grupları
                                </h2>
                                <p className="text-[12.5px] text-[#959ca3] mt-0.5">
                                    Yalnızca <strong className="text-[#f9f8ff]">Ses Uzantıları</strong> grubunda <code className="text-[#f5c518]">ffprobe</code> analizi yapılır.
                                </p>
                            </div>
                            {canEditSettings && (
                                <div className="flex flex-wrap items-center gap-2">
                                    <button
                                        type="button"
                                        onClick={handleAddGroup}
                                        disabled={savingExtensions}
                                        className="bg-[#1f2830] hover:bg-[#263038] border border-[#2a343c] text-[#f9f8ff] text-[12px] font-semibold px-3 py-1.5 rounded-[10px] flex items-center gap-1.5 cursor-pointer disabled:opacity-60"
                                    >
                                        <Plus className="size-3.5 text-[#f5c518]" />
                                        Yeni Grup
                                    </button>
                                    <button
                                        type="button"
                                        onClick={() => setExtensionGroups(DEFAULT_AUDIO_EXTENSION_GROUPS)}
                                        disabled={savingExtensions}
                                        className="bg-[#1f2830] hover:bg-[#263038] border border-[#2a343c] text-[#d5dbe0] text-[12px] font-medium px-3 py-1.5 rounded-[10px] flex items-center gap-1.5 cursor-pointer disabled:opacity-60"
                                    >
                                        <RotateCcw className="size-3.5" />
                                        Sıfırla
                                    </button>
                                </div>
                            )}
                        </div>

                        <div className="flex flex-col gap-3">
                            {extensionGroups.map((group) => {
                                const isLocked = Boolean(group.locked) || group.id === 'ses-uzantilari' || group.id === 'altyazi-uzantilari';
                                const isAudioGroup = group.id === 'ses-uzantilari';

                                return (
                                    <div
                                        key={group.id}
                                        className="bg-[#1f2830]/60 border border-[#2a343c] rounded-[14px] p-4 flex flex-col gap-3"
                                    >
                                        <div className="flex flex-wrap items-center justify-between gap-3">
                                            {isLocked ? (
                                                <div className="flex items-center gap-2">
                                                    <Lock className="size-3.5 text-[#959ca3]" />
                                                    <span className="text-[14px] font-semibold text-[#f9f8ff]">
                                                        {group.name}
                                                    </span>
                                                </div>
                                            ) : (
                                                <input
                                                    type="text"
                                                    value={group.name}
                                                    onChange={(e) => handleGroupNameChange(group.id, e.target.value)}
                                                    placeholder="Grup adı"
                                                    className="bg-[#161e24] border border-[#2a343c] focus:border-[#f5c518]/60 rounded-[10px] px-3 py-1.5 text-[14px] font-semibold text-[#f9f8ff] outline-none min-w-[200px] flex-1 max-w-xs"
                                                />
                                            )}

                                            <div className="flex items-center gap-2 flex-wrap">
                                                <span
                                                    className={`px-2.5 py-1 rounded-[8px] text-[11.5px] font-medium border ${
                                                        isAudioGroup
                                                            ? 'bg-[#22c55e]/10 border-[#22c55e]/30 text-[#4ade80]'
                                                            : 'bg-[#161e24] border-[#2a343c] text-[#959ca3]'
                                                    }`}
                                                >
                                                    {isAudioGroup ? 'ffprobe Analizi Yapılır' : 'ffprobe Analizi Yapılmaz'}
                                                </span>
                                                {!isLocked && (
                                                    <button
                                                        type="button"
                                                        onClick={() => handleRemoveGroup(group.id)}
                                                        aria-label={`${group.name} grubunu sil`}
                                                        className="p-1.5 rounded-[10px] bg-[#161e24] border border-[#2a343c] text-[#959ca3] hover:text-[#ef4444] hover:border-[#ef4444]/40 cursor-pointer"
                                                    >
                                                        <Trash2 className="size-4" />
                                                    </button>
                                                )}
                                            </div>
                                        </div>

                                        <div className="flex flex-wrap gap-1.5">
                                            {group.extensions.length === 0 ? (
                                                <span className="text-[12px] text-[#959ca3] italic">
                                                    Henüz uzantı yok.
                                                </span>
                                            ) : (
                                                group.extensions.map((ext) => (
                                                    <span
                                                        key={ext}
                                                        className="inline-flex items-center gap-1.5 bg-[#161e24] border border-[#2a343c] text-[#f9f8ff] text-[12px] font-mono px-2.5 py-1 rounded-[8px]"
                                                    >
                                                        .{ext}
                                                        <button
                                                            type="button"
                                                            onClick={() => handleRemoveExtensionFromGroup(group.id, ext)}
                                                            aria-label={`${ext} uzantısını kaldır`}
                                                            className="text-[#959ca3] hover:text-[#ef4444] cursor-pointer"
                                                        >
                                                            <X className="size-3" />
                                                        </button>
                                                    </span>
                                                ))
                                            )}
                                        </div>

                                        <div className="flex flex-wrap items-center gap-2">
                                            <input
                                                type="text"
                                                value={groupExtInputs[group.id] || ''}
                                                onChange={(e) =>
                                                    setGroupExtInputs((prev) => ({ ...prev, [group.id]: e.target.value }))
                                                }
                                                onKeyDown={(e) => {
                                                    if (e.key === 'Enter') {
                                                        e.preventDefault();
                                                        handleAddExtensionsToGroup(group.id);
                                                    }
                                                }}
                                                placeholder="Uzantı ekle (ör. srt, ass, vtt)"
                                                className="flex-1 min-w-[200px] max-w-sm bg-[#161e24] border border-[#2a343c] focus:border-[#f5c518]/60 rounded-[10px] px-3 py-1.5 text-[12.5px] text-[#f9f8ff] placeholder-[#68737d] outline-none"
                                            />
                                            <button
                                                type="button"
                                                onClick={() => handleAddExtensionsToGroup(group.id)}
                                                className="bg-[#161e24] hover:bg-[#263038] border border-[#2a343c] text-[#f9f8ff] font-semibold text-[12.5px] px-3 py-1.5 rounded-[10px] flex items-center gap-1 cursor-pointer"
                                            >
                                                <Plus className="size-3.5 text-[#f5c518]" />
                                                Ekle
                                            </button>
                                        </div>
                                    </div>
                                );
                            })}
                        </div>

                        {canEditSettings && (
                            <div className="border-t border-[#2a343c] pt-3 flex items-center justify-end">
                                <button
                                    type="button"
                                    onClick={handleSaveExtensionGroups}
                                    disabled={savingExtensions}
                                    className="bg-[#f5c518] hover:brightness-105 text-[#0e1518] font-bold text-[13px] px-4 py-2 rounded-[10px] cursor-pointer disabled:opacity-60"
                                >
                                    {savingExtensions ? 'Kaydediliyor...' : 'Uzantıları Kaydet'}
                                </button>
                            </div>
                        )}
                    </div>

                    {/* Zorunlu Şifre Sıfırlama */}
                    {canForcePasswordReset && (
                        <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-5 flex flex-col gap-3">
                            <div className="flex flex-wrap items-center justify-between gap-3">
                                <div>
                                    <h2 className="font-bold text-[16px] text-[#f9f8ff] flex items-center gap-2">
                                        <KeyRound className="size-4 text-[#f5c518]" />
                                        Toplu Zorunlu Şifre Sıfırlama
                                    </h2>
                                    <p className="text-[12.5px] text-[#959ca3] mt-0.5">
                                        Şifre algoritması değişikliği veya güvenlik güncellemelerinde tüm üyelerin (adminler hariç) ilk giriş denemelerinde e-posta ile yeni şifre belirlemesini zorunlu kılar.
                                    </p>
                                </div>
                                <button
                                    type="button"
                                    onClick={handleForcePasswordResetAll}
                                    disabled={forcingPasswordReset}
                                    className="bg-[#ef4444]/15 hover:bg-[#ef4444]/25 border border-[#ef4444]/40 text-[#fca5a5] font-bold text-[12.5px] px-4 py-2 rounded-[10px] flex items-center gap-2 cursor-pointer disabled:opacity-60 transition-colors"
                                >
                                    {forcingPasswordReset ? (
                                        <Loader2 className="size-3.5 animate-spin" />
                                    ) : (
                                        <KeyRound className="size-3.5" />
                                    )}
                                    {forcingPasswordReset ? 'Uygulanıyor...' : 'Tüm Üyeler İçin Zorunlu Kıl'}
                                </button>
                            </div>
                            {forceResetResult && (
                                <div className="bg-[#22c55e]/10 border border-[#22c55e]/30 text-[#86efac] text-[12.5px] px-3.5 py-2.5 rounded-[10px]">
                                    {forceResetResult.message}
                                </div>
                            )}
                            {forceResetStats?.has_campaign && (() => {
                                const statCards = [
                                    {
                                        key: 'targeted',
                                        label: 'Talepteki Üye',
                                        count: forceResetStats.total_targeted,
                                        users: forceResetStats.targeted_users || [],
                                        cardClass: 'bg-[#0e1518]/80 border-[#2a343c] hover:border-[#4b5864]',
                                        labelClass: 'text-[#959ca3]',
                                        countClass: 'text-[#f9f8ff]',
                                        badgeClass: 'bg-[#2a343c] text-[#f9f8ff]',
                                        popoverAlign: 'left-0',
                                    },
                                    {
                                        key: 'completed',
                                        label: 'Değiştiren',
                                        count: forceResetStats.completed_count,
                                        users: forceResetStats.completed_users || [],
                                        cardClass: 'bg-[#22c55e]/[0.06] border-[#22c55e]/25 hover:border-[#22c55e]/50',
                                        labelClass: 'text-[#86efac]/90',
                                        countClass: 'text-[#86efac]',
                                        badgeClass: 'bg-[#22c55e]/15 text-[#86efac]',
                                        popoverAlign: 'left-0',
                                    },
                                    {
                                        key: 'pending',
                                        label: 'Değiştirmeyen',
                                        count: forceResetStats.pending_count,
                                        users: forceResetStats.pending_users || [],
                                        cardClass: 'bg-[#f5c518]/[0.06] border-[#f5c518]/25 hover:border-[#f5c518]/50',
                                        labelClass: 'text-[#f5c518]/90',
                                        countClass: 'text-[#f5c518]',
                                        badgeClass: 'bg-[#f5c518]/15 text-[#f5c518]',
                                        popoverAlign: 'right-0',
                                    },
                                ];

                                const query = resetStatSearch.trim().toLowerCase();

                                return (
                                    <div className="grid grid-cols-1 sm:grid-cols-3 gap-2.5 pt-1">
                                        {statCards.map((card) => {
                                            const isOpen = hoveredResetStat === card.key;
                                            const filteredUsers = query
                                                ? card.users.filter(
                                                      (u) =>
                                                          (u.name || '').toLowerCase().includes(query) ||
                                                          (u.email || '').toLowerCase().includes(query)
                                                  )
                                                : card.users;

                                            return (
                                                <div
                                                    key={card.key}
                                                    className="relative"
                                                    onMouseEnter={() => {
                                                        if (hoveredResetStat !== card.key) {
                                                            setResetStatSearch('');
                                                        }
                                                        setHoveredResetStat(card.key);
                                                    }}
                                                    onMouseLeave={() => {
                                                        setHoveredResetStat((prev) => (prev === card.key ? null : prev));
                                                    }}
                                                >
                                                    <div
                                                        className={`border rounded-[12px] px-3.5 py-2.5 flex items-center justify-between gap-2 cursor-pointer transition-colors ${card.cardClass}`}
                                                    >
                                                        <span className={`text-[12px] ${card.labelClass}`}>{card.label}</span>
                                                        <span className={`text-[14px] font-bold tabular-nums ${card.countClass}`}>
                                                            {card.count}
                                                        </span>
                                                    </div>

                                                    {isOpen && (
                                                        <div
                                                            className={`absolute bottom-full ${card.popoverAlign} pb-1.5 z-40 w-full sm:w-[340px]`}
                                                        >
                                                            <div className="bg-[#0e1518] border border-[#2a343c] rounded-[14px] shadow-[0_18px_48px_rgba(0,0,0,0.65)] overflow-hidden">
                                                                <div className="px-3.5 py-2.5 border-b border-[#222b33] flex items-center justify-between gap-2">
                                                                    <span className="text-[12.5px] font-bold text-[#f9f8ff]">
                                                                        {card.label}
                                                                    </span>
                                                                    <span
                                                                        className={`text-[11px] font-bold px-2 py-0.5 rounded-full tabular-nums ${card.badgeClass}`}
                                                                    >
                                                                        {filteredUsers.length}
                                                                        {query ? ` / ${card.users.length}` : ''}
                                                                    </span>
                                                                </div>

                                                                {card.users.length > 8 && (
                                                                    <div className="px-3 py-2 border-b border-[#222b33]">
                                                                        <input
                                                                            type="text"
                                                                            value={resetStatSearch}
                                                                            onChange={(e) => setResetStatSearch(e.target.value)}
                                                                            placeholder="Üye adı veya e-posta ara..."
                                                                            className="w-full bg-[#161e24] border border-[#2a343c] focus:border-[#4b5864] rounded-[8px] px-2.5 py-1.5 text-[12px] text-[#f9f8ff] placeholder-[#6b7280] outline-none"
                                                                        />
                                                                    </div>
                                                                )}

                                                                <div className="max-h-[260px] overflow-y-auto divide-y divide-[#1b242b]">
                                                                    {filteredUsers.length === 0 ? (
                                                                        <div className="px-3.5 py-5 text-center text-[12px] text-[#959ca3]">
                                                                            {query
                                                                                ? 'Aramayla eşleşen üye bulunamadı.'
                                                                                : 'Bu listede üye bulunmuyor.'}
                                                                        </div>
                                                                    ) : (
                                                                        filteredUsers.map((user) => (
                                                                            <div
                                                                                key={user.id}
                                                                                className="px-3.5 py-2 flex items-center justify-between gap-2 hover:bg-[#161e24]/80 transition-colors"
                                                                            >
                                                                                <div className="min-w-0">
                                                                                    <Link
                                                                                        to={`/admin/users?user=${user.id}`}
                                                                                        onClick={() => setHoveredResetStat(null)}
                                                                                        className="block text-[12.5px] font-semibold text-[#f9f8ff] hover:text-[#f5c518] hover:underline truncate transition-colors"
                                                                                    >
                                                                                        {user.name}
                                                                                    </Link>
                                                                                    <div className="text-[11px] text-[#959ca3] truncate">
                                                                                        {user.email}
                                                                                    </div>
                                                                                </div>
                                                                                <div className="flex items-center gap-1.5 shrink-0">
                                                                                    <span
                                                                                        className={`text-[10.5px] font-semibold px-2 py-0.5 rounded-full border ${
                                                                                            user.active_plan_name
                                                                                                ? 'bg-[#f5c518]/10 text-[#f5c518] border-[#f5c518]/25'
                                                                                                : 'bg-[#1b242b] text-[#959ca3] border-[#2a343c]'
                                                                                        }`}
                                                                                        style={
                                                                                            user.active_plan_name && user.active_plan_color
                                                                                                ? {
                                                                                                    color: user.active_plan_color,
                                                                                                    borderColor: `${user.active_plan_color}40`,
                                                                                                    backgroundColor: `${user.active_plan_color}18`,
                                                                                                }
                                                                                                : undefined
                                                                                        }
                                                                                    >
                                                                                        {user.active_plan_name || 'Paket Yok'}
                                                                                    </span>
                                                                                    {card.key === 'targeted' && (
                                                                                        <span
                                                                                            className={`shrink-0 text-[10.5px] font-semibold px-2 py-0.5 rounded-full ${
                                                                                                user.status === 'completed'
                                                                                                    ? 'bg-[#22c55e]/15 text-[#86efac]'
                                                                                                    : 'bg-[#f5c518]/15 text-[#f5c518]'
                                                                                            }`}
                                                                                        >
                                                                                            {user.status === 'completed'
                                                                                                ? 'Değiştirdi'
                                                                                                : 'Bekliyor'}
                                                                                        </span>
                                                                                    )}
                                                                                </div>
                                                                            </div>
                                                                        ))
                                                                    )}
                                                                </div>
                                                            </div>
                                                        </div>
                                                    )}
                                                </div>
                                            );
                                        })}
                                    </div>
                                );
                            })()}
                        </div>
                    )}

                    {/* İçerikleri Sıfırla (Tehlikeli Bölge) */}
                    {canUseSystemTools && (
                        <div className="bg-[#161e24] border border-[#ef4444]/35 rounded-[18px] p-5 flex flex-col gap-3">
                            <div className="flex flex-wrap items-center justify-between gap-3">
                                <div>
                                    <h2 className="font-bold text-[16px] text-[#fca5a5] flex items-center gap-2">
                                        <AlertTriangle className="size-4 text-[#ef4444]" />
                                        İçerikleri Sıfırla (Tehlikeli Bölge)
                                    </h2>
                                    <p className="text-[12.5px] text-[#959ca3] mt-0.5">
                                        Tüm film/dizi içeriklerini, ses sürümlerini, altyazıları ve bağlı gateway sunucularındaki tüm dosyaları kalıcı olarak siler. İşlem için mevcut yönetici parolanız istenir.
                                    </p>
                                </div>
                                <button
                                    type="button"
                                    onClick={handleOpenResetMediaModal}
                                    disabled={resettingMedia}
                                    className="bg-[#ef4444]/15 hover:bg-[#ef4444]/25 border border-[#ef4444]/40 text-[#fca5a5] font-bold text-[12.5px] px-4 py-2 rounded-[10px] flex items-center gap-2 cursor-pointer disabled:opacity-60 transition-colors shrink-0"
                                >
                                    <Trash2 className="size-3.5" />
                                    Tüm İçerikleri Sıfırla
                                </button>
                            </div>
                            {resetMediaResult && (
                                <div className="bg-[#22c55e]/10 border border-[#22c55e]/30 text-[#86efac] text-[12.5px] px-3.5 py-2.5 rounded-[10px]">
                                    {resetMediaResult.message}
                                </div>
                            )}
                        </div>
                    )}

                    {/* Yedekleme & Sunucu Araçları */}
                    <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-5 flex flex-col gap-4">
                        <div className="flex flex-wrap items-center justify-between gap-3">
                            <div>
                                <h2 className="font-bold text-[16px] text-[#f9f8ff] flex items-center gap-2">
                                    <Archive className="size-4 text-[#f5c518]" />
                                    Yedekleme & Sunucu Araçları
                                </h2>
                                <p className="text-[12.5px] text-[#959ca3] mt-0.5">
                                    Taksonomi ve VIP planlarını yedekleyin veya sunucu bileşenlerini (<code className="text-[#f5c518]">ffprobe</code> / <code className="text-[#f5c518]">ffmpeg</code>) kontrol edin.
                                </p>
                            </div>
                            <div className="flex flex-wrap items-center gap-2">
                                {canUseSystemTools && (
                                    <>
                                        <a
                                            href="/api/admin/system/export"
                                            download
                                            className="bg-[#1f2830] hover:bg-[#263038] border border-[#2a343c] text-[#f9f8ff] font-semibold text-[12.5px] px-3.5 py-2 rounded-[10px] flex items-center gap-1.5"
                                        >
                                            <Download className="size-3.5 text-[#f5c518]" />
                                            Dışa Aktar (.zip)
                                        </a>
                                        <label
                                            className={`bg-[#1f2830] hover:bg-[#263038] border border-[#2a343c] text-[#f9f8ff] font-semibold text-[12.5px] px-3.5 py-2 rounded-[10px] flex items-center gap-1.5 cursor-pointer ${
                                                importing ? 'opacity-60 pointer-events-none' : ''
                                            }`}
                                        >
                                            {importing ? (
                                                <Loader2 className="size-3.5 animate-spin text-[#f5c518]" />
                                            ) : (
                                                <Upload className="size-3.5 text-[#f5c518]" />
                                            )}
                                            {importing ? 'Aktarılıyor...' : 'İçe Aktar (.zip)'}
                                            <input
                                                type="file"
                                                accept=".zip,application/zip"
                                                onChange={handleImport}
                                                className="hidden"
                                            />
                                        </label>
                                    </>
                                )}
                                <button
                                    type="button"
                                    onClick={loadStatus}
                                    disabled={loadingStatus}
                                    className="bg-[#1f2830] hover:bg-[#263038] border border-[#2a343c] text-[#f9f8ff] text-[12.5px] font-semibold px-3.5 py-2 rounded-[10px] flex items-center gap-1.5 cursor-pointer disabled:opacity-60"
                                >
                                    <RefreshCw className={`size-3.5 text-[#f5c518] ${loadingStatus ? 'animate-spin' : ''}`} />
                                    {loadingStatus ? 'Kontrol Ediliyor...' : status ? 'Yeniden Kontrol Et' : 'Bileşenleri Kontrol Et'}
                                </button>
                            </div>
                        </div>

                        {importResult && (
                            <div className="bg-[#22c55e]/10 border border-[#22c55e]/30 rounded-[12px] px-4 py-2.5 text-[12px] text-[#4ade80]">
                                Son içe aktarım: {importResult.audio_sources} ses kaynağı, {importResult.fps_profiles} FPS değeri, {importResult.audio_editions ?? 0} sürüm,{' '}
                                {importResult.vip_plans} VIP plan, {importResult.images} görsel geri yüklendi.
                            </div>
                        )}

                        {status && (
                            <div className="border-t border-[#2a343c] pt-4 flex flex-col gap-4">
                                <div className="flex flex-wrap items-center justify-between gap-3">
                                    <div
                                        className={`flex items-center gap-2 px-3.5 py-2 rounded-[12px] text-[12.5px] font-semibold border ${
                                            status.healthy
                                                ? 'bg-[#22c55e]/10 border-[#22c55e]/30 text-[#4ade80]'
                                                : 'bg-[#f59e0b]/10 border-[#f59e0b]/35 text-[#fbbf24]'
                                        }`}
                                    >
                                        {status.healthy ? (
                                            <>
                                                <CheckCircle2 className="size-4" />
                                                Sistem Sağlıklı — Tüm kritik bileşenler hazır ({status.os} • {status.arch})
                                            </>
                                        ) : (
                                            <>
                                                <AlertTriangle className="size-4" />
                                                Eksik bileşen tespit edildi ({status.os} • {status.arch})
                                            </>
                                        )}
                                    </div>
                                    {canUseSystemTools && (
                                        <div className="flex flex-wrap items-center gap-2">
                                            <button
                                                type="button"
                                                onClick={handleInstall}
                                                disabled={installing || !status.can_auto_install}
                                                className="bg-[#f5c518] hover:brightness-105 disabled:opacity-50 text-[#0e1518] font-bold text-[12.5px] px-4 py-2 rounded-[10px] flex items-center gap-1.5 cursor-pointer"
                                            >
                                                {installing ? <Loader2 className="size-3.5 animate-spin" /> : <Download className="size-3.5" />}
                                                {installing
                                                    ? 'Kuruluyor...'
                                                    : status.ffprobe.installed
                                                      ? 'ffprobe / ffmpeg Güncelle'
                                                      : 'ffprobe & ffmpeg Otomatik Kur'}
                                            </button>
                                            <button
                                                type="button"
                                                onClick={handleInstallSubtitleTools}
                                                disabled={installingSubtitleTools || !status.can_auto_install}
                                                className="bg-[#38bdf8] hover:brightness-105 disabled:opacity-50 text-[#0e1518] font-bold text-[12.5px] px-4 py-2 rounded-[10px] flex items-center gap-1.5 cursor-pointer"
                                            >
                                                {installingSubtitleTools ? <Loader2 className="size-3.5 animate-spin" /> : <Download className="size-3.5" />}
                                                {installingSubtitleTools
                                                    ? 'Kuruluyor...'
                                                    : status.subtitle_edit?.installed
                                                      ? 'Altyazı CLI (seconv) Güncelle'
                                                      : 'Altyazı CLI (seconv) Otomatik Kur'}
                                            </button>
                                        </div>
                                    )}
                                </div>

                                <div className="grid grid-cols-1 md:grid-cols-3 gap-3">
                                    {[
                                        { label: 'ffprobe', info: status.ffprobe },
                                        { label: 'ffmpeg', info: status.ffmpeg },
                                        ...(status.subtitle_edit ? [{ label: 'seconv (Altyazı SUP/OCR)', info: status.subtitle_edit }] : []),
                                    ].map(({ label, info }) => (
                                        <div key={label} className="bg-[#1f2830] border border-[#2a343c] rounded-[12px] p-3.5 flex flex-col gap-1 text-[12px]">
                                            <div className="flex items-center justify-between">
                                                <span className="font-bold text-[13.5px] text-[#f9f8ff]">{label}</span>
                                                <span
                                                    className={`px-2 py-0.5 rounded-[6px] text-[11px] font-semibold ${
                                                        info.installed ? 'bg-[#22c55e]/15 text-[#4ade80]' : 'bg-[#ef4444]/15 text-[#f87171]'
                                                    }`}
                                                >
                                                    {SOURCE_LABELS[info.source] || info.source}
                                                </span>
                                            </div>
                                            <p className="text-[#959ca3] truncate">{info.path || 'Bulunamadı'}</p>
                                            {info.version && <p className="text-[#d1d5db] text-[11px] truncate">{info.version}</p>}
                                        </div>
                                    ))}
                                </div>

                                <div className="grid grid-cols-1 lg:grid-cols-2 gap-3">
                                    <div className="bg-[#1f2830]/60 border border-[#2a343c] rounded-[12px] p-4 flex flex-col gap-2">
                                        <h3 className="font-bold text-[13.5px] text-[#f9f8ff]">Sistem Kontrolleri</h3>
                                        {status.checks.map((c) => (
                                            <div key={c.key} className="flex items-center justify-between gap-2 text-[12px]">
                                                <div className="min-w-0">
                                                    <span className="font-medium text-[#f9f8ff]">{c.label}</span>
                                                    <span className="text-[#959ca3] ml-2 text-[11px]">{c.value}</span>
                                                </div>
                                                {c.ok ? (
                                                    <CheckCircle2 className="size-3.5 text-[#4ade80] shrink-0" />
                                                ) : (
                                                    <AlertTriangle className={`size-3.5 shrink-0 ${c.critical ? 'text-[#f87171]' : 'text-[#fbbf24]'}`} />
                                                )}
                                            </div>
                                        ))}
                                    </div>
                                    <div className="bg-[#1f2830]/60 border border-[#2a343c] rounded-[12px] p-4 flex flex-col gap-2">
                                        <h3 className="font-bold text-[13.5px] text-[#f9f8ff]">PHP Eklentileri</h3>
                                        <div className="grid grid-cols-2 gap-1.5">
                                            {status.extensions.map((ext) => (
                                                <div key={ext.name} className="flex items-center justify-between bg-[#161e24] rounded-[8px] px-2.5 py-1.5 text-[11.5px]">
                                                    <code className="text-[#f9f8ff]">{ext.name}</code>
                                                    {ext.ok ? (
                                                        <CheckCircle2 className="size-3.5 text-[#4ade80]" />
                                                    ) : (
                                                        <AlertTriangle className="size-3.5 text-[#f87171]" />
                                                    )}
                                                </div>
                                            ))}
                                        </div>
                                    </div>
                                </div>

                                <div className="flex flex-col gap-1.5">
                                    <span className="text-[11.5px] font-semibold text-[#959ca3] flex items-center gap-1.5">
                                        <Terminal className="size-3.5 text-[#f5c518]" />
                                        Alternatif SSH Komutları
                                    </span>
                                    {commands.map((c) => (
                                        <div key={c.cmd} className="bg-[#0e1518] border border-[#2a343c] rounded-[10px] px-3 py-2 flex items-center justify-between gap-3">
                                            <div className="min-w-0">
                                                <p className="text-[10px] text-[#959ca3]">{c.label}</p>
                                                <code className="text-[11.5px] text-[#f5c518] break-all">{c.cmd}</code>
                                            </div>
                                            <button
                                                type="button"
                                                onClick={() => copyCmd(c.cmd)}
                                                title="Kopyala"
                                                className="text-[#959ca3] hover:text-[#f9f8ff] p-1 cursor-pointer shrink-0"
                                            >
                                                <Copy className="size-3.5" />
                                            </button>
                                        </div>
                                    ))}
                                </div>
                            </div>
                        )}
                    </div>
                </div>
            )}

            {activeTab === 'seo' && (
                <div className="flex flex-col gap-5">
                    {/* Arama Motoru Gizliliği */}
                    <div
                        className={`border rounded-[18px] p-5 flex flex-wrap items-center justify-between gap-4 transition-colors ${
                            sitePrivacyMode
                                ? 'bg-[#2a161b]/60 border-[#ef4444]/45'
                                : 'bg-[#161e24] border-[#2a343c]'
                        }`}
                    >
                        <div className="max-w-2xl">
                            <h2 className="font-bold text-[16px] text-[#f9f8ff] flex items-center gap-2">
                                <EyeOff className={`size-4 ${sitePrivacyMode ? 'text-[#f87171]' : 'text-[#f5c518]'}`} />
                                {siteVisibilityMode === 'private'
                                    ? 'Komple Gizli Mod Aktif (Özel Platform)'
                                    : siteVisibilityMode === 'home_only'
                                        ? 'Sadece Anasayfa Modu Aktif (Kısmi Gizlilik)'
                                        : 'Arama Motoru Gizliliği Kapalı (Komple Açık)'}
                            </h2>
                            <p className="text-[12.5px] text-[#959ca3] mt-0.5 leading-relaxed">
                                {siteVisibilityMode === 'private'
                                    ? 'Tüm arama motorları (Googlebot dahil) ve üye olmayan ziyaretçiler engellenmiştir; yalnızca özel giriş sayfası ve giriş/kayıt sayfaları aktiftir.'
                                    : siteVisibilityMode === 'home_only'
                                        ? 'Arama motorları engellenmiştir; üye olmayan ziyaretçiler yalnızca ana sayfayı ve giriş/kayıt sayfalarını görebilir.'
                                        : 'Arama motorları halka açık tüm sayfaları ve sitemap.xml haritasını normal şekilde tarayabilir.'}
                            </p>
                        </div>

                        <div className="flex items-center gap-2 shrink-0">
                            {sitePrivacyMode ? (
                                <button
                                    type="button"
                                    disabled={!canEditSettings || savingVisibilityMode}
                                    onClick={() => handleVisibilityModeChange('public')}
                                    className="inline-flex items-center gap-2 px-4 py-2 rounded-[12px] font-bold text-[13px] border bg-[#ef4444] hover:bg-[#dc2626] border-[#ef4444] text-white transition-all cursor-pointer disabled:opacity-50"
                                >
                                    {savingVisibilityMode && <Loader2 className="size-4 animate-spin" />}
                                    Komple Açık Moda Geç
                                </button>
                            ) : (
                                <button
                                    type="button"
                                    disabled={!canEditSettings || savingVisibilityMode}
                                    onClick={() => handleVisibilityModeChange('private')}
                                    className="inline-flex items-center gap-2 px-4 py-2 rounded-[12px] font-bold text-[13px] border bg-[#1f2830] hover:bg-[#263038] border-[#2a343c] text-[#f9f8ff] transition-all cursor-pointer disabled:opacity-50"
                                >
                                    {savingVisibilityMode && <Loader2 className="size-4 animate-spin" />}
                                    Komple Gizli Moda Geç
                                </button>
                            )}
                            <button
                                type="button"
                                onClick={() => setActiveTab('site')}
                                className="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-[12px] font-semibold text-[12.5px] border bg-[#161e24] hover:bg-[#1f2830] border-[#2a343c] text-[#d5dbe0] cursor-pointer"
                            >
                                Site Ayarlarında Seç
                            </button>
                        </div>
                    </div>

                    {/* SEO & Başlık Şablonları Formu */}
                    <form onSubmit={handleSaveSeo} className="flex flex-col gap-5">
                        {/* Genel Marka & Meta Bilgileri */}
                        <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-5 flex flex-col gap-4">
                            <div>
                                <h2 className="font-bold text-[16px] text-[#f9f8ff] flex items-center gap-2">
                                    <Globe className="size-4 text-[#f5c518]" />
                                    Genel Site & Meta Bilgileri
                                </h2>
                                <p className="text-[12.5px] text-[#959ca3] mt-0.5">
                                    Tüm sayfa başlıklarında kullanılan marka adı ve varsayılan arama motoru açıklamaları.
                                </p>
                            </div>

                            <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                                <div className="flex flex-col gap-1.5">
                                    <label className="text-[12.5px] font-semibold text-[#d5dbe0]">
                                        Site Adı (<code className="text-[#f5c518]">{'{site_name}'}</code>)
                                    </label>
                                    <input
                                        type="text"
                                        value={seoSettings.site_name}
                                        disabled={!canEditSettings}
                                        onChange={(e) => handleSeoFieldChange('site_name', e.target.value)}
                                        placeholder="TürkçeSesİndir"
                                        className="bg-[#1f2830] border border-[#2a343c] focus:border-[#f5c518]/60 rounded-[10px] px-3.5 py-2 text-[13.5px] text-[#f9f8ff] outline-none disabled:opacity-60"
                                    />
                                </div>

                                <div className="flex flex-col gap-1.5">
                                    <label className="text-[12.5px] font-semibold text-[#d5dbe0]">
                                        Panel / Kısa Marka Başlığı (<code className="text-[#f5c518]">{'{brand_title}'}</code>)
                                    </label>
                                    <input
                                        type="text"
                                        value={seoSettings.brand_title}
                                        disabled={!canEditSettings}
                                        onChange={(e) => handleSeoFieldChange('brand_title', e.target.value)}
                                        placeholder="TSI — TürkçeSesİndir.com"
                                        className="bg-[#1f2830] border border-[#2a343c] focus:border-[#f5c518]/60 rounded-[10px] px-3.5 py-2 text-[13.5px] text-[#f9f8ff] outline-none disabled:opacity-60"
                                    />
                                    <span className="text-[11px] text-[#959ca3]">
                                        Giriş, ayarlar, admin paneli ve gizlilik modunda kullanılır.
                                    </span>
                                </div>
                            </div>

                            <div className="flex flex-col gap-1.5">
                                <label className="text-[12.5px] font-semibold text-[#d5dbe0]">
                                    Varsayılan Meta Açıklama (Description)
                                </label>
                                <textarea
                                    rows={2}
                                    value={seoSettings.default_description}
                                    disabled={!canEditSettings}
                                    onChange={(e) => handleSeoFieldChange('default_description', e.target.value)}
                                    className="bg-[#1f2830] border border-[#2a343c] focus:border-[#f5c518]/60 rounded-[10px] px-3.5 py-2 text-[13px] text-[#f9f8ff] outline-none resize-y disabled:opacity-60"
                                />
                            </div>

                            <div className="flex flex-col gap-1.5">
                                <label className="text-[12.5px] font-semibold text-[#d5dbe0]">
                                    Varsayılan Anahtar Kelimeler (Keywords)
                                </label>
                                <input
                                    type="text"
                                    value={seoSettings.default_keywords}
                                    disabled={!canEditSettings}
                                    onChange={(e) => handleSeoFieldChange('default_keywords', e.target.value)}
                                    className="bg-[#1f2830] border border-[#2a343c] focus:border-[#f5c518]/60 rounded-[10px] px-3.5 py-2 text-[13px] text-[#f9f8ff] outline-none disabled:opacity-60"
                                />
                            </div>
                        </div>

                        {/* Sayfa Başlık Şablonları */}
                        <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-5 flex flex-col gap-4">
                            <div className="flex flex-wrap items-start justify-between gap-3">
                                <div>
                                    <h2 className="font-bold text-[16px] text-[#f9f8ff] flex items-center gap-2">
                                        <Sparkles className="size-4 text-[#f5c518]" />
                                        Sayfa Başlık Şablonları (&lt;title&gt;)
                                    </h2>
                                    <p className="text-[12.5px] text-[#959ca3] mt-0.5">
                                        Her sayfanın tarayıcı sekmesi ve arama sonuçlarındaki başlık yapısını özelleştirin.
                                    </p>
                                </div>
                                {canEditSettings && (
                                    <button
                                        type="button"
                                        onClick={handleResetSeoDefaults}
                                        className="bg-[#1f2830] hover:bg-[#263038] border border-[#2a343c] text-[#d5dbe0] text-[12px] font-medium px-3 py-1.5 rounded-[10px] flex items-center gap-1.5 cursor-pointer"
                                    >
                                        <RotateCcw className="size-3.5" />
                                        Varsayılanlara Sıfırla
                                    </button>
                                )}
                            </div>

                            <div className="grid grid-cols-1 lg:grid-cols-2 gap-3.5">
                                {SEO_TITLE_FIELDS.map((item) => (
                                    <div
                                        key={item.key}
                                        className="bg-[#1f2830]/60 border border-[#2a343c] rounded-[14px] p-3.5 flex flex-col gap-2"
                                    >
                                        <div className="flex items-center justify-between gap-2">
                                            <span className="text-[13.5px] font-semibold text-[#f9f8ff]">
                                                {item.label}
                                            </span>
                                            <code className="text-[11px] text-[#f5c518] bg-[#161e24] px-2 py-0.5 rounded-[6px] border border-[#2a343c]">
                                                {item.route}
                                            </code>
                                        </div>

                                        <input
                                            type="text"
                                            value={seoSettings.titles?.[item.key] ?? ''}
                                            disabled={!canEditSettings}
                                            onChange={(e) => handleSeoTitleChange(item.key, e.target.value)}
                                            className="bg-[#161e24] border border-[#2a343c] focus:border-[#f5c518]/60 rounded-[10px] px-3 py-2 text-[13px] text-[#f9f8ff] outline-none disabled:opacity-60"
                                        />

                                        <div className="flex flex-col gap-0.5 text-[11px] text-[#959ca3]">
                                            <span>{item.hint}</span>
                                            <span className="text-[#d5dbe0] truncate">
                                                Önizleme: <strong className="font-medium text-[#f9f8ff]">{previewTitle(item.key)}</strong>
                                            </span>
                                        </div>
                                    </div>
                                ))}
                            </div>

                            {canEditSettings && (
                                <div className="border-t border-[#2a343c] pt-4 flex items-center justify-end">
                                    <button
                                        type="submit"
                                        disabled={savingSeo}
                                        className="bg-[#f5c518] hover:brightness-105 text-[#0e1518] font-bold text-[13.5px] px-5 py-2.5 rounded-[12px] flex items-center gap-2 cursor-pointer disabled:opacity-60"
                                    >
                                        {savingSeo ? <Loader2 className="size-4 animate-spin" /> : <Save className="size-4" />}
                                        {savingSeo ? 'Kaydediliyor...' : 'SEO Ayarlarını Kaydet'}
                                    </button>
                                </div>
                            )}
                        </div>
                    </form>
                </div>
            )}

            {activeTab === 'social' && (
                <form onSubmit={handleSaveSocialChannels} className="flex flex-col gap-5">
                    <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-5 flex flex-col gap-4">
                        <div className="flex flex-wrap items-start justify-between gap-3">
                            <div>
                                <h2 className="font-bold text-[16px] text-[#f9f8ff] flex items-center gap-2">
                                    <Share2 className="size-4 text-[#f5c518]" />
                                    Sosyal Kanallar ve İletişim Adresleri
                                </h2>
                                <p className="text-[12.5px] text-[#959ca3] mt-0.5">
                                    Eklediğiniz bağlantılar kullanıcı tarafındaki sol menünün (sidebar) en altında ikonlar halinde görünür ve tıklandığında yeni sekmede açılır.
                                </p>
                            </div>
                            {canEditSettings && (
                                <button
                                    type="button"
                                    onClick={() => handleAddSocialChannel('telegram')}
                                    className="bg-[#1f2830] hover:bg-[#263038] border border-[#2a343c] text-[#f9f8ff] text-[12.5px] font-semibold px-3.5 py-2 rounded-[10px] flex items-center gap-1.5 cursor-pointer"
                                >
                                    <Plus className="size-4 text-[#f5c518]" />
                                    Kanal Ekle
                                </button>
                            )}
                        </div>

                        {socialChannels.length === 0 ? (
                            <div className="bg-[#1f2830]/50 border border-dashed border-[#2a343c] rounded-[14px] p-6 text-center flex flex-col items-center gap-2">
                                <Share2 className="size-7 text-[#959ca3]/60" />
                                <p className="text-[13.5px] font-medium text-[#d5dbe0]">
                                    Henüz sosyal kanal eklenmemiş.
                                </p>
                                <p className="text-[12px] text-[#959ca3]">
                                    Facebook, Twitter, Instagram, WhatsApp, Telegram gibi iletişim adresleri ekleyebilirsiniz.
                                </p>
                            </div>
                        ) : (
                            <div className="flex flex-col gap-3">
                                {socialChannels.map((channel, index) => {
                                    const meta = getSocialPlatformMeta(channel.platform);
                                    return (
                                        <div
                                            key={channel.id || index}
                                            className="bg-[#1f2830]/60 border border-[#2a343c] rounded-[14px] p-3.5 flex flex-col md:flex-row md:items-center gap-3"
                                        >
                                            <div className="flex items-center gap-2.5 shrink-0">
                                                <div className="size-9 rounded-[10px] bg-[#161e24] border border-[#2a343c] flex items-center justify-center text-[#f5c518] shrink-0">
                                                    <SocialPlatformIcon platform={channel.platform} className="size-4" />
                                                </div>
                                                <select
                                                    value={channel.platform}
                                                    disabled={!canEditSettings}
                                                    onChange={(e) => handleSocialChannelChange(index, 'platform', e.target.value)}
                                                    className="bg-[#161e24] border border-[#2a343c] focus:border-[#f5c518]/60 rounded-[10px] px-3 py-2 text-[13px] text-[#f9f8ff] outline-none disabled:opacity-60"
                                                >
                                                    {SOCIAL_PLATFORMS.map((p) => (
                                                        <option key={p.id} value={p.id}>
                                                            {p.name}
                                                        </option>
                                                    ))}
                                                </select>
                                            </div>

                                            <input
                                                type="text"
                                                value={channel.label || ''}
                                                disabled={!canEditSettings}
                                                onChange={(e) => handleSocialChannelChange(index, 'label', e.target.value)}
                                                placeholder={`Etiket (ör. ${meta.name})`}
                                                maxLength={80}
                                                className="md:w-44 bg-[#161e24] border border-[#2a343c] focus:border-[#f5c518]/60 rounded-[10px] px-3 py-2 text-[13px] text-[#f9f8ff] placeholder-[#959ca3]/70 outline-none disabled:opacity-60"
                                            />

                                            <input
                                                type="url"
                                                required
                                                value={channel.url || ''}
                                                disabled={!canEditSettings}
                                                onChange={(e) => handleSocialChannelChange(index, 'url', e.target.value)}
                                                placeholder={meta.placeholder}
                                                maxLength={500}
                                                className="flex-1 min-w-0 bg-[#161e24] border border-[#2a343c] focus:border-[#f5c518]/60 rounded-[10px] px-3 py-2 text-[13px] text-[#f9f8ff] placeholder-[#959ca3]/70 outline-none disabled:opacity-60"
                                            />

                                            <div className="flex items-center gap-1.5 shrink-0 self-end md:self-auto">
                                                {channel.url && /^https?:\/\//i.test(channel.url) && (
                                                    <a
                                                        href={channel.url}
                                                        target="_blank"
                                                        rel="noopener noreferrer"
                                                        title="Bağlantıyı yeni sekmede test et"
                                                        className="size-9 rounded-[10px] bg-[#161e24] border border-[#2a343c] hover:border-[#f5c518]/50 flex items-center justify-center text-[#959ca3] hover:text-[#f5c518] transition-colors"
                                                    >
                                                        <ExternalLink className="size-4" />
                                                    </a>
                                                )}
                                                {canEditSettings && (
                                                    <button
                                                        type="button"
                                                        onClick={() => handleRemoveSocialChannel(index)}
                                                        title="Kaldır"
                                                        className="size-9 rounded-[10px] bg-[#161e24] border border-[#2a343c] hover:border-red-500/50 flex items-center justify-center text-[#959ca3] hover:text-red-400 transition-colors cursor-pointer"
                                                    >
                                                        <Trash2 className="size-4" />
                                                    </button>
                                                )}
                                            </div>
                                        </div>
                                    );
                                })}
                            </div>
                        )}

                        {canEditSettings && (
                            <div className="border-t border-[#2a343c] pt-4 flex items-center justify-between gap-3">
                                <span className="text-[12px] text-[#959ca3]">
                                    Toplam {socialChannels.length} kanal
                                </span>
                                <button
                                    type="submit"
                                    disabled={savingSocialChannels}
                                    className="bg-[#f5c518] hover:brightness-105 text-[#0e1518] font-bold text-[13.5px] px-5 py-2.5 rounded-[12px] flex items-center gap-2 cursor-pointer disabled:opacity-60"
                                >
                                    {savingSocialChannels ? <Loader2 className="size-4 animate-spin" /> : <Save className="size-4" />}
                                    {savingSocialChannels ? 'Kaydediliyor...' : 'Sosyal Kanalları Kaydet'}
                                </button>
                            </div>
                        )}
                    </div>
                </form>
            )}

            {resetMediaModalOpen && (
                <div
                    className="fixed inset-0 z-50 bg-black/75 backdrop-blur-xs flex items-center justify-center p-4"
                    onClick={() => {
                        if (!resettingMedia) {
                            setResetMediaModalOpen(false);
                            setResetMediaPassword('');
                            setResetMediaError('');
                        }
                    }}
                >
                    <div
                        className="w-full max-w-[440px] bg-[#161e24] border border-[#ef4444]/40 rounded-[18px] p-5 flex flex-col gap-4 shadow-2xl"
                        onClick={(e) => e.stopPropagation()}
                    >
                        <div className="flex items-start justify-between gap-3">
                            <div className="flex items-center gap-2.5">
                                <div className="size-9 rounded-[10px] bg-[#ef4444]/15 border border-[#ef4444]/30 flex items-center justify-center shrink-0">
                                    <AlertTriangle className="size-4 text-[#ef4444]" />
                                </div>
                                <div>
                                    <h3 className="font-bold text-[15px] text-[#f9f8ff]">Tüm İçerikleri Sıfırla</h3>
                                    <p className="text-[12px] text-[#959ca3]">Bu işlem geri alınamaz</p>
                                </div>
                            </div>
                            <button
                                type="button"
                                disabled={resettingMedia}
                                onClick={() => {
                                    setResetMediaModalOpen(false);
                                    setResetMediaPassword('');
                                    setResetMediaError('');
                                }}
                                className="text-[#959ca3] hover:text-[#f9f8ff] cursor-pointer disabled:opacity-50"
                            >
                                <X className="size-4" />
                            </button>
                        </div>

                        <p className="text-[12.5px] text-[#d1d5db] leading-relaxed">
                            Sistemdeki tüm içerikler, ses sürümleri, altyazılar ve gateway sunucularındaki ilgili tüm medya dosyaları kalıcı olarak silinecektir. Devam etmek için yönetici parolanızı doğrulayın.
                        </p>

                        <form onSubmit={handleResetAllMedia} className="flex flex-col gap-3">
                            <div className="flex flex-col gap-1.5">
                                <label className="text-[12px] font-semibold text-[#d1d5db]">
                                    Yönetici Parolanız
                                </label>
                                <input
                                    type="password"
                                    autoFocus
                                    value={resetMediaPassword}
                                    onChange={(e) => {
                                        setResetMediaPassword(e.target.value);
                                        if (resetMediaError) setResetMediaError('');
                                    }}
                                    placeholder="Mevcut parolanızı girin..."
                                    disabled={resettingMedia}
                                    className="bg-[#0e1518] border border-[#2a343c] focus:border-[#ef4444] rounded-[10px] px-3.5 py-2.5 text-[13px] text-[#f9f8ff] placeholder:text-[#6b7280] outline-none"
                                />
                                {resetMediaError && (
                                    <p className="text-[12px] text-[#fca5a5]">{resetMediaError}</p>
                                )}
                            </div>

                            <div className="flex items-center justify-end gap-2 pt-1">
                                <button
                                    type="button"
                                    disabled={resettingMedia}
                                    onClick={() => {
                                        setResetMediaModalOpen(false);
                                        setResetMediaPassword('');
                                        setResetMediaError('');
                                    }}
                                    className="px-4 py-2 rounded-[10px] text-[12.5px] font-semibold bg-[#1f2830] hover:bg-[#263038] text-[#d1d5db] cursor-pointer disabled:opacity-50"
                                >
                                    Vazgeç
                                </button>
                                <button
                                    type="submit"
                                    disabled={resettingMedia || !resetMediaPassword}
                                    className="px-4 py-2 rounded-[10px] text-[12.5px] font-bold bg-[#ef4444] hover:bg-[#dc2626] text-white flex items-center gap-2 cursor-pointer disabled:opacity-50"
                                >
                                    {resettingMedia ? <Loader2 className="size-3.5 animate-spin" /> : <Trash2 className="size-3.5" />}
                                    {resettingMedia ? 'Sıfırlanıyor...' : 'Onayla ve Tümünü Sil'}
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            )}

            {activeTab === 'security' && (
                <div className="flex flex-col gap-5">
                    <AdminTwoFactorPolicyCard />
                </div>
            )}

            {activeTab === 'torrents' && (
                <div className="flex flex-col gap-5">
                    {/* Gateway Torrent Sistemi Durumu */}
                    <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-5 flex flex-wrap items-center justify-between gap-4">
                        <div>
                            <h2 className="font-bold text-[16px] text-[#f9f8ff] flex items-center gap-2">
                                <HardDrive className="size-4 text-[#f5c518]" />
                                Gateway Torrent Sistemi
                            </h2>
                            <p className="text-[12.5px] text-[#959ca3] mt-1">
                                Kapatıldığında kullanıcılar içerik sayfalarında &quot;Torrent Bul&quot; ve &quot;Aktif Torrentlerim&quot; özelliklerini kullanamaz.
                            </p>
                        </div>
                        <div className="flex items-center gap-2">
                            <button
                                type="button"
                                disabled={!canEditSettings || savingTorrentEnabled}
                                onClick={() => handleToggleTorrent(true)}
                                className={`px-3.5 py-2 rounded-[10px] text-[12px] font-bold border transition-all cursor-pointer disabled:opacity-50 ${
                                    torrentEnabled
                                        ? 'bg-emerald-500/15 border-emerald-500/60 text-emerald-300'
                                        : 'bg-[#0e1518] border-[#2a343c] text-[#959ca3] hover:text-white'
                                }`}
                            >
                                Açık
                            </button>
                            <button
                                type="button"
                                disabled={!canEditSettings || savingTorrentEnabled}
                                onClick={() => handleToggleTorrent(false)}
                                className={`px-3.5 py-2 rounded-[10px] text-[12px] font-bold border transition-all cursor-pointer disabled:opacity-50 ${
                                    !torrentEnabled
                                        ? 'bg-rose-500/15 border-rose-500/60 text-rose-300'
                                        : 'bg-[#0e1518] border-[#2a343c] text-[#959ca3] hover:text-white'
                                }`}
                            >
                                Kapalı
                            </button>
                        </div>
                    </div>

                    {/* Genel Torrent Parametreleri */}
                    <form
                        onSubmit={handleSaveTorrentSettings}
                        className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-5 flex flex-col gap-4"
                    >
                        <div>
                            <h2 className="font-bold text-[16px] text-[#f9f8ff]">Genel Torrent Ayarları</h2>
                            <p className="text-[12.5px] text-[#959ca3] mt-1">
                                VIP paket limitlerinden bağımsız olarak tüm sistem için geçerli indexer, önbellek, saklama süresi ve video uzantı kuralları.
                            </p>
                        </div>

                        <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                            <div className="flex flex-col gap-1.5">
                                <label className="text-[12.5px] font-medium text-[#d6dce2]">
                                    Torrentio / Indexer API Adresi
                                </label>
                                <input
                                    type="url"
                                    required
                                    disabled={!canEditSettings}
                                    value={torrentForm.torrentio_base_url}
                                    onChange={(e) => setTorrentForm((p) => ({ ...p, torrentio_base_url: e.target.value }))}
                                    placeholder="https://torrentio.strem.fun"
                                    className="bg-[#0e1518] border border-[#2a343c] focus:border-[#f5c518]/60 rounded-[10px] px-3 py-2 text-[13px] text-[#f9f8ff] outline-none"
                                />
                            </div>

                            <div className="flex flex-col gap-1.5">
                                <label className="text-[12.5px] font-medium text-[#d6dce2]">
                                    Arama Önbellek Süresi (Saat)
                                </label>
                                <input
                                    type="number"
                                    min={1}
                                    max={168}
                                    required
                                    disabled={!canEditSettings}
                                    value={torrentForm.search_cache_hours}
                                    onChange={(e) => setTorrentForm((p) => ({ ...p, search_cache_hours: e.target.value }))}
                                    className="bg-[#0e1518] border border-[#2a343c] focus:border-[#f5c518]/60 rounded-[10px] px-3 py-2 text-[13px] text-[#f9f8ff] outline-none"
                                />
                            </div>

                            <div className="flex flex-col gap-1.5">
                                <label className="text-[12.5px] font-medium text-[#d6dce2]">
                                    Gateway Saklama Süresi / TTL (Gün)
                                </label>
                                <input
                                    type="number"
                                    min={1}
                                    max={30}
                                    required
                                    disabled={!canEditSettings}
                                    value={torrentForm.retention_days}
                                    onChange={(e) => setTorrentForm((p) => ({ ...p, retention_days: e.target.value }))}
                                    className="bg-[#0e1518] border border-[#2a343c] focus:border-[#f5c518]/60 rounded-[10px] px-3 py-2 text-[13px] text-[#f9f8ff] outline-none"
                                />
                                <span className="text-[11px] text-[#959ca3]">
                                    Kullanıcı bu süre içinde indirmezse dosya Gateway depolama havuzundan silinir.
                                </span>
                            </div>

                            <div className="flex flex-col gap-1.5">
                                <label className="text-[12.5px] font-medium text-[#d6dce2]">
                                    Kullanıcı Başına Eşzamanlı Aktif Torrent (0 = Sınırsız)
                                </label>
                                <input
                                    type="number"
                                    min={0}
                                    max={50}
                                    required
                                    disabled={!canEditSettings}
                                    value={torrentForm.max_concurrent_per_user}
                                    onChange={(e) => setTorrentForm((p) => ({ ...p, max_concurrent_per_user: e.target.value }))}
                                    className="bg-[#0e1518] border border-[#2a343c] focus:border-[#f5c518]/60 rounded-[10px] px-3 py-2 text-[13px] text-[#f9f8ff] outline-none"
                                />
                            </div>
                        </div>

                        <div className="flex flex-col gap-1.5">
                            <label className="text-[12.5px] font-medium text-[#d6dce2]">
                                İzin Verilen Video Uzantıları (virgülle ayırın)
                            </label>
                            <input
                                type="text"
                                required
                                disabled={!canEditSettings}
                                value={torrentForm.allowed_video_extensions}
                                onChange={(e) => setTorrentForm((p) => ({ ...p, allowed_video_extensions: e.target.value }))}
                                placeholder="mkv, mp4, avi, mov, m4v, wmv, ts, m2ts, webm, flv"
                                className="bg-[#0e1518] border border-[#2a343c] focus:border-[#f5c518]/60 rounded-[10px] px-3 py-2 text-[13px] text-[#f9f8ff] outline-none"
                            />
                        </div>

                        <div className="flex justify-end pt-1">
                            <button
                                type="submit"
                                disabled={!canEditSettings || savingTorrentForm}
                                className="bg-[#f5c518] hover:brightness-105 text-[#0e1518] font-bold px-4 py-2 rounded-[10px] text-[13px] inline-flex items-center gap-2 cursor-pointer disabled:opacity-50"
                            >
                                {savingTorrentForm ? <Loader2 className="size-4 animate-spin" /> : <Save className="size-4" />}
                                Torrent Ayarlarını Kaydet
                            </button>
                        </div>
                    </form>
                </div>
            )}
        </AdminLayout>
    );
}
