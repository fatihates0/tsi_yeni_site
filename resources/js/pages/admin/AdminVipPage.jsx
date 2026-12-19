import React, { useEffect, useState } from 'react';
import { Crown, Plus, Pencil, Trash2, Power, BarChart3, History, ShieldAlert, X, Check } from 'lucide-react';
import AdminLayout from './AdminLayout';
import { api } from '../../lib/api';
import { useApp } from '../../context/AppContext';

const CHANNEL_OPTIONS = ['2.0', '5.1', '7.1'];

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
    description: '',
    pricing_options: { ...EMPTY_PRICING_OPTIONS },
    currency: 'TRY',
    duration_days: 30,
    is_lifetime: false,
    billing_cycle_mode: 'anniversary',
    allow_rollover: false,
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
    monthly_download_limit: '',
    monthly_zip_limit: '',
    daily_zip_download_limit: '',
    monthly_zip_download_limit: '',
    concurrent_convert_limit: '',
    max_file_size_mb: '',
    min_bitrate_kbps: '',
    max_bitrate_kbps: '',
    allowed_channels: [],
    is_popular: false,
    is_active: true,
    sort_order: 0,
    audio_codec_ids: [],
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
    const [tab, setTab] = useState('plans'); // plans | overview | history | logs
    const [plans, setPlans] = useState([]);
    const [codecs, setCodecs] = useState([]);
    const [overview, setOverview] = useState(null);
    const [history, setHistory] = useState([]);
    const [logs, setLogs] = useState([]);
    const [modalOpen, setModalOpen] = useState(false);
    const [editingId, setEditingId] = useState(null);
    const [form, setForm] = useState(EMPTY_PLAN);
    const [saving, setSaving] = useState(false);
    const [codecFilter, setCodecFilter] = useState('');
    const [slugTouched, setSlugTouched] = useState(false);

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

    const loadAll = async () => {
        try {
            const [pRes, cRes, oRes, hRes, lRes] = await Promise.all([
                api.get('/admin/vip-plans'),
                api.get('/admin/vip/codecs'),
                api.get('/admin/vip/overview'),
                api.get('/admin/vip/history'),
                api.get('/admin/vip/access-logs'),
            ]);
            setPlans(pRes.data || []);
            setCodecs(cRes.data || []);
            setOverview(oRes);
            setHistory(hRes.data || []);
            setLogs(lRes.data || []);
        } catch (err) {
            notify(err.message, 'error');
        }
    };

    useEffect(() => {
        loadAll();
    }, []);

    const openCreate = () => {
        setEditingId(null);
        setForm({ ...EMPTY_PLAN, pricing_options: { ...EMPTY_PRICING_OPTIONS } });
        setSlugTouched(false);
        setCodecFilter('');
        setModalOpen(true);
    };

    const openEdit = (plan) => {
        setEditingId(plan.id);
        setSlugTouched(false);
        const resolvedPricing = resolvePlanPricingOptions(plan);
        setForm({
            name: plan.name || '',
            slug: plan.slug || '',
            badge: plan.badge || '',
            description: plan.description || '',
            pricing_options: resolvedPricing,
            currency: plan.currency || 'TRY',
            duration_days: plan.is_lifetime ? '' : (plan.duration_days ?? ''),
            is_lifetime: !!plan.is_lifetime,
            billing_cycle_mode: plan.billing_cycle_mode || 'anniversary',
            allow_rollover: !!plan.allow_rollover,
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
            monthly_download_limit: plan.monthly_download_limit ?? '',
            monthly_zip_limit: plan.monthly_zip_limit ?? '',
            daily_zip_download_limit: plan.daily_zip_download_limit ?? '',
            monthly_zip_download_limit: plan.monthly_zip_download_limit ?? '',
            concurrent_convert_limit: plan.concurrent_convert_limit ?? '',
            max_file_size_mb: plan.max_file_size_mb ?? '',
            min_bitrate_kbps: plan.min_bitrate_kbps ?? '',
            max_bitrate_kbps: plan.max_bitrate_kbps ?? '',
            allowed_channels: Array.isArray(plan.allowed_channels) ? plan.allowed_channels : [],
            is_popular: !!plan.is_popular,
            is_active: plan.is_active !== false,
            sort_order: plan.sort_order ?? 0,
            audio_codec_ids: (plan.audio_codecs || []).map((c) => c.id),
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

            const payload = {
                name: form.name.trim(),
                slug: form.slug.trim() || undefined,
                badge: form.badge.trim() || null,
                description: form.description.trim(),
                pricing_options: pricingOptionsPayload,
                currency: form.currency || 'TRY',
                duration_days: onlyLifetime ? null : (nullIfEmpty(form.duration_days) ?? 30),
                is_lifetime: onlyLifetime,
                billing_cycle_mode: form.billing_cycle_mode,
                allow_rollover: !!form.allow_rollover,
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
                monthly_download_limit: nullIfEmpty(form.monthly_download_limit),
                monthly_zip_limit: nullIfEmpty(form.monthly_zip_limit),
                daily_zip_download_limit: nullIfEmpty(form.daily_zip_download_limit),
                monthly_zip_download_limit: nullIfEmpty(form.monthly_zip_download_limit),
                concurrent_convert_limit: nullIfEmpty(form.concurrent_convert_limit),
                max_file_size_mb: nullIfEmpty(form.max_file_size_mb),
                min_bitrate_kbps: nullIfEmpty(form.min_bitrate_kbps),
                max_bitrate_kbps: nullIfEmpty(form.max_bitrate_kbps),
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

    const toggleCodec = (id) => {
        setForm((prev) => ({
            ...prev,
            audio_codec_ids: prev.audio_codec_ids.includes(id)
                ? prev.audio_codec_ids.filter((x) => x !== id)
                : [...prev.audio_codec_ids, id],
        }));
    };

    const toggleChannel = (ch) => {
        setForm((prev) => ({
            ...prev,
            allowed_channels: prev.allowed_channels.includes(ch)
                ? prev.allowed_channels.filter((x) => x !== ch)
                : [...prev.allowed_channels, ch],
        }));
    };

    const filteredCodecs = codecs.filter((c) =>
        c.name.toLowerCase().includes(codecFilter.trim().toLowerCase())
    );

    const previewFeatures = (() => {
        const items = [];
        if (form.pricing_options?.lifetime !== null && form.pricing_options?.lifetime !== undefined) {
            items.push('Süresiz (Lifetime) üyelik seçeneği');
        }
        const hasConvertAccess = form.monthly_convert_limit === '' || Number(form.monthly_convert_limit) > 0;
        if (form.monthly_convert_limit === '') {
            items.push('Sınırsız aylık ses dönüştürme');
        } else if (Number(form.monthly_convert_limit) > 0) {
            items.push(`Aylık ${form.monthly_convert_limit} ses dönüştürme hakkı`);
        }
        if (hasConvertAccess && form.daily_convert_limit !== '' && Number(form.daily_convert_limit) > 0) {
            items.push(`Günlük maks. ${form.daily_convert_limit} dönüştürme`);
        }
        if (hasConvertAccess && form.weekly_convert_limit !== '' && Number(form.weekly_convert_limit) > 0) {
            items.push(`Haftalık maks. ${form.weekly_convert_limit} dönüştürme`);
        }
        if (form.monthly_request_limit === '') {
            items.push('Sınırsız aylık ses talebi');
        } else if (Number(form.monthly_request_limit) > 0) {
            items.push(`Aylık ${form.monthly_request_limit} ses talebi hakkı`);
        }
        if (form.monthly_download_limit !== '' && Number(form.monthly_download_limit) > 0) {
            items.push(`Aylık ${form.monthly_download_limit} ses indirme hakkı`);
        }
        if (form.monthly_zip_limit === '') {
            items.push('Sınırsız aylık sezon ZIP paketi');
        } else if (Number(form.monthly_zip_limit) > 0) {
            items.push(`Aylık ${form.monthly_zip_limit} sezon ZIP paketi hakkı`);
        }
        if (form.monthly_zip_download_limit === '') {
            items.push('Sınırsız aylık sezon ZIP indirme');
        } else if (Number(form.monthly_zip_download_limit) > 0) {
            items.push(`Aylık ${form.monthly_zip_download_limit} sezon ZIP indirme hakkı`);
        }
        if (form.daily_zip_download_limit !== '' && Number(form.daily_zip_download_limit) > 0 && form.monthly_zip_download_limit !== '0') {
            items.push(`Günlük maks. ${form.daily_zip_download_limit} sezon ZIP indirme`);
        }
        if (hasConvertAccess && form.concurrent_convert_limit !== '' && Number(form.concurrent_convert_limit) > 0) {
            items.push(`Eşzamanlı ${form.concurrent_convert_limit} dönüştürme işlemi`);
        }
        if (hasConvertAccess) {
            items.push(form.queue_name === 'vip_convert' ? 'VIP öncelikli dönüştürme kuyruğu' : 'Standart dönüştürme kuyruğu');
        }
        if (form.max_file_size_mb !== '' && Number(form.max_file_size_mb) > 0) {
            items.push(`Maks. ${form.max_file_size_mb} MB dosya boyutu`);
        }
        if (form.min_bitrate_kbps !== '' && form.max_bitrate_kbps !== '') {
            items.push(`${form.min_bitrate_kbps}–${form.max_bitrate_kbps} kbps bitrate aralığı`);
        } else if (form.max_bitrate_kbps !== '') {
            items.push(`Maks. ${form.max_bitrate_kbps} kbps bitrate desteği`);
        } else if (form.min_bitrate_kbps !== '') {
            items.push(`Min. ${form.min_bitrate_kbps} kbps bitrate desteği`);
        }
        if (form.allowed_channels.length > 0) items.push(`İzinli kanallar: ${form.allowed_channels.join(', ')}`);
        if (form.all_codecs_allowed) {
            items.push('Tüm ses codec formatlarına tam erişim');
        } else if (form.audio_codec_ids.length > 0) {
            const names = codecs.filter((c) => form.audio_codec_ids.includes(c.id)).map((c) => c.name);
            const preview = names.slice(0, 5).join(', ');
            const extra = names.length > 5 ? ` +${names.length - 5} format` : '';
            items.push(`Codec erişimi: ${preview}${extra}`);
        }
        items.push(form.billing_cycle_mode === 'calendar' ? 'Takvim ayına göre aylık kota yenileme' : 'VIP başlangıç tarihine göre aylık yenileme');
        if (form.allow_rollover) items.push('Kullanılmayan aylık haklar sonraki aya devreder');
        return items;
    })();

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
                        { id: 'overview', label: 'Raporlar & Özet', icon: BarChart3 },
                        { id: 'history', label: `İşlem Geçmişi (${history.length})`, icon: History },
                        { id: 'logs', label: `Engellenen İşlemler (${logs.length})`, icon: ShieldAlert },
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

                {tab === 'plans' && (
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
                                        {p.badge && (
                                            <span className="bg-[#f5c518]/15 text-[#f5c518] text-[10px] font-bold px-2 py-0.5 rounded-[6px]">
                                                {p.badge}
                                            </span>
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
                                <div><span className="text-[#959ca3]">Aylık ZIP:</span> <strong className="text-[#f9f8ff]">{fmtLimit(p.monthly_zip_limit)}</strong></div>
                                <div><span className="text-[#959ca3]">ZIP İndirme:</span> <strong className="text-[#f9f8ff]">{fmtLimit(p.monthly_zip_download_limit)}</strong></div>
                                <div><span className="text-[#959ca3]">Eşzamanlı İş:</span> <strong className="text-[#f9f8ff]">{fmtLimit(p.concurrent_convert_limit)}</strong></div>
                                <div><span className="text-[#959ca3]">Maks. Boyut:</span> <strong className="text-[#f9f8ff]">{p.max_file_size_mb ? `${p.max_file_size_mb} MB` : 'Sınırsız'}</strong></div>
                                <div><span className="text-[#959ca3]">Kuyruk:</span> <strong className="text-[#f9f8ff]">{p.queue_name === 'vip_convert' ? 'VIP Öncelikli' : 'Standart'}</strong></div>
                                <div><span className="text-[#959ca3]">Döngü:</span> <strong className="text-[#f9f8ff]">{p.billing_cycle_mode === 'calendar' ? 'Takvim Ayı' : 'Başlangıç'}</strong></div>
                                <div><span className="text-[#959ca3]">Kullanıcı:</span> <strong className="text-[#f5c518]">{p.users_count ?? 0}</strong></div>
                                <div><span className="text-[#959ca3]">Devir:</span> <strong className="text-[#f9f8ff]">{p.allow_rollover ? 'Açık' : 'Kapalı'}</strong></div>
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

                            <div className="flex items-center gap-2 pt-2 border-t border-[#2a343c]/60">
                                <button
                                    onClick={() => openEdit(p)}
                                    className="flex-1 flex items-center justify-center gap-1.5 bg-[#1f2830] hover:bg-[#2a343c] text-[#f9f8ff] text-[12px] font-semibold py-2 rounded-[10px] cursor-pointer"
                                >
                                    <Pencil className="size-3.5" /> Düzenle
                                </button>
                                <button
                                    onClick={() => toggleActive(p)}
                                    className="flex items-center justify-center bg-[#1f2830] hover:bg-[#2a343c] text-[#f5c518] p-2 rounded-[10px] cursor-pointer"
                                    title={p.is_active ? 'Pasife Al' : 'Aktif Et'}
                                >
                                    <Power className="size-4" />
                                </button>
                                <button
                                    type="button"
                                    onClick={() => openDeleteDialog(p)}
                                    className="inline-flex items-center justify-center gap-1.5 bg-[#1f2830] hover:bg-red-500/20 text-red-400 px-3 py-2 rounded-[10px] text-[12px] font-semibold cursor-pointer"
                                    title="Sil"
                                >
                                    <Trash2 className="size-3.5" /> Sil
                                </button>
                            </div>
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

            {/* Plan Create / Edit Modal */}
            {modalOpen && (
                <div className="fixed inset-0 z-50 bg-black/75 flex items-center justify-center p-4 overflow-y-auto">
                    <form
                        onSubmit={handleSave}
                        className="bg-[#161e24] border border-[#2a343c] rounded-[22px] w-full max-w-4xl max-h-[90vh] overflow-y-auto p-6 flex flex-col gap-5"
                    >
                        <div className="flex items-center justify-between">
                            <h2 className="font-bold text-[20px]">
                                {editingId ? 'VIP Paketini Düzenle' : 'Yeni VIP Paketi Oluştur'}
                            </h2>
                            <button type="button" onClick={() => setModalOpen(false)} className="text-[#959ca3] hover:text-white cursor-pointer">
                                <X className="size-5" />
                            </button>
                        </div>

                        <div className="grid grid-cols-1 md:grid-cols-3 gap-3 text-[13px]">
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
                                                    onChange={(e) =>
                                                        setForm((prev) => ({
                                                            ...prev,
                                                            pricing_options: {
                                                                ...prev.pricing_options,
                                                                [opt.key]: e.target.checked ? (prev.pricing_options?.[opt.key] ?? '0') : null,
                                                            },
                                                        }))
                                                    }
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

                        <Field label="Açıklama">
                            <textarea rows={2} value={form.description} onChange={(e) => setForm({ ...form, description: e.target.value })} className={inputCls} />
                        </Field>

                        <div className="flex flex-wrap gap-5 text-[13px]">
                            <label className="flex items-center gap-2 cursor-pointer">
                                <input type="checkbox" checked={form.is_active} onChange={(e) => setForm({ ...form, is_active: e.target.checked })} /> Aktif
                            </label>
                            <label className="flex items-center gap-2 cursor-pointer">
                                <input type="checkbox" checked={form.is_popular} onChange={(e) => setForm({ ...form, is_popular: e.target.checked })} /> Popüler olarak vurgula
                            </label>
                            <label className="flex items-center gap-2 cursor-pointer">
                                <input type="checkbox" checked={form.allow_rollover} onChange={(e) => setForm({ ...form, allow_rollover: e.target.checked })} /> Kullanılmayan hakları devret
                            </label>
                        </div>

                        {/* Limits */}
                        <div className="border-t border-[#2a343c] pt-4">
                            <h3 className="font-bold text-[14px] text-[#f5c518] mb-3">Kullanım Limitleri (Boş bırakılırsa sınırsız)</h3>
                            <div className="grid grid-cols-2 md:grid-cols-4 gap-3 text-[12px]">
                                <Field label="Günlük Dönüştürme"><input type="number" min="0" value={form.daily_convert_limit} onChange={(e) => setForm({ ...form, daily_convert_limit: e.target.value })} className={inputCls} placeholder="Sınırsız" /></Field>
                                <Field label="Haftalık Dönüştürme"><input type="number" min="0" value={form.weekly_convert_limit} onChange={(e) => setForm({ ...form, weekly_convert_limit: e.target.value })} className={inputCls} placeholder="Sınırsız" /></Field>
                                <Field label="Aylık Dönüştürme"><input type="number" min="0" value={form.monthly_convert_limit} onChange={(e) => setForm({ ...form, monthly_convert_limit: e.target.value })} className={inputCls} placeholder="Sınırsız" /></Field>
                                <Field label="Eşzamanlı İş"><input type="number" min="1" value={form.concurrent_convert_limit} onChange={(e) => setForm({ ...form, concurrent_convert_limit: e.target.value })} className={inputCls} placeholder="Sınırsız" /></Field>
                                <Field label="Günlük Talep"><input type="number" min="0" value={form.daily_request_limit} onChange={(e) => setForm({ ...form, daily_request_limit: e.target.value })} className={inputCls} placeholder="Sınırsız" /></Field>
                                <Field label="Haftalık Talep"><input type="number" min="0" value={form.weekly_request_limit} onChange={(e) => setForm({ ...form, weekly_request_limit: e.target.value })} className={inputCls} placeholder="Sınırsız" /></Field>
                                <Field label="Aylık Talep"><input type="number" min="0" value={form.monthly_request_limit} onChange={(e) => setForm({ ...form, monthly_request_limit: e.target.value })} className={inputCls} placeholder="Sınırsız" /></Field>
                                <Field label="Maks. Boyut (MB)"><input type="number" min="1" value={form.max_file_size_mb} onChange={(e) => setForm({ ...form, max_file_size_mb: e.target.value })} className={inputCls} placeholder="Sınırsız" /></Field>
                                <Field label="Günlük İndirme"><input type="number" min="0" value={form.daily_download_limit} onChange={(e) => setForm({ ...form, daily_download_limit: e.target.value })} className={inputCls} placeholder="Sınırsız" /></Field>
                                <Field label="Aylık İndirme"><input type="number" min="0" value={form.monthly_download_limit} onChange={(e) => setForm({ ...form, monthly_download_limit: e.target.value })} className={inputCls} placeholder="Sınırsız" /></Field>
                                <Field label="Aylık Sezon ZIP"><input type="number" min="0" value={form.monthly_zip_limit} onChange={(e) => setForm({ ...form, monthly_zip_limit: e.target.value })} className={inputCls} placeholder="Sınırsız" /></Field>
                                <Field label="Günlük ZIP İndirme"><input type="number" min="0" value={form.daily_zip_download_limit} onChange={(e) => setForm({ ...form, daily_zip_download_limit: e.target.value })} className={inputCls} placeholder="Sınırsız (0=Kapalı)" /></Field>
                                <Field label="Aylık ZIP İndirme"><input type="number" min="0" value={form.monthly_zip_download_limit} onChange={(e) => setForm({ ...form, monthly_zip_download_limit: e.target.value })} className={inputCls} placeholder="Sınırsız (0=Kapalı)" /></Field>
                                <Field label="Min. Bitrate (kbps)"><input type="number" min="16" value={form.min_bitrate_kbps} onChange={(e) => setForm({ ...form, min_bitrate_kbps: e.target.value })} className={inputCls} placeholder="Yok" /></Field>
                                <Field label="Maks. Bitrate (kbps)"><input type="number" min="16" value={form.max_bitrate_kbps} onChange={(e) => setForm({ ...form, max_bitrate_kbps: e.target.value })} className={inputCls} placeholder="Yok" /></Field>
                            </div>

                            <div className="mt-3 flex flex-wrap items-center gap-3 text-[12px]">
                                <span className="text-[#959ca3]">İzinli Kanallar (boş = hepsi):</span>
                                {CHANNEL_OPTIONS.map((ch) => (
                                    <button
                                        key={ch}
                                        type="button"
                                        onClick={() => toggleChannel(ch)}
                                        className={`px-3 py-1 rounded-[8px] font-semibold cursor-pointer border ${
                                            form.allowed_channels.includes(ch)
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
                                <h3 className="font-bold text-[14px] text-[#f5c518]">İzin Verilen Ses Codec Formatları</h3>
                                <label className="flex items-center gap-2 text-[13px] cursor-pointer">
                                    <input
                                        type="checkbox"
                                        checked={form.all_codecs_allowed}
                                        onChange={(e) => setForm({ ...form, all_codecs_allowed: e.target.checked })}
                                    />
                                    Tüm codeclere izin ver (sonradan eklenenler dahil)
                                </label>
                            </div>

                            {!form.all_codecs_allowed && (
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
                                            onClick={() => setForm({ ...form, audio_codec_ids: codecs.map((c) => c.id) })}
                                            className="px-3 py-2 bg-[#1f2830] rounded-[10px] text-[12px] whitespace-nowrap cursor-pointer"
                                        >
                                            Tümünü Seç
                                        </button>
                                        <button
                                            type="button"
                                            onClick={() => setForm({ ...form, audio_codec_ids: [] })}
                                            className="px-3 py-2 bg-[#1f2830] rounded-[10px] text-[12px] whitespace-nowrap cursor-pointer"
                                        >
                                            Temizle
                                        </button>
                                    </div>
                                    <div className="grid grid-cols-2 sm:grid-cols-3 md:grid-cols-4 gap-2 max-h-56 overflow-y-auto bg-[#0e1518]/60 p-3 rounded-[12px] border border-[#2a343c]">
                                        {filteredCodecs.map((c) => {
                                            const selected = form.audio_codec_ids.includes(c.id);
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

                        <div className="border-t border-[#2a343c] pt-4 flex flex-col gap-2">
                            <div className="flex items-center justify-between">
                                <h3 className="font-bold text-[13px] text-[#f5c518]">Vitrin Özellikleri (Otomatik Önizleme)</h3>
                                <span className="text-[11px] text-[#959ca3]">Limit ve codec ayarlarından canlı üretilir</span>
                            </div>
                            <div className="grid grid-cols-1 sm:grid-cols-2 gap-1.5 bg-[#0e1518]/60 border border-[#2a343c] rounded-[12px] p-3 text-[12px] text-[#f9f8ff]">
                                {previewFeatures.map((feat, i) => (
                                    <div key={i} className="flex items-center gap-2">
                                        <Check className="size-3.5 text-[#f5c518] shrink-0" />
                                        <span>{feat}</span>
                                    </div>
                                ))}
                            </div>
                        </div>

                        <div className="flex justify-end gap-3 pt-2 border-t border-[#2a343c]">
                            <button type="button" onClick={() => setModalOpen(false)} className="px-5 py-2.5 rounded-[12px] bg-[#1f2830] text-[13px] cursor-pointer">
                                Vazgeç
                            </button>
                            <button type="submit" disabled={saving} className="px-6 py-2.5 rounded-[12px] bg-[#f5c518] text-[#0e1518] font-bold text-[13px] cursor-pointer disabled:opacity-60">
                                {saving ? 'Kaydediliyor...' : 'Kaydet'}
                            </button>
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
