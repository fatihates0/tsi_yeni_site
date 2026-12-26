import React, { useCallback, useEffect, useState } from 'react';
import { Check, Crown, Save, ShieldCheck, Users } from 'lucide-react';
import { api } from '../lib/api';
import { useApp } from '../context/AppContext';

export default function AdminTwoFactorPolicyCard() {
    const { notify } = useApp();
    const [loading, setLoading] = useState(true);
    const [saving, setSaving] = useState(false);
    const [vipPlans, setVipPlans] = useState([]);
    const [roles, setRoles] = useState([]);
    const [policy, setPolicy] = useState({
        mode: 'disabled',
        all_vip: false,
        standard_users: false,
        vip_plan_ids: [],
        role_ids: [],
    });

    const loadMeta = useCallback(async () => {
        setLoading(true);
        try {
            const res = await api.get('/admin/system/two-factor-meta');
            if (res?.policy) {
                setPolicy({
                    mode: res.policy.mode || 'disabled',
                    all_vip: Boolean(res.policy.all_vip),
                    standard_users: Boolean(res.policy.standard_users),
                    vip_plan_ids: Array.isArray(res.policy.vip_plan_ids) ? res.policy.vip_plan_ids : [],
                    role_ids: Array.isArray(res.policy.role_ids) ? res.policy.role_ids : [],
                });
            }
            setVipPlans(Array.isArray(res?.vip_plans) ? res.vip_plans : []);
            setRoles(Array.isArray(res?.roles) ? res.roles : []);
        } catch (err) {
            notify(err.message || '2FA politika ayarları yüklenemedi.', 'error');
        } finally {
            setLoading(false);
        }
    }, [notify]);

    useEffect(() => {
        loadMeta();
    }, [loadMeta]);

    const toggleId = (field, id) => {
        setPolicy((prev) => {
            const current = prev[field] || [];
            const exists = current.includes(id);
            return {
                ...prev,
                [field]: exists ? current.filter((x) => x !== id) : [...current, id],
            };
        });
    };

    const handleSave = async (e) => {
        e.preventDefault();
        setSaving(true);
        try {
            const res = await api.put('/admin/system/site-settings', {
                two_factor_policy: policy,
            });
            if (res?.data?.two_factor_policy) {
                setPolicy(res.data.two_factor_policy);
            }
            notify('Zorunlu 2FA politikası güncellendi.');
        } catch (err) {
            notify(err.message || 'Politika kaydedilemedi.', 'error');
        } finally {
            setSaving(false);
        }
    };

    const modes = [
        {
            value: 'disabled',
            title: 'Pasif (İsteğe Bağlı)',
            desc: 'Kullanıcılar kendi profil ayarlarından 2FA koruması açıp kapatabilir. Kimseye zorunlu tutulmaz.',
        },
        {
            value: 'all_users',
            title: 'Herkes İçin Zorunlu',
            desc: 'Tüm üyeler ve yöneticiler 2FA kurulumunu tamamlamadan site özelliklerini kullanamaz.',
        },
        {
            value: 'groups',
            title: 'Seçili Üye Grupları İçin Zorunlu',
            desc: 'Yalnızca aşağıda işaretlenen VIP grupları, standart üyeler veya yetki rolleri için 2FA zorunlu olur.',
        },
    ];

    return (
        <form
            onSubmit={handleSave}
            className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-5 flex flex-col gap-5"
        >
            <div className="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <h2 className="font-bold text-[16px] text-[#f9f8ff] flex items-center gap-2">
                        <ShieldCheck className="size-4 text-[#f5c518]" />
                        Zorunlu İki Faktörlü Doğrulama (2FA) Politikası
                    </h2>
                    <p className="text-[12.5px] text-[#959ca3] mt-1">
                        Tüm kullanıcılar veya belirli üye/yetki grupları için iki faktörlü doğrulamayı zorunlu hale getirin.
                    </p>
                </div>
            </div>

            {loading ? (
                <div className="text-[13px] text-[#959ca3] py-4">Yükleniyor...</div>
            ) : (
                <>
                    <div className="grid grid-cols-1 md:grid-cols-3 gap-3">
                        {modes.map((item) => {
                            const active = policy.mode === item.value;
                            return (
                                <button
                                    key={item.value}
                                    type="button"
                                    onClick={() => setPolicy((p) => ({ ...p, mode: item.value }))}
                                    className={`text-left rounded-[14px] p-4 border transition-all cursor-pointer flex flex-col gap-1.5 ${
                                        active
                                            ? 'bg-[#f5c518]/12 border-[#f5c518] text-[#f9f8ff]'
                                            : 'bg-[#12191e] border-[#2a343c] text-[#959ca3] hover:border-[#3b4752]'
                                    }`}
                                >
                                    <div className="flex items-center justify-between gap-2">
                                        <span className="font-semibold text-[13.5px] text-[#f9f8ff]">{item.title}</span>
                                        {active && <Check className="size-4 text-[#f5c518]" />}
                                    </div>
                                    <p className="text-[12px] leading-relaxed">{item.desc}</p>
                                </button>
                            );
                        })}
                    </div>

                    {policy.mode === 'groups' && (
                        <div className="bg-[#12191e] border border-[#2a343c] rounded-[16px] p-4 flex flex-col gap-5">
                            {/* Genel Üye Grupları */}
                            <div className="flex flex-col gap-2.5">
                                <h3 className="text-[13px] font-semibold text-[#f9f8ff] flex items-center gap-2">
                                    <Users className="size-4 text-[#f5c518]" /> Genel Üye Grupları
                                </h3>
                                <div className="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
                                    <label className="flex items-center gap-2.5 bg-[#161e24] border border-[#2a343c] rounded-[12px] px-3.5 py-2.5 cursor-pointer">
                                        <input
                                            type="checkbox"
                                            checked={policy.all_vip}
                                            onChange={(e) => setPolicy((p) => ({ ...p, all_vip: e.target.checked }))}
                                            className="accent-[#f5c518] size-4"
                                        />
                                        <span className="text-[13px] text-[#f9f8ff]">Tüm Aktif VIP Üyeler</span>
                                    </label>
                                    <label className="flex items-center gap-2.5 bg-[#161e24] border border-[#2a343c] rounded-[12px] px-3.5 py-2.5 cursor-pointer">
                                        <input
                                            type="checkbox"
                                            checked={policy.standard_users}
                                            onChange={(e) => setPolicy((p) => ({ ...p, standard_users: e.target.checked }))}
                                            className="accent-[#f5c518] size-4"
                                        />
                                        <span className="text-[13px] text-[#f9f8ff]">Standart (VIP Olmayan) Üyeler</span>
                                    </label>
                                </div>
                            </div>

                            {/* VIP Paketleri */}
                            {vipPlans.length > 0 && (
                                <div className="flex flex-col gap-2.5">
                                    <h3 className="text-[13px] font-semibold text-[#f9f8ff] flex items-center gap-2">
                                        <Crown className="size-4 text-[#f5c518]" /> Belirli VIP Paketleri
                                    </h3>
                                    <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-2.5">
                                        {vipPlans.map((plan) => (
                                            <label
                                                key={plan.id}
                                                className="flex items-center gap-2.5 bg-[#161e24] border border-[#2a343c] rounded-[12px] px-3.5 py-2.5 cursor-pointer"
                                            >
                                                <input
                                                    type="checkbox"
                                                    checked={policy.vip_plan_ids.includes(plan.id)}
                                                    onChange={() => toggleId('vip_plan_ids', plan.id)}
                                                    className="accent-[#f5c518] size-4"
                                                />
                                                <span className="text-[13px] text-[#f9f8ff] truncate">{plan.name}</span>
                                            </label>
                                        ))}
                                    </div>
                                </div>
                            )}

                            {/* Yönetici / Yetki Grupları (Roller) */}
                            {roles.length > 0 && (
                                <div className="flex flex-col gap-2.5">
                                    <h3 className="text-[13px] font-semibold text-[#f9f8ff] flex items-center gap-2">
                                        <ShieldCheck className="size-4 text-[#f5c518]" /> Yönetici &amp; Yetki Grupları (Roller)
                                    </h3>
                                    <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-2.5">
                                        {roles.map((role) => (
                                            <label
                                                key={role.id}
                                                className="flex items-center gap-2.5 bg-[#161e24] border border-[#2a343c] rounded-[12px] px-3.5 py-2.5 cursor-pointer"
                                            >
                                                <input
                                                    type="checkbox"
                                                    checked={policy.role_ids.includes(role.id)}
                                                    onChange={() => toggleId('role_ids', role.id)}
                                                    className="accent-[#f5c518] size-4"
                                                />
                                                <span className="text-[13px] text-[#f9f8ff] truncate">{role.name}</span>
                                            </label>
                                        ))}
                                    </div>
                                </div>
                            )}
                        </div>
                    )}

                    <div className="flex justify-end">
                        <button
                            type="submit"
                            disabled={saving}
                            className="flex items-center gap-2 bg-[#f5c518] hover:brightness-105 disabled:opacity-50 text-[#0e1518] font-bold text-[13px] px-5 py-2.5 rounded-[12px] cursor-pointer"
                        >
                            <Save className="size-4" />
                            {saving ? 'Kaydediliyor...' : '2FA Politikasını Kaydet'}
                        </button>
                    </div>
                </>
            )}
        </form>
    );
}
