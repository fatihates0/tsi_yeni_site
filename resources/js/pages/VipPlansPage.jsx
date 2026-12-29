import React, { useEffect, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { api } from '../lib/api';
import { useApp } from '../context/AppContext';

const PRICING_CYCLE_OPTIONS = [
    { key: '1', shortLabel: '1 Ay', periodLabel: '/ ay', billingLabel: '1 Aylık' },
    { key: '3', shortLabel: '3 Ay', periodLabel: '/ 3 ay', billingLabel: '3 Aylık' },
    { key: '6', shortLabel: '6 Ay', periodLabel: '/ 6 ay', billingLabel: '6 Aylık' },
    { key: '12', shortLabel: '12 Ay', periodLabel: '/ yıl', billingLabel: '12 Aylık' },
    { key: 'lifetime', shortLabel: 'Süresiz', periodLabel: '/ süresiz', billingLabel: 'Lifetime (Süresiz)' },
];

const getPlanPricingList = (plan) => {
    const raw = plan?.pricing_options && typeof plan.pricing_options === 'object' ? plan.pricing_options : null;
    if (raw) {
        return PRICING_CYCLE_OPTIONS
            .filter((opt) => raw[opt.key] !== null && raw[opt.key] !== undefined)
            .map((opt) => ({ ...opt, price: Number(raw[opt.key]) }));
    }
    const fallback = [];
    if (plan?.monthly_price !== null && plan?.monthly_price !== undefined) {
        fallback.push({ ...PRICING_CYCLE_OPTIONS[0], price: Number(plan.monthly_price) });
    }
    if (plan?.yearly_price !== null && plan?.yearly_price !== undefined && Number(plan.yearly_price) > 0) {
        fallback.push({ ...PRICING_CYCLE_OPTIONS[3], price: Number(plan.yearly_price) });
    }
    if (plan?.is_lifetime) {
        fallback.push({ ...PRICING_CYCLE_OPTIONS[4], price: Number(plan.yearly_price ?? 0) });
    }
    return fallback;
};

const getEffectivePlanConfig = (plan, cycleKey) => {
    const ov = plan?.cycle_overrides && typeof plan.cycle_overrides === 'object' ? (plan.cycle_overrides[cycleKey] || {}) : {};
    const pick = (key) => (Object.prototype.hasOwnProperty.call(ov, key) ? ov[key] : plan?.[key]);

    return {
        daily_download_limit: pick('daily_download_limit'),
        weekly_download_limit: pick('weekly_download_limit'),
        monthly_download_limit: pick('monthly_download_limit'),
        daily_convert_limit: pick('daily_convert_limit'),
        weekly_convert_limit: pick('weekly_convert_limit'),
        monthly_convert_limit: pick('monthly_convert_limit'),
        daily_request_limit: pick('daily_request_limit'),
        weekly_request_limit: pick('weekly_request_limit'),
        monthly_request_limit: pick('monthly_request_limit'),
        daily_zip_download_limit: pick('daily_zip_download_limit'),
        weekly_zip_download_limit: pick('weekly_zip_download_limit'),
        monthly_zip_download_limit: pick('monthly_zip_download_limit'),
        concurrent_convert_limit: pick('concurrent_convert_limit'),
        queue_name: pick('queue_name') || 'convert',
        all_codecs_allowed: Boolean(pick('all_codecs_allowed')),
        allowed_channels: pick('allowed_channels'),
    };
};

const formatQuotaCell = ({ daily, weekly, monthly }) => {
    const active = [
        { val: daily, label: 'Günlük' },
        { val: weekly, label: 'Haftalık' },
        { val: monthly, label: 'Aylık' },
    ].find((p) => p.val !== null && p.val !== undefined);

    if (!active) {
        return { text: 'Sınırsız', tone: 'unlimited' };
    }
    if (Number(active.val) === 0) {
        return { text: 'Kapalı', tone: 'off' };
    }
    return { text: `${active.label} ${active.val}`, tone: 'limited' };
};

export default function VipPlansPage() {
    const navigate = useNavigate();
    const { user, notify } = useApp();
    const [plans, setPlans] = useState([]);
    const [selectedCycles, setSelectedCycles] = useState({});
    const [selectedPayments, setSelectedPayments] = useState({});
    const [vipSummary, setVipSummary] = useState(null);
    const [loadingSlug, setLoadingSlug] = useState(null);
    const [confirmPlan, setConfirmPlan] = useState(null);
    const [mobileCompareKey, setMobileCompareKey] = useState(null);

    const getPlanPricing = (plan) => {
        const list = getPlanPricingList(plan);
        const chosenKey = selectedCycles[plan.id];
        const chosen = list.find((o) => o.key === chosenKey) || list[0];
        if (chosen) {
            return chosen;
        }
        return { key: '1', shortLabel: '1 Ay', price: plan.monthly_price ?? 0, periodLabel: '/ ay', billingLabel: '1 Aylık' };
    };

    useEffect(() => {
        api.get('/vip-plans').then((res) => {
            const loaded = res.data || [];
            setPlans(loaded);
            const defaults = {};
            for (const p of loaded) {
                const list = getPlanPricingList(p);
                if (list.length > 0) {
                    defaults[p.id] = list[0].key;
                }
            }
            setSelectedCycles(defaults);
        });
    }, []);

    useEffect(() => {
        if (!user) {
            setVipSummary(null);
            return;
        }
        api.get('/profile').then((res) => setVipSummary(res.vip_summary || null)).catch(() => { });
    }, [user?.id]);

    const handleSelectClick = (plan) => {
        if (!user) {
            notify('VIP üyelik talebi oluşturmak için lütfen giriş yapın.', 'error');
            navigate('/login');
            return;
        }
        setConfirmPlan(plan);
    };

    const handleSubscribe = async (plan) => {
        if (!plan) return;
        if (!user) {
            notify('VIP üyelik talebi oluşturmak için lütfen giriş yapın.', 'error');
            navigate('/login');
            return;
        }
        const { key: cycleKey, price, periodLabel, billingLabel } = getPlanPricing(plan);
        const cardInstallments = Array.isArray(plan.installment_options)
            ? plan.installment_options.filter((opt) => !opt.cycle || opt.cycle === cycleKey)
            : [];
        const payChoice = selectedPayments[plan.id] || 'cash';
        const chosenInst = payChoice.startsWith('inst-')
            ? cardInstallments[Number(payChoice.replace('inst-', ''))] || null
            : null;
        const paymentLine = chosenInst
            ? `Ödeme Şekli: Taksitli (Aylık ₺${chosenInst.monthly_amount} × ${chosenInst.installment_count} Taksit = ₺${Number(chosenInst.monthly_amount) * Number(chosenInst.installment_count)})`
            : `Ödeme Şekli: Peşin (₺${price})`;

        setLoadingSlug(plan.slug);
        try {
            const res = await api.post('/support', {
                title: `VIP Üyelik Talebi: ${plan.name} (${chosenInst ? `₺${chosenInst.monthly_amount} × ${chosenInst.installment_count} Taksit` : `₺${price} ${periodLabel}`})`,
                description: `Merhaba, "${plan.name}" paketine geçmek istiyorum.\n\nPaket: ${plan.name}\nDönem: ${billingLabel}\n${paymentLine}\n\nÖdeme bilgilerini paylaşabilir misiniz?`,
                vip_plan_id: plan.id,
                vip_billing_cycle: cycleKey,
                vip_payment_type: chosenInst ? 'installment' : 'cash',
                ...(chosenInst
                    ? {
                          vip_installment_count: Number(chosenInst.installment_count),
                          vip_installment_monthly_amount: Number(chosenInst.monthly_amount),
                      }
                    : {}),
            });
            notify('VIP üyelik talebiniz destek kaydı olarak oluşturuldu.');
            setConfirmPlan(null);
            if (res.data?.uuid) {
                navigate(`/support/${res.data.uuid}`);
            } else {
                navigate('/support');
            }
        } catch (err) {
            notify(err.message, 'error');
        } finally {
            setLoadingSlug(null);
        }
    };

    return (
        <div className="flex flex-col gap-[24px] w-full">
            {/* Current VIP Membership Summary (Logged-in users) */}
            {vipSummary && (() => {
                const isAdmin = vipSummary.status === 'admin';
                const formatDate = (iso) =>
                    iso
                        ? new Date(iso).toLocaleDateString('tr-TR', { day: 'numeric', month: 'long', year: 'numeric' })
                        : null;
                const startsAtLabel = formatDate(vipSummary.starts_at) || '—';
                const expiresAtLabel = isAdmin || vipSummary.is_lifetime || (!vipSummary.expires_at && !vipSummary.plan)
                    ? 'Süresiz'
                    : (formatDate(vipSummary.expires_at) || '—');

                return (
                    <div className="grid grid-cols-1 sm:grid-cols-3 gap-[14px]">
                        <div className="bg-[#161e24] border border-[#2a343c] rounded-[16px] p-[16px]">
                            <div className="text-[11px] text-[#959ca3]">Mevcut Paket</div>
                            <div className="font-bold text-[18px] text-[#f5c518] mt-1">
                                {isAdmin ? 'Yönetici (Admin)' : (vipSummary.plan?.name || 'Standart Üye')}
                            </div>
                            <div className="text-[11px] text-[#959ca3] mt-0.5">
                                {isAdmin
                                    ? 'Tam Yetkili (Sınırsız)'
                                    : vipSummary.is_lifetime
                                        ? 'Süresiz (Lifetime)'
                                        : vipSummary.plan
                                            ? 'Aktif VIP Üyelik'
                                            : 'Ücretsiz Standart Üyelik'}
                            </div>
                        </div>
                        <div className="bg-[#161e24] border border-[#2a343c] rounded-[16px] p-[16px]">
                            <div className="text-[11px] text-[#959ca3]">Başlangıç Tarihi</div>
                            <div className="font-bold text-[18px] text-[#f9f8ff] mt-1">
                                {startsAtLabel}
                            </div>
                            <div className="text-[11px] text-[#959ca3] mt-0.5">
                                {vipSummary.starts_at ? 'Paketin tanımlandığı tarih' : 'Standart hesap'}
                            </div>
                        </div>
                        <div className="bg-[#161e24] border border-[#2a343c] rounded-[16px] p-[16px]">
                            <div className="text-[11px] text-[#959ca3]">Bitiş Tarihi</div>
                            <div className={`font-bold text-[18px] mt-1 ${expiresAtLabel === 'Süresiz' ? 'text-emerald-400' : 'text-[#f9f8ff]'}`}>
                                {expiresAtLabel}
                            </div>
                            <div className="text-[11px] text-[#959ca3] mt-0.5">
                                {vipSummary.expires_at && !isAdmin && !vipSummary.is_lifetime
                                    ? `Kalan: ${vipSummary.days_remaining} gün`
                                    : 'Süre sınırı yok'}
                            </div>
                        </div>
                    </div>
                );
            })()}

            {/* VIP Pricing Cards */}
            <div
                className={`grid grid-cols-1 md:grid-cols-2 ${plans.length >= 4 ? 'xl:grid-cols-4' : plans.length === 3 ? 'lg:grid-cols-3' : 'lg:grid-cols-2'
                    } gap-[16px] w-full`}
            >
                {plans.map((plan) => {
                    const pricingList = getPlanPricingList(plan);
                    const activePricing = getPlanPricing(plan);
                    const { price, periodLabel } = activePricing;
                    const isCurrent = Boolean(
                        vipSummary?.plan?.id === plan.id &&
                        !['expired', 'revoked'].includes(vipSummary?.status)
                    );

                    const cardInstallments = Array.isArray(plan.installment_options)
                        ? plan.installment_options.filter((opt) => !opt.cycle || opt.cycle === activePricing.key)
                        : [];

                    return (
                        <div
                            key={plan.id}
                            className={`flex flex-col gap-[18px] p-[24px] rounded-[22px] border ${plan.is_popular
                                ? 'bg-[#182229] border-2 border-[#f5c518]'
                                : 'bg-[#161e24] border-[#2a343c]'
                                }`}
                        >
                            <div className="flex items-center justify-between gap-2">
                                <h2 className="font-bold text-[#f9f8ff] text-[20px]">{plan.name}</h2>
                                {plan.badge && (
                                    <span
                                        className={`px-[10px] py-[4px] rounded-[8px] font-bold text-[10px] ${plan.is_popular
                                            ? 'bg-[#f5c518] text-[#0e1518]'
                                            : 'bg-[#263038] text-[#f9f8ff]'
                                            }`}
                                    >
                                        {plan.badge}
                                    </span>
                                )}
                            </div>

                            {pricingList.length > 1 && (
                                <div className="flex flex-wrap gap-1.5 bg-[#0e1518] border border-[#2a343c] p-1 rounded-[12px]">
                                    {pricingList.map((opt) => {
                                        const active = opt.key === activePricing.key;

                                        return (
                                            <button
                                                key={opt.key}
                                                type="button"
                                                onClick={() => setSelectedCycles((prev) => ({ ...prev, [plan.id]: opt.key }))}
                                                className={`flex-1 min-w-[54px] px-2.5 py-1.5 rounded-[9px] text-[12px] font-semibold transition-colors cursor-pointer ${active
                                                    ? 'bg-[#f5c518] text-[#0e1518]'
                                                    : 'text-[#959ca3] hover:text-[#f9f8ff]'
                                                    }`}
                                            >
                                                {opt.shortLabel}
                                            </button>
                                        );
                                    })}
                                </div>
                            )}

                            <div className="flex items-end gap-[6px]">
                                <span
                                    className={`font-bold text-[36px] leading-none ${plan.is_popular ? 'text-[#f5c518]' : 'text-[#f9f8ff]'
                                        }`}
                                >
                                    ₺{price}
                                </span>
                                <span className="font-medium text-[#959ca3] text-[14px]">
                                    {periodLabel}
                                </span>
                            </div>

                            <p className="text-[#959ca3] text-[13px] min-h-[38px]">{plan.description}</p>

                            {cardInstallments.length > 0 && (() => {
                                const payChoice = selectedPayments[plan.id] || 'cash';
                                const activeInst = payChoice.startsWith('inst-')
                                    ? cardInstallments[Number(payChoice.replace('inst-', ''))] || null
                                    : null;

                                return (
                                    <div className="flex flex-col gap-2 bg-[#0e1518] border border-[#f5c518]/30 rounded-[12px] p-2.5">
                                        <div className="text-[10px] font-bold uppercase tracking-wider text-[#f5c518] px-0.5">
                                            Ödeme Seçenekleri
                                        </div>
                                        <div className="flex flex-wrap gap-1.5">
                                            <button
                                                type="button"
                                                onClick={() => setSelectedPayments((prev) => ({ ...prev, [plan.id]: 'cash' }))}
                                                className={`flex-1 min-w-[90px] px-2.5 py-1.5 rounded-[8px] text-[11px] font-semibold border transition-colors cursor-pointer ${payChoice === 'cash'
                                                        ? 'bg-[#f5c518] text-[#0e1518] border-[#f5c518]'
                                                        : 'bg-[#161e24] text-[#f9f8ff] border-[#2a343c] hover:border-[#f5c518]/50'
                                                    }`}
                                            >
                                                Peşin · ₺{price}
                                            </button>
                                            {cardInstallments.map((inst, idx) => {
                                                const key = `inst-${idx}`;
                                                const active = payChoice === key;
                                                return (
                                                    <button
                                                        key={key}
                                                        type="button"
                                                        onClick={() => setSelectedPayments((prev) => ({ ...prev, [plan.id]: key }))}
                                                        className={`flex-1 min-w-[110px] px-2.5 py-1.5 rounded-[8px] text-[11px] font-semibold border transition-colors cursor-pointer ${active
                                                                ? 'bg-[#f5c518] text-[#0e1518] border-[#f5c518]'
                                                                : 'bg-[#161e24] text-[#f9f8ff] border-[#2a343c] hover:border-[#f5c518]/50'
                                                            }`}
                                                    >
                                                        Taksit · ₺{inst.monthly_amount} × {inst.installment_count}
                                                    </button>
                                                );
                                            })}
                                        </div>
                                        {activeInst && (
                                            <div className="text-[11px] text-[#f9f8ff] px-0.5 leading-snug">
                                                Aylık <strong className="text-[#f5c518]">₺{activeInst.monthly_amount}</strong> × {activeInst.installment_count} Taksit
                                                <span className="text-[#959ca3]"> (Toplam ₺{Number(activeInst.monthly_amount) * Number(activeInst.installment_count)})</span>
                                                {activeInst.note && (
                                                    <div className="text-[#f5c518]/90 mt-0.5">{activeInst.note}</div>
                                                )}
                                            </div>
                                        )}
                                    </div>
                                );
                            })()}

                            <button
                                disabled={isCurrent || loadingSlug === plan.slug}
                                onClick={() => handleSelectClick(plan)}
                                className={`mt-auto w-full py-[12px] rounded-[12px] font-bold text-[13px] transition-all ${isCurrent
                                    ? 'bg-[#1f2830] text-[#959ca3] cursor-default'
                                    : plan.is_popular
                                        ? 'bg-[#f5c518] text-[#0e1518] hover:brightness-105 cursor-pointer'
                                        : 'bg-[#f9f8ff] text-[#0e1518] hover:bg-[#f5c518] cursor-pointer'
                                    }`}
                            >
                                {loadingSlug === plan.slug
                                    ? 'İşleniyor...'
                                    : isCurrent
                                        ? 'Mevcut Plan'
                                        : 'Paketi Seç'}
                            </button>
                        </div>
                    );
                })}
            </div>

            {/* Feature Comparison Table */}
            {plans.length > 0 && (() => {
                const planGroups = plans.map((plan) => {
                    const list = getPlanPricingList(plan);
                    const cols = list.length > 0 ? list : [getPlanPricing(plan)];
                    return { plan, cols };
                });
                const comparisonColumns = planGroups.flatMap(({ plan, cols }) =>
                    cols.map((opt, idx) => ({
                        key: `${plan.id}-${opt.key}`,
                        plan,
                        opt,
                        isGroupStart: idx === 0,
                        isMultiCycle: cols.length > 1,
                    }))
                );

                const comparisonRows = [
                    {
                        label: 'Ses İndirme',
                        render: (cfg) => formatQuotaCell({
                            daily: cfg.daily_download_limit,
                            weekly: cfg.weekly_download_limit,
                            monthly: cfg.monthly_download_limit,
                        }),
                    },
                    {
                        label: 'Ses Dönüştürme',
                        render: (cfg) => formatQuotaCell({
                            daily: cfg.daily_convert_limit,
                            weekly: cfg.weekly_convert_limit,
                            monthly: cfg.monthly_convert_limit,
                        }),
                    },
                    {
                        label: 'Ses Talebi',
                        render: (cfg) => formatQuotaCell({
                            daily: cfg.daily_request_limit,
                            weekly: cfg.weekly_request_limit,
                            monthly: cfg.monthly_request_limit,
                        }),
                    },
                    {
                        label: 'ZIP Dosya İndirme',
                        render: (cfg) => formatQuotaCell({
                            daily: cfg.daily_zip_download_limit,
                            weekly: cfg.weekly_zip_download_limit,
                            monthly: cfg.monthly_zip_download_limit,
                        }),
                    },
                    {
                        label: 'Kuyruk Önceliği',
                        render: (cfg) => (
                            cfg.queue_name === 'vip_convert'
                                ? { text: 'VIP Öncelikli', tone: 'unlimited' }
                                : { text: 'Standart', tone: 'limited' }
                        ),
                    },
                    {
                        label: 'Ses Codec Erişimi',
                        render: (cfg, plan, cycleKey) => {
                            if (cfg.all_codecs_allowed) {
                                return { text: 'Tüm Formatlar', tone: 'unlimited' };
                            }
                            const names = Array.isArray(plan.cycle_codec_names?.[cycleKey])
                                ? plan.cycle_codec_names[cycleKey]
                                : (plan.audio_codecs || []).map((c) => c.name);
                            if (names.length === 0) {
                                return { text: 'Codec Seçilmedi', tone: 'off' };
                            }
                            const preview = names.slice(0, 3).join(', ');
                            const extra = names.length > 3 ? ` +${names.length - 3}` : '';
                            return { text: `${preview}${extra}`, tone: 'limited' };
                        },
                    },
                    {
                        label: 'İzinli Kanallar',
                        render: (cfg) => (
                            Array.isArray(cfg.allowed_channels) && cfg.allowed_channels.length > 0
                                ? { text: cfg.allowed_channels.join(', '), tone: 'limited' }
                                : { text: 'Tümü (2.0 / 5.1 / 7.1)', tone: 'unlimited' }
                        ),
                    },
                    {
                        label: 'Taksit Seçeneği',
                        render: (_cfg, plan, cycleKey) => {
                            const opts = Array.isArray(plan.installment_options)
                                ? plan.installment_options.filter((o) => !o.cycle || o.cycle === cycleKey)
                                : [];
                            if (opts.length === 0) {
                                return { text: 'Peşin', tone: 'limited' };
                            }
                            const notes = opts.map((o) => o.note?.trim()).filter(Boolean);
                            return {
                                text: `Peşin ya da ${opts.map((o) => `₺${o.monthly_amount} × ${o.installment_count} Ay`).join(' ya da ')}`,
                                subText: notes.length > 0 ? notes.join(' · ') : null,
                                tone: 'limited',
                            };
                        },
                    },
                ];

                const toneClass = (tone) =>
                    tone === 'unlimited'
                        ? 'text-emerald-400 font-semibold'
                        : tone === 'off'
                            ? 'text-red-400/90 font-semibold'
                            : 'text-[#f9f8ff]';

                const activeMobileCol =
                    comparisonColumns.find((c) => c.key === mobileCompareKey) || comparisonColumns[0];

                return (
                    <div className="bg-[#161e24] border border-[#2a343c] rounded-[22px] overflow-hidden">
                        <div className="px-[20px] sm:px-[24px] py-[18px] border-b border-[#2a343c] flex flex-wrap items-center justify-between gap-2">
                            <div>
                                <h2 className="font-bold text-[#f9f8ff] text-[16px]">Paket Karşılaştırma Tablosu</h2>
                                <p className="text-[12px] text-[#959ca3] mt-0.5">
                                    Tüm paket ve dönem seçeneklerinin limit ve yetkilerini karşılaştırın.
                                </p>
                            </div>
                        </div>

                        {/* Mobile Spec Switcher (< md) */}
                        {activeMobileCol && (() => {
                            const mCfg = getEffectivePlanConfig(activeMobileCol.plan, activeMobileCol.opt.key);
                            return (
                                <div className="md:hidden p-4 flex flex-col gap-3">
                                    <div className="flex gap-1.5 overflow-x-auto pb-1">
                                        {comparisonColumns.map((col) => {
                                            const selected = col.key === activeMobileCol.key;
                                            return (
                                                <button
                                                    key={col.key}
                                                    type="button"
                                                    onClick={() => setMobileCompareKey(col.key)}
                                                    className={`shrink-0 px-3 py-2 rounded-[10px] border text-left transition-colors cursor-pointer ${selected
                                                        ? 'bg-[#f5c518] text-[#0e1518] border-[#f5c518]'
                                                        : 'bg-[#0e1518] text-[#f9f8ff] border-[#2a343c]'
                                                        }`}
                                                >
                                                    <div className="text-[11px] font-bold leading-tight">{col.plan.name}</div>
                                                    <div className={`text-[10px] font-semibold mt-0.5 ${selected ? 'text-[#0e1518]/80' : 'text-[#f5c518]'}`}>
                                                        {col.opt.shortLabel} · ₺{col.opt.price}
                                                    </div>
                                                </button>
                                            );
                                        })}
                                    </div>

                                    <div className="bg-[#0e1518]/70 border border-[#2a343c] rounded-[14px] overflow-hidden">
                                        <div className="px-4 py-3 border-b border-[#2a343c] flex items-center justify-between gap-2">
                                            <div>
                                                <div className="font-bold text-[14px] text-[#f9f8ff]">{activeMobileCol.plan.name}</div>
                                                <div className="text-[12px] font-semibold text-[#f5c518]">
                                                    ₺{activeMobileCol.opt.price} {activeMobileCol.opt.periodLabel}
                                                </div>
                                            </div>
                                            {activeMobileCol.plan.badge && (
                                                <span className="px-2.5 py-1 rounded-[7px] bg-[#263038] text-[#f9f8ff] font-bold text-[10px]">
                                                    {activeMobileCol.plan.badge}
                                                </span>
                                            )}
                                        </div>
                                        <div className="divide-y divide-[#2a343c]/60">
                                            {comparisonRows.map((row) => {
                                                const cell = row.render(mCfg, activeMobileCol.plan, activeMobileCol.opt.key);
                                                return (
                                                    <div key={row.label} className="px-4 py-2.5 flex items-center justify-between gap-3 text-[12.5px]">
                                                        <span className="text-[#959ca3] font-medium">{row.label}</span>
                                                        <div className={`text-right ${toneClass(cell.tone)}`}>
                                                            <div>{cell.text}</div>
                                                            {cell.subText && (
                                                                <div className="text-[11px] font-normal text-[#f5c518]/90 mt-0.5">{cell.subText}</div>
                                                            )}
                                                        </div>
                                                    </div>
                                                );
                                            })}
                                        </div>
                                    </div>
                                </div>
                            );
                        })()}

                        {/* Desktop Comparison Table (>= md) */}
                        <div className="hidden md:block overflow-x-auto">
                            <table className="w-full table-fixed text-left border-collapse min-w-[760px]">
                                <colgroup>
                                    <col style={{ width: '170px' }} />
                                    {planGroups.flatMap(({ plan, cols }) =>
                                        cols.map((opt) => (
                                            <col
                                                key={`col-${plan.id}-${opt.key}`}
                                                style={{ width: `calc((100% - 170px) / ${planGroups.length * cols.length})` }}
                                            />
                                        ))
                                    )}
                                </colgroup>
                                <thead>
                                    <tr className="border-b border-[#2a343c]/60 bg-[#0e1518]/80">
                                        <th rowSpan={2} className="py-3 px-5 text-[12px] font-semibold text-[#959ca3] align-middle">
                                            Özellik
                                        </th>
                                        {planGroups.map(({ plan, cols }) => (
                                            <th
                                                key={plan.id}
                                                colSpan={cols.length}
                                                className={`pt-3 pb-1.5 px-3 text-center border-l border-[#2a343c] ${cols.length > 1 ? 'bg-[#f5c518]/[0.04]' : ''
                                                    }`}
                                            >
                                                <span className="font-bold text-[13px] text-[#f9f8ff]">{plan.name}</span>
                                            </th>
                                        ))}
                                    </tr>
                                    <tr className="border-b border-[#2a343c] bg-[#0e1518]/50">
                                        {comparisonColumns.map(({ plan, opt, isGroupStart, isMultiCycle }) => (
                                            <th
                                                key={`${plan.id}-${opt.key}`}
                                                className={`pt-1 pb-2.5 text-center ${isMultiCycle ? 'px-2.5 bg-[#f5c518]/[0.04]' : 'px-4'
                                                    } ${isGroupStart ? 'border-l border-[#2a343c]' : 'border-l border-[#2a343c]/25'}`}
                                            >
                                                <div className="text-[11px] font-semibold text-[#f5c518]">
                                                    {opt.shortLabel} · ₺{opt.price}
                                                </div>
                                            </th>
                                        ))}
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-[#2a343c]/60 text-[12.5px]">
                                    {comparisonRows.map((row) => (
                                        <tr key={row.label} className="hover:bg-[#1b242b]/40 transition-colors">
                                            <td className="py-3 px-5 font-semibold text-[#f9f8ff]">{row.label}</td>
                                            {comparisonColumns.map(({ key, plan, opt, isGroupStart, isMultiCycle }) => {
                                                const cfg = getEffectivePlanConfig(plan, opt.key);
                                                const cell = row.render(cfg, plan, opt.key);
                                                return (
                                                    <td
                                                        key={key}
                                                        className={`py-3 text-center ${isMultiCycle ? 'px-2.5 bg-[#f5c518]/[0.02]' : 'px-4'
                                                            } ${isGroupStart ? 'border-l border-[#2a343c]' : 'border-l border-[#2a343c]/25'} ${toneClass(cell.tone)}`}
                                                    >
                                                        {cell.text}
                                                        {cell.subText && (
                                                            <div className="text-[11px] font-normal text-[#f5c518]/90 mt-0.5">{cell.subText}</div>
                                                        )}
                                                    </td>
                                                );
                                            })}
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    </div>
                );
            })()}

            {/* VIP Application Confirmation Modal */}
            {confirmPlan && (() => {
                const { key: cycleKey, price, periodLabel, billingLabel } = getPlanPricing(confirmPlan);
                const cardInstallments = Array.isArray(confirmPlan.installment_options)
                    ? confirmPlan.installment_options.filter((opt) => !opt.cycle || opt.cycle === cycleKey)
                    : [];
                const payChoice = selectedPayments[confirmPlan.id] || 'cash';
                const chosenInst = payChoice.startsWith('inst-')
                    ? cardInstallments[Number(payChoice.replace('inst-', ''))] || null
                    : null;
                const isSubmitting = loadingSlug === confirmPlan.slug;

                return (
                    <div
                        className="fixed inset-0 z-50 flex items-center justify-center bg-black/75 backdrop-blur-sm p-4"
                        onClick={() => !isSubmitting && setConfirmPlan(null)}
                    >
                        <div
                            className="w-full max-w-[420px] bg-[#161e24] border border-[#2a343c] rounded-[20px] p-6 shadow-2xl flex flex-col gap-4"
                            onClick={(e) => e.stopPropagation()}
                        >
                            <div className="flex items-start justify-between gap-3">
                                <div>
                                    <h3 className="text-[17px] font-bold text-[#f9f8ff]">VIP Başvuru Onayı</h3>
                                    <p className="text-[13px] text-[#d0d6dc] mt-1.5 leading-relaxed">
                                        VIP başvuru talebiniz alınacaktır, onaylıyor musunuz?
                                    </p>
                                </div>
                                <button
                                    type="button"
                                    disabled={isSubmitting}
                                    onClick={() => setConfirmPlan(null)}
                                    className="w-8 h-8 rounded-[10px] bg-[#0e1518] border border-[#2a343c] text-[#959ca3] hover:text-[#f9f8ff] flex items-center justify-center text-[15px] cursor-pointer disabled:opacity-50"
                                    aria-label="Kapat"
                                >
                                    ✕
                                </button>
                            </div>

                            <div className="bg-[#0e1518] border border-[#2a343c] rounded-[14px] p-3.5 flex flex-col gap-1.5 text-[12.5px]">
                                <div className="flex items-center justify-between gap-2">
                                    <span className="text-[#959ca3]">Paket</span>
                                    <span className="font-semibold text-[#f5c518]">{confirmPlan.name}</span>
                                </div>
                                <div className="flex items-center justify-between gap-2">
                                    <span className="text-[#959ca3]">Dönem</span>
                                    <span className="font-medium text-[#f9f8ff]">{billingLabel}</span>
                                </div>
                                <div className="flex items-center justify-between gap-2">
                                    <span className="text-[#959ca3]">Tutar</span>
                                    <span className="font-semibold text-[#f9f8ff]">
                                        {chosenInst
                                            ? `₺${chosenInst.monthly_amount} × ${chosenInst.installment_count} Taksit`
                                            : `₺${price} ${periodLabel}`}
                                    </span>
                                </div>
                            </div>

                            <div className="flex items-center justify-end gap-2.5 pt-1">
                                <button
                                    type="button"
                                    disabled={isSubmitting}
                                    onClick={() => setConfirmPlan(null)}
                                    className="px-4 py-2.5 rounded-[11px] bg-[#1f2830] text-[#d0d6dc] hover:text-[#f9f8ff] text-[13px] font-semibold transition-colors cursor-pointer disabled:opacity-50"
                                >
                                    Vazgeç
                                </button>
                                <button
                                    type="button"
                                    disabled={isSubmitting}
                                    onClick={() => handleSubscribe(confirmPlan)}
                                    className="px-5 py-2.5 rounded-[11px] bg-[#f5c518] text-[#0e1518] hover:brightness-105 text-[13px] font-bold transition-all cursor-pointer disabled:opacity-60"
                                >
                                    {isSubmitting ? 'İşleniyor...' : 'Onayla'}
                                </button>
                            </div>
                        </div>
                    </div>
                );
            })()}
        </div>
    );
}
