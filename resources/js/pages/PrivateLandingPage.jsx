import React, { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { Shield, Lock, AudioWaveform, Headphones, ListChecks, UserPlus, LogIn, CheckCircle2, Ticket, Ban, Megaphone, Mail, X, Send, Loader2 } from 'lucide-react';
import { api } from '../lib/api';
import { useApp } from '../context/AppContext';
import { useEscapeKey } from '../hooks/useEscapeKey';

const REGISTRATION_STATUS_MAP = {
    open: {
        icon: CheckCircle2,
        badge: 'Kayıtlar Açık',
        shortDesc: 'Serbest üye kaydı aktif',
        shortApprovalDesc: 'Yönetici onayı ile açık',
        title: 'Yeni Üye Kayıtları Açık',
        desc: 'Platforma şu anda serbestçe kayıt olabilir ve ücretsiz hesabınızı hemen oluşturabilirsiniz.',
        barClass: 'bg-[#0f231c]/90 border-emerald-500/35',
        badgeClass: 'bg-emerald-500/15 text-emerald-300 border-emerald-500/30',
        iconWrapClass: 'bg-emerald-500/15 border-emerald-500/30 text-emerald-400',
        accentTextClass: 'text-emerald-400',
        dotClass: 'bg-emerald-400 shadow-[0_0_10px_rgba(52,211,153,0.8)]',
    },
    invite_only: {
        icon: Ticket,
        badge: 'Sadece Davetiye İle',
        shortDesc: 'Davetiye kodu gerekli',
        shortApprovalDesc: 'Davetiye + yönetici onayı',
        title: 'Kayıtlar Sadece Davetiye İle Açık',
        desc: 'Yeni üye kayıtları şu anda yalnızca mevcut üyelerden alınan geçerli bir davetiye kodu ile yapılmaktadır.',
        barClass: 'bg-[#1b1f24]/95 border-[#f5c518]/35',
        badgeClass: 'bg-[#f5c518]/15 text-[#f5c518] border-[#f5c518]/30',
        iconWrapClass: 'bg-[#f5c518]/15 border-[#f5c518]/30 text-[#f5c518]',
        accentTextClass: 'text-[#f5c518]',
        dotClass: 'bg-[#f5c518] shadow-[0_0_10px_rgba(245,197,24,0.8)]',
    },
    closed: {
        icon: Ban,
        badge: 'Kayıtlar Kapalı',
        shortDesc: 'Yeni alımlar geçici kapalı',
        shortApprovalDesc: 'Yeni alımlar geçici kapalı',
        title: 'Yeni Üye Kayıtları Kapalı',
        desc: 'Yeni üye alımları şu anda geçici olarak kapatılmıştır. Mevcut üyeler giriş yapmaya devam edebilir.',
        barClass: 'bg-[#2a1216]/90 border-[#ef4444]/35',
        badgeClass: 'bg-[#ef4444]/15 text-[#fca5a5] border-[#ef4444]/30',
        iconWrapClass: 'bg-[#ef4444]/15 border-[#ef4444]/30 text-[#fca5a5]',
        accentTextClass: 'text-[#fca5a5]',
        dotClass: 'bg-[#ef4444] shadow-[0_0_10px_rgba(239,68,68,0.8)]',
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
    const [contactEmail, setContactEmail] = useState('');
    const [contactOpen, setContactOpen] = useState(false);
    const [contactForm, setContactForm] = useState({
        full_name: '',
        phone: '',
        email: '',
        message: '',
    });
    const [contactSubmitting, setContactSubmitting] = useState(false);
    const [contactError, setContactError] = useState('');
    const [contactSuccess, setContactSuccess] = useState('');

    useEscapeKey(contactOpen, () => {
        if (!contactSubmitting) {
            setContactOpen(false);
        }
    });

    const openContactModal = () => {
        setContactError('');
        setContactSuccess('');
        setContactOpen(true);
    };

    const handleContactSubmit = async (e) => {
        e.preventDefault();
        if (contactSubmitting) return;
        setContactError('');
        setContactSuccess('');

        if (!contactForm.full_name.trim() || contactForm.full_name.trim().length < 2) {
            setContactError('Lütfen isim soyisim giriniz.');
            return;
        }
        if (!contactForm.email.trim()) {
            setContactError('Lütfen e-posta adresinizi giriniz.');
            return;
        }
        if (!contactForm.message.trim() || contactForm.message.trim().length < 5) {
            setContactError('Lütfen en az 5 karakterlik bir mesaj yazınız.');
            return;
        }

        setContactSubmitting(true);
        try {
            const res = await api.post('/contact', {
                first_name: contactForm.full_name.trim(),
                phone: contactForm.phone.trim() || null,
                email: contactForm.email.trim(),
                message: contactForm.message.trim(),
            });
            setContactSuccess(res?.message || 'Mesajınız başarıyla iletildi.');
            setContactForm({
                full_name: '',
                phone: '',
                email: '',
                message: '',
            });
        } catch (err) {
            setContactError(err?.message || 'Mesaj gönderilemedi. Lütfen tekrar deneyiniz.');
        } finally {
            setContactSubmitting(false);
        }
    };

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
                const email = res?.data?.contact_email;
                if (mounted && typeof email === 'string' && email.trim() !== '') {
                    setContactEmail(email.trim());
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
        <div
            className="min-h-screen bg-[#0e1518] text-[#f9f8ff] flex flex-col overflow-x-clip"
            style={{
                backgroundImage: 'radial-gradient(ellipse 80% 40% at 50% 0%, rgba(245, 197, 24, 0.06), transparent)',
            }}
        >
            {/* Top Header — matching Layout.jsx */}
            <header className="bg-[#0e1518] border-b border-[#2a343c]/60">
                <div className="w-full max-w-[1240px] mx-auto px-3.5 sm:px-6 lg:px-[28px] py-[12px] sm:py-[14px] flex items-center justify-between gap-2 sm:gap-4">
                    <Link to="/" className="flex items-center gap-2 sm:gap-[10px] min-w-0 flex-1">
                        <img
                            src={siteLogo}
                            alt={displayName}
                            style={{
                                height: `${siteLogoHeight || 32}px`,
                                width: 'auto',
                                maxWidth: hasBrandText ? '120px' : '200px',
                            }}
                            className="object-contain object-left shrink-0"
                        />
                        {hasBrandText && (
                            <div className="flex flex-col items-start min-w-0 flex-1">
                                {siteBrandName && (
                                    <span className="font-bold leading-[20px] sm:leading-[22px] text-[#f9f8ff] text-[17px] sm:text-[19px] truncate w-full">
                                        {siteBrandName}
                                    </span>
                                )}
                                {siteBrandTagline && (
                                    <span className="hidden sm:block font-medium leading-[13px] text-[#959ca3] text-[10px] truncate w-full">
                                        {siteBrandTagline}
                                    </span>
                                )}
                            </div>
                        )}
                    </Link>

                    <div className="flex items-center gap-1.5 sm:gap-2 shrink-0">
                        <button
                            type="button"
                            onClick={openContactModal}
                            className="bg-[#161e24] hover:bg-[#1f2830] border border-[#2a343c]/80 hover:border-[#f5c518]/40 text-[#f9f8ff] font-medium text-[12px] sm:text-[13px] px-2.5 sm:px-3.5 h-[38px] sm:h-[46px] rounded-[11px] sm:rounded-[14px] flex items-center gap-1.5 transition-colors whitespace-nowrap cursor-pointer"
                        >
                            <Mail className="size-3.5 sm:size-4 text-[#f5c518] shrink-0" />
                            <span>İletişim</span>
                        </button>
                        <Link
                            to="/login"
                            className="bg-[#1f2830] hover:bg-[#263038] border border-[#2a343c]/70 text-[#f9f8ff] font-medium text-[12px] sm:text-[13px] px-2.5 sm:px-4 h-[38px] sm:h-[46px] rounded-[11px] sm:rounded-[14px] flex items-center gap-1 sm:gap-1.5 transition-colors whitespace-nowrap"
                        >
                            <LogIn className="size-3.5 sm:size-4 text-[#f5c518] shrink-0" />
                            <span>Giriş Yap</span>
                        </Link>
                        <Link
                            to="/register"
                            className="bg-[#f5c518] hover:brightness-105 text-[#0e1518] font-bold text-[12px] sm:text-[13px] px-2.5 sm:px-4 h-[38px] sm:h-[46px] rounded-[11px] sm:rounded-[14px] flex items-center gap-1 sm:gap-1.5 transition-all whitespace-nowrap shadow-[0_8px_24px_-8px_rgba(245,197,24,0.45)]"
                        >
                            <UserPlus className="size-3.5 sm:size-4 shrink-0" />
                            <span>Kayıt Ol</span>
                        </Link>
                    </div>
                </div>
            </header>

            {/* Main Content */}
            <main className="flex-1 w-full max-w-[1240px] mx-auto px-4 sm:px-6 lg:px-[28px] py-7 sm:py-9 flex flex-col gap-6 sm:gap-7">
                {/* Hero Showcase Banner — matching HomePage v2 & LoginPage showcase style */}
                <section className="relative rounded-[24px] overflow-hidden border border-[#2a343c]/80 bg-[#161e24] shadow-[0_24px_60px_-15px_rgba(0,0,0,0.65)]">
                    <img
                        src="/assets/images/84c0ec94d6e945da.png"
                        alt=""
                        aria-hidden="true"
                        className="absolute inset-0 size-full object-cover object-center opacity-50"
                    />
                    <div className="absolute inset-0 bg-gradient-to-r from-[#0d141a] via-[#0d141ae8] via-[58%] to-[#0d141a8c]" />
                    <div className="absolute inset-0 bg-gradient-to-t from-[#0d141ae0] via-transparent to-transparent" />

                    <div className="relative z-10 p-6 sm:p-9 lg:p-11 flex flex-col lg:flex-row lg:items-end justify-between gap-8">
                        <div className="flex flex-col items-start gap-5 max-w-2xl">
                            {/* Top Pills — matching HomePage hero pills */}
                            <div className="flex flex-wrap items-center gap-2">
                                <div className="inline-flex items-center gap-1.5 bg-[#f5c518] px-[12px] py-[5px] rounded-full">
                                    <Lock className="size-3.5 text-[#0e1518]" />
                                    <span className="font-bold text-[#0e1518] text-[11px] uppercase tracking-wide">
                                        Özel Erişim • Üyelere Özel Platform
                                    </span>
                                </div>
                            </div>

                            <h1 className="font-bold text-[#f9f8ff] text-[24px] sm:text-[32px] lg:text-[34px] leading-[1.2] tracking-tight">
                                {displayName} — Özel Ses ve Altyazı Topluluk Platformu
                            </h1>

                            <p className="text-[14px] sm:text-[15px] text-[#d5dbe0]/90 leading-relaxed">
                                Üyelerimize özel dijital içerikler, gelişmiş araçlar ve yenilikçi çözümler sunan, sürekli gelişen bir platformuz.
                            </p>

                            <div className="flex flex-wrap gap-[8px]">
                                {['Türkçe Ses Çözümleri', 'Altyazı Desteği', 'Ses Dönüştürücü', 'Özel Topluluk'].map((pill) => (
                                    <span
                                        key={pill}
                                        className="bg-[#141a1f7a] backdrop-blur-md border border-[#ffffff24] px-[12px] py-[6px] rounded-full font-medium text-[#f9f8ff] text-[12px]"
                                    >
                                        {pill}
                                    </span>
                                ))}
                            </div>

                            <div className="pt-1 grid grid-cols-2 sm:hidden gap-2.5 w-full">
                                <Link
                                    to="/login"
                                    className="bg-[#f5c518] hover:brightness-105 text-[#0e1518] font-bold text-[13.5px] px-4 h-[44px] rounded-[16px] inline-flex items-center justify-center gap-2 transition-all shadow-[0_10px_25px_-10px_rgba(245,197,24,0.5)] whitespace-nowrap"
                                >
                                    <LogIn className="size-4 shrink-0" />
                                    <span>Giriş Yap</span>
                                </Link>
                                <Link
                                    to="/register"
                                    className="bg-[#141a1fbf] hover:bg-[#1f2830] backdrop-blur-md border border-[#ffffff2e] text-[#f9f8ff] font-medium text-[13.5px] px-4 h-[44px] rounded-[16px] inline-flex items-center justify-center gap-2 transition-colors whitespace-nowrap"
                                >
                                    <UserPlus className="size-4 text-[#f5c518] shrink-0" />
                                    <span>Kayıt Ol</span>
                                </Link>
                            </div>
                        </div>

                        {/* Right Showcase Badge Card — dynamic registration status */}
                        <div className="flex flex-col items-start lg:items-end gap-3 shrink-0">
                            <div className="bg-[#141a1f99] backdrop-blur-md border border-[#ffffff24] rounded-[20px] p-4 w-full sm:w-[270px] lg:w-[250px] flex flex-col gap-3 shadow-xl">
                                <div className="flex items-center justify-between gap-2">
                                    <span className={`text-[10px] font-bold uppercase tracking-wider ${regStatus ? regStatus.accentTextClass : 'text-[#f5c518]'}`}>
                                        Üye Kayıt Durumu
                                    </span>
                                    <span className={`size-2 rounded-full ${regStatus ? regStatus.dotClass : 'bg-[#f5c518] shadow-[0_0_10px_rgba(245,197,24,0.8)]'}`} />
                                </div>
                                <div className="flex items-center gap-3">
                                    <div className={`size-10 rounded-[12px] border flex items-center justify-center shrink-0 ${regStatus ? regStatus.iconWrapClass : 'bg-[#ffffff1a] border-[#ffffff24] text-[#f5c518]'}`}>
                                        {RegIcon ? <RegIcon className="size-5" /> : <Lock className="size-5" />}
                                    </div>
                                    <div className="flex flex-col min-w-0">
                                        <span className="text-[13px] font-semibold text-[#f9f8ff] truncate">
                                            {regStatus ? regStatus.badge : 'Yükleniyor...'}
                                        </span>
                                        <span className="text-[11.5px] text-[#959ca3] truncate">
                                            {regStatus
                                                ? (policy?.require_admin_approval ? regStatus.shortApprovalDesc : regStatus.shortDesc)
                                                : 'Kayıt politikası alınıyor'}
                                        </span>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </section>

                {/* Visitor Note Banner — matching SiteNoticeManager NoticeCard style */}
                {visitorNote && (
                    <section className="bg-[#1b1f24]/95 border border-[#f5c518]/40 rounded-[18px] p-4 sm:p-5 flex items-start sm:items-center gap-3.5 shadow-lg">
                        <div className="size-[42px] rounded-[12px] border border-[#f5c518]/35 bg-[#f5c518]/15 text-[#f5c518] flex items-center justify-center shrink-0">
                            <Megaphone className="size-5" />
                        </div>
                        <div className="flex flex-col gap-0.5 min-w-0">
                            <span className="text-[11px] font-bold uppercase tracking-wider text-[#f5c518]">
                                Bilgilendirme
                            </span>
                            <p className="text-[13.5px] text-[#f9f8ff]/90 leading-relaxed whitespace-pre-line break-words">
                                {visitorNote}
                            </p>
                        </div>
                    </section>
                )}

                {/* Capabilities Section — matching AudioPackCard & HomePage grid */}
                <section className="flex flex-col gap-4 pt-1">
                    <div className="flex items-center justify-between gap-3">
                        <div className="flex items-center gap-2.5">
                            <span className="w-[4px] h-[20px] rounded-full bg-[#f5c518]" />
                            <h2 className="font-bold text-[17px] text-[#f9f8ff]">Platformda Neler Var?</h2>
                        </div>
                        <span className="hidden sm:inline-flex items-center gap-1.5 bg-[#1f2830] border border-[#2a343c]/80 text-[#959ca3] text-[11.5px] font-medium px-3 py-1 rounded-full">
                            Üyelere Özel Özellikler
                        </span>
                    </div>

                    <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
                        {CAPABILITIES.map((item) => {
                            const Icon = item.icon;
                            return (
                                <div
                                    key={item.title}
                                    className="group relative bg-[#161e24] border border-[#2a343c]/80 hover:border-[#f5c518]/45 rounded-[18px] p-5 flex flex-col gap-3.5 transition-all duration-200 hover:-translate-y-1 overflow-hidden shadow-[0_12px_30px_-15px_rgba(0,0,0,0.5)]"
                                >
                                    <div className="absolute inset-0 bg-[radial-gradient(circle_at_100%_0%,rgba(245,197,24,0.08),transparent_55%)] opacity-60 group-hover:opacity-100 transition-opacity pointer-events-none" />

                                    <div className="relative z-10 flex items-center gap-3">
                                        <div className="size-[42px] shrink-0 rounded-[12px] bg-[#1f2830] border border-[#2a343c] group-hover:border-[#f5c518]/40 flex items-center justify-center text-[#f5c518] transition-colors">
                                            <Icon className="size-5" />
                                        </div>
                                        <h3 className="font-semibold text-[15px] leading-snug text-[#f9f8ff] group-hover:text-[#f5c518] transition-colors">
                                            {item.title}
                                        </h3>
                                    </div>

                                    <p className="relative z-10 text-[13px] text-[#959ca3] leading-relaxed">
                                        {item.desc}
                                    </p>
                                </div>
                            );
                        })}
                    </div>
                </section>
            </main>

            {/* Footer */}
            <footer className="w-full max-w-[1240px] mx-auto px-4 sm:px-6 lg:px-[28px] py-5 border-t border-[#2a343c]/60 flex flex-wrap items-center justify-between gap-3 text-[12px] text-[#959ca3]">
                <div className="flex flex-wrap items-center gap-x-4 gap-y-1">
                    <span>
                        {displayName}
                        {siteBrandTagline ? ` • ${siteBrandTagline}` : ''}
                    </span>
                    {contactEmail && (
                        <span className="inline-flex items-center gap-1.5 text-[#d5dbe0]">
                            <span className="text-[#959ca3]">İletişim:</span>
                            <a
                                href={`mailto:${contactEmail}`}
                                className="text-[#f5c518] hover:underline font-medium"
                            >
                                {contactEmail}
                            </a>
                        </span>
                    )}
                </div>
                <div className="flex flex-wrap items-center gap-3">
                    <button
                        type="button"
                        onClick={openContactModal}
                        className="text-[#f5c518] hover:underline font-medium cursor-pointer"
                    >
                        İletişim Formu
                    </button>
                    <span className="text-[#2a343c]">•</span>
                    <span>İçeriklere erişmek için giriş yapmanız gerekmektedir.</span>
                </div>
            </footer>

            {/* Contact Modal */}
            {contactOpen && (
                <div
                    className="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/75 backdrop-blur-sm"
                    onClick={() => {
                        if (!contactSubmitting) setContactOpen(false);
                    }}
                >
                    <div
                        className="relative w-full max-w-[520px] bg-[#161e24] border border-[#2a343c] rounded-[22px] shadow-[0_24px_60px_-15px_rgba(0,0,0,0.8)] overflow-hidden"
                        onClick={(e) => e.stopPropagation()}
                    >
                        <div className="flex items-start justify-between gap-4 px-6 py-5 border-b border-[#2a343c]/80">
                            <div className="flex items-center gap-3">
                                <div className="size-10 rounded-[12px] bg-[#f5c518]/15 border border-[#f5c518]/30 text-[#f5c518] flex items-center justify-center shrink-0">
                                    <Mail className="size-5" />
                                </div>
                                <div>
                                    <h3 className="font-bold text-[17px] text-[#f9f8ff]">İletişim Formu</h3>
                                    <p className="text-[12.5px] text-[#959ca3] mt-0.5">
                                        Mesajınız doğrudan yönetim ekibimize iletilir.
                                    </p>
                                </div>
                            </div>
                            <button
                                type="button"
                                disabled={contactSubmitting}
                                onClick={() => setContactOpen(false)}
                                className="size-8 rounded-[10px] bg-[#1f2830] hover:bg-[#263038] border border-[#2a343c] text-[#959ca3] hover:text-[#f9f8ff] flex items-center justify-center transition-colors cursor-pointer disabled:opacity-50"
                                aria-label="Kapat"
                            >
                                <X className="size-4" />
                            </button>
                        </div>

                        {contactSuccess ? (
                            <div className="p-6 flex flex-col items-center text-center gap-4">
                                <div className="size-12 rounded-full bg-emerald-500/15 border border-emerald-500/35 text-emerald-400 flex items-center justify-center">
                                    <CheckCircle2 className="size-6" />
                                </div>
                                <div className="flex flex-col gap-1">
                                    <h4 className="font-bold text-[16px] text-[#f9f8ff]">Mesajınız İletildi</h4>
                                    <p className="text-[13.5px] text-[#959ca3]">{contactSuccess}</p>
                                </div>
                                <button
                                    type="button"
                                    onClick={() => setContactOpen(false)}
                                    className="mt-1 px-5 py-2.5 rounded-[12px] bg-[#f5c518] hover:brightness-105 text-[#0e1518] font-bold text-[13px] transition-all cursor-pointer"
                                >
                                    Tamam
                                </button>
                            </div>
                        ) : (
                            <form onSubmit={handleContactSubmit} className="p-6 flex flex-col gap-4">
                                {contactError && (
                                    <div className="px-3.5 py-2.5 rounded-[12px] bg-[#ef4444]/10 border border-[#ef4444]/30 text-[#fca5a5] text-[13px]">
                                        {contactError}
                                    </div>
                                )}

                                <div className="flex flex-col gap-1.5">
                                    <label className="text-[12.5px] font-medium text-[#d5dbe0]">
                                        İsim Soyisim <span className="text-[#f5c518]">*</span>
                                    </label>
                                    <input
                                        type="text"
                                        required
                                        maxLength={100}
                                        value={contactForm.full_name}
                                        onChange={(e) => setContactForm((p) => ({ ...p, full_name: e.target.value }))}
                                        disabled={contactSubmitting}
                                        placeholder="Adınız Soyadınız"
                                        className="w-full rounded-[12px] bg-[#0e1518] border border-[#2a343c] focus:border-[#f5c518] outline-none px-3.5 py-2.5 text-[13.5px] text-[#f9f8ff] placeholder:text-[#959ca3]/60 disabled:opacity-60"
                                    />
                                </div>

                                <div className="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                                    <div className="flex flex-col gap-1.5">
                                        <label className="text-[12.5px] font-medium text-[#d5dbe0]">
                                            E-posta <span className="text-[#f5c518]">*</span>
                                        </label>
                                        <input
                                            type="email"
                                            required
                                            maxLength={150}
                                            value={contactForm.email}
                                            onChange={(e) => setContactForm((p) => ({ ...p, email: e.target.value }))}
                                            disabled={contactSubmitting}
                                            placeholder="ornek@mail.com"
                                            className="w-full rounded-[12px] bg-[#0e1518] border border-[#2a343c] focus:border-[#f5c518] outline-none px-3.5 py-2.5 text-[13.5px] text-[#f9f8ff] placeholder:text-[#959ca3]/60 disabled:opacity-60"
                                        />
                                    </div>
                                    <div className="flex flex-col gap-1.5">
                                        <label className="text-[12.5px] font-medium text-[#d5dbe0]">
                                            Telefon
                                        </label>
                                        <input
                                            type="tel"
                                            maxLength={40}
                                            value={contactForm.phone}
                                            onChange={(e) => setContactForm((p) => ({ ...p, phone: e.target.value }))}
                                            disabled={contactSubmitting}
                                            placeholder="05XX XXX XX XX"
                                            className="w-full rounded-[12px] bg-[#0e1518] border border-[#2a343c] focus:border-[#f5c518] outline-none px-3.5 py-2.5 text-[13.5px] text-[#f9f8ff] placeholder:text-[#959ca3]/60 disabled:opacity-60"
                                        />
                                    </div>
                                </div>

                                <div className="flex flex-col gap-1.5">
                                    <label className="text-[12.5px] font-medium text-[#d5dbe0]">
                                        Mesaj <span className="text-[#f5c518]">*</span>
                                    </label>
                                    <textarea
                                        required
                                        rows={4}
                                        maxLength={5000}
                                        value={contactForm.message}
                                        onChange={(e) => setContactForm((p) => ({ ...p, message: e.target.value }))}
                                        disabled={contactSubmitting}
                                        placeholder="İletmek istediğiniz mesajı yazınız..."
                                        className="w-full rounded-[12px] bg-[#0e1518] border border-[#2a343c] focus:border-[#f5c518] outline-none px-3.5 py-2.5 text-[13.5px] text-[#f9f8ff] placeholder:text-[#959ca3]/60 resize-y disabled:opacity-60"
                                    />
                                </div>

                                <div className="flex items-center justify-end gap-2.5 pt-1">
                                    <button
                                        type="button"
                                        disabled={contactSubmitting}
                                        onClick={() => setContactOpen(false)}
                                        className="px-4 py-2.5 rounded-[12px] text-[13px] font-medium border border-[#2a343c] bg-[#1f2830] hover:bg-[#263038] text-[#959ca3] hover:text-[#f9f8ff] transition-colors cursor-pointer disabled:opacity-50"
                                    >
                                        Vazgeç
                                    </button>
                                    <button
                                        type="submit"
                                        disabled={contactSubmitting}
                                        className="inline-flex items-center gap-2 px-5 py-2.5 rounded-[12px] text-[13px] font-bold bg-[#f5c518] hover:brightness-105 text-[#0e1518] transition-all cursor-pointer disabled:opacity-50 shadow-[0_8px_24px_-8px_rgba(245,197,24,0.45)]"
                                    >
                                        {contactSubmitting ? (
                                            <Loader2 className="size-4 animate-spin" />
                                        ) : (
                                            <Send className="size-4" />
                                        )}
                                        {contactSubmitting ? 'Gönderiliyor...' : 'Gönder'}
                                    </button>
                                </div>
                            </form>
                        )}
                    </div>
                </div>
            )}
        </div>
    );
}
