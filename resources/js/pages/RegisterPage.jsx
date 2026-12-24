import React, { useEffect, useState } from 'react';
import { Link, useNavigate, useSearchParams } from 'react-router-dom';
import { Check, EyeOff, Loader2, Ticket, X } from 'lucide-react';
import { api } from '../lib/api';
import { useApp } from '../context/AppContext';

export default function RegisterPage() {
    const navigate = useNavigate();
    const [searchParams] = useSearchParams();
    const { setUser, notify, siteLogo, siteBrandName, siteBrandTagline, siteLogoHeight } = useApp();
    const hasBrandText = Boolean(siteBrandName || siteBrandTagline);

    const [name, setName] = useState('');
    const [usernameStatus, setUsernameStatus] = useState('idle'); // 'idle' | 'checking' | 'available' | 'taken'
    const [usernameHint, setUsernameHint] = useState('');
    const [email, setEmail] = useState('');
    const [password, setPassword] = useState('');
    const [passwordConfirmation, setPasswordConfirmation] = useState('');
    const [inviteCode, setInviteCode] = useState(() => (searchParams.get('invite') || '').toUpperCase().trim());
    const [policy, setPolicy] = useState({ registration_mode: 'open', invite_required: false, is_closed: false });
    const [terms, setTerms] = useState(true);
    const [showPass, setShowPass] = useState(false);
    const [showPassConfirm, setShowPassConfirm] = useState(false);
    const [submitting, setSubmitting] = useState(false);
    const [error, setError] = useState('');

    useEffect(() => {
        const initialInvite = searchParams.get('invite') || '';
        const query = initialInvite ? `?invite=${encodeURIComponent(initialInvite)}` : '';
        api.get(`/auth/registration-policy${query}`)
            .then((res) => {
                setPolicy(res);
                if (res.invite_valid === false && res.invite_message) {
                    setError(res.invite_message);
                }
            })
            .catch(() => {});
    }, [searchParams]);

    useEffect(() => {
        const trimmed = name.trim();
        if (!trimmed) {
            setUsernameStatus('idle');
            setUsernameHint('');
            return;
        }
        if (!/^\p{L}/u.test(trimmed)) {
            setUsernameStatus('taken');
            setUsernameHint('Kullanıcı adı bir harf ile başlamalıdır.');
            return;
        }
        if (trimmed.length < 2) {
            setUsernameStatus('taken');
            setUsernameHint('En az 2 karakter olmalıdır.');
            return;
        }

        setUsernameStatus('checking');
        const timer = setTimeout(async () => {
            try {
                const res = await api.get(`/auth/check-username?name=${encodeURIComponent(trimmed)}`);
                setUsernameStatus(res.available ? 'available' : 'taken');
                setUsernameHint(res.message);
            } catch {
                setUsernameStatus('idle');
            }
        }, 350);

        return () => clearTimeout(timer);
    }, [name]);

    const handleSubmit = async (e) => {
        e.preventDefault();
        setError('');
        if (usernameStatus === 'taken') {
            setError(usernameHint || 'Bu kullanıcı adı kullanılamaz.');
            return;
        }
        if (password !== passwordConfirmation) {
            setError('Şifreler birbiriyle eşleşmiyor.');
            return;
        }
        if (!terms) {
            setError('Kullanım Koşulları ve Gizlilik Politikasını kabul etmelisiniz.');
            return;
        }

        setSubmitting(true);
        try {
            const res = await api.post('/auth/register', {
                name,
                email,
                password,
                password_confirmation: passwordConfirmation,
                terms,
                invite_code: inviteCode.trim() || null,
            });
            if (res.pending_approval) {
                notify(res.message);
                navigate('/login');
                return;
            }
            setUser(res.user);
            notify(res.message);
            navigate('/');
        } catch (err) {
            setError(err.message);
        } finally {
            setSubmitting(false);
        }
    };

    return (
        <div className="min-h-screen bg-[#0e1518] text-[#f9f8ff] flex flex-col lg:flex-row">
            {/* Left: Brand Showcase (Figma 24:65 - %10 küçültülmüş) */}
            <div className="relative lg:w-[752px] lg:min-h-screen h-[363px] shrink-0 overflow-hidden">
                <img
                    src="/assets/images/a9350d4af42e4a15.png"
                    alt="TSI Ücretsiz Üyelik"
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
                        <span className="font-bold text-[#0e1518] text-[11px]">ÜCRETSİZ ÜYELİK</span>
                    </div>
                    <h2 className="font-bold text-[#f9f8ff] text-[26px] leading-[34px]">
                        Ücretsiz Hesap Oluşturun, Türkçe Ses Arşivine Hemen Erişin
                    </h2>
                    <div className="flex flex-col gap-[8px]">
                        {[
                            'Günlük ücretsiz Türkçe ses dosyası indirme',
                            'Film & dizi içeriklerini favorileme',
                            'Türkçe ses dosyalarını anında format ve FPS dönüştürme',
                        ].map((item) => (
                            <div key={item} className="flex items-center gap-[10px]">
                                <img src="/assets/images/586a9ac50209fc4a.svg" alt="" className="size-[16px] shrink-0" />
                                <span className="font-medium text-[#f9f8ff] text-[13px]">{item}</span>
                            </div>
                        ))}
                    </div>
                </div>
            </div>

            {/* Right: Register Form Container (Figma 24:98) */}
            <div className="flex-1 flex items-center justify-center p-6 lg:px-[80px] py-12">
                <form
                    onSubmit={handleSubmit}
                    className="bg-[#161e24] border border-[#2a343c] rounded-[24px] px-[28px] sm:px-[36px] py-[32px] w-full max-w-[480px] flex flex-col gap-[18px]"
                >
                    <div className="flex flex-col gap-[4px]">
                        <h1 className="font-bold text-[#f9f8ff] text-[26px] leading-tight">Hesap Oluştur</h1>
                        <p className="text-[#959ca3] text-[13px]">TürkçeSesİndir.com (TSI) dünyasına katılın.</p>
                    </div>

                    {error && (
                        <div className="bg-[#ef4444]/15 border border-[#ef4444]/40 text-[#fca5a5] text-[13px] px-4 py-2.5 rounded-[12px]">
                            {error}
                        </div>
                    )}

                    <div className="flex flex-col gap-[6px]">
                        <div className="flex items-center justify-between">
                            <label className="font-medium text-[#f9f8ff] text-[12px]">Kullanıcı Adı</label>
                            {usernameHint && usernameStatus !== 'idle' && (
                                <span
                                    className={`text-[11px] font-medium ${
                                        usernameStatus === 'available'
                                            ? 'text-emerald-400'
                                            : usernameStatus === 'taken'
                                            ? 'text-[#ef4444]'
                                            : 'text-[#959ca3]'
                                    }`}
                                >
                                    {usernameHint}
                                </span>
                            )}
                        </div>
                        <div
                            className={`bg-[#1f2830] border rounded-[12px] px-[14px] py-[12px] flex items-center gap-[10px] transition-colors ${
                                usernameStatus === 'available'
                                    ? 'border-emerald-500/60'
                                    : usernameStatus === 'taken'
                                    ? 'border-[#ef4444]/60'
                                    : 'border-[#2a343c] focus-within:border-[#f5c518]'
                            }`}
                        >
                            <input
                                type="text"
                                required
                                value={name}
                                onChange={(e) => setName(e.target.value)}
                                placeholder="yuki_r"
                                className="flex-1 bg-transparent text-[#f9f8ff] placeholder-[#959ca3] text-[13px] outline-none min-w-0"
                            />
                            {usernameStatus === 'checking' && (
                                <Loader2 className="size-[16px] text-[#959ca3] animate-spin shrink-0" />
                            )}
                            {usernameStatus === 'available' && (
                                <Check className="size-[17px] text-emerald-400 stroke-[2.5] shrink-0" />
                            )}
                            {usernameStatus === 'taken' && (
                                <X className="size-[17px] text-[#ef4444] stroke-[2.5] shrink-0" />
                            )}
                        </div>
                    </div>

                    <div className="flex flex-col gap-[6px]">
                        <label className="font-medium text-[#f9f8ff] text-[12px]">E-posta Adresi</label>
                        <input
                            type="email"
                            required
                            value={email}
                            onChange={(e) => setEmail(e.target.value)}
                            placeholder="ornek@turkcesesindir.com"
                            className="bg-[#1f2830] border border-[#2a343c] focus:border-[#f5c518] rounded-[12px] px-[14px] py-[12px] text-[#f9f8ff] placeholder-[#959ca3] text-[13px] outline-none transition-colors"
                        />
                    </div>

                    {policy.is_closed ? (
                        <div className="rounded-[12px] border border-[#ef4444]/40 bg-[#ef4444]/10 px-[14px] py-[12px] text-[12px] text-[#fca5a5]">
                            Yeni üye kayıtları şu anda kapalıdır.
                        </div>
                    ) : (
                        <div className="flex flex-col gap-[6px]">
                            <div className="flex items-center justify-between">
                                <label className="font-medium text-[#f9f8ff] text-[12px] flex items-center gap-[6px]">
                                    <Ticket className="size-[13px] text-[#f5c518]" />
                                    Davetiye Kodu
                                </label>
                                <span className="text-[11px] text-[#959ca3]">
                                    {policy.invite_required ? 'Zorunlu' : 'İsteğe bağlı'}
                                </span>
                            </div>
                            <input
                                type="text"
                                required={policy.invite_required}
                                value={inviteCode}
                                onChange={(e) => setInviteCode(e.target.value.toUpperCase())}
                                placeholder="TSI-XXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXX"
                                className="bg-[#1f2830] border border-[#2a343c] focus:border-[#f5c518] rounded-[12px] px-[14px] py-[12px] text-[#f9f8ff] placeholder-[#959ca3] text-[13px] font-mono outline-none transition-colors"
                            />
                        </div>
                    )}

                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-[12px]">
                        <div className="flex flex-col gap-[6px]">
                            <label className="font-medium text-[#f9f8ff] text-[12px]">Şifre</label>
                            <div className="bg-[#1f2830] border border-[#2a343c] focus-within:border-[#f5c518] rounded-[12px] px-[14px] py-[12px] flex items-center gap-[10px]">
                                <input
                                    type={showPass ? 'text' : 'password'}
                                    required
                                    minLength={6}
                                    value={password}
                                    onChange={(e) => setPassword(e.target.value)}
                                    placeholder="••••••••"
                                    className="flex-1 bg-transparent text-[#f9f8ff] placeholder-[#959ca3] text-[13px] outline-none min-w-0"
                                />
                                <button
                                    type="button"
                                    onClick={() => setShowPass((v) => !v)}
                                    className="shrink-0 cursor-pointer"
                                >
                                    {showPass ? (
                                        <EyeOff className="size-[16px] text-[#959ca3]" />
                                    ) : (
                                        <img src="/assets/images/87749e6518a5849c.svg" alt="" className="size-[16px]" />
                                    )}
                                </button>
                            </div>
                        </div>

                        <div className="flex flex-col gap-[6px]">
                            <label className="font-medium text-[#f9f8ff] text-[12px]">Şifre Tekrar</label>
                            <div className="bg-[#1f2830] border border-[#2a343c] focus-within:border-[#f5c518] rounded-[12px] px-[14px] py-[12px] flex items-center gap-[10px]">
                                <input
                                    type={showPassConfirm ? 'text' : 'password'}
                                    required
                                    minLength={6}
                                    value={passwordConfirmation}
                                    onChange={(e) => setPasswordConfirmation(e.target.value)}
                                    placeholder="••••••••"
                                    className="flex-1 bg-transparent text-[#f9f8ff] placeholder-[#959ca3] text-[13px] outline-none min-w-0"
                                />
                                <button
                                    type="button"
                                    onClick={() => setShowPassConfirm((v) => !v)}
                                    className="shrink-0 cursor-pointer"
                                >
                                    {showPassConfirm ? (
                                        <EyeOff className="size-[16px] text-[#959ca3]" />
                                    ) : (
                                        <img src="/assets/images/87749e6518a5849c.svg" alt="" className="size-[16px]" />
                                    )}
                                </button>
                            </div>
                        </div>
                    </div>

                    <button
                        type="button"
                        onClick={() => setTerms((v) => !v)}
                        className="flex items-center gap-[10px] text-left cursor-pointer"
                    >
                        <span
                            className={`size-[16px] rounded-[4px] shrink-0 flex items-center justify-center transition-colors ${
                                terms ? 'bg-[#f5c518]' : 'bg-[#1f2830] border border-[#2a343c]'
                            }`}
                        >
                            {terms && <Check className="size-3 text-[#0e1518] stroke-[3]" />}
                        </span>
                        <span className="text-[#959ca3] text-[12px]">
                            Kullanım Koşulları ve Gizlilik Politikası'nı kabul ediyorum.
                        </span>
                    </button>

                    <button
                        type="submit"
                        disabled={submitting || policy.is_closed}
                        className="bg-[#f5c518] hover:brightness-105 disabled:opacity-60 py-[14px] rounded-[14px] font-bold text-[#0e1518] text-[14px] w-full cursor-pointer transition-all"
                    >
                        {submitting ? 'Hesap Oluşturuluyor...' : 'Kayıt Ol'}
                    </button>

                    <div className="flex items-center gap-[12px] w-full">
                        <div className="bg-[#2a343c] flex-1 h-px" />
                        <span className="text-[#959ca3] text-[12px]">veya</span>
                        <div className="bg-[#2a343c] flex-1 h-px" />
                    </div>

                    <button
                        type="button"
                        onClick={() => notify('Google ile Hızlı Kayıt yakında aktif edilecektir.')}
                        className="bg-[#1f2830] hover:bg-[#263038] border border-[#2a343c] py-[12px] rounded-[12px] font-medium text-[#f9f8ff] text-[13px] w-full cursor-pointer transition-colors"
                    >
                        Google ile Hızlı Kayıt
                    </button>

                    <div className="flex items-center justify-center gap-[6px] text-[13px]">
                        <span className="text-[#959ca3]">Zaten hesabınız var mı?</span>
                        <Link to="/login" className="font-semibold text-[#f5c518] hover:underline">
                            Giriş Yap
                        </Link>
                    </div>
                </form>
            </div>
        </div>
    );
}
