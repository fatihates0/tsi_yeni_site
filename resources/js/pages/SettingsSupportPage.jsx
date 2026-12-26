import React, { useEffect, useRef, useState } from 'react';
import { Link, useNavigate, useSearchParams } from 'react-router-dom';
import { AudioWaveform, Camera, CheckCircle2, Crown, Download, History, KeyRound, LogOut, Mail, MailWarning, ShieldCheck, User as UserIcon } from 'lucide-react';
import { useApp } from '../context/AppContext';
import { api } from '../lib/api';
import TwoFactorSettingsCard from '../components/TwoFactorSettingsCard';

const USAGE_GROUPS = [
    { key: 'convert', label: 'Ses Dönüştürme', periods: ['daily', 'weekly', 'monthly', 'concurrent'] },
    { key: 'request', label: 'Ses Talebi', periods: ['daily', 'weekly', 'monthly'] },
    { key: 'download', label: 'İndirme', periods: ['daily', 'weekly', 'monthly'] },
    { key: 'zip_download', label: 'ZIP Dosya İndirme', periods: ['daily', 'weekly', 'monthly'] },
];

const PERIOD_LABELS = {
    daily: 'Günlük',
    weekly: 'Haftalık',
    monthly: 'Aylık',
    concurrent: 'Eşzamanlı',
};

const VIP_ACTION_LABELS = {
    assigned: 'Paket Atandı',
    changed: 'Paket Değiştirildi',
    extended: 'Süre Uzatıldı',
    shortened: 'Süre Kısaltıldı',
    revoked: 'Sonlandırıldı',
    expired: 'Süresi Doldu',
    subscribed: 'Satın Alındı / Geçiş',
    installment_paid: 'Taksit Ödendi',
    installment_completed: 'Taksit Tamamlandı',
};

const MAIL_PREFERENCE_ITEMS = [
    {
        key: 'vip_updates',
        label: 'VIP Üyelik ve Taksit Bildirimleri',
        description: 'VIP paket atamaları, süre bitiş hatırlatmaları ve taksit ödeme/vade uyarıları.',
    },
    {
        key: 'support_updates',
        label: 'Destek Talebi Güncellemeleri',
        description: 'Açtığınız destek taleplerine yönetici yanıtı geldiğinde veya durumu değiştiğinde.',
    },
    {
        key: 'media_ready',
        label: 'Ses ve Medya Hazır Bildirimleri',
        description: 'Talep ettiğiniz veya dönüştürülmesini beklediğiniz ses dosyası hazır olduğunda.',
    },
    {
        key: 'invitation_updates',
        label: 'Davetiye Kullanım Bildirimleri',
        description: 'Oluşturduğunuz davetiye koduyla yeni bir üye kayıt olduğunda.',
    },
    {
        key: 'security_alerts',
        label: 'Hesap Güvenlik Uyarıları',
        description: 'Şifre veya e-posta adresi değişikliği yapıldığında gönderilen bilgilendirme mailleri.',
    },
];

const CONV_STATUS_BADGE = {
    queued: { label: 'Sırada', cls: 'bg-[#1f2830] text-[#959ca3]' },
    processing: { label: 'İşleniyor', cls: 'bg-[#f5c518]/15 text-[#f5c518]' },
    completed: { label: 'Tamamlandı', cls: 'bg-emerald-500/15 text-emerald-400' },
    failed: { label: 'Başarısız', cls: 'bg-red-500/15 text-red-400' },
    cancelled: { label: 'İptal', cls: 'bg-orange-500/15 text-orange-400' },
};

export default function SettingsSupportPage() {
    const { user, authLoading, setUser, refreshUser, logout, notify } = useApp();
    const navigate = useNavigate();
    const [searchParams, setSearchParams] = useSearchParams();
    const fileInputRef = useRef(null);

    const [vipSummary, setVipSummary] = useState(null);
    const [history, setHistory] = useState({ downloads: [], vip_history: [], conversions: [] });
    const [historyTab, setHistoryTab] = useState('downloads');
    const [historyLoading, setHistoryLoading] = useState(false);
    const [profileForm, setProfileForm] = useState({ name: '', email: '' });
    const [passwordForm, setPasswordForm] = useState({
        current_password: '',
        password: '',
        password_confirmation: '',
    });
    const [savingProfile, setSavingProfile] = useState(false);
    const [savingPassword, setSavingPassword] = useState(false);
    const [uploadingAvatar, setUploadingAvatar] = useState(false);
    const [sendingVerification, setSendingVerification] = useState(false);
    const [resendingEmailChange, setResendingEmailChange] = useState(false);
    const [emailChangeCooldown, setEmailChangeCooldown] = useState(0);
    const [mailPreferences, setMailPreferences] = useState({
        vip_updates: true,
        support_updates: true,
        media_ready: true,
        invitation_updates: true,
        security_alerts: true,
    });
    const [savingMailPrefKey, setSavingMailPrefKey] = useState(null);

    useEffect(() => {
        const verified = searchParams.get('verified');
        const emailChange = searchParams.get('email_change');
        if (!verified && !emailChange) return;

        if (verified === '1') {
            notify('E-posta adresiniz başarıyla doğrulandı.');
            refreshUser();
        } else if (verified === 'invalid') {
            notify('E-posta doğrulama bağlantısı geçersiz.', 'error');
        }

        if (emailChange === 'confirmed') {
            notify('E-posta adresiniz başarıyla güncellendi.');
            refreshUser();
        } else if (emailChange === 'invalid') {
            notify('E-posta değişikliği onay bağlantısı geçersiz veya süresi dolmuş.', 'error');
        } else if (emailChange === 'conflict') {
            notify('Bu e-posta adresi başka bir hesap tarafından kullanılıyor.', 'error');
        }

        searchParams.delete('verified');
        searchParams.delete('email_change');
        setSearchParams(searchParams, { replace: true });
    }, [searchParams, setSearchParams, notify, refreshUser]);

    useEffect(() => {
        if (!user?.pending_email || !user?.email_change_expires_at) {
            setEmailChangeCooldown(0);
            return;
        }
        const resendAtMs = new Date(user.email_change_expires_at).getTime() - 58 * 60 * 1000;
        const updateCooldown = () => {
            const diff = Math.max(0, Math.ceil((resendAtMs - Date.now()) / 1000));
            setEmailChangeCooldown(diff);
        };
        updateCooldown();
        const timer = setInterval(updateCooldown, 1000);
        return () => clearInterval(timer);
    }, [user?.pending_email, user?.email_change_expires_at]);

    useEffect(() => {
        if (!user) return;
        setProfileForm({ name: user.name || '', email: user.email || '' });
        api.get('/profile')
            .then((res) => {
                setVipSummary(res.vip_summary || null);
                if (res.mail_preferences) {
                    setMailPreferences((prev) => ({ ...prev, ...res.mail_preferences }));
                }
            })
            .catch(() => {});
        setHistoryLoading(true);
        api.get('/profile/history')
            .then((res) =>
                setHistory({
                    downloads: res.downloads || [],
                    vip_history: res.vip_history || [],
                    conversions: res.conversions || [],
                })
            )
            .catch(() => {})
            .finally(() => setHistoryLoading(false));
    }, [user?.id]);

    if (authLoading) {
        return (
            <div className="flex items-center justify-center py-20 text-[13px] text-[#959ca3]">
                Profil yükleniyor...
            </div>
        );
    }

    if (!user) {
        return (
            <div className="flex flex-col items-center justify-center py-20 gap-4 text-center">
                <div className="bg-[#161e24] border border-[#2a343c] rounded-[24px] p-8 max-w-md w-full flex flex-col gap-4">
                    <h1 className="font-bold text-[22px] text-[#f9f8ff]">Profilim</h1>
                    <p className="text-[13px] text-[#959ca3]">
                        Hesap bilgilerinizi görüntülemek ve düzenlemek için giriş yapmanız gerekiyor.
                    </p>
                    <div className="flex gap-3 justify-center pt-1">
                        <Link
                            to="/login"
                            className="bg-[#f5c518] text-[#0e1518] font-bold text-[13px] px-5 py-2.5 rounded-[12px] hover:brightness-105"
                        >
                            Giriş Yap
                        </Link>
                        <Link
                            to="/register"
                            className="bg-[#1f2830] text-[#f9f8ff] font-medium text-[13px] px-5 py-2.5 rounded-[12px] hover:bg-[#263038]"
                        >
                            Kayıt Ol
                        </Link>
                    </div>
                </div>
            </div>
        );
    }

    const handleProfileSave = async (e) => {
        e.preventDefault();
        setSavingProfile(true);
        try {
            const res = await api.put('/profile', { email: profileForm.email });
            setUser(res.data);
            notify(res.message);
        } catch (err) {
            notify(err.message, 'error');
        } finally {
            setSavingProfile(false);
        }
    };

    const handleResendEmailChange = async () => {
        if (emailChangeCooldown > 0 || resendingEmailChange) return;
        setResendingEmailChange(true);
        try {
            const res = await api.post('/profile/email-change/resend');
            if (res.data) setUser(res.data);
            notify(res.message);
        } catch (err) {
            if (err.retry_after_seconds) {
                setEmailChangeCooldown(Number(err.retry_after_seconds));
            }
            notify(err.message || 'Onay e-postası gönderilemedi.', 'error');
        } finally {
            setResendingEmailChange(false);
        }
    };

    const formatCountdown = (seconds) => {
        const mins = Math.floor(seconds / 60);
        const secs = seconds % 60;
        return `${String(mins).padStart(2, '0')}:${String(secs).padStart(2, '0')}`;
    };

    const handlePasswordSave = async (e) => {
        e.preventDefault();
        setSavingPassword(true);
        try {
            const res = await api.put('/profile/password', passwordForm);
            setPasswordForm({ current_password: '', password: '', password_confirmation: '' });
            notify(res.message);
        } catch (err) {
            notify(err.message, 'error');
        } finally {
            setSavingPassword(false);
        }
    };

    const handleAvatarChange = async (e) => {
        const file = e.target.files?.[0];
        if (!file) return;
        setUploadingAvatar(true);
        try {
            const fd = new FormData();
            fd.append('avatar', file);
            const res = await api.upload('/profile/avatar', fd);
            setUser(res.data);
            notify(res.message);
        } catch (err) {
            notify(err.message, 'error');
        } finally {
            setUploadingAvatar(false);
            e.target.value = '';
        }
    };

    const handleLogout = async () => {
        await logout();
        navigate('/');
    };

    const usageEntries = React.useMemo(() => {
        if (!vipSummary?.usage) return [];
        const isAdmin = vipSummary.status === 'admin';
        const items = [];

        for (const group of USAGE_GROUPS) {
            const groupData = vipSummary.usage[group.key];
            if (!groupData) continue;

            if (isAdmin) {
                items.push({
                    key: group.key,
                    label: group.label,
                    used: groupData.monthly?.used ?? 0,
                    limit: null,
                });
                continue;
            }

            let addedForGroup = false;
            for (const period of group.periods) {
                const metric = groupData[period];
                if (!metric) continue;
                const limit = period === 'concurrent' ? metric.limit : metric.effective_limit;
                if (limit === null || limit === undefined) continue;
                if ((group.key === 'zip' || group.key === 'zip_download') && limit === 0) continue;

                const used = period === 'concurrent' ? (metric.active ?? 0) : (metric.used ?? 0);
                items.push({
                    key: `${group.key}.${period}`,
                    label: `${group.label} (${PERIOD_LABELS[period]})`,
                    used,
                    limit,
                });
                addedForGroup = true;
            }

            if (!addedForGroup && (group.key === 'convert' || group.key === 'request' || group.key === 'download')) {
                items.push({
                    key: group.key,
                    label: group.label,
                    used: groupData.monthly?.used ?? 0,
                    limit: null,
                });
            }
        }

        return items;
    }, [vipSummary]);

    return (
        <div className="flex flex-col gap-[24px] w-full">
            <h1 className="font-bold text-[#f9f8ff] text-[20px] sm:text-[26px]">Profilim</h1>

            {/* Account Summary Card */}
            <div className="bg-[#161e24] border border-[#2a343c]/50 flex flex-wrap sm:flex-nowrap gap-[20px] items-center px-[24px] py-[22px] rounded-[20px] w-full">
                <div className="relative shrink-0">
                    <img
                        src={user.avatar_url || '/assets/images/d504ae5316acbd04.png'}
                        alt={user.name}
                        className="size-[72px] rounded-full object-cover border-2 border-[#2a343c]"
                    />
                    <button
                        type="button"
                        onClick={() => fileInputRef.current?.click()}
                        disabled={uploadingAvatar}
                        title="Profil fotoğrafını değiştir"
                        className="absolute -bottom-1 -right-1 bg-[#f5c518] text-[#0e1518] size-7 rounded-full flex items-center justify-center shadow hover:brightness-105 cursor-pointer disabled:opacity-60"
                    >
                        <Camera className="size-3.5" />
                    </button>
                    <input
                        ref={fileInputRef}
                        type="file"
                        accept="image/png,image/jpeg,image/webp,image/gif"
                        onChange={handleAvatarChange}
                        className="hidden"
                    />
                </div>

                <div className="flex-1 min-w-0 flex flex-col gap-[6px]">
                    <div className="flex flex-wrap items-center gap-2">
                        <h2 className="font-bold text-[#f9f8ff] text-[20px] truncate">{user.name}</h2>
                        <span className="inline-flex items-center gap-1 bg-[#1f2830] text-[#f5c518] text-[11px] font-bold px-2.5 py-0.5 rounded-[8px]">
                            {user.role === 'admin' ? <ShieldCheck className="size-3" /> : <Crown className="size-3" />}
                            {user.role === 'admin' ? 'Yönetici' : (vipSummary?.plan?.name || user.vip_plan || 'Standart Üye')}
                        </span>
                    </div>
                    <div className="flex flex-wrap items-center gap-2">
                        <p className="text-[#959ca3] text-[13px] truncate">{user.email}</p>
                        {user.email_verified_at ? (
                            <span className="inline-flex items-center gap-1 bg-emerald-500/15 text-emerald-400 text-[11px] font-semibold px-2 py-0.5 rounded-[6px]">
                                <CheckCircle2 className="size-3" /> Doğrulandı
                            </span>
                        ) : (
                            <button
                                type="button"
                                disabled={sendingVerification}
                                onClick={async () => {
                                    setSendingVerification(true);
                                    try {
                                        const res = await api.post('/auth/email/verification-notification');
                                        notify(res.message || 'Doğrulama bağlantısı gönderildi.');
                                    } catch (err) {
                                        notify(err.message || 'E-posta gönderilemedi.', 'error');
                                    } finally {
                                        setSendingVerification(false);
                                    }
                                }}
                                className="inline-flex items-center gap-1 bg-amber-500/15 hover:bg-amber-500/25 text-amber-300 text-[11px] font-semibold px-2 py-0.5 rounded-[6px] cursor-pointer disabled:opacity-60"
                            >
                                <MailWarning className="size-3" />
                                {sendingVerification ? 'Gönderiliyor...' : 'E-postayı Doğrula'}
                            </button>
                        )}
                    </div>
                    {user.created_at && (
                        <p className="text-[#6c757d] text-[12px]">
                            Kayıt tarihi: {new Date(user.created_at).toLocaleDateString('tr-TR')}
                        </p>
                    )}
                </div>

                <div className="flex flex-wrap items-center gap-2.5 shrink-0">
                    <Link
                        to="/vip"
                        className="bg-[#f5c518] hover:brightness-105 px-[16px] py-[10px] rounded-[12px] font-bold text-[#0e1518] text-[13px] whitespace-nowrap transition-all"
                    >
                        VIP Üyelik
                    </Link>
                    <button
                        type="button"
                        onClick={handleLogout}
                        className="inline-flex items-center gap-1.5 bg-[#1f2830] hover:bg-red-500/20 hover:text-red-400 px-[16px] py-[10px] rounded-[12px] font-semibold text-[#f9f8ff] text-[13px] whitespace-nowrap cursor-pointer transition-colors"
                    >
                        <LogOut className="size-4" /> Çıkış Yap
                    </button>
                </div>
            </div>

            {/* VIP Usage Summary */}
            {vipSummary && (
                <div className="bg-[#161e24] border border-[#2a343c]/50 p-[24px] rounded-[20px] flex flex-col gap-4">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <h3 className="font-semibold text-[#f9f8ff] text-[17px] flex items-center gap-2">
                            <Crown className="size-4 text-[#f5c518]" /> Üyelik & Kullanım Özeti
                        </h3>
                        <span className="text-[12px] text-[#959ca3]">
                            {vipSummary.is_lifetime
                                ? 'Süresiz (Lifetime)'
                                : vipSummary.expires_at
                                ? `Bitiş: ${new Date(vipSummary.expires_at).toLocaleDateString('tr-TR')}`
                                : 'Standart Erişim'}
                        </span>
                    </div>

                    {vipSummary.installment?.is_active && (
                        <div className="bg-[#1f2830] border border-[#f5c518]/35 rounded-[14px] px-4 py-3 flex flex-col gap-3">
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <div className="flex flex-wrap items-center gap-2.5">
                                    <span className="px-2 py-0.5 rounded bg-[#f5c518]/15 text-[#f5c518] text-[11px] font-bold">
                                        Taksitli Üyelik
                                    </span>
                                    <span className="text-[13px] font-semibold text-[#f9f8ff]">
                                        Kalan Taksit: {vipSummary.installment.remaining} / {vipSummary.installment.total}
                                    </span>
                                    {vipSummary.installment.overdue_count > 0 && (
                                        <span className="px-2 py-0.5 rounded bg-red-500/15 text-red-400 text-[11px] font-bold">
                                            {vipSummary.installment.overdue_count} Gecikmiş
                                        </span>
                                    )}
                                </div>
                                {vipSummary.installment.target_plan_name && (
                                    <span className="text-[12px] text-[#959ca3]">
                                        Hedef Paket:{' '}
                                        <strong className="text-[#f9f8ff]">
                                            {vipSummary.installment.target_plan_name}
                                        </strong>
                                    </span>
                                )}
                            </div>
                            {Array.isArray(vipSummary.installment.schedule) && vipSummary.installment.schedule.length > 0 && (
                                <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-2 pt-2 border-t border-[#2a343c]/60">
                                    {vipSummary.installment.schedule.map((row) => {
                                        const isPaid = row.status === 'paid';
                                        const isOverdue = row.status === 'pending' && Boolean(row.is_overdue);
                                        return (
                                            <div
                                                key={row.id}
                                                className="bg-[#161e24] border border-[#2a343c]/70 rounded-[10px] px-3 py-2 flex items-center justify-between gap-2 text-[12px]"
                                            >
                                                <div className="flex flex-col">
                                                    <span className="font-semibold text-[#f9f8ff]">
                                                        {row.installment_number}/{vipSummary.installment.total} Taksit
                                                        {row.amount !== null && row.amount !== undefined && (
                                                            <span className="text-[#f5c518] ml-1.5">
                                                                ₺{Number(row.amount).toLocaleString('tr-TR')}
                                                            </span>
                                                        )}
                                                    </span>
                                                    <span className="text-[11px] text-[#959ca3]">
                                                        Vade: {row.due_date ? new Date(row.due_date).toLocaleDateString('tr-TR') : '—'}
                                                    </span>
                                                </div>
                                                {isPaid ? (
                                                    <span className="px-2 py-0.5 rounded bg-emerald-500/15 text-emerald-400 font-bold text-[10px] shrink-0">
                                                        Ödendi
                                                    </span>
                                                ) : isOverdue ? (
                                                    <span className="px-2 py-0.5 rounded bg-red-500/15 text-red-400 font-bold text-[10px] shrink-0">
                                                        Gecikmiş
                                                    </span>
                                                ) : (
                                                    <span className="px-2 py-0.5 rounded bg-amber-500/15 text-amber-400 font-bold text-[10px] shrink-0">
                                                        Ödenecek
                                                    </span>
                                                )}
                                            </div>
                                        );
                                    })}
                                </div>
                            )}
                        </div>
                    )}

                    {usageEntries.length > 0 && (
                        <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
                            {usageEntries.map((item) => {
                                const limit = item.limit;
                                const pct = limit && limit > 0 ? Math.min(100, Math.round((item.used / limit) * 100)) : 0;
                                return (
                                    <div key={item.key} className="bg-[#1f2830] rounded-[14px] p-4 flex flex-col gap-2">
                                        <div className="flex items-center justify-between text-[12px] gap-2">
                                            <span className="text-[#959ca3]">{item.label}</span>
                                            <span className="font-bold text-[#f9f8ff] shrink-0">
                                                {item.used} / {limit === null ? '∞' : limit}
                                            </span>
                                        </div>
                                        {limit !== null && (
                                            <div className="h-1.5 w-full bg-[#0e1518] rounded-full overflow-hidden">
                                                <div
                                                    className="h-full bg-[#f5c518] rounded-full"
                                                    style={{ width: `${pct}%` }}
                                                />
                                            </div>
                                        )}
                                    </div>
                                );
                            })}
                        </div>
                    )}
                </div>
            )}

            {/* Profile & Security Forms */}
            <div className="grid grid-cols-1 lg:grid-cols-2 gap-[24px] w-full">
                {/* Profile Info */}
                <form
                    onSubmit={handleProfileSave}
                    className="bg-[#161e24] border border-[#2a343c]/50 flex flex-col gap-[16px] p-[24px] rounded-[20px]"
                >
                    <h3 className="font-semibold text-[#f9f8ff] text-[18px] flex items-center gap-2">
                        <UserIcon className="size-4 text-[#f5c518]" /> Profil Bilgileri
                    </h3>

                    <label className="flex flex-col gap-1.5 text-[12px]">
                        <span className="text-[#959ca3]">Kullanıcı Adı</span>
                        <input
                            type="text"
                            value={profileForm.name}
                            disabled
                            readOnly
                            className={`${inputCls} opacity-60 cursor-not-allowed`}
                        />
                        <span className="text-[11px] text-[#6c757d]">
                            Kullanıcı adı yalnızca yönetici tarafından değiştirilebilir.
                        </span>
                    </label>

                    <label className="flex flex-col gap-1.5 text-[12px]">
                        <span className="text-[#959ca3]">E-posta Adresi</span>
                        <input
                            type="email"
                            required
                            maxLength={255}
                            value={profileForm.email}
                            onChange={(e) => setProfileForm((f) => ({ ...f, email: e.target.value }))}
                            className={inputCls}
                        />
                        <span className="text-[11px] text-[#6c757d]">
                            E-posta değişikliği için mevcut e-posta adresinize onay bağlantısı gönderilir.
                        </span>
                    </label>

                    {user.pending_email && (
                        <div className="bg-amber-500/10 border border-amber-500/30 rounded-[12px] px-3.5 py-2.5 text-[12px] text-amber-200 leading-relaxed flex flex-col gap-2">
                            <div>
                                Onay bekleyen yeni e-posta: <strong>{user.pending_email}</strong>. İşlemi tamamlamak için mevcut e-posta adresinize (<strong>{user.email}</strong>) gönderilen bağlantıyı onaylayın.
                            </div>
                            <div className="flex items-center gap-2 flex-wrap">
                                <button
                                    type="button"
                                    onClick={handleResendEmailChange}
                                    disabled={emailChangeCooldown > 0 || resendingEmailChange}
                                    className="bg-amber-500/20 hover:bg-amber-500/30 disabled:opacity-60 disabled:cursor-not-allowed border border-amber-500/40 text-amber-100 font-semibold text-[11px] px-3 py-1.5 rounded-[8px] cursor-pointer transition-colors"
                                >
                                    {resendingEmailChange
                                        ? 'Gönderiliyor...'
                                        : emailChangeCooldown > 0
                                            ? `Tekrar Gönder (${formatCountdown(emailChangeCooldown)})`
                                            : 'Tekrar Onay Maili Gönder'}
                                </button>
                            </div>
                        </div>
                    )}

                    <button
                        type="submit"
                        disabled={savingProfile}
                        className="mt-auto bg-[#f5c518] hover:brightness-105 text-[#0e1518] font-bold text-[13px] py-2.5 px-5 rounded-[12px] self-start cursor-pointer disabled:opacity-50"
                    >
                        {savingProfile ? 'Kaydediliyor...' : 'Bilgileri Güncelle'}
                    </button>
                </form>

                {/* Change Password */}
                <form
                    onSubmit={handlePasswordSave}
                    className="bg-[#161e24] border border-[#2a343c]/50 flex flex-col gap-[16px] p-[24px] rounded-[20px]"
                >
                    <h3 className="font-semibold text-[#f9f8ff] text-[18px] flex items-center gap-2">
                        <KeyRound className="size-4 text-[#f5c518]" /> Şifre Değiştir
                    </h3>

                    <label className="flex flex-col gap-1.5 text-[12px]">
                        <span className="text-[#959ca3]">Mevcut Şifre</span>
                        <input
                            type="password"
                            required
                            value={passwordForm.current_password}
                            onChange={(e) => setPasswordForm((f) => ({ ...f, current_password: e.target.value }))}
                            className={inputCls}
                        />
                    </label>

                    <label className="flex flex-col gap-1.5 text-[12px]">
                        <span className="text-[#959ca3]">Yeni Şifre</span>
                        <input
                            type="password"
                            required
                            minLength={6}
                            value={passwordForm.password}
                            onChange={(e) => setPasswordForm((f) => ({ ...f, password: e.target.value }))}
                            className={inputCls}
                        />
                    </label>

                    <label className="flex flex-col gap-1.5 text-[12px]">
                        <span className="text-[#959ca3]">Yeni Şifre (Tekrar)</span>
                        <input
                            type="password"
                            required
                            minLength={6}
                            value={passwordForm.password_confirmation}
                            onChange={(e) => setPasswordForm((f) => ({ ...f, password_confirmation: e.target.value }))}
                            className={inputCls}
                        />
                    </label>

                    <button
                        type="submit"
                        disabled={savingPassword}
                        className="mt-auto bg-[#f5c518] hover:brightness-105 text-[#0e1518] font-bold text-[13px] py-2.5 px-5 rounded-[12px] self-start cursor-pointer disabled:opacity-50"
                    >
                        {savingPassword ? 'Güncelleniyor...' : 'Şifreyi Değiştir'}
                    </button>
                </form>
            </div>

            {/* Two-Factor Authentication */}
            <TwoFactorSettingsCard />

            {/* Email Notification Preferences */}
            <div className="bg-[#161e24] border border-[#2a343c]/50 p-[24px] rounded-[20px] flex flex-col gap-4">
                <div className="flex flex-wrap items-center justify-between gap-2">
                    <div>
                        <h3 className="font-semibold text-[#f9f8ff] text-[18px] flex items-center gap-2">
                            <Mail className="size-4 text-[#f5c518]" /> E-posta Bildirim Tercihleri
                        </h3>
                        <p className="text-[12px] text-[#959ca3] mt-1">
                            Hangi konularda e-posta almak istediğinizi buradan yönetebilirsiniz. E-posta doğrulama ve şifre sıfırlama gibi zorunlu işlem mailleri her zaman gönderilir.
                        </p>
                    </div>
                </div>

                <div className="grid grid-cols-1 md:grid-cols-2 gap-3">
                    {MAIL_PREFERENCE_ITEMS.map((item) => {
                        const enabled = Boolean(mailPreferences[item.key]);
                        const busy = savingMailPrefKey === item.key;

                        return (
                            <label
                                key={item.key}
                                className="flex items-start justify-between gap-4 p-4 rounded-[14px] bg-[#0e1518]/80 border border-[#2a343c]/60 cursor-pointer hover:border-[#f5c518]/40 transition-colors"
                            >
                                <div className="flex flex-col gap-1">
                                    <span className="text-[13px] font-semibold text-[#f9f8ff]">{item.label}</span>
                                    <span className="text-[12px] text-[#959ca3] leading-relaxed">{item.description}</span>
                                </div>
                                <button
                                    type="button"
                                    role="switch"
                                    aria-checked={enabled}
                                    disabled={busy}
                                    onClick={async () => {
                                        const nextValue = !enabled;
                                        const nextPrefs = { ...mailPreferences, [item.key]: nextValue };
                                        setMailPreferences(nextPrefs);
                                        setSavingMailPrefKey(item.key);
                                        try {
                                            const res = await api.put('/profile/preferences', {
                                                mail_preferences: { [item.key]: nextValue },
                                            });
                                            if (res.mail_preferences) {
                                                setMailPreferences(res.mail_preferences);
                                            }
                                            notify('E-posta tercihiniz güncellendi.');
                                        } catch (err) {
                                            setMailPreferences(mailPreferences);
                                            notify(err?.message || 'Tercih güncellenemedi.', 'error');
                                        } finally {
                                            setSavingMailPrefKey(null);
                                        }
                                    }}
                                    className={`relative shrink-0 mt-0.5 inline-flex h-6 w-11 items-center rounded-full transition-colors cursor-pointer disabled:opacity-50 ${
                                        enabled ? 'bg-[#f5c518]' : 'bg-[#2a343c]'
                                    }`}
                                >
                                    <span
                                        className={`inline-block h-4 w-4 transform rounded-full bg-[#0e1518] transition-transform ${
                                            enabled ? 'translate-x-6' : 'translate-x-1'
                                        }`}
                                    />
                                </button>
                            </label>
                        );
                    })}
                </div>
            </div>

            {/* Account History */}
            <div className="bg-[#161e24] border border-[#2a343c]/50 p-[24px] rounded-[20px] flex flex-col gap-4">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <h3 className="font-semibold text-[#f9f8ff] text-[18px] flex items-center gap-2">
                        <History className="size-4 text-[#f5c518]" /> Hesap Geçmişi
                    </h3>
                    <div className="flex flex-wrap items-center gap-2">
                        {[
                            { id: 'downloads', label: `İndirmeler (${history.downloads.length})`, icon: Download },
                            { id: 'vip', label: `VIP Geçmişi (${history.vip_history.length})`, icon: Crown },
                            { id: 'conversions', label: `Dönüştürmeler (${history.conversions.length})`, icon: AudioWaveform },
                        ].map((tab) => {
                            const Icon = tab.icon;
                            const active = historyTab === tab.id;
                            return (
                                <button
                                    key={tab.id}
                                    type="button"
                                    onClick={() => setHistoryTab(tab.id)}
                                    className={`inline-flex items-center gap-1.5 px-3.5 py-2 rounded-[10px] text-[12px] font-semibold cursor-pointer transition-colors ${
                                        active
                                            ? 'bg-[#f5c518] text-[#0e1518]'
                                            : 'bg-[#1f2830] text-[#959ca3] hover:text-[#f9f8ff]'
                                    }`}
                                >
                                    <Icon className="size-3.5" /> {tab.label}
                                </button>
                            );
                        })}
                    </div>
                </div>

                {historyLoading ? (
                    <p className="text-[13px] text-[#959ca3] py-6 text-center">Geçmiş yükleniyor...</p>
                ) : historyTab === 'downloads' ? (
                    history.downloads.length === 0 ? (
                        <p className="text-[13px] text-[#959ca3] py-6 text-center">Henüz indirme kaydınız bulunmuyor.</p>
                    ) : (
                        <div className="flex flex-col gap-2 max-h-[420px] overflow-y-auto pr-1">
                            {history.downloads.map((d) => {
                                const href = d.media_item?.slug
                                    ? (d.media_item.type === 'series' ? `/series/${d.media_item.slug}` : `/movie/${d.media_item.slug}`)
                                    : null;
                                return (
                                    <div key={d.id} className="flex items-center gap-3 bg-[#1f2830] rounded-[12px] px-3.5 py-2.5">
                                        {d.poster_url && (
                                            <img
                                                src={d.poster_url}
                                                alt=""
                                                className="w-9 h-12 rounded-[6px] object-cover shrink-0 bg-[#0e1518]"
                                            />
                                        )}
                                        <div className="flex-1 min-w-0">
                                            {href ? (
                                                <Link to={href} className="font-semibold text-[13px] text-[#f9f8ff] hover:text-[#f5c518] truncate block">
                                                    {d.title}
                                                </Link>
                                            ) : (
                                                <span className="font-semibold text-[13px] text-[#f9f8ff] truncate block">{d.title}</span>
                                            )}
                                            <span className="text-[12px] text-[#959ca3]">{d.format_label}</span>
                                        </div>
                                        <span className="text-[11px] text-[#959ca3] whitespace-nowrap">
                                            {new Date(d.created_at).toLocaleString('tr-TR')}
                                        </span>
                                    </div>
                                );
                            })}
                        </div>
                    )
                ) : historyTab === 'vip' ? (
                    history.vip_history.length === 0 ? (
                        <p className="text-[13px] text-[#959ca3] py-6 text-center">Henüz VIP işlem geçmişiniz bulunmuyor.</p>
                    ) : (
                        <div className="flex flex-col gap-2 max-h-[420px] overflow-y-auto pr-1">
                            {history.vip_history.map((h) => {
                                const cycle = h.meta?.billing_cycle;
                                const price = cycle === 'yearly'
                                    ? h.plan?.price_yearly
                                    : cycle === 'monthly'
                                    ? h.plan?.price_monthly
                                    : null;
                                return (
                                    <div key={h.id} className="flex flex-wrap sm:flex-nowrap items-center justify-between gap-3 bg-[#1f2830] rounded-[12px] px-4 py-3 text-[12px]">
                                        <div className="flex flex-col gap-1 min-w-0">
                                            <div className="flex flex-wrap items-center gap-2">
                                                <span className="bg-[#f5c518]/15 text-[#f5c518] font-bold px-2 py-0.5 rounded-[6px] text-[11px]">
                                                    {VIP_ACTION_LABELS[h.action] || h.action}
                                                </span>
                                                <span className="font-semibold text-[#f9f8ff]">
                                                    {h.previous_plan?.name ? `${h.previous_plan.name} → ` : ''}
                                                    {h.plan?.name || 'Standart Üye'}
                                                </span>
                                                {price !== null && price !== undefined && (
                                                    <span className="text-emerald-400 font-semibold">
                                                        ₺{Number(price).toLocaleString('tr-TR')} {cycle === 'yearly' ? '/ yıl' : '/ ay'}
                                                    </span>
                                                )}
                                            </div>
                                            <div className="text-[#959ca3] text-[11px]">
                                                {h.plan?.is_lifetime
                                                    ? 'Süresiz (Lifetime)'
                                                    : h.expires_at
                                                    ? `Bitiş: ${new Date(h.expires_at).toLocaleDateString('tr-TR')}`
                                                    : ''}
                                                {h.note ? `${h.expires_at || h.plan?.is_lifetime ? ' • ' : ''}${h.note}` : ''}
                                            </div>
                                        </div>
                                        <span className="text-[11px] text-[#959ca3] whitespace-nowrap">
                                            {new Date(h.created_at).toLocaleString('tr-TR')}
                                        </span>
                                    </div>
                                );
                            })}
                        </div>
                    )
                ) : history.conversions.length === 0 ? (
                    <p className="text-[13px] text-[#959ca3] py-6 text-center">Henüz ses dönüştürme kaydınız bulunmuyor.</p>
                ) : (
                    <div className="flex flex-col gap-2 max-h-[420px] overflow-y-auto pr-1">
                        {history.conversions.map((c) => {
                            const st = CONV_STATUS_BADGE[c.status] || { label: c.status, cls: 'bg-[#1f2830] text-[#959ca3]' };
                            return (
                                <div key={c.id} className="flex flex-wrap sm:flex-nowrap items-center justify-between gap-3 bg-[#1f2830] rounded-[12px] px-4 py-3 text-[12px]">
                                    <div className="flex flex-col gap-1 min-w-0">
                                        <div className="flex flex-wrap items-center gap-2">
                                            <span className={`font-bold px-2 py-0.5 rounded-[6px] text-[11px] ${st.cls}`}>
                                                {st.label}
                                            </span>
                                            <span className="font-semibold text-[#f9f8ff] truncate">
                                                {c.output_file || c.source_title || c.source_file}
                                            </span>
                                        </div>
                                        <span className="text-[11px] text-[#959ca3]">
                                            {[c.target_codec, c.bitrate, c.channels, c.fps_sync].filter(Boolean).join(' • ')}
                                        </span>
                                    </div>
                                    <span className="text-[11px] text-[#959ca3] whitespace-nowrap">
                                        {new Date(c.created_at).toLocaleString('tr-TR')}
                                    </span>
                                </div>
                            );
                        })}
                    </div>
                )}
            </div>
        </div>
    );
}

const inputCls = 'w-full bg-[#1f2830] border border-[#2a343c] rounded-[12px] px-4 py-2.5 text-[13px] text-[#f9f8ff] outline-none focus:border-[#f5c518]';
