import React from 'react';
import { Link } from 'react-router-dom';
import { Shield, Lock, AudioWaveform, Subtitles, Film, UserPlus, LogIn, Sparkles } from 'lucide-react';
import { useApp } from '../context/AppContext';

export default function PrivateLandingPage() {
    const { siteLogo, siteBrandName, siteBrandTagline, siteLogoHeight } = useApp();

    const displayName = siteBrandName || 'TSI';
    const displayTagline = siteBrandTagline || 'Özel Erişim Platformu';

    return (
        <div className="min-h-screen bg-[#0e1518] text-[#f9f8ff] flex flex-col justify-between relative overflow-hidden">
            {/* Subtle ambient glow */}
            <div className="pointer-events-none absolute -top-40 left-1/2 -translate-x-1/2 w-[680px] h-[360px] rounded-full bg-[#f5c518]/[0.06] blur-[120px]" />

            {/* Top Header */}
            <header className="relative z-10 w-full max-w-[1080px] mx-auto px-5 sm:px-8 py-5 flex items-center justify-between gap-4 border-b border-[#2a343c]/60">
                <Link to="/" className="flex items-center gap-3 min-w-0">
                    <img
                        src={siteLogo}
                        alt={displayName}
                        style={{ height: `${Math.min(Math.max(siteLogoHeight || 32, 24), 48)}px`, width: 'auto' }}
                        className="object-contain shrink-0"
                    />
                    {(siteBrandName || siteBrandTagline) && (
                        <div className="flex flex-col min-w-0">
                            {siteBrandName && (
                                <span className="font-bold text-[18px] leading-tight text-[#f9f8ff] truncate">
                                    {siteBrandName}
                                </span>
                            )}
                            {siteBrandTagline && (
                                <span className="text-[11px] font-medium text-[#959ca3] truncate">
                                    {siteBrandTagline}
                                </span>
                            )}
                        </div>
                    )}
                </Link>

                <div className="flex items-center gap-2.5 shrink-0">
                    <Link
                        to="/login"
                        className="inline-flex items-center gap-2 px-4 py-2 rounded-[10px] bg-[#161e24] hover:bg-[#1f2830] border border-[#2a343c] text-[#f9f8ff] text-[13px] font-semibold transition-colors"
                    >
                        <LogIn className="size-4 text-[#f5c518]" />
                        <span>Giriş Yap</span>
                    </Link>
                    <Link
                        to="/register"
                        className="inline-flex items-center gap-2 px-4 py-2 rounded-[10px] bg-[#f5c518] hover:brightness-105 text-[#0e1518] text-[13px] font-bold transition-all"
                    >
                        <UserPlus className="size-4" />
                        <span>Kayıt Ol</span>
                    </Link>
                </div>
            </header>

            {/* Main Private Dashboard */}
            <main className="relative z-10 flex-1 flex items-center justify-center px-5 sm:px-8 py-12">
                <div className="w-full max-w-[920px] flex flex-col gap-7">
                    <div className="bg-[#161e24]/90 border border-[#2a343c] rounded-[22px] p-6 sm:p-10 shadow-2xl">
                        <div className="inline-flex items-center gap-2 px-3 py-1 rounded-full bg-[#f5c518]/10 border border-[#f5c518]/25 text-[#f5c518] text-[12px] font-semibold mb-5">
                            <Lock className="size-3.5" />
                            <span>Özel Erişim • Üyelere Özel Platform</span>
                        </div>

                        <h1 className="text-[26px] sm:text-[34px] font-bold tracking-tight text-[#f9f8ff] leading-tight">
                            {displayName} — Özel Türkçe Dublaj Ses &amp; Medya Arşivi
                        </h1>

                        <p className="mt-3.5 text-[14.5px] sm:text-[15.5px] text-[#959ca3] leading-relaxed max-w-2xl">
                            Bu platform yalnızca kayıtlı üyelerin erişimine açıktır. Film, dizi ve belgeseller için
                            senkronize edilmiş yüksek kaliteli Türkçe dublaj ses dosyaları, altyazı paketleri ve
                            tarayıcı tabanlı ses dönüştürme araçları sunuyoruz.
                        </p>

                        <div className="mt-7 flex flex-wrap items-center gap-3">
                            <Link
                                to="/login"
                                className="inline-flex items-center gap-2 px-6 py-3 rounded-[12px] bg-[#f5c518] hover:brightness-105 text-[#0e1518] text-[14px] font-bold transition-all shadow-lg shadow-[#f5c518]/10"
                            >
                                <LogIn className="size-4" />
                                <span>Üye Girişi Yap</span>
                            </Link>
                            <Link
                                to="/register"
                                className="inline-flex items-center gap-2 px-6 py-3 rounded-[12px] bg-[#1f2830] hover:bg-[#263038] border border-[#2a343c] text-[#f9f8ff] text-[14px] font-semibold transition-colors"
                            >
                                <UserPlus className="size-4 text-[#f5c518]" />
                                <span>Hesap Oluştur</span>
                            </Link>
                        </div>
                    </div>

                    {/* Core Capabilities Summary */}
                    <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3.5">
                        <div className="bg-[#161e24]/80 border border-[#2a343c] rounded-[16px] p-4.5 flex flex-col gap-2">
                            <div className="size-9 rounded-[10px] bg-[#f5c518]/10 border border-[#f5c518]/20 flex items-center justify-center text-[#f5c518]">
                                <Film className="size-4" />
                            </div>
                            <h2 className="font-semibold text-[14px] text-[#f9f8ff]">Senkronize Ses Arşivi</h2>
                            <p className="text-[12.5px] text-[#959ca3] leading-relaxed">
                                Film, dizi ve belgeseller için sürüm uyumlu Türkçe dublaj ses dosyaları ve toplu paketler.
                            </p>
                        </div>

                        <div className="bg-[#161e24]/80 border border-[#2a343c] rounded-[16px] p-4.5 flex flex-col gap-2">
                            <div className="size-9 rounded-[10px] bg-[#f5c518]/10 border border-[#f5c518]/20 flex items-center justify-center text-[#f5c518]">
                                <Subtitles className="size-4" />
                            </div>
                            <h2 className="font-semibold text-[14px] text-[#f9f8ff]">Çoklu Format &amp; Altyazı</h2>
                            <p className="text-[12.5px] text-[#959ca3] leading-relaxed">
                                AC3, EAC3, DTS, TrueHD ve çeşitli altyazı formatlarıyla eksiksiz teknik uyumluluk.
                            </p>
                        </div>

                        <div className="bg-[#161e24]/80 border border-[#2a343c] rounded-[16px] p-4.5 flex flex-col gap-2">
                            <div className="size-9 rounded-[10px] bg-[#f5c518]/10 border border-[#f5c518]/20 flex items-center justify-center text-[#f5c518]">
                                <AudioWaveform className="size-4" />
                            </div>
                            <h2 className="font-semibold text-[14px] text-[#f9f8ff]">Ses Dönüştürücü</h2>
                            <p className="text-[12.5px] text-[#959ca3] leading-relaxed">
                                Video dosyalarından ses/altyazı ayıklama ve format dönüştürme için entegre araçlar.
                            </p>
                        </div>

                        <div className="bg-[#161e24]/80 border border-[#2a343c] rounded-[16px] p-4.5 flex flex-col gap-2">
                            <div className="size-9 rounded-[10px] bg-[#f5c518]/10 border border-[#f5c518]/20 flex items-center justify-center text-[#f5c518]">
                                <Shield className="size-4" />
                            </div>
                            <h2 className="font-semibold text-[14px] text-[#f9f8ff]">Gizlilik Odaklı Yapı</h2>
                            <p className="text-[12.5px] text-[#959ca3] leading-relaxed">
                                Arama motorlarına ve dış taramalara tamamen kapalı, yalnızca üyelere açık erişim.
                            </p>
                        </div>
                    </div>
                </div>
            </main>

            {/* Minimal Footer */}
            <footer className="relative z-10 w-full max-w-[1080px] mx-auto px-5 sm:px-8 py-4 border-t border-[#2a343c]/60 flex flex-wrap items-center justify-between gap-2 text-[12px] text-[#959ca3]">
                <span className="flex items-center gap-1.5">
                    <Sparkles className="size-3.5 text-[#f5c518]" />
                    <span>{displayName} • {displayTagline}</span>
                </span>
                <span>İçeriklere erişmek için giriş yapmanız gerekmektedir.</span>
            </footer>
        </div>
    );
}
