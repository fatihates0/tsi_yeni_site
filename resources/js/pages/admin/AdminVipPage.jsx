import React, { useEffect, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { Crown, Plus, Pencil, Trash2, Power, BarChart3, History, ShieldAlert, X, Check, CalendarDays, Users, ExternalLink } from 'lucide-react';
import AdminLayout from './AdminLayout';
import { api } from '../../lib/api';
import { useApp } from '../../context/AppContext';
import { usePermission } from '../../hooks/usePermission';
import { useEscapeKey } from '../../hooks/useEscapeKey';
import VipMemberBadge, { DEFAULT_MEMBER_BADGE, normalizeMemberBadge } from '../../components/VipMemberBadge';
import VipMemberBadgeDesigner from '../../components/VipMemberBadgeDesigner';

const CHANNEL_OPTIONS = ['2.0', '5.1', '7.1'];

const CYCLE_LIMIT_FIELDS = [
    { key: 'daily_convert_limit', label: 'Günlük Dönüştürme', min: 0, placeholder: 'Sınırsız' },
    { key: 'weekly_convert_limit', label: 'Haftalık Dönüştürme', min: 0, placeholder: 'Sınırsız' },
    { key: 'monthly_convert_limit', label: 'Aylık Dönüştürme', min: 0, placeholder: 'Sınırsız' },
    { key: 'concurrent_convert_limit', label: 'Eşzamanlı İş', min: 1, placeholder: 'Sınırsız' },
    { key: 'daily_request_limit', label: 'Günlük Talep', min: 0, placeholder: 'Sınırsız' },
    { key: 'weekly_request_limit', label: 'Haftalık Talep', min: 0, placeholder: 'Sınırsız' },
    { key: 'monthly_request_limit', label: 'Aylık Talep', min: 0, placeholder: 'Sınırsız' },
    { key: 'max_file_size_mb', label: 'Maks. Boyut (MB)', min: 1, placeholder: 'Sınırsız' },
    { key: 'daily_download_limit', label: 'Günlük İndirme', min: 0, placeholder: 'Sınırsız' },
    { key: 'weekly_download_limit', label: 'Haftalık İndirme', min: 0, placeholder: 'Sınırsız' },
    { key: 'monthly_download_limit', label: 'Aylık İndirme', min: 0, placeholder: 'Sınırsız' },
    { key: 'max_download_speed_kbps', label: 'Maksimum İndirme Hızı (KB/s)', min: 0, placeholder: 'Sınırsız (0=Limitsiz)' },
    { key: 'max_concurrent_downloads', label: 'Eş Zamanlı İndirme', min: 1, placeholder: 'Sınırsız' },
    { key: 'max_connections_per_download', label: 'İndirme Başına Bağlantı (IDM)', min: 1, placeholder: 'Sınırsız' },
    { key: 'download_priority', label: 'İndirme Önceliği', min: 0, placeholder: '0 (Normal)' },
    { key: 'daily_zip_download_limit', label: 'Günlük ZIP Dosya İndirme', min: 0, placeholder: 'Sınırsız (0=Kapalı)' },
    { key: 'weekly_zip_download_limit', label: 'Haftalık ZIP Dosya İndirme', min: 0, placeholder: 'Sınırsız (0=Kapalı)' },
    { key: 'monthly_zip_download_limit', label: 'Aylık ZIP Dosya İndirme', min: 0, placeholder: 'Sınırsız (0=Kapalı)' },
    { key: 'daily_torrent_limit', label: 'Günlük Torrent İndirme', min: 0, placeholder: 'Sınırsız (0=Kapalı)' },
    { key: 'weekly_torrent_limit', label: 'Haftalık Torrent İndirme', min: 0, placeholder: 'Sınırsız (0=Kapalı)' },
    { key: 'monthly_torrent_limit', label: 'Aylık Torrent İndirme', min: 0, placeholder: 'Sınırsız (0=Kapalı)' },
    { key: 'max_torrent_size_gb', label: 'Maks. Torrent Boyutu (GB)', min: 0, placeholder: 'Sınırsız (0=Kapalı)' },
    { key: 'max_zip_size_mb', label: 'Maks. ZIP Boyutu (MB)', min: 1, placeholder: 'Sınırsız' },
    { key: 'max_zip_file_count', label: 'Maks. ZIP Dosya Sayısı', min: 1, placeholder: 'Sınırsız' },
    { key: 'max_download_list_items', label: 'Maks. İndirme Listesi İçeriği', min: 0, placeholder: 'Sınırsız (0=Kapalı)' },
    { key: 'min_bitrate_kbps', label: 'Min. Bitrate (kbps)', min: 16, placeholder: 'Yok' },
    { key: 'max_bitrate_kbps', label: 'Maks. Bitrate (kbps)', min: 16, placeholder: 'Yok' },
    { key: 'max_download_bitrate_kbps', label: 'Maks. İndirme Bitrate (kbps)', min: 16, placeholder: 'Sınırsız' },
];

const LIMIT_FIELD_MAP = Object.fromEntries(CYCLE_LIMIT_FIELDS.map((f) => [f.key, f]));

const FEATURE_GROUPS = [
    {
        id: 'convert',
        title: 'Ses Dönüştürme',
        offHint: 'Kapalı — kullanıcılar bu pakette ses dönüştürme yapamaz.',
        quotaKeys: ['daily_convert_limit', 'weekly_convert_limit', 'monthly_convert_limit'],
        extraKeys: ['concurrent_convert_limit', 'max_file_size_mb', 'min_bitrate_kbps', 'max_bitrate_kbps'],
    },
    {
        id: 'request',
        title: 'Ses Talebi',
        offHint: 'Kapalı — kullanıcılar bu pakette ses talebi oluşturamaz.',
        quotaKeys: ['daily_request_limit', 'weekly_request_limit', 'monthly_request_limit'],
        extraKeys: [],
    },
    {
        id: 'download',
        title: 'Ses İndirme',
        offHint: 'Kapalı — kullanıcılar bu pakette tekil ses dosyası indiremez.',
        quotaKeys: ['daily_download_limit', 'weekly_download_limit', 'monthly_download_limit'],
        extraKeys: ['max_download_bitrate_kbps', 'max_download_speed_kbps', 'max_concurrent_downloads', 'max_connections_per_download', 'download_priority'],
    },
    {
        id: 'zip',
        title: 'ZIP Dosya İndirme',
        offHint: 'Kapalı — kullanıcılar bu pakette sezon ZIP indirme yapamaz.',
        quotaKeys: ['daily_zip_download_limit', 'weekly_zip_download_limit', 'monthly_zip_download_limit'],
        extraKeys: ['max_zip_size_mb', 'max_zip_file_count', 'max_download_list_items'],
    },
    {
        id: 'torrent',
        title: 'Torrent İndirme',
        offHint: 'Kapalı — kullanıcılar bu pakette Gateway üzerinden torrent indiremez.',
        quotaKeys: ['daily_torrent_limit', 'weekly_torrent_limit', 'monthly_torrent_limit'],
        extraKeys: ['max_torrent_size_gb'],
    },
];

const hasOwn = (obj, key) => Boolean(obj) && Object.prototype.hasOwnProperty.call(obj, key);

const PRICING_CYCLE_OPTIONS = [
    { key: '1', label: '1 Aylık', shortLabel: '1 Ay' },
    { key: '3', label: '3 Aylık', shortLabel: '3 Ay' },
    { key: '6', label: '6 Aylık', shortLabel: '6 Ay' },
    { key: '12', label: '12 Aylık', shortLabel: '12 Ay' },
    { key: 'lifetime', label: 'Lifetime (Süresiz)', shortLabel: 'Süresiz' },
];

const EMPTY_PRICING_OPTIONS = {
    '1': '0',
    '3': null,
    '6': null,
    '12': null,
    lifetime: null,
};

const resolvePlanPricingOptions = (plan) => {
    const raw = plan?.pricing_options && typeof plan.pricing_options === 'object' ? plan.pricing_options : null;
    if (raw) {
        return {
            '1': raw['1'] !== null && raw['1'] !== undefined ? String(raw['1']) : null,
            '3': raw['3'] !== null && raw['3'] !== undefined ? String(raw['3']) : null,
            '6': raw['6'] !== null && raw['6'] !== undefined ? String(raw['6']) : null,
            '12': raw['12'] !== null && raw['12'] !== undefined ? String(raw['12']) : null,
            lifetime: raw.lifetime !== null && raw.lifetime !== undefined ? String(raw.lifetime) : null,
        };
    }
    return {
        '1': plan?.monthly_price !== null && plan?.monthly_price !== undefined ? String(plan.monthly_price) : null,
        '3': null,
        '6': null,
        '12': plan?.yearly_price !== null && plan?.yearly_price !== undefined && Number(plan.yearly_price) > 0 ? String(plan.yearly_price) : null,
        lifetime: plan?.is_lifetime ? String(plan?.yearly_price ?? 0) : null,
    };
};

const EMPTY_PLAN = {
    name: '',
    slug: '',
    badge: '',
    member_badge: { ...DEFAULT_MEMBER_BADGE },
    description: '',
    pricing_options: { ...EMPTY_PRICING_OPTIONS },
    currency: 'TRY',
    duration_days: 30,
    is_lifetime: false,
    billing_cycle_mode: 'anniversary',
    allow_rollover: false,
    include_in_download_delay: false,
    priority_level: 0,
    queue_name: 'convert',
    all_codecs_allowed: false,
    daily_convert_limit: '',
    weekly_convert_limit: '',
    monthly_convert_limit: '',
    daily_request_limit: '',
    weekly_request_limit: '',
    monthly_request_limit: '',
    daily_download_limit: '',
    weekly_download_limit: '',
    monthly_download_limit: '',
    max_download_speed_kbps: '',
    max_concurrent_downloads: '',
    max_connections_per_download: '',
    download_priority: '',
    daily_zip_download_limit: '',
    weekly_zip_download_limit: '',
    monthly_zip_download_limit: '',
    daily_torrent_limit: '',
    weekly_torrent_limit: '',
    monthly_torrent_limit: '',
    max_torrent_size_gb: '',
    max_zip_size_mb: '',
    max_zip_file_count: '',
    max_download_list_items: '',
    concurrent_convert_limit: '',
    max_file_size_mb: '',
    min_bitrate_kbps: '',
    max_bitrate_kbps: '',
    max_download_bitrate_kbps: '',
    allowed_channels: [],
    is_popular: false,
    is_active: true,
    sort_order: 0,
    audio_codec_ids: [],
    cycle_overrides: {},
    installment_options: [],
};

const ACTION_LABELS = {
    assigned: 'Atandı',
    upgraded: 'Yükseltildi',
    downgraded: 'Düşürüldü',
    extended: 'Uzatıldı',
    shortened: 'Kısaltıldı',
    revoked: 'Sonlandırıldı',
    expired: 'Süresi Doldu',
    override_updated: 'Özel Limit / Bonus',
};

export default function AdminVipPage() {
    const { notify } = useApp();
    const { hasPermission } = usePermission();
    const canManagePlans = hasPermission('vip.plans.manage');
    const canManageInstallments = hasPermission('vip.installments.manage');
    const canViewLogs = hasPermission('vip.logs.view');
    const [tab, setTab] = useState('plans'); // plans | overview | history | logs | installments
    const [plans, setPlans] = useState([]);
    const [codecs, setCodecs] = useState([]);
    const [overview, setOverview] = useState(null);
    const [history, setHistory] = useState([]);
    const [logs, setLogs] = useState([]);
    const [installmentsData, setInstallmentsData] = useState([]);
    const [installmentsSummary, setInstallmentsSummary] = useState(null);
    const [installmentFilter, setInstallmentFilter] = useState('all'); // all | overdue | upcoming
    const [installmentsLoading, setInstallmentsLoading] = useState(false);
    const [payingUserId, setPayingUserId] = useState(null);
    const [modalOpen, setModalOpen] = useState(false);
    const [modalTab, setModalTab] = useState('general'); // general | badge | pricing | limits
    useEscapeKey(modalOpen, () => setModalOpen(false));
    const [editingId, setEditingId] = useState(null);
    const [form, setForm] = useState(EMPTY_PLAN);
    const [saving, setSaving] = useState(false);
    const [codecFilter, setCodecFilter] = useState('');
    const [slugTouched, setSlugTouched] = useState(false);
    const [activeCycle, setActiveCycle] = useState('1');

    const firstEnabledCycleKey = (pricing) => {
        const found = PRICING_CYCLE_OPTIONS.find((opt) => pricing?.[opt.key] !== null && pricing?.[opt.key] !== undefined);
        return found ? found.key : '1';
    };

    const toSlug = (text) => {
        const trMap = { ğ: 'g', Ğ: 'g', ü: 'u', Ü: 'u', ş: 's', Ş: 's', ı: 'i', İ: 'i', ö: 'o', Ö: 'o', ç: 'c', Ç: 'c' };
        return String(text || '')
            .replace(/[ğĞüÜşŞıİöÖçÇ]/g, (ch) => trMap[ch] || ch)
            .toLowerCase()
            .normalize('NFD')
            .replace(/[\u0300-\u036f]/g, '')
            .replace(/[^a-z0-9]+/g, '-')
            .replace(/^-+|-+$/g, '');
    };
    const [deleteTarget, setDeleteTarget] = useState(null);
    const [forceDeleteInfo, setForceDeleteInfo] = useState(null);
    const [deleting, setDeleting] = useState(false);
    useEscapeKey(Boolean(deleteTarget), () => {
        if (!deleting) closeDeleteDialog();
    });

    const navigate = useNavigate();
    const [usersModalPlan, setUsersModalPlan] = useState(null);
    const [usersModalList, setUsersModalList] = useState([]);
    const [usersModalLoading, setUsersModalLoading] = useState(false);
    useEscapeKey(Boolean(usersModalPlan), () => setUsersModalPlan(null));

    const openUsersModal = async (plan) => {
        setUsersModalPlan(plan);
        setUsersModalList([]);
        setUsersModalLoading(true);
        try {
            const res = await api.get(`/admin/vip-plans/${plan.id}/users`);
            setUsersModalList(Array.isArray(res?.data) ? res.data : []);
        } catch (err) {
            notify(err.message || 'Kullanıcı listesi yüklenemedi.', 'error');
            setUsersModalPlan(null);
        } finally {
            setUsersModalLoading(false);
        }
    };

    const loadInstallments = async (filterVal = installmentFilter) => {
        setInstallmentsLoading(true);
        try {
            const res = await api.get(`/admin/vip/installments?filter=${filterVal}`);
            setInstallmentsData(res.data || []);
            setInstallmentsSummary(res.summary || null);
        } catch (err) {
            notify(err.message, 'error');
        } finally {
            setInstallmentsLoading(false);
        }
    };

    const handleQuickPayInstallment = async (userId) => {
        setPayingUserId(userId);
        try {
            const res = await api.post(`/admin/users/${userId}/vip/installment/pay`, { count: 1 });
            notify(res.message);
            await Promise.all([loadInstallments(installmentFilter), loadAll()]);
        } catch (err) {
            notify(err.message, 'error');
        } finally {
            setPayingUserId(null);
        }
    };

    const loadAll = async () => {
        try {
            const [pRes, cRes, oRes, hRes, lRes, iRes] = await Promise.all([
                api.get('/admin/vip-plans'),
                api.get('/admin/vip/codecs'),
                api.get('/admin/vip/overview'),
                api.get('/admin/vip/history'),
                api.get('/admin/vip/access-logs'),
                api.get(`/admin/vip/installments?filter=${installmentFilter}`),
            ]);
            setPlans(pRes.data || []);
            setCodecs(cRes.data || []);
            setOverview(oRes);
            setHistory(hRes.data || []);
            setLogs(lRes.data || []);
            setInstallmentsData(iRes.data || []);
            setInstallmentsSummary(iRes.summary || null);
        } catch (err) {
            notify(err.message, 'error');
        }
    };

    useEffect(() => {
        loadAll();
    }, []);

    const openCreate = () => {
        setEditingId(null);
        setForm({ ...EMPTY_PLAN, member_badge: { ...DEFAULT_MEMBER_BADGE }, pricing_options: { ...EMPTY_PRICING_OPTIONS }, cycle_overrides: {} });
        setSlugTouched(false);
        setCodecFilter('');
        setActiveCycle('base');
        setModalTab('general');
        setModalOpen(true);
    };

    const normalizeCycleOverrides = (raw) => {
        if (!raw || typeof raw !== 'object' || Array.isArray(raw)) return {};
        const out = {};
        for (const [cycleKey, ov] of Object.entries(raw)) {
            if (!ov || typeof ov !== 'object' || Array.isArray(ov)) continue;
            const copy = {};
            for (const [k, v] of Object.entries(ov)) {
                if (Array.isArray(v)) {
                    copy[k] = [...v];
                } else {
                    copy[k] = v === null ? null : (typeof v === 'boolean' ? v : String(v));
                }
            }
            if (Object.keys(copy).length > 0) {
                out[cycleKey] = copy;
            }
        }
        return out;
    };

    const openEdit = (plan) => {
        setEditingId(plan.id);
        setSlugTouched(false);
        const resolvedPricing = resolvePlanPricingOptions(plan);
        setActiveCycle('base');
        setModalTab('general');
        setForm({
            name: plan.name || '',
            slug: plan.slug || '',
            badge: plan.badge || '',
            member_badge: normalizeMemberBadge(plan.member_badge),
            description: plan.description || '',
            pricing_options: resolvedPricing,
            currency: plan.currency || 'TRY',
            duration_days: plan.is_lifetime ? '' : (plan.duration_days ?? ''),
            is_lifetime: !!plan.is_lifetime,
            billing_cycle_mode: plan.billing_cycle_mode || 'anniversary',
            allow_rollover: !!plan.allow_rollover,
            include_in_download_delay: !!plan.include_in_download_delay,
            priority_level: plan.priority_level ?? 0,
            queue_name: plan.queue_name || 'convert',
            all_codecs_allowed: !!plan.all_codecs_allowed,
            daily_convert_limit: plan.daily_convert_limit ?? '',
            weekly_convert_limit: plan.weekly_convert_limit ?? '',
            monthly_convert_limit: plan.monthly_convert_limit ?? '',
            daily_request_limit: plan.daily_request_limit ?? '',
            weekly_request_limit: plan.weekly_request_limit ?? '',
            monthly_request_limit: plan.monthly_request_limit ?? '',
            daily_download_limit: plan.daily_download_limit ?? '',
            weekly_download_limit: plan.weekly_download_limit ?? '',
            monthly_download_limit: plan.monthly_download_limit ?? '',
            max_download_speed_kbps: plan.max_download_speed_kbps ?? '',
            max_concurrent_downloads: plan.max_concurrent_downloads ?? '',
            max_connections_per_download: plan.max_connections_per_download ?? '',
            download_priority: plan.download_priority ?? '',
            daily_zip_download_limit: plan.daily_zip_download_limit ?? '',
            weekly_zip_download_limit: plan.weekly_zip_download_limit ?? '',
            monthly_zip_download_limit: plan.monthly_zip_download_limit ?? '',
            daily_torrent_limit: plan.daily_torrent_limit ?? '',
            weekly_torrent_limit: plan.weekly_torrent_limit ?? '',
            monthly_torrent_limit: plan.monthly_torrent_limit ?? '',
            max_torrent_size_gb: plan.max_torrent_size_gb ?? '',
            max_zip_size_mb: plan.max_zip_size_mb ?? '',
            max_zip_file_count: plan.max_zip_file_count ?? '',
            max_download_list_items: plan.max_download_list_items ?? '',
            concurrent_convert_limit: plan.concurrent_convert_limit ?? '',
            max_file_size_mb: plan.max_file_size_mb ?? '',
            min_bitrate_kbps: plan.min_bitrate_kbps ?? '',
            max_bitrate_kbps: plan.max_bitrate_kbps ?? '',
            max_download_bitrate_kbps: plan.max_download_bitrate_kbps ?? '',
            allowed_channels: Array.isArray(plan.allowed_channels) ? plan.allowed_channels : [],
            is_popular: !!plan.is_popular,
            is_active: plan.is_active !== false,
            sort_order: plan.sort_order ?? 0,
            audio_codec_ids: (plan.audio_codecs || []).map((c) => c.id),
            cycle_overrides: normalizeCycleOverrides(plan.cycle_overrides),
            installment_options: Array.isArray(plan.installment_options)
                ? plan.installment_options.map((opt) => ({
                    cycle: opt?.cycle || '',
                    installment_count: opt?.installment_count ?? '',
                    monthly_amount: opt?.monthly_amount ?? '',
                    note: opt?.note || '',
                }))
                : [],
        });
        setCodecFilter('');
        setModalOpen(true);
    };

    const nullIfEmpty = (v) => (v === '' || v === null || v === undefined ? null : Number(v));

    const handleSave = async (e) => {
        e.preventDefault();
        const hasAnyPricing = PRICING_CYCLE_OPTIONS.some(
            (opt) => form.pricing_options[opt.key] !== null && form.pricing_options[opt.key] !== undefined
        );
        if (!hasAnyPricing) {
            notify('En az bir fiyatlandırma seçeneği aktif olmalıdır.', 'error');
            return;
        }
        setSaving(true);
        try {
            const pricingOptionsPayload = {};
            for (const opt of PRICING_CYCLE_OPTIONS) {
                const rawVal = form.pricing_options[opt.key];
                pricingOptionsPayload[opt.key] =
                    rawVal === null || rawVal === undefined
                        ? null
                        : rawVal === ''
                          ? 0
                          : Math.max(0, Math.round(Number(rawVal)));
            }
            const onlyLifetime =
                pricingOptionsPayload.lifetime !== null &&
                ['1', '3', '6', '12'].every((k) => pricingOptionsPayload[k] === null);

            const cycleOverridesPayload = {};
            for (const opt of PRICING_CYCLE_OPTIONS) {
                if (pricingOptionsPayload[opt.key] === null) continue;
                const rawOv = form.cycle_overrides?.[opt.key];
                if (!rawOv || typeof rawOv !== 'object') continue;
                const cleanedOv = {};
                for (const lf of CYCLE_LIMIT_FIELDS) {
                    if (hasOwn(rawOv, lf.key)) {
                        if (rawOv[lf.key] === null) {
                            cleanedOv[lf.key] = null;
                        } else if (rawOv[lf.key] !== '' && rawOv[lf.key] !== undefined) {
                            cleanedOv[lf.key] = Number(rawOv[lf.key]);
                        }
                    }
                }
                if (hasOwn(rawOv, 'priority_level') && rawOv.priority_level !== '' && rawOv.priority_level !== undefined) {
                    cleanedOv.priority_level = Number(rawOv.priority_level) || 0;
                }
                if (hasOwn(rawOv, 'queue_name') && rawOv.queue_name) {
                    cleanedOv.queue_name = rawOv.queue_name;
                }
                if (hasOwn(rawOv, 'allow_rollover')) {
                    cleanedOv.allow_rollover = !!rawOv.allow_rollover;
                }
                if (hasOwn(rawOv, 'include_in_download_delay')) {
                    cleanedOv.include_in_download_delay = !!rawOv.include_in_download_delay;
                }
                if (hasOwn(rawOv, 'allowed_channels')) {
                    cleanedOv.allowed_channels =
                        Array.isArray(rawOv.allowed_channels) && rawOv.allowed_channels.length > 0
                            ? rawOv.allowed_channels
                            : null;
                }
                if (hasOwn(rawOv, 'all_codecs_allowed')) {
                    cleanedOv.all_codecs_allowed = !!rawOv.all_codecs_allowed;
                }
                if (hasOwn(rawOv, 'audio_codec_ids')) {
                    cleanedOv.audio_codec_ids = Array.isArray(rawOv.audio_codec_ids) ? rawOv.audio_codec_ids : [];
                }
                if (Object.keys(cleanedOv).length > 0) {
                    cycleOverridesPayload[opt.key] = cleanedOv;
                }
            }

            const installmentOptionsPayload = (form.installment_options || [])
                .filter((opt) => Number(opt.installment_count) >= 2 && Number(opt.monthly_amount) >= 1)
                .map((opt) => ({
                    cycle: opt.cycle || null,
                    installment_count: Number(opt.installment_count),
                    monthly_amount: Number(opt.monthly_amount),
                    note: opt.note?.trim() || null,
                }));

            const payload = {
                name: form.name.trim(),
                slug: form.slug.trim() || undefined,
                badge: form.badge.trim() || null,
                member_badge: form.member_badge
                    ? { ...form.member_badge, text: (form.member_badge.text || '').trim() }
                    : null,
                description: form.description.trim(),
                pricing_options: pricingOptionsPayload,
                cycle_overrides: cycleOverridesPayload,
                installment_options: installmentOptionsPayload,
                currency: form.currency || 'TRY',
                duration_days: onlyLifetime ? null : (nullIfEmpty(form.duration_days) ?? 30),
                is_lifetime: onlyLifetime,
                billing_cycle_mode: form.billing_cycle_mode,
                allow_rollover: !!form.allow_rollover,
                include_in_download_delay: !!form.include_in_download_delay,
                priority_level: Number(form.priority_level) || 0,
                queue_name: form.queue_name,
                all_codecs_allowed: !!form.all_codecs_allowed,
                daily_convert_limit: nullIfEmpty(form.daily_convert_limit),
                weekly_convert_limit: nullIfEmpty(form.weekly_convert_limit),
                monthly_convert_limit: nullIfEmpty(form.monthly_convert_limit),
                daily_request_limit: nullIfEmpty(form.daily_request_limit),
                weekly_request_limit: nullIfEmpty(form.weekly_request_limit),
                monthly_request_limit: nullIfEmpty(form.monthly_request_limit),
                daily_download_limit: nullIfEmpty(form.daily_download_limit),
                weekly_download_limit: nullIfEmpty(form.weekly_download_limit),
                monthly_download_limit: nullIfEmpty(form.monthly_download_limit),
                max_download_speed_kbps: nullIfEmpty(form.max_download_speed_kbps),
                max_concurrent_downloads: nullIfEmpty(form.max_concurrent_downloads),
                max_connections_per_download: nullIfEmpty(form.max_connections_per_download),
                download_priority: nullIfEmpty(form.download_priority),
                daily_zip_download_limit: nullIfEmpty(form.daily_zip_download_limit),
                weekly_zip_download_limit: nullIfEmpty(form.weekly_zip_download_limit),
                monthly_zip_download_limit: nullIfEmpty(form.monthly_zip_download_limit),
                daily_torrent_limit: nullIfEmpty(form.daily_torrent_limit),
                weekly_torrent_limit: nullIfEmpty(form.weekly_torrent_limit),
                monthly_torrent_limit: nullIfEmpty(form.monthly_torrent_limit),
                max_torrent_size_gb: nullIfEmpty(form.max_torrent_size_gb),
                max_zip_size_mb: nullIfEmpty(form.max_zip_size_mb),
                max_zip_file_count: nullIfEmpty(form.max_zip_file_count),
                max_download_list_items: nullIfEmpty(form.max_download_list_items),
                concurrent_convert_limit: nullIfEmpty(form.concurrent_convert_limit),
                max_file_size_mb: nullIfEmpty(form.max_file_size_mb),
                min_bitrate_kbps: nullIfEmpty(form.min_bitrate_kbps),
                max_bitrate_kbps: nullIfEmpty(form.max_bitrate_kbps),
                max_download_bitrate_kbps: nullIfEmpty(form.max_download_bitrate_kbps),
                allowed_channels: form.allowed_channels.length > 0 ? form.allowed_channels : null,
                is_popular: !!form.is_popular,
                is_active: !!form.is_active,
                sort_order: Number(form.sort_order) || 0,
                audio_codec_ids: form.audio_codec_ids,
            };

            const res = editingId
                ? await api.put(`/admin/vip-plans/${editingId}`, payload)
                : await api.post('/admin/vip-plans', payload);

            notify(res.message);
            setModalOpen(false);
            loadAll();
        } catch (err) {
            notify(err.message, 'error');
        } finally {
            setSaving(false);
        }
    };

    const toggleActive = async (plan) => {
        try {
            const res = await api.post(`/admin/vip-plans/${plan.id}/toggle`);
            notify(res.message);
            loadAll();
        } catch (err) {
            notify(err.message, 'error');
        }
    };

    const openDeleteDialog = (plan) => {
        setDeleteTarget(plan);
        setForceDeleteInfo(null);
    };

    const closeDeleteDialog = () => {
        if (deleting) return;
        setDeleteTarget(null);
        setForceDeleteInfo(null);
    };

    const confirmDeletePlan = async (force = false) => {
        if (!deleteTarget) return;
        setDeleting(true);
        try {
            const suffix = force ? '?force=1' : '';
            const res = await api.delete(`/admin/vip-plans/${deleteTarget.id}${suffix}`);
            setPlans((prev) => prev.filter((p) => p.id !== deleteTarget.id));
            setDeleteTarget(null);
            setForceDeleteInfo(null);
            notify(res.message || 'VIP paketi silindi.');
            loadAll();
        } catch (err) {
            if (!force && err?.status === 422 && (err?.data?.active_users_count > 0 || err?.data?.requires_force)) {
                setForceDeleteInfo({
                    count: err.data.active_users_count ?? 0,
                    message: err.data.message,
                });
            } else {
                notify(err.message, 'error');
            }
        } finally {
            setDeleting(false);
        }
    };

    const isBaseCycle = activeCycle === 'base';
    const activeOverride = !isBaseCycle ? (form.cycle_overrides?.[activeCycle] || {}) : null;

    const setCycleOverrideField = (key, value) => {
        if (isBaseCycle) return;
        setForm((prev) => {
            const nextOverrides = { ...(prev.cycle_overrides || {}) };
            const currentCycleOv = { ...(nextOverrides[activeCycle] || {}) };
            if (value === undefined) {
                delete currentCycleOv[key];
            } else {
                currentCycleOv[key] = value;
            }
            if (Object.keys(currentCycleOv).length === 0) {
                delete nextOverrides[activeCycle];
            } else {
                nextOverrides[activeCycle] = currentCycleOv;
            }
            return { ...prev, cycle_overrides: nextOverrides };
        });
    };

    const clearCycleOverrides = (cycleKey) => {
        setForm((prev) => {
            const nextOverrides = { ...(prev.cycle_overrides || {}) };
            delete nextOverrides[cycleKey];
            return { ...prev, cycle_overrides: nextOverrides };
        });
    };

    const effectiveChannels = isBaseCycle
        ? form.allowed_channels
        : (hasOwn(activeOverride, 'allowed_channels') ? (activeOverride.allowed_channels || []) : form.allowed_channels);

    const effectiveAllCodecs = isBaseCycle
        ? form.all_codecs_allowed
        : (hasOwn(activeOverride, 'all_codecs_allowed') ? !!activeOverride.all_codecs_allowed : form.all_codecs_allowed);

    const effectiveCodecIds = isBaseCycle
        ? form.audio_codec_ids
        : (hasOwn(activeOverride, 'audio_codec_ids') ? (activeOverride.audio_codec_ids || []) : form.audio_codec_ids);

    const toggleCodec = (id) => {
        if (isBaseCycle) {
            setForm((prev) => ({
                ...prev,
                audio_codec_ids: prev.audio_codec_ids.includes(id)
                    ? prev.audio_codec_ids.filter((x) => x !== id)
                    : [...prev.audio_codec_ids, id],
            }));
            return;
        }
        const nextIds = effectiveCodecIds.includes(id)
            ? effectiveCodecIds.filter((x) => x !== id)
            : [...effectiveCodecIds, id];
        setCycleOverrideField('audio_codec_ids', nextIds);
    };

    const toggleChannel = (ch) => {
        if (isBaseCycle) {
            setForm((prev) => ({
                ...prev,
                allowed_channels: prev.allowed_channels.includes(ch)
                    ? prev.allowed_channels.filter((x) => x !== ch)
                    : [...prev.allowed_channels, ch],
            }));
            return;
        }
        const nextCh = effectiveChannels.includes(ch)
            ? effectiveChannels.filter((x) => x !== ch)
            : [...effectiveChannels, ch];
        setCycleOverrideField('allowed_channels', nextCh);
    };

    const filteredCodecs = codecs.filter((c) =>
        c.name.toLowerCase().includes(codecFilter.trim().toLowerCase())
    );

    const fmtLimit = (v) => (v === null || v === undefined ? 'Sınırsız' : v);

    return (
        <AdminLayout
            title="Dinamik VIP Üyelik Sistemi"
            subtitle="VIP paketleri, codec yetkileri, kullanım limitleri, raporlar ve denetim kayıtlarını yönetin"
        >
            {/* Tabs */}
            <div className="flex flex-wrap items-center justify-between gap-3">
                <div className="flex flex-wrap gap-2 bg-[#161e24] border border-[#2a343c] p-1.5 rounded-[14px]">
                    {[
                        { id: 'plans', label: `Paketler (${plans.length})`, icon: Crown },
                        { id: 'installments', label: `Taksitli Üyelikler (${installmentsSummary?.total_active_users ?? installmentsData.length})`, icon: CalendarDays },
                        { id: 'overview', label: 'Raporlar & Özet', icon: BarChart3 },
                        ...(canViewLogs ? [
                            { id: 'history', label: `İşlem Geçmişi (${history.length})`, icon: History },
                            { id: 'logs', label: `Engellenen İşlemler (${logs.length})`, icon: ShieldAlert },
                        ] : []),
                    ].map((t) => {
                        const Icon = t.icon;
                        return (
                            <button
                                key={t.id}
                                onClick={() => setTab(t.id)}
                                className={`flex items-center gap-2 px-4 py-2 rounded-[10px] text-[13px] font-semibold cursor-pointer transition-colors ${
                                    tab === t.id
                                        ? 'bg-[#f5c518] text-[#0e1518]'
                                        : 'text-[#959ca3] hover:text-[#f9f8ff]'
                                }`}
                            >
                                <Icon className="size-4" />
                                {t.label}
                            </button>
                        );
                    })}
                </div>

                {tab === 'plans' && canManagePlans && (
                    <button
                        onClick={openCreate}
                        className="flex items-center gap-2 bg-[#f5c518] text-[#0e1518] font-bold text-[13px] px-4 py-2.5 rounded-[12px] cursor-pointer hover:brightness-105"
                    >
                        <Plus className="size-4" /> Yeni VIP Paketi
                    </button>
                )}
            </div>

            {/* Tab: Plans */}
            {tab === 'plans' && (
                <div className="grid grid-cols-1 lg:grid-cols-2 xl:grid-cols-3 gap-4">
                    {plans.map((p) => (
                        <div
                            key={p.id}
                            className={`bg-[#161e24] border rounded-[18px] p-5 flex flex-col gap-4 ${
                                p.is_active ? 'border-[#2a343c]' : 'border-[#2a343c]/40 opacity-65'
                            }`}
                        >
                            <div className="flex items-start justify-between gap-2">
                                <div>
                                    <div className="flex items-center gap-2 flex-wrap">
                                        <h3 className="font-bold text-[18px] text-[#f9f8ff]">{p.name}</h3>
                                        {p.slug === 'standart-uye' && (
                                            <span className="bg-sky-500/15 text-sky-400 text-[10px] font-bold px-2 py-0.5 rounded-[6px]">
                                                Varsayılan Limitler (VIP Olmayanlar)
                                            </span>
                                        )}
                                        {p.badge && (
                                            <span className="bg-[#f5c518]/15 text-[#f5c518] text-[10px] font-bold px-2 py-0.5 rounded-[6px]">
                                                {p.badge}
                                            </span>
                                        )}
                                        {p.member_badge?.enabled && (
                                            <VipMemberBadge badge={p.member_badge} fallbackText={p.name} size="sm" />
                                        )}
                                        {p.is_lifetime && (
                                            <span className="bg-emerald-500/15 text-emerald-400 text-[10px] font-bold px-2 py-0.5 rounded-[6px]">
                                                Süresiz
                                            </span>
                                        )}
                                        {!p.is_active && (
                                            <span className="bg-red-500/15 text-red-400 text-[10px] font-bold px-2 py-0.5 rounded-[6px]">
                                                Pasif
                                            </span>
                                        )}
                                    </div>
                                    <p className="text-[12px] text-[#959ca3] mt-1">{p.description || '—'}</p>
                                </div>
                                <div className="text-right shrink-0">
                                    {(() => {
                                        const opts = resolvePlanPricingOptions(p);
                                        const activeOpts = PRICING_CYCLE_OPTIONS.filter((o) => opts[o.key] !== null);
                                        const primary = activeOpts[0];
                                        return primary ? (
                                            <>
                                                <div className="font-bold text-[20px] text-[#f5c518]">₺{opts[primary.key]}</div>
                                                <div className="text-[11px] text-[#959ca3]">{primary.shortLabel}</div>
                                            </>
                                        ) : (
                                            <div className="text-[12px] text-[#959ca3]">Fiyat yok</div>
                                        );
                                    })()}
                                </div>
                            </div>

                            {(() => {
                                const opts = resolvePlanPricingOptions(p);
                                const activeOpts = PRICING_CYCLE_OPTIONS.filter((o) => opts[o.key] !== null);
                                if (activeOpts.length === 0) return null;
                                return (
                                    <div className="flex flex-wrap gap-1.5">
                                        {activeOpts.map((o) => (
                                            <span
                                                key={o.key}
                                                className={`inline-flex items-center gap-1.5 px-2.5 py-1 rounded-[8px] text-[11px] font-semibold border ${
                                                    o.key === 'lifetime'
                                                        ? 'bg-emerald-500/10 border-emerald-500/30 text-emerald-400'
                                                        : 'bg-[#0e1518]/80 border-[#2a343c] text-[#f9f8ff]'
                                                }`}
                                            >
                                                <span className="text-[#959ca3]">{o.shortLabel}:</span>
                                                <span className="text-[#f5c518]">₺{opts[o.key]}</span>
                                            </span>
                                        ))}
                                    </div>
                                );
                            })()}

                            <div className="grid grid-cols-2 gap-2 text-[12px] bg-[#0e1518]/70 rounded-[12px] p-3">
                                <div><span className="text-[#959ca3]">Aylık Dönüştürme:</span> <strong className="text-[#f9f8ff]">{fmtLimit(p.monthly_convert_limit)}</strong></div>
                                <div><span className="text-[#959ca3]">Aylık Talep:</span> <strong className="text-[#f9f8ff]">{fmtLimit(p.monthly_request_limit)}</strong></div>
                                <div><span className="text-[#959ca3]">ZIP İndirme:</span> <strong className="text-[#f9f8ff]">{fmtLimit(p.monthly_zip_download_limit)}</strong></div>
                                <div><span className="text-[#959ca3]">Eşzamanlı İş:</span> <strong className="text-[#f9f8ff]">{fmtLimit(p.concurrent_convert_limit)}</strong></div>
                                <div><span className="text-[#959ca3]">Maks. Boyut:</span> <strong className="text-[#f9f8ff]">{p.max_file_size_mb ? `${p.max_file_size_mb} MB` : 'Sınırsız'}</strong></div>
                                <div><span className="text-[#959ca3]">Maks. İndirme Bitrate:</span> <strong className="text-[#f9f8ff]">{p.max_download_bitrate_kbps ? `${p.max_download_bitrate_kbps} kbps` : 'Sınırsız'}</strong></div>
                                <div><span className="text-[#959ca3]">İndirme Hızı:</span> <strong className="text-[#f9f8ff]">{p.max_download_speed_kbps > 0 ? (p.max_download_speed_kbps >= 1024 ? `${(p.max_download_speed_kbps / 1024).toFixed(1)} MB/s` : `${p.max_download_speed_kbps} KB/s`) : 'Limitsiz'}</strong></div>
                                <div><span className="text-[#959ca3]">Eş Z. İndirme / IDM:</span> <strong className="text-[#f9f8ff]">{fmtLimit(p.max_concurrent_downloads)} / {fmtLimit(p.max_connections_per_download)}</strong></div>
                                <div><span className="text-[#959ca3]">Kuyruk:</span> <strong className="text-[#f9f8ff]">{p.queue_name === 'vip_convert' ? 'VIP Öncelikli' : 'Standart'}</strong></div>
                                <div><span className="text-[#959ca3]">Döngü:</span> <strong className="text-[#f9f8ff]">{p.billing_cycle_mode === 'calendar' ? 'Takvim Ayı' : 'Başlangıç'}</strong></div>
                                <div>
                                    <span className="text-[#959ca3]">Kullanıcı:</span>{' '}
                                    <button
                                        type="button"
                                        onClick={() => openUsersModal(p)}
                                        className="font-bold text-[#f5c518] hover:underline cursor-pointer"
                                        title="Bu paketteki kullanıcıları görüntüle"
                                    >
                                        {p.users_count ?? 0}
                                    </button>
                                </div>
                                <div><span className="text-[#959ca3]">Devir:</span> <strong className="text-[#f9f8ff]">{p.allow_rollover ? 'Açık' : 'Kapalı'}</strong></div>
                                <div><span className="text-[#959ca3]">Geciktirme:</span> <strong className="text-[#f9f8ff]">{p.include_in_download_delay ? 'Dahil' : 'Muaf'}</strong></div>
                            </div>

                            <div className="flex flex-wrap gap-1.5">
                                {p.all_codecs_allowed ? (
                                    <span className="bg-emerald-500/15 text-emerald-400 text-[11px] font-semibold px-2.5 py-0.5 rounded-[8px]">
                                        Tüm Codecler (Gelecektekiler Dahil)
                                    </span>
                                ) : (p.audio_codecs || []).length > 0 ? (
                                    <>
                                        {p.audio_codecs.slice(0, 8).map((c) => (
                                            <span key={c.id} className="bg-[#1f2830] text-[#f9f8ff] text-[11px] px-2 py-0.5 rounded-[6px]">
                                                {c.name}
                                            </span>
                                        ))}
                                        {p.audio_codecs.length > 8 && (
                                            <span className="text-[11px] text-[#959ca3] px-1">+{p.audio_codecs.length - 8}</span>
                                        )}
                                    </>
                                ) : (
                                    <span className="text-[11px] text-[#959ca3]">Codec seçilmedi (tümü kısıtlı)</span>
                                )}
                            </div>

                            {canManagePlans && (
                                <div className="flex items-center gap-2 pt-2 border-t border-[#2a343c]/60">
                                    <button
                                        onClick={() => openEdit(p)}
                                        className="flex-1 flex items-center justify-center gap-1.5 bg-[#1f2830] hover:bg-[#2a343c] text-[#f9f8ff] text-[12px] font-semibold py-2 rounded-[10px] cursor-pointer"
                                    >
                                        <Pencil className="size-3.5" /> Düzenle
                                    </button>
                                    {(p.slug !== 'standart-uye' || !p.is_active) && (
                                        <button
                                            onClick={() => toggleActive(p)}
                                            className="flex items-center justify-center bg-[#1f2830] hover:bg-[#2a343c] text-[#f5c518] p-2 rounded-[10px] cursor-pointer"
                                            title={p.is_active ? 'Pasife Al' : 'Aktif Et'}
                                        >
                                            <Power className="size-4" />
                                        </button>
                                    )}
                                    {p.slug !== 'standart-uye' && (
                                        <button
                                            type="button"
                                            onClick={() => openDeleteDialog(p)}
                                            className="inline-flex items-center justify-center gap-1.5 bg-[#1f2830] hover:bg-red-500/20 text-red-400 px-3 py-2 rounded-[10px] text-[12px] font-semibold cursor-pointer"
                                            title="Sil"
                                        >
                                            <Trash2 className="size-3.5" /> Sil
                                        </button>
                                    )}
                                </div>
                            )}
                        </div>
                    ))}
                </div>
            )}

            {/* Tab: Overview */}
            {tab === 'overview' && overview && (
                <div className="flex flex-col gap-5">
                    <div className="grid grid-cols-2 lg:grid-cols-4 gap-4">
                        {[
                            { label: 'Aktif VIP Üye', val: overview.kpis.active_vip_users },
                            { label: '7 Gün İçinde Bitecek', val: overview.kpis.expiring_7_days },
                            { label: 'Aylık Dönüştürme', val: overview.kpis.monthly_converts },
                            { label: 'Bugün Engellenen', val: overview.kpis.blocked_today },
                        ].map((k) => (
                            <div key={k.label} className="bg-[#161e24] border border-[#2a343c] rounded-[16px] p-4">
                                <div className="text-[12px] text-[#959ca3]">{k.label}</div>
                                <div className="text-[28px] font-bold text-[#f5c518] mt-1">{k.val}</div>
                            </div>
                        ))}
                    </div>

                    <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-5 overflow-x-auto">
                        <h3 className="font-bold text-[16px] mb-3">Paket Bazlı Kullanım Raporu</h3>
                        <table className="w-full text-left border-collapse text-[13px]">
                            <thead>
                                <tr className="border-b border-[#2a343c] text-[#959ca3] text-[12px]">
                                    <th className="py-2.5 px-3">Paket</th>
                                    <th className="py-2.5 px-3">Durum</th>
                                    <th className="py-2.5 px-3">Aktif Üye</th>
                                    <th className="py-2.5 px-3">Dönüştürme</th>
                                    <th className="py-2.5 px-3">Talep</th>
                                    <th className="py-2.5 px-3">İndirme</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-[#2a343c]/50">
                                {(overview.plan_stats || []).map((ps) => (
                                    <tr key={ps.id}>
                                        <td className="py-2.5 px-3 font-semibold">{ps.name}</td>
                                        <td className="py-2.5 px-3">{ps.is_active ? 'Aktif' : 'Pasif'}</td>
                                        <td className="py-2.5 px-3 text-[#f5c518] font-bold">{ps.active_users_count}</td>
                                        <td className="py-2.5 px-3">{ps.converts}</td>
                                        <td className="py-2.5 px-3">{ps.requests}</td>
                                        <td className="py-2.5 px-3">{ps.downloads}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>

                    <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-5">
                        <h3 className="font-bold text-[16px] mb-3">Süresi Dolmak Üzere Olan VIP Üyelikler (7 Gün)</h3>
                        {(overview.expiring_soon || []).length === 0 ? (
                            <p className="text-[13px] text-[#959ca3]">Önümüzdeki 7 gün içinde süresi dolacak VIP üyelik yok.</p>
                        ) : (
                            <div className="flex flex-col gap-2">
                                {overview.expiring_soon.map((u) => (
                                    <div key={u.id} className="flex items-center justify-between bg-[#0e1518]/60 rounded-[12px] px-4 py-2.5 text-[13px]">
                                        <div>
                                            <span className="font-semibold">{u.name}</span>
                                            <span className="text-[#959ca3] ml-2">({u.email})</span>
                                        </div>
                                        <div className="flex items-center gap-3">
                                            <span className="text-[#f5c518] font-semibold">{u.vip_plan_ref?.name || u.vip_plan}</span>
                                            <span className="text-red-400 text-[12px]">
                                                {u.vip_expires_at ? new Date(u.vip_expires_at).toLocaleString('tr-TR') : '—'}
                                            </span>
                                        </div>
                                    </div>
                                ))}
                            </div>
                        )}
                    </div>
                </div>
            )}

            {/* Tab: History */}
            {tab === 'history' && (
                <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] overflow-x-auto">
                    <table className="w-full text-left border-collapse text-[13px]">
                        <thead>
                            <tr className="border-b border-[#2a343c] text-[#959ca3] text-[12px]">
                                <th className="py-3 px-4">Tarih</th>
                                <th className="py-3 px-4">Kullanıcı</th>
                                <th className="py-3 px-4">İşlem</th>
                                <th className="py-3 px-4">Önceki → Yeni Paket</th>
                                <th className="py-3 px-4">Bitiş</th>
                                <th className="py-3 px-4">Yapan</th>
                                <th className="py-3 px-4">Not</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-[#2a343c]/50">
                            {history.map((h) => (
                                <tr key={h.id}>
                                    <td className="py-2.5 px-4 text-[12px] text-[#959ca3] whitespace-nowrap">
                                        {new Date(h.created_at).toLocaleString('tr-TR')}
                                    </td>
                                    <td className="py-2.5 px-4 font-semibold">{h.user?.name || '—'}</td>
                                    <td className="py-2.5 px-4">
                                        <span className="bg-[#f5c518]/15 text-[#f5c518] text-[11px] font-bold px-2 py-0.5 rounded-[6px]">
                                            {ACTION_LABELS[h.action] || h.action}
                                        </span>
                                    </td>
                                    <td className="py-2.5 px-4 text-[12px]">
                                        {h.previous_plan?.name || '—'} → <strong>{h.plan?.name || 'Yok'}</strong>
                                    </td>
                                    <td className="py-2.5 px-4 text-[12px] whitespace-nowrap">
                                        {h.expires_at ? new Date(h.expires_at).toLocaleDateString('tr-TR') : '—'}
                                    </td>
                                    <td className="py-2.5 px-4 text-[12px] text-[#959ca3]">{h.actor?.name || 'Sistem'}</td>
                                    <td className="py-2.5 px-4 text-[12px] text-[#959ca3]">{h.note || '—'}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}

            {/* Tab: Access Logs */}
            {tab === 'logs' && (
                <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] overflow-x-auto">
                    <table className="w-full text-left border-collapse text-[13px]">
                        <thead>
                            <tr className="border-b border-[#2a343c] text-[#959ca3] text-[12px]">
                                <th className="py-3 px-4">Tarih</th>
                                <th className="py-3 px-4">Kullanıcı</th>
                                <th className="py-3 px-4">Paket</th>
                                <th className="py-3 px-4">Tür</th>
                                <th className="py-3 px-4">Sebep</th>
                                <th className="py-3 px-4">IP</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-[#2a343c]/50">
                            {logs.map((l) => (
                                <tr key={l.id}>
                                    <td className="py-2.5 px-4 text-[12px] text-[#959ca3] whitespace-nowrap">
                                        {new Date(l.created_at).toLocaleString('tr-TR')}
                                    </td>
                                    <td className="py-2.5 px-4 font-semibold">{l.user?.name || '—'}</td>
                                    <td className="py-2.5 px-4 text-[12px]">{l.plan?.name || 'Standart'}</td>
                                    <td className="py-2.5 px-4 text-[12px] text-red-400 font-semibold">{l.action}</td>
                                    <td className="py-2.5 px-4 text-[12px]">{l.reason}</td>
                                    <td className="py-2.5 px-4 text-[12px] text-[#959ca3]">{l.ip_address || '—'}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}

            {/* Tab: Taksitli Üyelikler */}
            {tab === 'installments' && (
                <div className="flex flex-col gap-5">
                    {installmentsSummary && (
                        <div className="grid grid-cols-2 md:grid-cols-5 gap-3 text-[12px]">
                            <div className="bg-[#161e24] border border-[#2a343c] rounded-[14px] p-4">
                                <div className="text-[#959ca3] text-[11px]">Aktif Taksitli Üye</div>
                                <div className="font-bold text-[#f9f8ff] text-[20px] mt-1">
                                    {installmentsSummary.total_active_users ?? 0}
                                </div>
                            </div>
                            <div className={`bg-[#161e24] border rounded-[14px] p-4 ${installmentsSummary.overdue_users_count > 0 ? 'border-red-500/40 bg-red-500/5' : 'border-[#2a343c]'}`}>
                                <div className="text-[#959ca3] text-[11px]">Geciken Üye</div>
                                <div className={`font-bold text-[20px] mt-1 ${installmentsSummary.overdue_users_count > 0 ? 'text-red-400' : 'text-[#f9f8ff]'}`}>
                                    {installmentsSummary.overdue_users_count ?? 0}
                                </div>
                            </div>
                            <div className="bg-[#161e24] border border-[#2a343c] rounded-[14px] p-4">
                                <div className="text-[#959ca3] text-[11px]">Geciken Taksit</div>
                                <div className={`font-bold text-[20px] mt-1 ${installmentsSummary.total_overdue_installments > 0 ? 'text-red-400' : 'text-[#f9f8ff]'}`}>
                                    {installmentsSummary.total_overdue_installments ?? 0}
                                </div>
                            </div>
                            <div className="bg-[#161e24] border border-[#2a343c] rounded-[14px] p-4">
                                <div className="text-[#959ca3] text-[11px]">7 Gün İçinde Vade</div>
                                <div className="font-bold text-amber-400 text-[20px] mt-1">
                                    {installmentsSummary.upcoming_7_days_count ?? 0}
                                </div>
                            </div>
                            <div className="bg-[#161e24] border border-[#2a343c] rounded-[14px] p-4">
                                <div className="text-[#959ca3] text-[11px]">Bekleyen Tutar</div>
                                <div className="font-bold text-[#f5c518] text-[20px] mt-1">
                                    ₺{Number(installmentsSummary.total_pending_amount ?? 0).toLocaleString('tr-TR')}
                                </div>
                            </div>
                        </div>
                    )}

                    <div className="flex flex-wrap items-center justify-between gap-3">
                        <div className="flex items-center gap-2">
                            {[
                                { id: 'all', label: 'Tümü' },
                                { id: 'overdue', label: 'Gecikmiş' },
                                { id: 'upcoming', label: 'Yaklaşan' },
                            ].map((f) => (
                                <button
                                    key={f.id}
                                    type="button"
                                    onClick={() => {
                                        setInstallmentFilter(f.id);
                                        loadInstallments(f.id);
                                    }}
                                    className={`px-3.5 py-1.5 rounded-[10px] text-[12px] font-semibold cursor-pointer transition-colors ${
                                        installmentFilter === f.id
                                            ? 'bg-[#f5c518] text-[#0e1518] font-bold'
                                            : 'bg-[#161e24] border border-[#2a343c] text-[#959ca3] hover:text-[#f9f8ff]'
                                    }`}
                                >
                                    {f.label}
                                </button>
                            ))}
                        </div>
                    </div>

                    <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] overflow-x-auto">
                        {installmentsLoading ? (
                            <div className="p-8 text-center text-[13px] text-[#959ca3]">Yükleniyor...</div>
                        ) : installmentsData.length === 0 ? (
                            <div className="p-8 text-center text-[13px] text-[#959ca3]">
                                Seçili filtrede aktif taksitli üyelik bulunmuyor.
                            </div>
                        ) : (
                            <table className="w-full text-left border-collapse text-[13px]">
                                <thead>
                                    <tr className="border-b border-[#2a343c] text-[#959ca3] text-[12px]">
                                        <th className="py-3 px-4">Kullanıcı</th>
                                        <th className="py-3 px-4">Mevcut → Hedef Paket</th>
                                        <th className="py-3 px-4">Ödenen / Toplam</th>
                                        <th className="py-3 px-4">Sonraki Vade</th>
                                        <th className="py-3 px-4">Durum</th>
                                        <th className="py-3 px-4 text-right">Hızlı İşlem</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-[#2a343c]/50">
                                    {installmentsData.map((row) => (
                                        <tr key={row.user?.id}>
                                            <td className="py-3 px-4">
                                                <div className="font-semibold text-[#f9f8ff]">{row.user?.name || '—'}</div>
                                                <div className="text-[11px] text-[#959ca3]">{row.user?.email || ''}</div>
                                            </td>
                                            <td className="py-3 px-4 text-[12px]">
                                                <span className="text-[#959ca3]">{row.current_plan?.name || 'Paketsiz'}</span>
                                                <span className="mx-1.5 text-[#f5c518]">→</span>
                                                <span className="font-semibold text-[#f9f8ff]">{row.target_plan?.name || 'Belirtilmedi'}</span>
                                            </td>
                                            <td className="py-3 px-4">
                                                <span className="font-bold text-[#f9f8ff]">{row.paid} / {row.total}</span>
                                                <span className="ml-2 text-[11px] text-[#959ca3]">({row.remaining} kalan)</span>
                                            </td>
                                            <td className="py-3 px-4 text-[12px] whitespace-nowrap">
                                                {row.next_due_date
                                                    ? new Date(row.next_due_date).toLocaleDateString('tr-TR')
                                                    : '—'}
                                            </td>
                                            <td className="py-3 px-4 whitespace-nowrap">
                                                {row.overdue_count > 0 ? (
                                                    <span className="px-2 py-0.5 rounded bg-red-500/15 text-red-400 font-bold text-[11px]">
                                                        Gecikmiş ({row.overdue_count})
                                                    </span>
                                                ) : (
                                                    <span className="px-2 py-0.5 rounded bg-emerald-500/15 text-emerald-400 font-bold text-[11px]">
                                                        Güncel
                                                    </span>
                                                )}
                                            </td>
                                            <td className="py-3 px-4 text-right whitespace-nowrap">
                                                {canManageInstallments && (
                                                    <button
                                                        type="button"
                                                        disabled={payingUserId === row.user?.id}
                                                        onClick={() => handleQuickPayInstallment(row.user.id)}
                                                        className="px-3 py-1.5 rounded-[9px] bg-[#f5c518] text-[#0e1518] font-bold text-[12px] hover:brightness-105 cursor-pointer disabled:opacity-50"
                                                    >
                                                        {payingUserId === row.user?.id ? 'İşleniyor...' : 'Sonraki Taksiti İşle (+1 Ay)'}
                                                    </button>
                                                )}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        )}
                    </div>
                </div>
            )}

            {/* Plan Create / Edit Modal */}
            {modalOpen && (
                <div className="fixed inset-0 z-50 bg-black/80 backdrop-blur-xs flex items-center justify-center p-3 sm:p-5">
                    <form
                        onSubmit={handleSave}
                        className="bg-[#161e24] border border-[#2a343c] rounded-[22px] w-full max-w-6xl h-[92vh] flex flex-col overflow-hidden shadow-2xl"
                    >
                        {/* Sticky Modal Header */}
                        <div className="px-6 pt-5 pb-0 border-b border-[#2a343c] bg-[#12191e] shrink-0">
                            <div className="flex items-center justify-between gap-4 pb-4">
                                <div className="flex items-center gap-3 flex-wrap">
                                    <div className="p-2 rounded-[11px] bg-[#f5c518]/15 text-[#f5c518]">
                                        <Crown className="size-5" />
                                    </div>
                                    <div>
                                        <h2 className="font-bold text-[19px] text-[#f9f8ff] leading-tight">
                                            {editingId ? 'VIP Paketini Düzenle' : 'Yeni VIP Paketi Oluştur'}
                                        </h2>
                                        <p className="text-[12px] text-[#959ca3] mt-0.5">
                                            {form.name?.trim() ? form.name : 'Paket ayarlarını sekmeler üzerinden yönetin'}
                                        </p>
                                    </div>
                                    {form.member_badge?.enabled && (
                                        <VipMemberBadge badge={form.member_badge} fallbackText={form.name} size="sm" />
                                    )}
                                </div>
                                <button
                                    type="button"
                                    onClick={() => setModalOpen(false)}
                                    className="p-2 rounded-[10px] text-[#959ca3] hover:text-white hover:bg-[#1f2830] transition-colors cursor-pointer"
                                    aria-label="Kapat"
                                >
                                    <X className="size-5" />
                                </button>
                            </div>

                            {/* Modal Tabs */}
                            <div className="flex items-center gap-1 overflow-x-auto -mb-px">
                                {[
                                    { id: 'general', label: 'Genel Bilgiler' },
                                    {
                                        id: 'badge',
                                        label: 'Üye Başlığı & Rozet',
                                        dot: Boolean(form.member_badge?.enabled),
                                    },
                                    { id: 'pricing', label: 'Fiyatlandırma & Taksit' },
                                    { id: 'limits', label: 'Limitler, Kanallar & Codec' },
                                ].map((t) => {
                                    const active = modalTab === t.id;
                                    return (
                                        <button
                                            key={t.id}
                                            type="button"
                                            onClick={() => setModalTab(t.id)}
                                            className={`px-4 py-2.5 text-[13px] font-semibold whitespace-nowrap border-b-2 transition-colors cursor-pointer flex items-center gap-2 ${
                                                active
                                                    ? 'border-[#f5c518] text-[#f5c518] bg-[#161e24] rounded-t-[10px]'
                                                    : 'border-transparent text-[#959ca3] hover:text-[#f9f8ff]'
                                            }`}
                                        >
                                            <span>{t.label}</span>
                                            {t.dot && (
                                                <span className="size-2 rounded-full bg-emerald-400" title="Aktif" />
                                            )}
                                        </button>
                                    );
                                })}
                            </div>
                        </div>

                        {/* Scrollable Modal Body */}
                        <div className="flex-1 overflow-y-auto p-6 space-y-6">
                        {modalTab === 'general' && (
                        <div className="space-y-5">
                        <div className="grid grid-cols-1 md:grid-cols-3 gap-4 text-[13px]">
                            <Field label="Paket Adı *">
                                <input
                                    required
                                    value={form.name}
                                    onChange={(e) => {
                                        const name = e.target.value;
                                        setSlugTouched(false);
                                        setForm((prev) => ({
                                            ...prev,
                                            name,
                                            slug: toSlug(name),
                                        }));
                                    }}
                                    className={inputCls}
                                    placeholder="Örn: VIP Ultra"
                                />
                            </Field>
                            <Field label="Slug (opsiyonel)">
                                <input
                                    value={form.slug}
                                    onChange={(e) => {
                                        const slug = e.target.value;
                                        setSlugTouched(slug.trim() !== '');
                                        setForm((prev) => ({ ...prev, slug }));
                                    }}
                                    onBlur={() => {
                                        if (!form.slug.trim() && form.name.trim()) {
                                            setSlugTouched(false);
                                            setForm((prev) => ({ ...prev, slug: toSlug(prev.name) }));
                                        }
                                    }}
                                    className={inputCls}
                                    placeholder="otomatik oluşturulur"
                                />
                            </Field>
                            <Field label="Rozet">
                                <input value={form.badge} onChange={(e) => setForm({ ...form, badge: e.target.value })} className={inputCls} placeholder="En Popüler" />
                            </Field>
                            <Field label="Aylık Döngü Tipi">
                                <select value={form.billing_cycle_mode} onChange={(e) => setForm({ ...form, billing_cycle_mode: e.target.value })} className={inputCls}>
                                    <option value="anniversary">VIP Başlangıç Tarihine Göre</option>
                                    <option value="calendar">Takvim Ayına Göre</option>
                                </select>
                            </Field>
                            <Field label="Dönüştürme Kuyruğu">
                                <select value={form.queue_name} onChange={(e) => setForm({ ...form, queue_name: e.target.value })} className={inputCls}>
                                    <option value="convert">Standart (convert)</option>
                                    <option value="vip_convert">VIP Öncelikli (vip_convert)</option>
                                </select>
                            </Field>
                            <Field label="Öncelik Seviyesi / Sıra">
                                <div className="flex gap-2">
                                    <input type="number" min="0" max="100" value={form.priority_level} onChange={(e) => setForm({ ...form, priority_level: e.target.value })} className={inputCls} title="Öncelik" />
                                    <input type="number" min="0" value={form.sort_order} onChange={(e) => setForm({ ...form, sort_order: e.target.value })} className={inputCls} title="Sıralama" />
                                </div>
                            </Field>
                        </div>

                        <Field label="Açıklama">
                            <textarea rows={3} value={form.description} onChange={(e) => setForm({ ...form, description: e.target.value })} className={inputCls} placeholder="Paket hakkında kısa açıklama..." />
                        </Field>

                        <div className="bg-[#0e1518] border border-[#2a343c] rounded-[14px] p-4 flex flex-wrap gap-6 text-[13px]">
                            <label className="flex items-center gap-2.5 cursor-pointer">
                                <input type="checkbox" checked={form.is_active} onChange={(e) => setForm({ ...form, is_active: e.target.checked })} className="accent-[#f5c518] size-4" />
                                <span className="font-medium text-[#f9f8ff]">Paket Aktif</span>
                            </label>
                            <label className="flex items-center gap-2.5 cursor-pointer">
                                <input type="checkbox" checked={form.is_popular} onChange={(e) => setForm({ ...form, is_popular: e.target.checked })} className="accent-[#f5c518] size-4" />
                                <span className="font-medium text-[#f9f8ff]">Popüler olarak vurgula</span>
                            </label>
                            <label className="flex items-center gap-2.5 cursor-pointer">
                                <input type="checkbox" checked={form.allow_rollover} onChange={(e) => setForm({ ...form, allow_rollover: e.target.checked })} className="accent-[#f5c518] size-4" />
                                <span className="font-medium text-[#f9f8ff]">Kullanılmayan hakları devret</span>
                            </label>
                            <label className="flex items-center gap-2.5 cursor-pointer">
                                <input type="checkbox" checked={form.include_in_download_delay} onChange={(e) => setForm({ ...form, include_in_download_delay: e.target.checked })} className="accent-[#f5c518] size-4" />
                                <span className="font-medium text-[#f9f8ff]">İndirme geciktirmesine dahil et</span>
                            </label>
                        </div>
                        </div>
                        )}

                        {modalTab === 'badge' && (
                        <div>
                        {/* Member Badge Designer */}
                        <VipMemberBadgeDesigner
                            value={form.member_badge}
                            onChange={(member_badge) => setForm((prev) => ({ ...prev, member_badge }))}
                            planName={form.name}
                        />
                        </div>
                        )}

                        {modalTab === 'pricing' && (
                        <div className="space-y-6">
                        {/* Pricing Options */}
                        <div className="border-t border-[#2a343c] pt-4">
                            <div className="flex flex-wrap items-center justify-between gap-2 mb-3">
                                <h3 className="font-bold text-[14px] text-[#f5c518]">Fiyatlandırma Seçenekleri</h3>
                                <span className="text-[11px] text-[#959ca3]">Aktif etmek istediğiniz süreleri seçip fiyat (₺) belirleyin</span>
                            </div>
                            <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-3">
                                {PRICING_CYCLE_OPTIONS.map((opt) => {
                                    const rawVal = form.pricing_options?.[opt.key];
                                    const enabled = rawVal !== null && rawVal !== undefined;
                                    return (
                                        <div
                                            key={opt.key}
                                            className={`rounded-[12px] border p-3 flex flex-col gap-2.5 transition-colors ${
                                                enabled
                                                    ? 'bg-[#0e1518] border-[#f5c518]/60'
                                                    : 'bg-[#0e1518]/40 border-[#2a343c] opacity-70'
                                            }`}
                                        >
                                            <label className="flex items-center justify-between gap-2 cursor-pointer">
                                                <span className="text-[12px] font-semibold text-[#f9f8ff]">{opt.label}</span>
                                                <input
                                                    type="checkbox"
                                                    checked={enabled}
                                                    onChange={(e) => {
                                                        const checked = e.target.checked;
                                                        const nextPricing = {
                                                            ...form.pricing_options,
                                                            [opt.key]: checked ? (form.pricing_options?.[opt.key] ?? '0') : null,
                                                        };
                                                        if (!checked && activeCycle === opt.key) {
                                                            setActiveCycle('base');
                                                        }
                                                        setForm((prev) => ({
                                                            ...prev,
                                                            pricing_options: {
                                                                ...prev.pricing_options,
                                                                [opt.key]: checked ? (prev.pricing_options?.[opt.key] ?? '0') : null,
                                                            },
                                                        }));
                                                    }}
                                                />
                                            </label>
                                            <div className="relative">
                                                <span className="absolute left-3 top-1/2 -translate-y-1/2 text-[12px] text-[#959ca3]">₺</span>
                                                <input
                                                    type="number"
                                                    min="0"
                                                    disabled={!enabled}
                                                    value={enabled ? rawVal : ''}
                                                    placeholder={enabled ? '0' : 'Kapalı'}
                                                    onChange={(e) =>
                                                        setForm((prev) => ({
                                                            ...prev,
                                                            pricing_options: {
                                                                ...prev.pricing_options,
                                                                [opt.key]: e.target.value,
                                                            },
                                                        }))
                                                    }
                                                    className={`${inputCls} pl-7 ${!enabled ? 'cursor-not-allowed opacity-50' : ''}`}
                                                />
                                            </div>
                                        </div>
                                    );
                                })}
                            </div>
                        </div>

                        {/* Installment Options */}
                        <div className="border-t border-[#2a343c] pt-4 flex flex-col gap-2.5">
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <div>
                                    <h3 className="font-bold text-[14px] text-[#f5c518]">Pakete Özel Taksit Seçenekleri</h3>
                                    <p className="text-[11px] text-[#959ca3]">
                                        Bu pakete özel taksit planı tanımlayın (ör. Aylık ₺1.000 × 5 Taksit).
                                    </p>
                                </div>
                                <button
                                    type="button"
                                    onClick={() =>
                                        setForm((prev) => ({
                                            ...prev,
                                            installment_options: [
                                                ...(prev.installment_options || []),
                                                { cycle: activeCycle || '', installment_count: '4', monthly_amount: '', note: '' },
                                            ],
                                        }))
                                    }
                                    className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-[9px] bg-[#1f2830] hover:bg-[#2a343c] text-[#f5c518] text-[12px] font-semibold cursor-pointer"
                                >
                                    <Plus className="size-3.5" /> Taksit Seçeneği Ekle
                                </button>
                            </div>
                            {(form.installment_options || []).length > 0 && (
                                <div className="flex flex-col gap-2">
                                    {(form.installment_options || []).map((inst, idx) => {
                                        const total = (Number(inst.installment_count) || 0) * (Number(inst.monthly_amount) || 0);
                                        const updateInst = (patch) =>
                                            setForm((prev) => ({
                                                ...prev,
                                                installment_options: prev.installment_options.map((item, i) =>
                                                    i === idx ? { ...item, ...patch } : item
                                                ),
                                            }));
                                        return (
                                            <div
                                                key={idx}
                                                className="grid grid-cols-1 md:grid-cols-12 gap-2 items-end bg-[#0e1518] border border-[#2a343c] rounded-[12px] p-3"
                                            >
                                                <div className="md:col-span-3">
                                                    <Field label="Dönem">
                                                        <select
                                                            value={inst.cycle || ''}
                                                            onChange={(e) => updateInst({ cycle: e.target.value })}
                                                            className={inputCls}
                                                        >
                                                            <option value="">Tüm Dönemler</option>
                                                            {PRICING_CYCLE_OPTIONS.map((o) => (
                                                                <option key={o.key} value={o.key}>{o.label}</option>
                                                            ))}
                                                        </select>
                                                    </Field>
                                                </div>
                                                <div className="md:col-span-2">
                                                    <Field label="Taksit Sayısı">
                                                        <input
                                                            type="number"
                                                            min="2"
                                                            max="36"
                                                            value={inst.installment_count}
                                                            onChange={(e) => updateInst({ installment_count: e.target.value })}
                                                            className={inputCls}
                                                            placeholder="5"
                                                        />
                                                    </Field>
                                                </div>
                                                <div className="md:col-span-2">
                                                    <Field label="Aylık Tutar (₺)">
                                                        <input
                                                            type="number"
                                                            min="1"
                                                            value={inst.monthly_amount}
                                                            onChange={(e) => updateInst({ monthly_amount: e.target.value })}
                                                            className={inputCls}
                                                            placeholder="1000"
                                                        />
                                                    </Field>
                                                </div>
                                                <div className="md:col-span-4">
                                                    <Field label={`Not / Koşul${total > 0 ? ` (Toplam: ₺${total})` : ''}`}>
                                                        <input
                                                            type="text"
                                                            value={inst.note || ''}
                                                            onChange={(e) => updateInst({ note: e.target.value })}
                                                            className={inputCls}
                                                            placeholder="Örn: 48 saatte 5 mesaj sınırı"
                                                        />
                                                    </Field>
                                                </div>
                                                <div className="md:col-span-1 flex justify-end">
                                                    <button
                                                        type="button"
                                                        onClick={() =>
                                                            setForm((prev) => ({
                                                                ...prev,
                                                                installment_options: prev.installment_options.filter((_, i) => i !== idx),
                                                            }))
                                                        }
                                                        className="p-2 rounded-[9px] bg-[#1f2830] hover:bg-red-500/20 text-red-400 cursor-pointer"
                                                        title="Kaldır"
                                                    >
                                                        <Trash2 className="size-4" />
                                                    </button>
                                                </div>
                                            </div>
                                        );
                                    })}
                                </div>
                            )}
                        </div>
                        </div>
                        )}

                        {modalTab === 'limits' && (
                        <div className="space-y-5">
                        {/* Cycle Selector Bar for Per-Cycle Overrides */}
                        {(() => {
                            const enabledPricingCycles = PRICING_CYCLE_OPTIONS.filter(
                                (opt) => form.pricing_options?.[opt.key] !== null && form.pricing_options?.[opt.key] !== undefined
                            );
                            const currentCycleKey = activeCycle === 'base'
                                ? 'base'
                                : (enabledPricingCycles.some((o) => o.key === activeCycle)
                                    ? activeCycle
                                    : 'base');
                            const activeCycleLabel = currentCycleKey === 'base'
                                ? 'Genel (Varsayılan)'
                                : (PRICING_CYCLE_OPTIONS.find((o) => o.key === currentCycleKey)?.label || currentCycleKey);
                            const activeOverrideCount = currentCycleKey !== 'base' && activeOverride ? Object.keys(activeOverride).length : 0;

                            return (
                                <div className="border-t border-[#2a343c] pt-4 flex flex-col gap-2.5">
                                    <div className="flex flex-wrap items-center justify-between gap-2">
                                        <div>
                                            <h3 className="font-bold text-[14px] text-[#f5c518]">Paket &amp; Döngü Bazlı Limit Ayarları</h3>
                                            <p className="text-[11px] text-[#959ca3]">
                                                {currentCycleKey === 'base'
                                                    ? 'Tüm döngüler ve mevcut üyeler için varsayılan limit, özellik yetkisi ve codec ayarlarını düzenliyorsunuz.'
                                                    : `${activeCycleLabel} döngüsü için özel limit, özellik yetkisi ve codec istisnalarını düzenliyorsunuz.`}
                                            </p>
                                        </div>
                                        {currentCycleKey !== 'base' && activeOverrideCount > 0 && (
                                            <button
                                                type="button"
                                                onClick={() => clearCycleOverrides(currentCycleKey)}
                                                className="px-3 py-1.5 rounded-[9px] bg-[#1f2830] hover:bg-red-500/20 hover:text-red-400 text-[#959ca3] text-[11px] font-semibold cursor-pointer transition-colors"
                                            >
                                                Döngü Ayarlarını Sıfırla ({activeOverrideCount})
                                            </button>
                                        )}
                                    </div>
                                    <div className="flex flex-wrap gap-1.5 bg-[#0e1518] border border-[#2a343c] p-1.5 rounded-[12px]">
                                        <button
                                            type="button"
                                            onClick={() => setActiveCycle('base')}
                                            className={`px-3 py-1.5 rounded-[9px] text-[12px] font-semibold transition-colors cursor-pointer flex items-center gap-1.5 ${
                                                currentCycleKey === 'base'
                                                    ? 'bg-[#f5c518] text-[#0e1518]'
                                                    : 'text-[#959ca3] hover:text-[#f9f8ff]'
                                            }`}
                                        >
                                            <span>Genel (Varsayılan)</span>
                                        </button>
                                        {enabledPricingCycles.map((opt) => {
                                                const active = currentCycleKey === opt.key;
                                                const ovCount = form.cycle_overrides?.[opt.key]
                                                    ? Object.keys(form.cycle_overrides[opt.key]).length
                                                    : 0;
                                                return (
                                                    <button
                                                        key={opt.key}
                                                        type="button"
                                                        onClick={() => setActiveCycle(opt.key)}
                                                        className={`px-3 py-1.5 rounded-[9px] text-[12px] font-semibold transition-colors cursor-pointer flex items-center gap-1.5 ${
                                                            active
                                                                ? 'bg-[#f5c518] text-[#0e1518]'
                                                                : 'text-[#959ca3] hover:text-[#f9f8ff]'
                                                        }`}
                                                    >
                                                        <span>{opt.label}</span>
                                                        {ovCount > 0 && (
                                                            <span
                                                                className={`px-1.5 py-0.2 rounded-full text-[10px] font-bold ${
                                                                    active
                                                                        ? 'bg-[#0e1518]/20 text-[#0e1518]'
                                                                        : 'bg-[#f5c518]/20 text-[#f5c518]'
                                                                }`}
                                                            >
                                                                {ovCount}
                                                            </span>
                                                        )}
                                                    </button>
                                                );
                                            })}
                                    </div>
                                </div>
                            );
                        })()}

                        {/* Limits */}
                        <div className="pt-1">
                            <div className="flex flex-wrap items-center justify-between gap-2 mb-3">
                                <h3 className="font-bold text-[14px] text-[#f5c518]">
                                    Özellik Yetkileri &amp; Kullanım Limitleri {isBaseCycle ? '(Boş bırakılırsa sınırsız)' : '(Döngü Özel)'}
                                </h3>
                            </div>
                            {(() => {
                                const isZeroVal = (v) => v !== '' && v !== null && v !== undefined && Number(v) === 0;
                                const getEffVal = (key) => {
                                    if (isBaseCycle) {
                                        return form[key];
                                    }
                                    return hasOwn(activeOverride, key) ? activeOverride[key] : form[key];
                                };
                                const isGroupOn = (group) => !group.quotaKeys.every((k) => isZeroVal(getEffVal(k)));
                                const toggleGroup = (group, enable) => {
                                    if (isBaseCycle) {
                                        setForm((prev) => {
                                            const next = { ...prev };
                                            for (const k of group.quotaKeys) {
                                                next[k] = enable ? (isZeroVal(prev[k]) ? '' : prev[k]) : '0';
                                            }
                                            return next;
                                        });
                                        return;
                                    }
                                    setForm((prev) => {
                                        const ov = { ...(prev.cycle_overrides || {}) };
                                        const cur = { ...(ov[activeCycle] || {}) };
                                        for (const k of group.quotaKeys) {
                                            if (enable) {
                                                if (isZeroVal(cur[k]) || (!hasOwn(cur, k) && isZeroVal(prev[k]))) {
                                                    cur[k] = null;
                                                }
                                            } else {
                                                cur[k] = 0;
                                            }
                                        }
                                        ov[activeCycle] = cur;
                                        return { ...prev, cycle_overrides: ov };
                                    });
                                };

                                const renderLimitField = (lf) => {
                                    if (!lf) {
                                        return null;
                                    }
                                    if (isBaseCycle) {
                                        return (
                                            <Field key={lf.key} label={lf.label}>
                                                <input
                                                    type="number"
                                                    min={lf.min}
                                                    value={form[lf.key]}
                                                    onChange={(e) => setForm({ ...form, [lf.key]: e.target.value })}
                                                    className={inputCls}
                                                    placeholder={lf.placeholder}
                                                />
                                            </Field>
                                        );
                                    }

                                    const isOverridden = hasOwn(activeOverride, lf.key);
                                    const effVal = isOverridden ? activeOverride[lf.key] : form[lf.key];
                                    const displayVal = effVal === null || effVal === undefined ? '' : effVal;

                                    return (
                                        <div key={lf.key} className="flex flex-col gap-1">
                                            <span className="text-[11px] font-medium text-[#959ca3] truncate">{lf.label}</span>
                                            <input
                                                type="number"
                                                min={lf.min}
                                                value={displayVal}
                                                onChange={(e) =>
                                                    setCycleOverrideField(lf.key, e.target.value === '' ? null : e.target.value)
                                                }
                                                className={`${inputCls} ${isOverridden ? 'border-[#f5c518]/60' : ''}`}
                                                placeholder={lf.placeholder}
                                            />
                                        </div>
                                    );
                                };

                                return (
                                    <div className="flex flex-col gap-3">
                                        {FEATURE_GROUPS.map((group) => {
                                            const enabled = isGroupOn(group);
                                            const fieldKeys = [...group.quotaKeys, ...group.extraKeys];
                                            return (
                                                <div
                                                    key={group.id}
                                                    className={`rounded-[14px] border p-3.5 transition-colors ${
                                                        enabled
                                                            ? 'bg-[#0e1518]/70 border-[#2a343c]'
                                                            : 'bg-[#0e1518]/30 border-[#2a343c]/50'
                                                    }`}
                                                >
                                                    <div className="flex items-center justify-between gap-3">
                                                        <div className="flex items-center gap-2.5">
                                                            <span className="font-semibold text-[13px] text-[#f9f8ff]">{group.title}</span>
                                                            <span
                                                                className={`px-2 py-0.5 rounded-[6px] text-[10px] font-bold uppercase ${
                                                                    enabled
                                                                        ? 'bg-emerald-500/15 text-emerald-400'
                                                                        : 'bg-red-500/15 text-red-400'
                                                                }`}
                                                            >
                                                                {enabled ? 'ON' : 'OFF'}
                                                            </span>
                                                        </div>
                                                        <button
                                                            type="button"
                                                            onClick={() => toggleGroup(group, !enabled)}
                                                            className={`relative inline-flex h-6 w-11 shrink-0 items-center rounded-full transition-colors cursor-pointer ${
                                                                enabled ? 'bg-emerald-500' : 'bg-[#2a343c]'
                                                            }`}
                                                            title={enabled ? 'Özelliği Kapat (OFF)' : 'Özelliği Aç (ON)'}
                                                        >
                                                            <span
                                                                className={`inline-block h-4 w-4 transform rounded-full bg-white transition-transform ${
                                                                    enabled ? 'translate-x-6' : 'translate-x-1'
                                                                }`}
                                                            />
                                                        </button>
                                                    </div>

                                                    {enabled ? (
                                                        <div className="grid grid-cols-2 md:grid-cols-4 gap-3 text-[12px] mt-3 pt-3 border-t border-[#2a343c]/60">
                                                            {fieldKeys.map((k) => renderLimitField(LIMIT_FIELD_MAP[k]))}
                                                        </div>
                                                    ) : (
                                                        <p className="text-[11px] text-[#959ca3] mt-2">{group.offHint}</p>
                                                    )}
                                                </div>
                                            );
                                        })}
                                    </div>
                                );
                            })()}

                            <div className="mt-3 flex flex-wrap items-center gap-3 text-[12px]">
                                <span className="text-[#959ca3]">İzinli Kanallar (boş = hepsi):</span>
                                {CHANNEL_OPTIONS.map((ch) => (
                                    <button
                                        key={ch}
                                        type="button"
                                        onClick={() => toggleChannel(ch)}
                                        className={`px-3 py-1 rounded-[8px] font-semibold cursor-pointer border ${
                                            effectiveChannels.includes(ch)
                                                ? 'bg-[#f5c518] text-[#0e1518] border-[#f5c518]'
                                                : 'bg-[#0e1518] text-[#959ca3] border-[#2a343c]'
                                        }`}
                                    >
                                        {ch}
                                    </button>
                                ))}
                            </div>
                        </div>

                        {/* Codec Permissions */}
                        <div className="border-t border-[#2a343c] pt-4 flex flex-col gap-3">
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <div className="flex items-center gap-2">
                                    <h3 className="font-bold text-[14px] text-[#f5c518]">İzin Verilen Ses Codec Formatları</h3>
                                </div>
                                <label className="flex items-center gap-2 text-[13px] cursor-pointer">
                                    <input
                                        type="checkbox"
                                        checked={effectiveAllCodecs}
                                        onChange={(e) => {
                                            if (isBaseCycle) {
                                                setForm({ ...form, all_codecs_allowed: e.target.checked });
                                            } else {
                                                setCycleOverrideField('all_codecs_allowed', e.target.checked);
                                            }
                                        }}
                                    />
                                    Tüm codeclere izin ver (sonradan eklenenler dahil)
                                </label>
                            </div>

                            {!effectiveAllCodecs && (
                                <>
                                    <div className="flex items-center gap-2">
                                        <input
                                            value={codecFilter}
                                            onChange={(e) => setCodecFilter(e.target.value)}
                                            placeholder="Codec ara... (Atmos, DTS, TrueHD, FLAC)"
                                            className={inputCls}
                                        />
                                        <button
                                            type="button"
                                            onClick={() => {
                                                const allIds = codecs.map((c) => c.id);
                                                if (isBaseCycle) {
                                                    setForm({ ...form, audio_codec_ids: allIds });
                                                } else {
                                                    setCycleOverrideField('audio_codec_ids', allIds);
                                                }
                                            }}
                                            className="px-3 py-2 bg-[#1f2830] rounded-[10px] text-[12px] whitespace-nowrap cursor-pointer"
                                        >
                                            Tümünü Seç
                                        </button>
                                        <button
                                            type="button"
                                            onClick={() => {
                                                if (isBaseCycle) {
                                                    setForm({ ...form, audio_codec_ids: [] });
                                                } else {
                                                    setCycleOverrideField('audio_codec_ids', []);
                                                }
                                            }}
                                            className="px-3 py-2 bg-[#1f2830] rounded-[10px] text-[12px] whitespace-nowrap cursor-pointer"
                                        >
                                            Temizle
                                        </button>
                                    </div>
                                    <div className="grid grid-cols-2 sm:grid-cols-3 md:grid-cols-4 gap-2 max-h-56 overflow-y-auto bg-[#0e1518]/60 p-3 rounded-[12px] border border-[#2a343c]">
                                        {filteredCodecs.map((c) => {
                                            const selected = effectiveCodecIds.includes(c.id);
                                            return (
                                                <button
                                                    key={c.id}
                                                    type="button"
                                                    onClick={() => toggleCodec(c.id)}
                                                    className={`flex items-center gap-1.5 px-2.5 py-1.5 rounded-[8px] text-[12px] text-left cursor-pointer border transition-colors ${
                                                        selected
                                                            ? 'bg-[#f5c518]/15 border-[#f5c518] text-[#f5c518] font-semibold'
                                                            : 'bg-[#161e24] border-[#2a343c] text-[#959ca3] hover:text-white'
                                                    }`}
                                                >
                                                    {selected && <Check className="size-3.5 shrink-0" />}
                                                    <span className="truncate">{c.name}</span>
                                                </button>
                                            );
                                        })}
                                    </div>
                                </>
                            )}
                        </div>
                        </div>
                        )}
                        </div>

                        {/* Sticky Modal Footer */}
                        <div className="px-6 py-4 border-t border-[#2a343c] bg-[#12191e] flex items-center justify-between gap-3 shrink-0">
                            <div className="text-[12px] text-[#959ca3] hidden sm:flex items-center gap-2">
                                <span className={`size-2 rounded-full ${form.is_active ? 'bg-emerald-400' : 'bg-red-400'}`} />
                                <span>{form.is_active ? 'Aktif Paket' : 'Pasif Paket'}</span>
                            </div>
                            <div className="flex items-center gap-3 ml-auto">
                                <button type="button" onClick={() => setModalOpen(false)} className="px-5 py-2.5 rounded-[12px] bg-[#1f2830] hover:bg-[#2a343c] text-[13px] font-semibold text-[#f9f8ff] cursor-pointer">
                                    Vazgeç
                                </button>
                                <button type="submit" disabled={saving} className="px-6 py-2.5 rounded-[12px] bg-[#f5c518] hover:bg-[#e0b415] text-[#0e1518] font-bold text-[13px] cursor-pointer disabled:opacity-60">
                                    {saving ? 'Kaydediliyor...' : 'Kaydet'}
                                </button>
                            </div>
                        </div>
                    </form>
                </div>
            )}

            {/* Plan Delete / Force-Delete Confirmation Dialog */}
            {deleteTarget && (
                <div className="fixed inset-0 z-50 bg-black/75 flex items-center justify-center p-4">
                    <div className="bg-[#161e24] border border-[#2a343c] rounded-[20px] w-full max-w-md p-6 flex flex-col gap-4">
                        <div className="flex items-start justify-between gap-3">
                            <div className="flex items-center gap-2.5">
                                <div className="p-2 rounded-[10px] bg-red-500/15 text-red-400">
                                    <ShieldAlert className="size-5" />
                                </div>
                                <div>
                                    <h3 className="font-bold text-[17px] text-[#f9f8ff]">
                                        {forceDeleteInfo ? 'Aktif Kullanıcılar Bulundu' : 'VIP Paketini Sil'}
                                    </h3>
                                    <p className="text-[12px] text-[#959ca3]">{deleteTarget.name}</p>
                                </div>
                            </div>
                            <button
                                type="button"
                                disabled={deleting}
                                onClick={closeDeleteDialog}
                                className="text-[#959ca3] hover:text-white cursor-pointer disabled:opacity-50"
                            >
                                <X className="size-5" />
                            </button>
                        </div>

                        {forceDeleteInfo ? (
                            <div className="bg-red-500/10 border border-red-500/30 rounded-[12px] p-3.5 text-[13px] text-red-200 leading-relaxed">
                                <p>
                                    Bu pakete bağlı <strong className="text-white">{forceDeleteInfo.count} aktif kullanıcı</strong> bulunuyor.
                                </p>
                                <p className="mt-1.5 text-[12px] text-red-200/80">
                                    Paketi zorla silerseniz tüm bağlı kullanıcılar paketsiz (Standart) duruma alınacaktır. Devam etmek istiyor musunuz?
                                </p>
                            </div>
                        ) : (
                            <p className="text-[13px] text-[#959ca3] leading-relaxed">
                                <strong className="text-[#f9f8ff]">"{deleteTarget.name}"</strong> paketini silmek istediğinize emin misiniz? Bu işlem geri alınamaz.
                            </p>
                        )}

                        <div className="flex items-center justify-end gap-2.5 pt-2">
                            <button
                                type="button"
                                disabled={deleting}
                                onClick={closeDeleteDialog}
                                className="px-4 py-2 rounded-[10px] bg-[#1f2830] hover:bg-[#2a343c] text-[#f9f8ff] text-[12px] font-semibold cursor-pointer disabled:opacity-50"
                            >
                                İptal
                            </button>
                            {forceDeleteInfo ? (
                                <button
                                    type="button"
                                    disabled={deleting}
                                    onClick={() => confirmDeletePlan(true)}
                                    className="px-4 py-2 rounded-[10px] bg-red-500 hover:brightness-110 text-white text-[12px] font-bold cursor-pointer disabled:opacity-50"
                                >
                                    {deleting ? 'Siliniyor...' : 'Zorla Sil'}
                                </button>
                            ) : (
                                <button
                                    type="button"
                                    disabled={deleting}
                                    onClick={() => confirmDeletePlan(false)}
                                    className="px-4 py-2 rounded-[10px] bg-red-500 hover:brightness-110 text-white text-[12px] font-bold cursor-pointer disabled:opacity-50"
                                >
                                    {deleting ? 'Siliniyor...' : 'Evet, Sil'}
                                </button>
                            )}
                        </div>
                    </div>
                </div>
            )}

            {usersModalPlan && (
                <div
                    className="fixed inset-0 z-50 bg-black/75 flex items-center justify-center p-4"
                    onClick={() => setUsersModalPlan(null)}
                >
                    <div
                        className="bg-[#161e24] border border-[#2a343c] rounded-[20px] w-full max-w-md p-5 flex flex-col gap-4 shadow-2xl max-h-[80vh]"
                        onClick={(e) => e.stopPropagation()}
                    >
                        <div className="flex items-center justify-between gap-3">
                            <div className="flex items-center gap-2.5 min-w-0">
                                <div className="p-2 rounded-[10px] bg-[#f5c518]/15 text-[#f5c518] shrink-0">
                                    <Users className="size-4" />
                                </div>
                                <div className="min-w-0">
                                    <h3 className="font-bold text-[16px] text-[#f9f8ff] truncate">
                                        {usersModalPlan.name}
                                    </h3>
                                    <p className="text-[12px] text-[#959ca3]">
                                        {usersModalLoading ? 'Yükleniyor...' : `${usersModalList.length} kullanıcı`}
                                    </p>
                                </div>
                            </div>
                            <button
                                type="button"
                                onClick={() => setUsersModalPlan(null)}
                                className="text-[#959ca3] hover:text-white cursor-pointer shrink-0"
                            >
                                <X className="size-5" />
                            </button>
                        </div>

                        <div className="overflow-y-auto flex-1 flex flex-col gap-1.5 pr-1">
                            {usersModalLoading ? (
                                <div className="py-8 text-center text-[13px] text-[#959ca3]">
                                    Kullanıcılar yükleniyor...
                                </div>
                            ) : usersModalList.length === 0 ? (
                                <div className="py-8 text-center text-[13px] text-[#959ca3]">
                                    Bu pakete kayıtlı kullanıcı bulunmuyor.
                                </div>
                            ) : (
                                usersModalList.map((u) => (
                                    <button
                                        key={u.id}
                                        type="button"
                                        onClick={() => {
                                            setUsersModalPlan(null);
                                            navigate(`/admin/users?user=${u.id}`);
                                        }}
                                        className="w-full flex items-center justify-between gap-3 p-2.5 rounded-[12px] bg-[#0e1518]/80 hover:bg-[#1f2830] border border-[#2a343c]/60 hover:border-[#f5c518]/40 text-left transition-colors cursor-pointer group"
                                    >
                                        <div className="flex items-center gap-2.5 min-w-0">
                                            <img
                                                src={u.avatar_url || '/assets/images/d504ae5316acbd04.png'}
                                                alt=""
                                                className="size-8 rounded-full object-cover border border-[#2a343c] shrink-0"
                                            />
                                            <div className="min-w-0">
                                                <div className="flex items-center gap-1.5">
                                                    <span className="text-[13px] font-semibold text-[#f9f8ff] truncate group-hover:text-[#f5c518] transition-colors">
                                                        {u.name}
                                                    </span>
                                                    <span className="text-[11px] font-mono text-[#959ca3]">#{u.id}</span>
                                                </div>
                                                <div className="text-[11px] text-[#959ca3] truncate">{u.email}</div>
                                                <div className="text-[11px] mt-0.5 tabular-nums">
                                                    {u.vip_billing_cycle === 'lifetime' ? (
                                                        <span className="text-emerald-400">Süresiz</span>
                                                    ) : u.vip_expires_at ? (
                                                        <span className={u.vip_status === 'expired' || new Date(u.vip_expires_at) < new Date() ? 'text-red-400' : 'text-[#959ca3]'}>
                                                            Bitiş: {new Date(u.vip_expires_at).toLocaleDateString('tr-TR')}
                                                        </span>
                                                    ) : (
                                                        <span className="text-[#959ca3]">Süresiz</span>
                                                    )}
                                                </div>
                                            </div>
                                        </div>
                                        <ExternalLink className="size-3.5 text-[#959ca3] group-hover:text-[#f5c518] shrink-0 transition-colors" />
                                    </button>
                                ))
                            )}
                        </div>
                    </div>
                </div>
            )}
        </AdminLayout>
    );
}

const inputCls = 'w-full bg-[#0e1518] border border-[#2a343c] rounded-[10px] px-3 py-2 text-[13px] text-[#f9f8ff] outline-none focus:border-[#f5c518]';

function Field({ label, children }) {
    return (
        <label className="flex flex-col gap-1">
            <span className="text-[11px] text-[#959ca3] font-medium">{label}</span>
            {children}
        </label>
    );
}
