import React, { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { Shield, Lock, AudioWaveform, Headphones, ListChecks, UserPlus, LogIn, CheckCircle2, Ticket, Ban, Megaphone } from 'lucide-react';
import { api } from '../lib/api';
import { useApp } from '../context/AppContext';

const REGISTRATION_STATUS_MAP = {
    open: {
        icon: CheckCircle2,
        badge: 'Kayıtlar Açık',
        title: 'Yeni Üye Kayıtları Açık',
        desc: 'Platforma şu anda serbestçe kayıt olabilir ve ücretsiz hesabınızı hemen oluşturabilirsiniz.',
        badgeClass: 'bg-emerald-500/15 text-emerald-400 border-emerald-500/30',
        iconWrapClass: 'bg-emerald-500/10 border-emerald-500/25 text-emerald-400',
        borderClass: 'border-emerald-500/25',
    },
    invite_only: {
        icon: Ticket,
        badge: 'Sadece Davetiye İle',
        title: 'Kayıtlar Sadece Davetiye İle Açık',
        desc: 'Yeni üye kayıtları şu anda yalnızca mevcut üyelerden alınan geçerli bir davetiye kodu ile yapılmaktadır.',
        badgeClass: 'bg-[#f5c518]/15 text-[#f5c518] border-[#f5c518]/30',
        iconWrapClass: 'bg-[#f5c518]/10 border-[#f5c518]/25 text-[#f5c518]',
        borderClass: 'border-[#f5c518]/25',
    },
    closed: {
        icon: Ban,
        badge: 'Kayıtlar Kapalı',
        title: 'Yeni Üye Kayıtları Kapalı',
        desc: 'Yeni üye alımları şu anda geçici olarak kapatılmıştır. Mevcut üyeler giriş yapmaya devam edebilir.',
        badgeClass: 'bg-[#ef4444]/15 text-[#fca5a5] border-[#ef4444]/30',
        iconWrapClass: 'bg-[#ef4444]/10 border-[#ef4444]/25 text-[#ef4444]',
        borderClass: 'border-[#ef4444]/25',
    },
};

const CAPABILITIES = [
    {
        icon: Headphones,
        title: 'Senkronize Türkçe Ses',
        desc: 'Farklı sürüm ve FPS profilleriyle uyumlu, yüksek kaliteli Türkçe ses ve altyazı seçenekleri.',
    },
    {
        icon: AudioWaveform,
        title: 'Online Ses Dönüştürücü',
        desc: 'Tarayıcı üzerinden hızlı ses format dönüştürme ve teknik düzenleme araçları.',
    },
    {
        icon: ListChecks,
        title: 'İstek & Kişisel Listeler',
        desc: 'Üyelere özel ses istekleri oluşturma, favori ve izleme listeleri ile topluluk içi geri bildirim.',
    },
    {
        icon: Shield,
        title: 'Özel & Gizli Altyapı',
        desc: 'Arama motorlarına tamamen kapalı, yalnızca kayıtlı üyelere açık güvenli erişim sistemi.',
    },
];

export default function PrivateLandingPage() {
    const { siteLogo, siteBrandName, siteBrandTagline, siteLogoHeight } = useApp();
    const hasBrandText = Boolean(siteBrandName || siteBrandTagline);
    const displayName = siteBrandName || 'TSI';
    const [policy, setPolicy] = useState(null);
    const [visitorNote, setVisitorNote] = useState('');

    useEffect(() => {
        let mounted = true;
        api.get('/auth/registration-policy')
            .then((res) => {
                if (mounted && res) {
                    setPolicy(res);
                }
            })
            .catch(() => {});
        api.get('/settings/site')
            .then((res) => {
                const note = res?.data?.private_landing_note;
                if (mounted && typeof note === 'string' && note.trim() !== '') {
                    setVisitorNote(note.trim());
                }
            })
            .catch(() => {});
        return () => {
            mounted = false;
        };
    }, []);

    const regMode = policy?.is_closed
        ? 'closed'
        : policy?.invite_required || policy?.registration_mode === 'invite_only'
        ? 'invite_only'
        : 'open';
    const regStatus = policy ? REGISTRATION_STATUS_MAP[regMode] : null;
    const RegIcon = regStatus?.icon;

    return (
        <div className="min-h-screen bg-[#0e1518] text-[#f9f8ff] flex flex-col">
            {/* Top Header — matching Layout.jsx */}
            <header className="w-full max-w-[1240px] mx-auto px-4 sm:px-6 lg:px-[28px] py-[16px] flex items-center justify-between gap-4 border-b border-[#2a343c]/60">
                <Link to="/" className="flex items-center gap-[10px] min-w-0 shrink-0">
                    <img
                        src={siteLogo}
                        alt={displayName}
                        style={{
                            height: `${siteLogoHeight || 32}px`,
                            width: 'auto',
                            maxWidth: hasBrandText ? '160px' : '240px',
                        }}
                        className="object-contain object-left shrink-0"
                    />
                    {hasBrandText && (
                        <div className="flex flex-col items-start whitespace-nowrap min-w-0">
                            {siteBrandName && (
                                <span className="font-bold leading-[22px] text-[#f9f8ff] text-[19px] truncate">
                                    {siteBrandName}
                                </span>
                            )}
                            {siteBrandTagline && (
                                <span className="font-medium leading-[13px] text-[#959ca3] text-[10px] truncate">
                                    {siteBrandTagline}
                                </span>
                            )}
                        </div>
                    )}
                </Link>

                <div className="flex items-center gap-2 shrink-0">
                    <Link
                        to="/login"
                        className="bg-[#1f2830] hover:bg-[#263038] text-[#f9f8ff] font-medium text-[13px] px-3.5 sm:px-4 h-[42px] sm:h-[46px] rounded-[12px] sm:rounded-[14px] flex items-center gap-1.5 transition-colors whitespace-nowrap"
                    >
                        <LogIn className="size-4 text-[#f5c518]" />
                        <span>Giriş Yap</span>
                    </Link>
                    <Link
                        to="/register"
                        className="bg-[#f5c518] hover:brightness-105 text-[#0e1518] font-bold text-[13px] px-3.5 sm:px-4 h-[42px] sm:h-[46px] rounded-[12px] sm:rounded-[14px] flex items-center gap-1.5 transition-all whitespace-nowrap"
                    >
                        <UserPlus className="size-4" />
                        <span>Kayıt Ol</span>
                    </Link>
                </div>
            </header>

            {/* Main Content */}
            <main className="flex-1 w-full max-w-[1240px] mx-auto px-4 sm:px-6 lg:px-[28px] py-8 sm:py-10 flex flex-col gap-8">
                {/* Hero Showcase Banner — matching HomePage & LoginPage showcase style */}
                <section className="relative rounded-[22px] overflow-hidden border border-[#2a343c] bg-[#161e24]">
                    <img
                        src="/assets/images/84c0ec94d6e945da.png"
                        alt=""
                        aria-hidden="true"
                        className="absolute inset-0 size-full object-cover opacity-35"
                    />
                    <div className="absolute inset-0 bg-gradient-to-r from-[#0d141a] via-[#0d141af2] to-[#0d141ab8]" />

                    <div className="relative z-10 p-6 sm:p-10 lg:p-12 flex flex-col items-start gap-5">
                        <div className="inline-flex items-center gap-1.5 bg-[#f5c518] px-[12px] py-[5px] rounded-[10px]">
                            <Lock className="size-3.5 text-[#0e1518]" />
                            <span className="font-bold text-[#0e1518] text-[11px] uppercase tracking-wide">
                                Özel Erişim • Üyelere Özel Platform
                            </span>
                        </div>

                        <h1 className="font-bold text-[#f9f8ff] text-[24px] sm:text-[32px] leading-[1.22]">
                            {displayName} — Özel Ses ve Altyazı Topluluk Platformu
                        </h1>

                        <p className="text-[14px] sm:text-[15px] text-[#d5dbe0]/85 leading-relaxed max-w-2xl">
                           Üyelerimize özel dijital içerikler, gelişmiş araçlar ve yenilikçi çözümler sunan, sürekli gelişen bir platformuz.
                        </p>

                        <div className="flex flex-wrap gap-[10px]">
                            {['Türkçe Ses Çözümleri', 'Altyazı Desteği', 'Ses Dönüştürücü', 'Özel Topluluk'].map((pill) => (
                                <span
                                    key={pill}
                                    className="bg-[#ffffff1a] backdrop-blur-sm border border-[#ffffff1f] px-[12px] py-[6px] rounded-[12px] font-medium text-[#f9f8ff] text-[12px]"
                                >
                                    {pill}
                                </span>
                            ))}
                        </div>

                        <div className="pt-2 flex flex-wrap items-center gap-3">
                            <Link
                                to="/login"
                                className="bg-[#f5c518] hover:brightness-105 text-[#0e1518] font-bold text-[14px] px-6 h-[46px] rounded-[14px] inline-flex items-center gap-2 transition-all"
                            >
                                <LogIn className="size-4" />
                                <span>Üye Girişi Yap</span>
                            </Link>
                            <Link
                                to="/register"
                                className="bg-[#1f2830] hover:bg-[#263038] border border-[#2a343c] text-[#f9f8ff] font-medium text-[14px] px-6 h-[46px] rounded-[14px] inline-flex items-center gap-2 transition-colors"
                            >
                                <UserPlus className="size-4 text-[#f5c518]" />
                                <span>Hesap Oluştur</span>
                            </Link>
                        </div>
                    </div>
                </section>

                {/* Visitor Note Banner */}
                {visitorNote && (
                    <section className="bg-[#161e24] border border-[#f5c518]/30 rounded-[18px] p-4 sm:p-5 flex items-start sm:items-center gap-3.5">
                        <div className="size-[42px] rounded-[12px] border border-[#f5c518]/30 bg-[#f5c518]/10 text-[#f5c518] flex items-center justify-center shrink-0">
                            <Megaphone className="size-5" />
                        </div>
                        <div className="flex flex-col gap-0.5 min-w-0">
                            <h2 className="font-semibold text-[15px] text-[#f9f8ff]">
                                Bilgilendirme
                            </h2>
                            <p className="text-[13.5px] text-[#d5dbe0]/90 leading-relaxed whitespace-pre-line break-words">
                                {visitorNote}
                            </p>
                        </div>
                    </section>
                )}

                {/* Registration Status Banner */}
                {regStatus && (
                    <section
                        className={`bg-[#161e24] border ${regStatus.borderClass} rounded-[18px] p-4 sm:p-5 flex flex-col sm:flex-row sm:items-center justify-between gap-4`}
                    >
                        <div className="flex items-start sm:items-center gap-3.5">
                            <div
                                className={`size-[42px] rounded-[12px] border flex items-center justify-center shrink-0 ${regStatus.iconWrapClass}`}
                            >
                                <RegIcon className="size-5" />
                            </div>
                            <div className="flex flex-col gap-0.5">
                                <div className="flex flex-wrap items-center gap-2">
                                    <h2 className="font-semibold text-[15px] text-[#f9f8ff]">
                                        {regStatus.title}
                                    </h2>
                                    {policy?.require_admin_approval && regMode !== 'closed' && (
                                        <span className="text-[11px] font-medium px-2 py-0.5 rounded-[8px] bg-[#1f2830] border border-[#2a343c] text-[#959ca3]">
                                            Yönetici Onaylı
                                        </span>
                                    )}
                                </div>
                                <p className="text-[13px] text-[#959ca3] leading-relaxed">
                                    {regStatus.desc}
                                </p>
                            </div>
                        </div>

                        <span
                            className={`self-start sm:self-center shrink-0 inline-flex items-center gap-1.5 px-3 py-1.5 rounded-[10px] border text-[12px] font-semibold whitespace-nowrap ${regStatus.badgeClass}`}
                        >
                            <RegIcon className="size-3.5" />
                            <span>{regStatus.badge}</span>
                        </span>
                    </section>
                )}

                {/* Capabilities Section */}
                <section className="flex flex-col gap-4">
                    <div className="flex items-center gap-2.5">
                        <span className="w-[4px] h-[20px] rounded-full bg-[#f5c518]" />
                        <h2 className="font-bold text-[17px] text-[#f9f8ff]">Platformda Neler Var?</h2>
                    </div>

                    <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
                        {CAPABILITIES.map((item) => {
                            const Icon = item.icon;
                            return (
                                <div
                                    key={item.title}
                                    className="bg-[#161e24] border border-[#2a343c] hover:border-[#f5c518]/40 rounded-[18px] p-5 flex flex-col gap-3 transition-colors"
                                >
                                    <div className="size-[42px] rounded-[12px] bg-[#1f2830] border border-[#2a343c] flex items-center justify-center text-[#f5c518]">
                                        <Icon className="size-5" />
                                    </div>
                                    <h3 className="font-semibold text-[15px] text-[#f9f8ff]">{item.title}</h3>
                                    <p className="text-[13px] text-[#959ca3] leading-relaxed">{item.desc}</p>
                                </div>
                            );
                        })}
                    </div>
                </section>
            </main>

            {/* Footer */}
            <footer className="w-full max-w-[1240px] mx-auto px-4 sm:px-6 lg:px-[28px] py-5 border-t border-[#2a343c]/60 flex flex-wrap items-center justify-between gap-2 text-[12px] text-[#959ca3]">
                <span>
                    {displayName}
                    {siteBrandTagline ? ` • ${siteBrandTagline}` : ''}
                </span>
                <span>İçeriklere erişmek için giriş yapmanız gerekmektedir.</span>
            </footer>
        </div>
    );
}
