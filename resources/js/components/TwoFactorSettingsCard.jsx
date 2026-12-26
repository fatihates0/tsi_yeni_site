import React, { useCallback, useEffect, useState } from 'react';
import {
    AlertTriangle,
    Check,
    Copy,
    Download,
    KeyRound,
    Mail,
    RefreshCw,
    ShieldCheck,
    ShieldOff,
    Smartphone,
} from 'lucide-react';
import { api } from '../lib/api';
import { useApp } from '../context/AppContext';

const inputCls =
    'bg-[#1f2830] border border-[#2a343c] focus:border-[#f5c518] rounded-[12px] px-[14px] py-[11px] text-[#f9f8ff] placeholder-[#6c757d] text-[13px] outline-none w-full';

export default function TwoFactorSettingsCard() {
    const { user, setUser, notify } = useApp();

    const [loading, setLoading] = useState(true);
    const [status, setStatus] = useState({
        enabled: Boolean(user?.two_factor_enabled),
        method: user?.two_factor_method || null,
        pending_setup: false,
        confirmed_at: null,
        recovery_codes_remaining: 0,
        required_by_policy: Boolean(user?.two_factor_required_by_policy),
        setup_required: Boolean(user?.two_factor_setup_required),
        requirement_reason: null,
        email_hint: '',
    });

    // Method selector & Setup state
    const [showSetupPanel, setShowSetupPanel] = useState(Boolean(user?.two_factor_setup_required));
    const [selectedMethod, setSelectedMethod] = useState('app');
    const [setupData, setSetupData] = useState(null); // { method: 'app'|'email', ... }
    const [startingSetup, setStartingSetup] = useState(false);
    const [confirmCode, setConfirmCode] = useState('');
    const [confirming, setConfirming] = useState(false);
    const [copiedSecret, setCopiedSecret] = useState(false);
    const [setupCooldown, setSetupCooldown] = useState(0);
    const [resendingSetup, setResendingSetup] = useState(false);

    // Recovery codes state
    const [recoveryCodes, setRecoveryCodes] = useState(null);
    const [showRecoveryPrompt, setShowRecoveryPrompt] = useState(false);
    const [recoveryPassword, setRecoveryPassword] = useState('');
    const [loadingRecovery, setLoadingRecovery] = useState(false);
    const [copiedCodes, setCopiedCodes] = useState(false);

    // Disable state
    const [showDisableForm, setShowDisableForm] = useState(false);
    const [disableForm, setDisableForm] = useState({ password: '', code: '' });
    const [disabling, setDisabling] = useState(false);
    const [disableCooldown, setDisableCooldown] = useState(0);
    const [sendingDisableCode, setSendingDisableCode] = useState(false);

    const fetchStatus = useCallback(async () => {
        setLoading(true);
        try {
            const res = await api.get('/profile/two-factor');
            setStatus(res);
            if (res.setup_required || res.pending_setup) {
                setShowSetupPanel(true);
            }
        } catch (err) {
            notify(err.message || '2FA durumu alınamadı.', 'error');
        } finally {
            setLoading(false);
        }
    }, [notify]);

    useEffect(() => {
        fetchStatus();
    }, [fetchStatus]);

    useEffect(() => {
        if (setupCooldown <= 0) return;
        const id = setInterval(() => {
            setSetupCooldown((s) => (s > 0 ? s - 1 : 0));
        }, 1000);
        return () => clearInterval(id);
    }, [setupCooldown]);

    useEffect(() => {
        if (disableCooldown <= 0) return;
        const id = setInterval(() => {
            setDisableCooldown((s) => (s > 0 ? s - 1 : 0));
        }, 1000);
        return () => clearInterval(id);
    }, [disableCooldown]);

    const handleStartSetup = async (methodOverride) => {
        const method = methodOverride || selectedMethod;
        setStartingSetup(true);
        try {
            const res = await api.post('/profile/two-factor/setup', { method });
            setSetupData(res);
            setConfirmCode('');
            if (res?.method === 'email') {
                setSetupCooldown(res.cooldown_seconds || 60);
                notify(`Doğrulama kodu e-posta adresinize (${res.email_hint}) gönderildi.`);
            }
        } catch (err) {
            if (err?.status === 429 && err?.data?.retry_after_seconds) {
                setSetupCooldown(err.data.retry_after_seconds);
            }
            notify(err.message || '2FA kurulumu başlatılamadı.', 'error');
        } finally {
            setStartingSetup(false);
        }
    };

    const handleResendSetupCode = async () => {
        setResendingSetup(true);
        try {
            const res = await api.post('/profile/two-factor/resend');
            setSetupCooldown(res.cooldown_seconds || 60);
            notify(res.message || 'Doğrulama kodu tekrar gönderildi.');
        } catch (err) {
            if (err?.status === 429 && err?.data?.retry_after_seconds) {
                setSetupCooldown(err.data.retry_after_seconds);
            }
            notify(err.message || 'Kod tekrar gönderilemedi.', 'error');
        } finally {
            setResendingSetup(false);
        }
    };

    const handleConfirmSetup = async (e) => {
        e.preventDefault();
        setConfirming(true);
        try {
            const res = await api.post('/profile/two-factor/confirm', { code: confirmCode });
            setRecoveryCodes(res.recovery_codes || []);
            setSetupData(null);
            setShowSetupPanel(false);
            setConfirmCode('');
            setSetupCooldown(0);
            setUser((prev) =>
                prev
                    ? {
                          ...prev,
                          two_factor_enabled: true,
                          two_factor_method: res.method || selectedMethod,
                          two_factor_setup_required: false,
                      }
                    : prev
            );
            await fetchStatus();
            notify(res.message || '2FA etkinleştirildi.');
        } catch (err) {
            notify(err.message || 'Doğrulama kodu geçersiz.', 'error');
        } finally {
            setConfirming(false);
        }
    };

    const handleCopySecret = async () => {
        if (!setupData?.secret) return;
        try {
            await navigator.clipboard.writeText(setupData.secret);
            setCopiedSecret(true);
            setTimeout(() => setCopiedSecret(false), 2000);
        } catch {
            notify('Kopyalama başarısız oldu.', 'error');
        }
    };

    const handleViewRecoveryCodes = async (e) => {
        e.preventDefault();
        setLoadingRecovery(true);
        try {
            const res = await api.post('/profile/two-factor/recovery-codes', {
                password: recoveryPassword,
            });
            setRecoveryCodes(res.recovery_codes || []);
            setShowRecoveryPrompt(false);
            setRecoveryPassword('');
        } catch (err) {
            notify(err.message || 'Yedek kodlar alınamadı.', 'error');
        } finally {
            setLoadingRecovery(false);
        }
    };

    const handleRegenerateRecoveryCodes = async () => {
        if (!recoveryPassword.trim()) {
            notify('Yenilemek için mevcut şifrenizi girin.', 'error');
            return;
        }
        setLoadingRecovery(true);
        try {
            const res = await api.post('/profile/two-factor/recovery-codes/regenerate', {
                password: recoveryPassword,
            });
            setRecoveryCodes(res.recovery_codes || []);
            setShowRecoveryPrompt(false);
            setRecoveryPassword('');
            await fetchStatus();
            notify(res.message || 'Yeni yedek kodlar oluşturuldu.');
        } catch (err) {
            notify(err.message || 'Yedek kodlar yenilenemedi.', 'error');
        } finally {
            setLoadingRecovery(false);
        }
    };

    const handleCopyRecoveryCodes = async () => {
        if (!recoveryCodes?.length) return;
        try {
            await navigator.clipboard.writeText(recoveryCodes.join('\n'));
            setCopiedCodes(true);
            setTimeout(() => setCopiedCodes(false), 2000);
        } catch {
            notify('Kopyalama başarısız oldu.', 'error');
        }
    };

    const handleDownloadRecoveryCodes = () => {
        if (!recoveryCodes?.length) return;
        const text = [
            'TSI - İki Faktörlü Doğrulama (2FA) Yedek Kurtarma Kodları',
            `Hesap: ${user?.email || ''}`,
            `Tarih: ${new Date().toLocaleString('tr-TR')}`,
            '',
            'Her kod yalnızca bir kez kullanılabilir. Güvenli bir yerde saklayın:',
            '',
            ...recoveryCodes,
        ].join('\n');

        const blob = new Blob([text], { type: 'text/plain;charset=utf-8' });
        const url = URL.createObjectURL(blob);
        const a = document.createElement('a');
        a.href = url;
        a.download = 'tsi-2fa-yedek-kodlar.txt';
        a.click();
        URL.revokeObjectURL(url);
    };

    const handleSendDisableCode = async () => {
        setSendingDisableCode(true);
        try {
            const res = await api.post('/profile/two-factor/disable-code');
            setDisableCooldown(res.cooldown_seconds || 60);
            notify(res.message || 'Doğrulama kodu e-posta adresinize gönderildi.');
        } catch (err) {
            if (err?.status === 429 && err?.data?.retry_after_seconds) {
                setDisableCooldown(err.data.retry_after_seconds);
            }
            notify(err.message || 'Kod gönderilemedi.', 'error');
        } finally {
            setSendingDisableCode(false);
        }
    };

    const handleDisable = async (e) => {
        e.preventDefault();
        setDisabling(true);
        try {
            const res = await api.delete('/profile/two-factor', disableForm);
            setShowDisableForm(false);
            setShowSetupPanel(false);
            setDisableForm({ password: '', code: '' });
            setRecoveryCodes(null);
            setDisableCooldown(0);
            setUser((prev) =>
                prev
                    ? {
                          ...prev,
                          two_factor_enabled: false,
                          two_factor_method: null,
                          two_factor_setup_required: Boolean(prev.two_factor_required_by_policy),
                      }
                    : prev
            );
            await fetchStatus();
            notify(res.message || '2FA devre dışı bırakıldı.');
        } catch (err) {
            notify(err.message || '2FA devre dışı bırakılamadı.', 'error');
        } finally {
            setDisabling(false);
        }
    };

    const methodLabel = status.method === 'email' ? 'E-posta Doğrulaması' : 'Authenticator Uygulaması';
    const isToggleOn = status.enabled ? !showDisableForm : showSetupPanel;

    const handleMasterToggle = () => {
        if (loading) return;
        if (status.enabled) {
            if (status.required_by_policy) return;
            setShowDisableForm((v) => !v);
            setShowRecoveryPrompt(false);
            return;
        }
        setShowSetupPanel((prev) => {
            const next = !prev;
            if (!next) {
                setSetupData(null);
                setConfirmCode('');
            }
            return next;
        });
    };

    return (
        <div className="bg-[#161e24] border border-[#2a343c]/50 p-[24px] rounded-[20px] flex flex-col gap-5">
            <div className="flex flex-wrap items-center justify-between gap-3">
                <div className="flex items-center gap-3">
                    <div
                        className={`size-10 rounded-[12px] flex items-center justify-center border ${
                            status.enabled
                                ? 'bg-emerald-500/15 border-emerald-500/30 text-emerald-400'
                                : 'bg-[#f5c518]/15 border-[#f5c518]/30 text-[#f5c518]'
                        }`}
                    >
                        {status.enabled ? (
                            <ShieldCheck className="size-5" />
                        ) : selectedMethod === 'email' ? (
                            <Mail className="size-5" />
                        ) : (
                            <Smartphone className="size-5" />
                        )}
                    </div>
                    <div>
                        <h3 className="font-semibold text-[#f9f8ff] text-[18px]">
                            İki Faktörlü Doğrulama (2FA)
                        </h3>
                        <p className="text-[12px] text-[#959ca3]">
                            Authenticator uygulaması (QR/Kod) veya e-posta doğrulama kodu ile hesabınızı koruyun.
                        </p>
                    </div>
                </div>

                {!loading && (
                    <div className="flex items-center gap-3">
                        {status.enabled && (
                            <span className="px-3 py-1 rounded-full text-[11px] font-semibold bg-[#1f2830] border border-[#2a343c] text-[#d1d5db]">
                                {methodLabel}
                            </span>
                        )}
                        <span
                            className={`px-3 py-1 rounded-full text-[11px] font-bold border ${
                                status.enabled
                                    ? 'bg-emerald-500/15 border-emerald-500/35 text-emerald-300'
                                    : status.setup_required
                                        ? 'bg-red-500/15 border-red-500/35 text-red-300'
                                        : 'bg-[#1f2830] border-[#2a343c] text-[#959ca3]'
                            }`}
                        >
                            {status.enabled ? 'Etkin' : status.setup_required ? 'Kurulum Zorunlu' : 'Devre Dışı'}
                        </span>
                        <button
                            type="button"
                            role="switch"
                            aria-checked={isToggleOn}
                            aria-label="2FA Aç / Kapat"
                            disabled={status.enabled && status.required_by_policy}
                            onClick={handleMasterToggle}
                            title={
                                status.enabled && status.required_by_policy
                                    ? 'Zorunlu 2FA politikası nedeniyle kapatılamaz'
                                    : isToggleOn
                                        ? "2FA'yı Kapat"
                                        : "2FA'yı Aç"
                            }
                            className={`relative inline-flex h-[26px] w-[48px] shrink-0 items-center rounded-full transition-colors cursor-pointer disabled:opacity-45 disabled:cursor-not-allowed ${
                                isToggleOn ? 'bg-[#f5c518]' : 'bg-[#2a343c]'
                            }`}
                        >
                            <span
                                className={`inline-block size-[20px] transform rounded-full bg-[#0e1518] transition-transform ${
                                    isToggleOn ? 'translate-x-[24px]' : 'translate-x-[3px]'
                                }`}
                            />
                        </button>
                    </div>
                )}
            </div>

            {status.required_by_policy && (
                <div
                    className={`rounded-[14px] px-4 py-3 text-[12.5px] flex items-start gap-2.5 border ${
                        status.setup_required
                            ? 'bg-amber-500/12 border-amber-500/40 text-amber-200'
                            : 'bg-[#1f2830] border-[#2a343c] text-[#d1d5db]'
                    }`}
                >
                    <AlertTriangle className="size-4 text-amber-400 shrink-0 mt-0.5" />
                    <div>
                        <p className="font-semibold text-[#f9f8ff]">Zorunlu 2FA Politikası Aktif</p>
                        <p className="text-[12px] text-[#959ca3] mt-0.5">
                            {status.requirement_reason}
                            {status.setup_required && ' Sitenin diğer bölümlerine erişebilmek için kurulumu tamamlamalısınız.'}
                        </p>
                    </div>
                </div>
            )}

            {/* Newly generated or viewed recovery codes */}
            {recoveryCodes && (
                <div className="bg-[#12191e] border border-[#f5c518]/35 rounded-[16px] p-5 flex flex-col gap-4">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <div>
                            <h4 className="font-semibold text-[#f9f8ff] text-[15px]">
                                Yedek Kurtarma Kodlarınız
                            </h4>
                            <p className="text-[12px] text-[#959ca3]">
                                Doğrulama yönteminize erişemezseniz bu tek kullanımlık kodlarla giriş yapabilirsiniz.
                            </p>
                        </div>
                        <div className="flex items-center gap-2">
                            <button
                                type="button"
                                onClick={handleCopyRecoveryCodes}
                                className="flex items-center gap-1.5 bg-[#1f2830] hover:bg-[#263038] border border-[#2a343c] text-[#f9f8ff] text-[12px] font-medium px-3 py-1.5 rounded-[10px] cursor-pointer"
                            >
                                {copiedCodes ? <Check className="size-3.5 text-emerald-400" /> : <Copy className="size-3.5" />}
                                {copiedCodes ? 'Kopyalandı' : 'Kopyala'}
                            </button>
                            <button
                                type="button"
                                onClick={handleDownloadRecoveryCodes}
                                className="flex items-center gap-1.5 bg-[#1f2830] hover:bg-[#263038] border border-[#2a343c] text-[#f9f8ff] text-[12px] font-medium px-3 py-1.5 rounded-[10px] cursor-pointer"
                            >
                                <Download className="size-3.5" />
                                .TXT İndir
                            </button>
                        </div>
                    </div>

                    <div className="grid grid-cols-2 sm:grid-cols-4 gap-2.5">
                        {recoveryCodes.map((code) => (
                            <div
                                key={code}
                                className="bg-[#1b242b] border border-[#2a343c] rounded-[10px] px-3 py-2 text-center font-mono text-[13px] font-semibold text-[#f5c518] tracking-wider select-all"
                            >
                                {code}
                            </div>
                        ))}
                    </div>

                    <button
                        type="button"
                        onClick={() => setRecoveryCodes(null)}
                        className="self-end text-[12px] text-[#959ca3] hover:text-[#f9f8ff] cursor-pointer"
                    >
                        Kodları Gizle
                    </button>
                </div>
            )}

            {/* Disabled state: Method selection (shown when toggle is ON) */}
            {!loading && !status.enabled && showSetupPanel && !setupData && (
                <div className="flex flex-col gap-4 bg-[#12191e] border border-[#2a343c]/70 rounded-[16px] p-4">
                    <div className="grid grid-cols-1 md:grid-cols-2 gap-3">
                        <button
                            type="button"
                            onClick={() => setSelectedMethod('app')}
                            className={`text-left rounded-[14px] p-4 border transition-all cursor-pointer flex items-start gap-3 ${
                                selectedMethod === 'app'
                                    ? 'bg-[#f5c518]/12 border-[#f5c518]'
                                    : 'bg-[#161e24] border-[#2a343c] hover:border-[#3b4752]'
                            }`}
                        >
                            <Smartphone
                                className={`size-5 shrink-0 mt-0.5 ${
                                    selectedMethod === 'app' ? 'text-[#f5c518]' : 'text-[#959ca3]'
                                }`}
                            />
                            <div className="flex-1 min-w-0">
                                <div className="flex items-center justify-between gap-2">
                                    <span className="font-semibold text-[13.5px] text-[#f9f8ff]">
                                        Authenticator Uygulaması
                                    </span>
                                    {selectedMethod === 'app' && <Check className="size-4 text-[#f5c518]" />}
                                </div>
                                <p className="text-[12px] text-[#959ca3] mt-1">
                                    QR kod veya kurulum anahtarı ile Google Authenticator, Authy vb. üzerinden 6 haneli kodlar üretir.
                                </p>
                            </div>
                        </button>

                        <button
                            type="button"
                            onClick={() => setSelectedMethod('email')}
                            className={`text-left rounded-[14px] p-4 border transition-all cursor-pointer flex items-start gap-3 ${
                                selectedMethod === 'email'
                                    ? 'bg-[#f5c518]/12 border-[#f5c518]'
                                    : 'bg-[#161e24] border-[#2a343c] hover:border-[#3b4752]'
                            }`}
                        >
                            <Mail
                                className={`size-5 shrink-0 mt-0.5 ${
                                    selectedMethod === 'email' ? 'text-[#f5c518]' : 'text-[#959ca3]'
                                }`}
                            />
                            <div className="flex-1 min-w-0">
                                <div className="flex items-center justify-between gap-2">
                                    <span className="font-semibold text-[13.5px] text-[#f9f8ff]">
                                        E-posta Doğrulama Kodu
                                    </span>
                                    {selectedMethod === 'email' && <Check className="size-4 text-[#f5c518]" />}
                                </div>
                                <p className="text-[12px] text-[#959ca3] mt-1">
                                    Giriş yaparken kayıtlı e-posta adresinize ({user?.email}) 6 haneli tek kullanımlık kod gönderilir.
                                </p>
                            </div>
                        </button>
                    </div>

                    <div className="flex justify-end">
                        <button
                            type="button"
                            onClick={() => handleStartSetup(selectedMethod)}
                            disabled={startingSetup}
                            className="bg-[#f5c518] hover:brightness-105 disabled:opacity-50 text-[#0e1518] font-bold text-[13px] px-5 py-2.5 rounded-[12px] cursor-pointer shrink-0"
                        >
                            {startingSetup
                                ? 'Hazırlanıyor...'
                                : selectedMethod === 'email'
                                    ? 'E-posta ile 2FA Başlat'
                                    : 'Authenticator ile 2FA Başlat'}
                        </button>
                    </div>
                </div>
            )}

            {/* Setup flow: App (QR + Secret) */}
            {setupData && setupData.method === 'app' && (
                <div className="bg-[#12191e] border border-[#2a343c] rounded-[16px] p-5 grid grid-cols-1 md:grid-cols-[220px_1fr] gap-6 items-center">
                    <div className="flex flex-col items-center gap-2">
                        <div
                            className="bg-white p-3 rounded-[14px] shadow-sm w-[200px] h-[200px] flex items-center justify-center [&>svg]:w-full [&>svg]:h-full"
                            dangerouslySetInnerHTML={{ __html: setupData.qr_svg }}
                        />
                        <span className="text-[11px] text-[#959ca3] text-center">
                            Uygulamanızla QR kodu tarayın
                        </span>
                    </div>

                    <form onSubmit={handleConfirmSetup} className="flex flex-col gap-4">
                        <div className="flex flex-col gap-1.5">
                            <span className="text-[12px] font-medium text-[#959ca3]">
                                QR tarayamıyorsanız kurulum anahtarını manuel girin:
                            </span>
                            <div className="flex items-center gap-2">
                                <code className="flex-1 bg-[#1b242b] border border-[#2a343c] rounded-[10px] px-3 py-2 font-mono text-[13px] text-[#f5c518] tracking-wider select-all overflow-x-auto">
                                    {setupData.formatted_secret}
                                </code>
                                <button
                                    type="button"
                                    onClick={handleCopySecret}
                                    className="bg-[#1f2830] hover:bg-[#263038] border border-[#2a343c] text-[#f9f8ff] px-3 py-2 rounded-[10px] text-[12px] flex items-center gap-1.5 cursor-pointer shrink-0"
                                >
                                    {copiedSecret ? <Check className="size-3.5 text-emerald-400" /> : <Copy className="size-3.5" />}
                                    {copiedSecret ? 'Kopyalandı' : 'Kopyala'}
                                </button>
                            </div>
                        </div>

                        <label className="flex flex-col gap-1.5 text-[12px]">
                            <span className="text-[#959ca3] font-medium">
                                Uygulamadaki 6 Haneli Doğrulama Kodu
                            </span>
                            <input
                                type="text"
                                inputMode="numeric"
                                autoComplete="one-time-code"
                                required
                                maxLength={12}
                                value={confirmCode}
                                onChange={(e) => setConfirmCode(e.target.value)}
                                placeholder="000 000"
                                className={`${inputCls} font-mono text-[16px] tracking-[0.25em]`}
                            />
                        </label>

                        <div className="flex flex-wrap items-center gap-2.5">
                            <button
                                type="submit"
                                disabled={confirming}
                                className="bg-[#f5c518] hover:brightness-105 disabled:opacity-50 text-[#0e1518] font-bold text-[13px] px-5 py-2.5 rounded-[12px] cursor-pointer"
                            >
                                {confirming ? 'Doğrulanıyor...' : 'Doğrula ve Etkinleştir'}
                            </button>
                            <button
                                type="button"
                                onClick={() => {
                                    setSetupData(null);
                                    if (!status.setup_required) {
                                        setShowSetupPanel(false);
                                    }
                                }}
                                className="bg-[#1f2830] hover:bg-[#263038] border border-[#2a343c] text-[#959ca3] hover:text-[#f9f8ff] text-[13px] px-4 py-2.5 rounded-[12px] cursor-pointer"
                            >
                                İptal
                            </button>
                        </div>
                    </form>
                </div>
            )}

            {/* Setup flow: Email OTP */}
            {setupData && setupData.method === 'email' && (
                <form
                    onSubmit={handleConfirmSetup}
                    className="bg-[#12191e] border border-[#2a343c] rounded-[16px] p-5 flex flex-col gap-4"
                >
                    <div className="flex items-start gap-3">
                        <div className="size-10 rounded-[12px] bg-[#f5c518]/15 border border-[#f5c518]/30 flex items-center justify-center shrink-0">
                            <Mail className="size-5 text-[#f5c518]" />
                        </div>
                        <div>
                            <h4 className="font-semibold text-[#f9f8ff] text-[14.5px]">
                                E-posta Adresinize Kod Gönderildi
                            </h4>
                            <p className="text-[12.5px] text-[#959ca3] mt-0.5">
                                <strong className="text-[#f9f8ff]">{user?.email || setupData.email_hint}</strong> adresine gönderilen 6 haneli doğrulama kodunu aşağıya girin.
                            </p>
                        </div>
                    </div>

                    <label className="flex flex-col gap-1.5 text-[12px] max-w-sm">
                        <span className="text-[#959ca3] font-medium">6 Haneli E-posta Kodu</span>
                        <input
                            type="text"
                            inputMode="numeric"
                            autoComplete="one-time-code"
                            required
                            maxLength={12}
                            value={confirmCode}
                            onChange={(e) => setConfirmCode(e.target.value)}
                            placeholder="000 000"
                            className={`${inputCls} font-mono text-[16px] tracking-[0.25em]`}
                        />
                    </label>

                    <div className="flex flex-wrap items-center gap-2.5">
                        <button
                            type="submit"
                            disabled={confirming}
                            className="bg-[#f5c518] hover:brightness-105 disabled:opacity-50 text-[#0e1518] font-bold text-[13px] px-5 py-2.5 rounded-[12px] cursor-pointer"
                        >
                            {confirming ? 'Doğrulanıyor...' : 'Doğrula ve Etkinleştir'}
                        </button>
                        <button
                            type="button"
                            disabled={setupCooldown > 0 || resendingSetup}
                            onClick={handleResendSetupCode}
                            className="bg-[#1f2830] hover:bg-[#263038] disabled:opacity-50 border border-[#2a343c] text-[#f9f8ff] text-[12.5px] font-medium px-4 py-2.5 rounded-[12px] cursor-pointer"
                        >
                            {resendingSetup
                                ? 'Gönderiliyor...'
                                : setupCooldown > 0
                                    ? `Tekrar Gönder (${setupCooldown}s)`
                                    : 'Kodu Tekrar Gönder'}
                        </button>
                        <button
                            type="button"
                            onClick={() => {
                                setSetupData(null);
                                if (!status.setup_required) {
                                    setShowSetupPanel(false);
                                }
                            }}
                            className="bg-[#1f2830] hover:bg-[#263038] border border-[#2a343c] text-[#959ca3] hover:text-[#f9f8ff] text-[13px] px-4 py-2.5 rounded-[12px] cursor-pointer"
                        >
                            İptal
                        </button>
                    </div>
                </form>
            )}

            {/* Enabled state: Recovery codes & Disable controls */}
            {!loading && status.enabled && (
                <div className="flex flex-col gap-4">
                    <div className="flex flex-wrap items-center justify-between gap-3 bg-[#12191e] border border-[#2a343c]/70 rounded-[16px] p-4">
                        <div className="flex items-center gap-3">
                            <KeyRound className="size-4 text-[#f5c518] shrink-0" />
                            <div>
                                <p className="text-[13px] font-medium text-[#f9f8ff]">
                                    Kalan Yedek Kurtarma Kodu: <span className="text-[#f5c518] font-bold">{status.recovery_codes_remaining}</span>
                                </p>
                                <p className="text-[11.5px] text-[#959ca3]">
                                    Kodlarınızı görüntüleyebilir veya mevcut kodları geçersiz kılarak yenilerini oluşturabilirsiniz.
                                </p>
                            </div>
                        </div>

                        <div className="flex flex-wrap items-center gap-2">
                            <button
                                type="button"
                                onClick={() => {
                                    setShowRecoveryPrompt((v) => !v);
                                    setShowDisableForm(false);
                                }}
                                className="bg-[#1f2830] hover:bg-[#263038] border border-[#2a343c] text-[#f9f8ff] text-[12.5px] font-semibold px-4 py-2 rounded-[10px] cursor-pointer"
                            >
                                Yedek Kodları Yönet
                            </button>

                            <button
                                type="button"
                                disabled={status.required_by_policy}
                                onClick={() => {
                                    setShowDisableForm((v) => !v);
                                    setShowRecoveryPrompt(false);
                                }}
                                title={status.required_by_policy ? 'Zorunlu 2FA politikası nedeniyle kapatılamaz' : ''}
                                className="flex items-center gap-1.5 bg-red-500/12 hover:bg-red-500/20 disabled:opacity-40 disabled:cursor-not-allowed border border-red-500/35 text-red-300 text-[12.5px] font-semibold px-4 py-2 rounded-[10px] cursor-pointer"
                            >
                                <ShieldOff className="size-3.5" />
                                Devre Dışı Bırak
                            </button>
                        </div>
                    </div>

                    {showRecoveryPrompt && (
                        <form
                            onSubmit={handleViewRecoveryCodes}
                            className="bg-[#12191e] border border-[#2a343c] rounded-[16px] p-4 flex flex-col gap-3"
                        >
                            <p className="text-[12.5px] text-[#d1d5db]">
                                Güvenlik doğrulaması için mevcut şifrenizi girin:
                            </p>
                            <div className="flex flex-wrap items-center gap-2.5">
                                <input
                                    type="password"
                                    required
                                    value={recoveryPassword}
                                    onChange={(e) => setRecoveryPassword(e.target.value)}
                                    placeholder="Mevcut şifreniz"
                                    className={`${inputCls} max-w-xs`}
                                />
                                <button
                                    type="submit"
                                    disabled={loadingRecovery}
                                    className="bg-[#f5c518] hover:brightness-105 disabled:opacity-50 text-[#0e1518] font-bold text-[12.5px] px-4 py-2.5 rounded-[10px] cursor-pointer"
                                >
                                    {loadingRecovery ? 'Yükleniyor...' : 'Kodları Göster'}
                                </button>
                                <button
                                    type="button"
                                    disabled={loadingRecovery}
                                    onClick={handleRegenerateRecoveryCodes}
                                    className="flex items-center gap-1.5 bg-[#1f2830] hover:bg-[#263038] border border-[#2a343c] text-[#f9f8ff] text-[12.5px] font-semibold px-4 py-2.5 rounded-[10px] cursor-pointer"
                                >
                                    <RefreshCw className="size-3.5" />
                                    Yeni Kodlar Üret
                                </button>
                            </div>
                        </form>
                    )}

                    {showDisableForm && !status.required_by_policy && (
                        <form
                            onSubmit={handleDisable}
                            className="bg-red-500/8 border border-red-500/30 rounded-[16px] p-4 flex flex-col gap-3"
                        >
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <p className="text-[12.5px] text-red-200 font-medium">
                                    {status.method === 'email'
                                        ? '2FA korumasını kapatmak için mevcut şifrenizi ve e-postanıza gönderilen kodu (veya bir yedek kodu) girin.'
                                        : '2FA korumasını kapatmak için mevcut şifrenizi ve güncel 6 haneli doğrulama kodunu (veya bir yedek kodu) girin.'}
                                </p>
                                {status.method === 'email' && (
                                    <button
                                        type="button"
                                        disabled={disableCooldown > 0 || sendingDisableCode}
                                        onClick={handleSendDisableCode}
                                        className="bg-[#1f2830] hover:bg-[#263038] disabled:opacity-50 border border-[#2a343c] text-[#f9f8ff] text-[12px] font-semibold px-3 py-1.5 rounded-[8px] cursor-pointer shrink-0"
                                    >
                                        {sendingDisableCode
                                            ? 'Gönderiliyor...'
                                            : disableCooldown > 0
                                                ? `Kod Gönderildi (${disableCooldown}s)`
                                                : 'E-postama Kod Gönder'}
                                    </button>
                                )}
                            </div>
                            <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                <input
                                    type="password"
                                    required
                                    value={disableForm.password}
                                    onChange={(e) => setDisableForm((f) => ({ ...f, password: e.target.value }))}
                                    placeholder="Mevcut şifreniz"
                                    className={inputCls}
                                />
                                <input
                                    type="text"
                                    required
                                    value={disableForm.code}
                                    onChange={(e) => setDisableForm((f) => ({ ...f, code: e.target.value }))}
                                    placeholder="6 haneli kod veya yedek kod"
                                    className={inputCls}
                                />
                            </div>
                            <div className="flex items-center gap-2">
                                <button
                                    type="submit"
                                    disabled={disabling}
                                    className="bg-red-500 hover:bg-red-600 disabled:opacity-50 text-white font-bold text-[12.5px] px-4 py-2 rounded-[10px] cursor-pointer"
                                >
                                    {disabling ? 'Kapatılıyor...' : "2FA'yı Devre Dışı Bırak"}
                                </button>
                                <button
                                    type="button"
                                    onClick={() => setShowDisableForm(false)}
                                    className="text-[12.5px] text-[#959ca3] hover:text-[#f9f8ff] px-3 py-2 cursor-pointer"
                                >
                                    Vazgeç
                                </button>
                            </div>
                        </form>
                    )}
                </div>
            )}
        </div>
    );
}
