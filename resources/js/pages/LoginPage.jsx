import React, { useEffect, useState } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import { Check, EyeOff, KeyRound, Mail, MailCheck, ShieldCheck } from 'lucide-react';
import { api } from '../lib/api';
import { useApp } from '../context/AppContext';

export default function LoginPage() {
    const navigate = useNavigate();
    const { setUser, notify, siteLogo, siteBrandName, siteBrandTagline, siteLogoHeight } = useApp();
    const hasBrandText = Boolean(siteBrandName || siteBrandTagline);

    const [login, setLogin] = useState('');
    const [password, setPassword] = useState('');
    const [remember, setRemember] = useState(true);
    const [showPass, setShowPass] = useState(false);
    const [submitting, setSubmitting] = useState(false);
    const [error, setError] = useState('');
    const [resetNotice, setResetNotice] = useState(null);
    const [twoFactorChallenge, setTwoFactorChallenge] = useState(null); // { method, emailHint }
    const [twoFactorCode, setTwoFactorCode] = useState('');
    const [useRecoveryCode, setUseRecoveryCode] = useState(false);
    const [resendCooldown, setResendCooldown] = useState(0);
    const [resendingCode, setResendingCode] = useState(false);

    useEffect(() => {
        if (resendCooldown <= 0) return;
        const id = setInterval(() => {
            setResendCooldown((s) => (s > 0 ? s - 1 : 0));
        }, 1000);
        return () => clearInterval(id);
    }, [resendCooldown]);

    const handleSubmit = async (e) => {
        e.preventDefault();
        setError('');
        setResetNotice(null);
        setSubmitting(true);
        try {
            const res = await api.post('/auth/login', { login, password, remember });
            if (res?.two_factor_required) {
                setTwoFactorChallenge({
                    method: res.method || 'app',
                    emailHint: res.email_hint || '',
                });
                setResendCooldown(res.cooldown_seconds || 0);
                setTwoFactorCode('');
                setUseRecoveryCode(false);
                return;
            }
            setUser(res.user);
            notify(`Tekrar hoş geldin, ${res.user.name}!`);
            navigate(res.user?.two_factor_setup_required ? '/profil' : '/');
        } catch (err) {
            if (err?.status === 423 || err?.data?.password_reset_required) {
                setResetNotice({
                    message: err.message,
                    emailHint: err.data?.email_hint || '',
                    throttled: Boolean(err.data?.throttled),
                });
            } else {
                setError(err.message);
            }
        } finally {
            setSubmitting(false);
        }
    };

    const handleTwoFactorSubmit = async (e) => {
        e.preventDefault();
        setError('');
        setSubmitting(true);
        try {
            const payload = useRecoveryCode
                ? { recovery_code: twoFactorCode }
                : { code: twoFactorCode };
            const res = await api.post('/auth/two-factor-challenge', payload);
            setUser(res.user);
            notify(`Tekrar hoş geldin, ${res.user.name}!`);
            navigate(res.user?.two_factor_setup_required ? '/profil' : '/');
        } catch (err) {
            setError(err.message);
            if (err?.data?.challenge_expired) {
                setTwoFactorChallenge(null);
                setTwoFactorCode('');
            }
        } finally {
            setSubmitting(false);
        }
    };

    const handleResendChallengeCode = async () => {
        setResendingCode(true);
        setError('');
        try {
            const res = await api.post('/auth/two-factor-challenge/resend');
            setResendCooldown(res.cooldown_seconds || 60);
            notify(res.message || 'Doğrulama kodu tekrar gönderildi.');
        } catch (err) {
            if (err?.status === 429 && err?.data?.retry_after_seconds) {
                setResendCooldown(err.data.retry_after_seconds);
            }
            if (err?.data?.challenge_expired) {
                setTwoFactorChallenge(null);
                setTwoFactorCode('');
            }
            setError(err.message);
        } finally {
            setResendingCode(false);
        }
    };

    return (
        <div className="min-h-screen bg-[#0e1518] text-[#f9f8ff] flex flex-col lg:flex-row">
            {/* Left: Brand Showcase (Figma 24:3 - %10 küçültülmüş) */}
            <div className="relative lg:w-[752px] lg:min-h-screen h-[363px] shrink-0 overflow-hidden">
                <img
                    src="/assets/images/84c0ec94d6e945da.png"
                    alt="TSI Brand Showcase"
                    className="absolute inset-0 size-full object-cover"
                />
                <div className="absolute inset-0 bg-gradient-to-b from-[#0d141a73] to-[#0d141af0]" />

                <Link to="/" className="absolute left-[28px] lg:left-[44px] top-[28px] lg:top-[40px] flex gap-[10px] items-center z-10">
                    <img
                        src={siteLogo}
                        alt={siteBrandName || 'Site Logosu'}
                        style={{
                            height: `${siteLogoHeight}px`,
                            width: 'auto',
                            maxWidth: hasBrandText ? '160px' : '240px',
                        }}
                        className="object-contain object-left shrink-0"
                    />
                    {hasBrandText && (
                        <div className="flex flex-col items-start whitespace-nowrap">
                            {siteBrandName && (
                                <span className="font-bold leading-[22px] text-[#f9f8ff] text-[19px]">{siteBrandName}</span>
                            )}
                            {siteBrandTagline && (
                                <span className="font-medium leading-[13px] text-[#959ca3] text-[10px]">{siteBrandTagline}</span>
                            )}
                        </div>
                    )}
                </Link>

                <div className="hidden lg:flex absolute left-[44px] right-[44px] bottom-[56px] flex-col gap-[16px] items-start z-10">
                    <div className="bg-[#f5c518] px-[12px] py-[5px] rounded-[10px]">
                        <span className="font-bold text-[#0e1518] text-[11px]">TÜRKÇESESİNDİR.COM</span>
                    </div>
                    <h2 className="font-bold text-[#f9f8ff] text-[26px] leading-[34px]">
                        Binlerce Film ve Dizi İçin Stüdyo Kalitesinde Türkçe Ses Dosyaları
                    </h2>
                    <div className="flex flex-wrap gap-[10px]">
                        {['12.400+ Ses Dosyası', 'Alternatif Dublajlar', 'Ses Dönüştürücü'].map((pill) => (
                            <span
                                key={pill}
                                className="bg-[#ffffff24] backdrop-blur-sm px-[12px] py-[6px] rounded-[12px] font-medium text-[#f9f8ff] text-[12px]"
                            >
                                {pill}
                            </span>
                        ))}
                    </div>
                </div>
            </div>

            {/* Right: Login Form Container (Figma 24:30) */}
            <div className="flex-1 flex items-center justify-center p-6 lg:px-[80px] py-12">
                {twoFactorChallenge ? (
                    <form
                        onSubmit={handleTwoFactorSubmit}
                        className="bg-[#161e24] border border-[#2a343c] rounded-[24px] p-[28px] sm:p-[36px] w-full max-w-[460px] flex flex-col gap-[20px]"
                    >
                        <div className="size-12 rounded-[14px] bg-[#f5c518]/15 border border-[#f5c518]/35 flex items-center justify-center">
                            {useRecoveryCode ? (
                                <KeyRound className="size-6 text-[#f5c518]" />
                            ) : twoFactorChallenge.method === 'email' ? (
                                <Mail className="size-6 text-[#f5c518]" />
                            ) : (
                                <ShieldCheck className="size-6 text-[#f5c518]" />
                            )}
                        </div>

                        <div className="flex flex-col gap-[6px]">
                            <h1 className="font-bold text-[#f9f8ff] text-[24px] leading-tight">
                                İki Faktörlü Doğrulama
                            </h1>
                            <p className="text-[#959ca3] text-[13px] leading-relaxed">
                                {useRecoveryCode
                                    ? 'Tek kullanımlık yedek kurtarma kodlarınızdan birini girin.'
                                    : twoFactorChallenge.method === 'email'
                                        ? `E-posta adresinize (${twoFactorChallenge.emailHint}) gönderilen 6 haneli doğrulama kodunu girin.`
                                        : 'Authenticator uygulamanızdaki 6 haneli doğrulama kodunu girin.'}
                            </p>
                        </div>

                        {error && (
                            <div className="bg-[#ef4444]/15 border border-[#ef4444]/40 text-[#fca5a5] text-[13px] px-4 py-2.5 rounded-[12px]">
                                {error}
                            </div>
                        )}

                        <div className="flex flex-col gap-[6px]">
                            <label className="font-medium text-[#f9f8ff] text-[12px]">
                                {useRecoveryCode ? 'Yedek Kurtarma Kodu' : '6 Haneli Doğrulama Kodu'}
                            </label>
                            <input
                                type="text"
                                required
                                autoFocus
                                inputMode={useRecoveryCode ? 'text' : 'numeric'}
                                autoComplete="one-time-code"
                                value={twoFactorCode}
                                onChange={(e) => setTwoFactorCode(e.target.value)}
                                placeholder={useRecoveryCode ? 'XXXXX-XXXXX' : '000 000'}
                                className="bg-[#1f2830] border border-[#2a343c] focus:border-[#f5c518] rounded-[12px] px-[16px] py-[13px] text-[#f9f8ff] placeholder-[#959ca3] font-mono text-[16px] tracking-[0.2em] outline-none transition-colors"
                            />
                        </div>

                        <button
                            type="submit"
                            disabled={submitting}
                            className="bg-[#f5c518] hover:brightness-105 disabled:opacity-60 py-[14px] rounded-[14px] font-bold text-[#0e1518] text-[14px] w-full cursor-pointer transition-all"
                        >
                            {submitting ? 'Doğrulanıyor...' : 'Doğrula ve Giriş Yap'}
                        </button>

                        <div className="flex flex-wrap items-center justify-between gap-2 text-[12.5px]">
                            <div className="flex items-center gap-3">
                                <button
                                    type="button"
                                    onClick={() => {
                                        setUseRecoveryCode((v) => !v);
                                        setTwoFactorCode('');
                                        setError('');
                                    }}
                                    className="font-semibold text-[#f5c518] hover:underline cursor-pointer"
                                >
                                    {useRecoveryCode
                                        ? twoFactorChallenge.method === 'email'
                                            ? 'E-posta Kodu Kullan'
                                            : 'Authenticator Kodu Kullan'
                                        : 'Yedek Kurtarma Kodu Kullan'}
                                </button>
                                {!useRecoveryCode && twoFactorChallenge.method === 'email' && (
                                    <button
                                        type="button"
                                        disabled={resendCooldown > 0 || resendingCode}
                                        onClick={handleResendChallengeCode}
                                        className="text-[#959ca3] hover:text-[#f9f8ff] disabled:opacity-50 cursor-pointer"
                                    >
                                        {resendingCode
                                            ? 'Gönderiliyor...'
                                            : resendCooldown > 0
                                                ? `Tekrar Gönder (${resendCooldown}s)`
                                                : 'Tekrar Gönder'}
                                    </button>
                                )}
                            </div>
                            <button
                                type="button"
                                onClick={() => {
                                    setTwoFactorChallenge(null);
                                    setTwoFactorCode('');
                                    setError('');
                                }}
                                className="text-[#959ca3] hover:text-[#f9f8ff] cursor-pointer"
                            >
                                Geri Dön
                            </button>
                        </div>
                    </form>
                ) : resetNotice ? (
                    <div className="bg-[#161e24] border border-[#2a343c] rounded-[24px] p-[28px] sm:p-[36px] w-full max-w-[460px] flex flex-col gap-[20px]">
                        <div className="size-12 rounded-[14px] bg-[#f5c518]/15 border border-[#f5c518]/35 flex items-center justify-center">
                            <MailCheck className="size-6 text-[#f5c518]" />
                        </div>

                        <div className="flex flex-col gap-[8px]">
                            <h1 className="font-bold text-[#f9f8ff] text-[24px] leading-tight">
                                Yeni Şifre Belirlemeniz Gerekiyor
                            </h1>
                            <p className="text-[#959ca3] text-[13px] leading-relaxed">
                                {resetNotice.message}
                            </p>
                        </div>

                        {resetNotice.emailHint && (
                            <div className="bg-[#1f2830] border border-[#2a343c] rounded-[12px] px-4 py-3 text-[13px] text-[#d1d5db]">
                                E-posta adresi: <span className="font-semibold text-[#f5c518]">{resetNotice.emailHint}</span>
                            </div>
                        )}

                        <div className="bg-emerald-500/10 border border-emerald-500/30 text-emerald-300 text-[12.5px] px-4 py-3 rounded-[12px] leading-relaxed">
                            Gelen kutunuzu (ve gerekiyorsa spam/gereksiz klasörünü) kontrol edip bağlantıya tıklayarak yeni şifrenizi belirleyebilirsiniz.
                        </div>

                        <div className="flex flex-col gap-2.5">
                            <button
                                type="button"
                                onClick={() => setResetNotice(null)}
                                className="bg-[#f5c518] hover:brightness-105 py-[13px] rounded-[14px] font-bold text-[#0e1518] text-[14px] w-full cursor-pointer transition-all"
                            >
                                Giriş Formuna Dön
                            </button>
                            <Link
                                to="/forgot-password"
                                className="text-center text-[12.5px] font-medium text-[#959ca3] hover:text-[#f9f8ff] py-1.5"
                            >
                                Bağlantı gelmediyse tekrar gönder
                            </Link>
                        </div>
                    </div>
                ) : (
                <form
                    onSubmit={handleSubmit}
                    className="bg-[#161e24] border border-[#2a343c] rounded-[24px] p-[28px] sm:p-[36px] w-full max-w-[460px] flex flex-col gap-[20px]"
                >
                    <div className="flex flex-col gap-[6px]">
                        <h1 className="font-bold text-[#f9f8ff] text-[26px] leading-tight">Tekrar Hoş Geldiniz</h1>
                        <p className="text-[#959ca3] text-[13px]">
                            TSI hesabınıza giriş yapın ve Türkçe ses dosyalarını indirin.
                        </p>
                    </div>

                    {error && (
                        <div className="bg-[#ef4444]/15 border border-[#ef4444]/40 text-[#fca5a5] text-[13px] px-4 py-2.5 rounded-[12px]">
                            {error}
                        </div>
                    )}

                    <div className="flex flex-col gap-[6px]">
                        <label className="font-medium text-[#f9f8ff] text-[12px]">E-posta veya Kullanıcı Adı</label>
                        <input
                            type="text"
                            required
                            value={login}
                            onChange={(e) => setLogin(e.target.value)}
                            placeholder="ornek@turkcesesindir.com"
                            className="bg-[#1f2830] border border-[#2a343c] focus:border-[#f5c518] rounded-[12px] px-[16px] py-[13px] text-[#f9f8ff] placeholder-[#959ca3] text-[13px] outline-none transition-colors"
                        />
                    </div>

                    <div className="flex flex-col gap-[6px]">
                        <label className="font-medium text-[#f9f8ff] text-[12px]">Şifre</label>
                        <div className="bg-[#1f2830] border border-[#2a343c] focus-within:border-[#f5c518] rounded-[12px] px-[16px] py-[13px] flex items-center gap-[10px] transition-colors">
                            <input
                                type={showPass ? 'text' : 'password'}
                                required
                                value={password}
                                onChange={(e) => setPassword(e.target.value)}
                                placeholder="••••••••••••"
                                className="flex-1 bg-transparent text-[#f9f8ff] placeholder-[#959ca3] text-[13px] outline-none min-w-0"
                            />
                            <button
                                type="button"
                                onClick={() => setShowPass((v) => !v)}
                                className="shrink-0 cursor-pointer opacity-80 hover:opacity-100"
                            >
                                {showPass ? (
                                    <EyeOff className="size-[16px] text-[#959ca3]" />
                                ) : (
                                    <img src="/assets/images/87749e6518a5849c.svg" alt="Göster" className="size-[16px]" />
                                )}
                            </button>
                        </div>
                    </div>

                    <div className="flex items-center justify-between gap-2 text-[12px]">
                        <button
                            type="button"
                            onClick={() => setRemember((v) => !v)}
                            className="flex items-center gap-[10px] cursor-pointer text-[#959ca3]"
                        >
                            <span
                                className={`size-[16px] rounded-[4px] flex items-center justify-center transition-colors ${remember ? 'bg-[#f5c518]' : 'bg-[#1f2830] border border-[#2a343c]'
                                    }`}
                            >
                                {remember && <Check className="size-3 text-[#0e1518] stroke-[3]" />}
                            </span>
                            <span>Beni hatırla</span>
                        </button>
                        <Link
                            to="/forgot-password"
                            className="font-semibold text-[#f5c518] hover:underline"
                        >
                            Şifremi unuttum?
                        </Link>
                    </div>

                    <button
                        type="submit"
                        disabled={submitting}
                        className="bg-[#f5c518] hover:brightness-105 disabled:opacity-60 py-[14px] rounded-[14px] font-bold text-[#0e1518] text-[14px] w-full cursor-pointer transition-all"
                    >
                        {submitting ? 'Giriş Yapılıyor...' : 'Giriş Yap'}
                    </button>

                    <div className="flex items-center gap-[12px] w-full">
                        <div className="bg-[#2a343c] flex-1 h-px" />
                        <span className="text-[#959ca3] text-[12px]">veya</span>
                        <div className="bg-[#2a343c] flex-1 h-px" />
                    </div>

                    <div className="grid grid-cols-2 gap-[12px] w-full">
                        <button
                            type="button"
                            onClick={() => notify('Google OAuth yakında aktif edilecektir.')}
                            className="bg-[#1f2830] hover:bg-[#263038] border border-[#2a343c] py-[12px] rounded-[12px] font-medium text-[#f9f8ff] text-[13px] cursor-pointer transition-colors"
                        >
                            Google ile Giriş
                        </button>
                        <button
                            type="button"
                            onClick={() => notify('Discord OAuth yakında aktif edilecektir.')}
                            className="bg-[#1f2830] hover:bg-[#263038] border border-[#2a343c] py-[12px] rounded-[12px] font-medium text-[#f9f8ff] text-[13px] cursor-pointer transition-colors"
                        >
                            Discord ile Giriş
                        </button>
                    </div>

                    <div className="flex items-center justify-center gap-[6px] text-[13px]">
                        <span className="text-[#959ca3]">Henüz hesabınız yok mu?</span>
                        <Link to="/register" className="font-semibold text-[#f5c518] hover:underline">
                            Kayıt Ol
                        </Link>
                    </div>
                </form>
                )}
            </div>
        </div>
    );
}
