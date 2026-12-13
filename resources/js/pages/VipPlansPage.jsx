import React, { useEffect, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { api } from '../lib/api';
import { useApp } from '../context/AppContext';

export default function VipPlansPage() {
    const navigate = useNavigate();
    const { user, notify } = useApp();
    const [plans, setPlans] = useState([]);
    const [vipSummary, setVipSummary] = useState(null);
    const [loadingSlug, setLoadingSlug] = useState(null);

    const getPlanPricing = (plan) => {
        if (plan.is_lifetime) {
            return { price: plan.yearly_price, periodLabel: '/ süresiz', billingLabel: 'Süresiz (Lifetime)' };
        }
        const isYearly = Number(plan.duration_days) >= 365;
        return isYearly
            ? { price: plan.yearly_price, periodLabel: '/ yıl', billingLabel: 'Yıllık' }
            : { price: plan.monthly_price, periodLabel: '/ ay', billingLabel: 'Aylık' };
    };

    useEffect(() => {
        api.get('/vip-plans').then((res) => setPlans(res.data || []));
        if (user) {
            api.get('/profile').then((res) => setVipSummary(res.vip_summary || null)).catch(() => {});
        }
    }, [user?.id]);

    const handleSubscribe = async (plan) => {
        if (!user) {
            notify('VIP üyelik talebi oluşturmak için lütfen giriş yapın.', 'error');
            navigate('/login');
            return;
        }
        const { price, periodLabel, billingLabel } = getPlanPricing(plan);

        setLoadingSlug(plan.slug);
        try {
            const res = await api.post('/support', {
                title: `VIP Üyelik Talebi: ${plan.name} (₺${price} ${periodLabel})`,
                description: `Merhaba, "${plan.name}" paketine geçmek istiyorum.\n\nPaket: ${plan.name}\nDönem: ${billingLabel}\nÜcret: ₺${price} ${periodLabel}\n\nÖdeme ve aktivasyon bilgilerini paylaşabilir misiniz?`,
            });
            notify('VIP üyelik talebiniz destek kaydı olarak oluşturuldu.');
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
            {/* VIP Header */}
            <div className="bg-[#161e24] border border-[#2a343c] flex flex-col gap-[12px] px-[28px] py-[26px] rounded-[22px] w-full">
                <div className="flex flex-wrap gap-[12px] items-center justify-between w-full">
                    <div className="bg-[#f5c518] px-[12px] py-[4px] rounded-[10px]">
                        <span className="font-bold text-[#0e1518] text-[11px]">TSI VIP ÜYELİK</span>
                    </div>
                </div>
                <h1 className="font-bold text-[#f9f8ff] text-[26px] md:text-[28px]">
                    Sınırsız ve Kayıpsız Türkçe Ses İndirme Deneyimi
                </h1>
                <p className="text-[#959ca3] text-[14px]">
                    Reklamsız yüksek hızlı CDN sunucuları, FFmpeg ile sınırsız ses formatı dönüştürme ve toplu sezon ZIP indirme ayrıcalığı.
                </p>
            </div>

            {/* Live VIP Usage Summary (Logged-in users) */}
            {vipSummary && (
                <div className="grid grid-cols-2 lg:grid-cols-4 gap-[14px]">
                    <div className="bg-[#161e24] border border-[#2a343c] rounded-[16px] p-[16px]">
                        <div className="text-[11px] text-[#959ca3]">Mevcut Paket</div>
                        <div className="font-bold text-[18px] text-[#f5c518] mt-1">{vipSummary.plan?.name || 'Standart Üye'}</div>
                        <div className="text-[11px] text-[#959ca3] mt-0.5">
                            {vipSummary.is_lifetime
                                ? 'Süresiz (Lifetime)'
                                : vipSummary.expires_at
                                    ? `Kalan: ${vipSummary.days_remaining} gün`
                                    : 'Süresiz / Standart'}
                        </div>
                    </div>
                    <div className="bg-[#161e24] border border-[#2a343c] rounded-[16px] p-[16px]">
                        <div className="text-[11px] text-[#959ca3]">Aylık Dönüştürme</div>
                        <div className="font-bold text-[18px] text-[#f9f8ff] mt-1">
                            {vipSummary.usage.convert.monthly.used} / {vipSummary.usage.convert.monthly.effective_limit ?? '∞'}
                        </div>
                    </div>
                    <div className="bg-[#161e24] border border-[#2a343c] rounded-[16px] p-[16px]">
                        <div className="text-[11px] text-[#959ca3]">Aylık Ses Talebi</div>
                        <div className="font-bold text-[18px] text-[#f9f8ff] mt-1">
                            {vipSummary.usage.request.monthly.used} / {vipSummary.usage.request.monthly.effective_limit ?? '∞'}
                        </div>
                    </div>
                    <div className="bg-[#161e24] border border-[#2a343c] rounded-[16px] p-[16px]">
                        <div className="text-[11px] text-[#959ca3]">Kuyruk Önceliği</div>
                        <div className="font-bold text-[18px] text-emerald-400 mt-1">
                            {vipSummary.plan?.queue_name === 'vip_convert' ? 'VIP Öncelikli' : 'Standart'}
                        </div>
                    </div>
                </div>
            )}

            {/* VIP Pricing Cards */}
            <div className="grid grid-cols-1 lg:grid-cols-3 gap-[20px] w-full">
                {plans.map((plan) => {
                    const { price, periodLabel } = getPlanPricing(plan);
                    const isCurrent =
                        (user?.vip_plan === 'Premium' && plan.slug === 'vip-pro') ||
                        user?.vip_plan === plan.name;

                    return (
                        <div
                            key={plan.id}
                            className={`flex flex-col gap-[18px] p-[24px] rounded-[22px] border ${
                                plan.is_popular
                                    ? 'bg-[#182229] border-2 border-[#f5c518]'
                                    : 'bg-[#161e24] border-[#2a343c]'
                            }`}
                        >
                            <div className="flex items-center justify-between gap-2">
                                <h2 className="font-bold text-[#f9f8ff] text-[20px]">{plan.name}</h2>
                                {plan.badge && (
                                    <span
                                        className={`px-[10px] py-[4px] rounded-[8px] font-bold text-[10px] ${
                                            plan.is_popular
                                                ? 'bg-[#f5c518] text-[#0e1518]'
                                                : 'bg-[#263038] text-[#f9f8ff]'
                                        }`}
                                    >
                                        {plan.badge}
                                    </span>
                                )}
                            </div>

                            <div className="flex items-end gap-[6px]">
                                <span
                                    className={`font-bold text-[36px] leading-none ${
                                        plan.is_popular ? 'text-[#f5c518]' : 'text-[#f9f8ff]'
                                    }`}
                                >
                                    ₺{price}
                                </span>
                                <span className="font-medium text-[#959ca3] text-[14px]">
                                    {periodLabel}
                                </span>
                            </div>

                            <p className="text-[#959ca3] text-[13px] min-h-[38px]">{plan.description}</p>

                            <div className="bg-[#2a343c] h-px w-full" />

                            <div className="flex flex-col gap-[12px] flex-1">
                                {(plan.features || []).map((feat, i) => (
                                    <div key={i} className="flex gap-[10px] items-center">
                                        <img src="/assets/figma/586a9ac50209fc4a.svg" alt="" className="size-[16px] shrink-0" />
                                        <span className="font-medium text-[#f9f8ff] text-[13px]">{feat}</span>
                                    </div>
                                ))}
                            </div>

                            <button
                                disabled={isCurrent || loadingSlug === plan.slug}
                                onClick={() => handleSubscribe(plan)}
                                className={`w-full py-[13px] rounded-[14px] font-bold text-[14px] transition-all ${
                                    isCurrent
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
                                    : plan.slug === 'vip-pro'
                                    ? "VIP Pro'ya Geç"
                                    : `${plan.name}'yu Seç`}
                            </button>
                        </div>
                    );
                })}
            </div>

            {/* Trust & Guarantees */}
            <div className="bg-[#161e24] border border-[#2a343c]/50 grid grid-cols-1 md:grid-cols-3 gap-[16px] px-[22px] py-[14px] rounded-[16px] text-[#959ca3] text-[13px] font-medium">
                <p>⚡  Ödeme sonrası anında VIP aktivasyon</p>
                <p>🔄  İstediğin zaman tek tıkla üyelik iptali</p>
                <p>🔒  256-bit SSL ile güvenli ödeme altyapısı</p>
            </div>
        </div>
    );
}
