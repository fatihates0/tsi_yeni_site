import React, { useCallback, useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { Copy, Check, Plus, Ticket, Ban, History, AlertTriangle, RefreshCw } from 'lucide-react';
import { api } from '../lib/api';
import { useApp } from '../context/AppContext';

const STATUS_BADGES = {
    active: { label: 'Aktif', cls: 'bg-emerald-500/15 text-emerald-300 border-emerald-500/30' },
    partially_used: { label: 'Kısmen Kullanıldı', cls: 'bg-amber-500/15 text-amber-300 border-amber-500/30' },
    used: { label: 'Kullanıldı', cls: 'bg-sky-500/15 text-sky-300 border-sky-500/30' },
    expired: { label: 'Süresi Doldu', cls: 'bg-slate-500/15 text-slate-300 border-slate-500/30' },
    revoked: { label: 'İptal Edildi', cls: 'bg-rose-500/15 text-rose-300 border-rose-500/30' },
    blocked: { label: 'Engellendi', cls: 'bg-red-500/15 text-red-300 border-red-500/30' },
};

export default function InvitationsPage() {
    const { user, notify } = useApp();
    const [loading, setLoading] = useState(true);
    const [data, setData] = useState(null);
    const [creating, setCreating] = useState(false);
    const [emailConstraint, setEmailConstraint] = useState('');
    const [createdResult, setCreatedResult] = useState(null);
    const [copiedKey, setCopiedKey] = useState('');
    const [revokingId, setRevokingId] = useState(null);

    const fetchInvitations = useCallback(async () => {
        setLoading(true);
        try {
            const res = await api.get('/invitations');
            setData(res);
        } catch (err) {
            notify(err.message || 'Davetiye bilgileri yüklenemedi.', 'error');
        } finally {
            setLoading(false);
        }
    }, [notify]);

    useEffect(() => {
        if (user) {
            fetchInvitations();
        } else {
            setLoading(false);
        }
    }, [user, fetchInvitations]);

    const handleCopy = async (text, key) => {
        try {
            await navigator.clipboard.writeText(text);
            setCopiedKey(key);
            notify('Panoya kopyalandı.');
            setTimeout(() => setCopiedKey(''), 2000);
        } catch {
            notify('Kopyalama başarısız oldu.', 'error');
        }
    };

    const handleCreate = async (e) => {
        e.preventDefault();
        setCreating(true);
        try {
            const res = await api.post('/invitations', {
                email_constraint: emailConstraint.trim() || null,
            });
            setCreatedResult(res);
            setEmailConstraint('');
            notify(res.message);
            await fetchInvitations();
        } catch (err) {
            notify(err.message || 'Davetiye oluşturulamadı.', 'error');
        } finally {
            setCreating(false);
        }
    };

    const handleRevoke = async (id) => {
        setRevokingId(id);
        try {
            const res = await api.post(`/invitations/${id}/revoke`, {});
            notify(res.message);
            await fetchInvitations();
        } catch (err) {
            notify(err.message || 'Davetiye iptal edilemedi.', 'error');
        } finally {
            setRevokingId(null);
        }
    };

    if (!user) {
        return (
            <div className="bg-[#161e24] border border-[#2a343c] rounded-[22px] p-10 text-center flex flex-col items-center gap-4 max-w-lg mx-auto mt-8">
                <div className="size-12 rounded-[14px] bg-[#f5c518]/15 flex items-center justify-center">
                    <Ticket className="size-6 text-[#f5c518]" />
                </div>
                <h1 className="font-bold text-[22px] text-[#f9f8ff]">Davetiye Paneli</h1>
                <p className="text-[13px] text-[#959ca3]">
                    Davetiye panelini görüntülemek ve davetiye kodu oluşturmak için lütfen giriş yapın.
                </p>
                <div className="flex gap-3 pt-1">
                    <Link to="/login" className="bg-[#f5c518] text-[#0e1518] font-bold text-[13px] px-5 py-2.5 rounded-[12px]">
                        Giriş Yap
                    </Link>
                    <Link to="/register" className="bg-[#1f2830] text-[#f9f8ff] font-medium text-[13px] px-5 py-2.5 rounded-[12px]">
                        Kayıt Ol
                    </Link>
                </div>
            </div>
        );
    }

    const balance = data?.balance || { available: 0, reserved: 0, consumed: 0, total_granted: 0, is_blocked: false };
    const policy = data?.policy || { generation_enabled: false, default_validity_days: 7, default_max_uses: 1, max_active_invitations: 5, allow_user_revoke: true };
    const invitations = data?.invitations?.data || [];
    const transactions = data?.transactions || [];

    return (
        <div className="flex flex-col gap-[20px] w-full">
            <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                <div>
                    <h1 className="font-bold text-[#f9f8ff] text-[20px] sm:text-[26px]">
                        Davetiye Paneli
                    </h1>
                    <p className="text-[13px] text-[#959ca3] mt-0.5">
                        TSI- davetiye kodlarınızı oluşturun, hak bakiyenizi ve davet ettiğiniz üyeleri takip edin.
                    </p>
                </div>
                <button
                    type="button"
                    onClick={fetchInvitations}
                    disabled={loading}
                    className="inline-flex items-center gap-2 px-4 py-2.5 rounded-[12px] bg-[#1f2830] hover:bg-[#263038] border border-[#2a343c] text-[13px] font-medium text-[#f9f8ff] transition-colors cursor-pointer disabled:opacity-60 shrink-0 self-start sm:self-auto"
                >
                    <RefreshCw className={`size-4 ${loading ? 'animate-spin' : ''}`} />
                    Yenile
                </button>
            </div>

            {balance.is_blocked && (
                <div className="bg-[#161e24] rounded-[18px] border border-red-500/40 px-5 py-4 flex items-start gap-3 text-[13px] text-red-200">
                    <AlertTriangle className="size-5 text-red-400 shrink-0 mt-0.5" />
                    <div>
                        <div className="font-semibold">Davetiye Oluşturma Yetkiniz Engellendi</div>
                        <p className="text-red-200/80 mt-0.5">{balance.blocked_reason || 'Yönetici tarafından davetiye üretiminiz durdurulmuştur.'}</p>
                    </div>
                </div>
            )}

            {/* Balance Summary Cards */}
            <div className="grid grid-cols-2 lg:grid-cols-4 gap-[14px]">
                {[
                    { label: 'Toplam Tanımlanan', value: balance.total_granted, color: 'text-[#f9f8ff]' },
                    { label: 'Kullanılabilir Hak', value: balance.available, color: 'text-emerald-400' },
                    { label: 'Aktif / Rezerve Hak', value: balance.reserved, color: 'text-[#f5c518]' },
                    { label: 'Kullanılan Hak', value: balance.consumed, color: 'text-sky-400' },
                ].map((card) => (
                    <div key={card.label} className="bg-[#161e24] border border-[#2a343c] rounded-[16px] p-[16px]">
                        <div className="text-[11px] text-[#959ca3]">{card.label}</div>
                        <div className={`text-[22px] font-bold mt-1 ${card.color}`}>{card.value}</div>
                    </div>
                ))}
            </div>

            {/* Create Invitation Card */}
            <div className="rounded-[18px] bg-[#161e24] border border-[#2a343c] p-5 flex flex-col gap-4">
                <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                    <div>
                        <h2 className="text-[15px] font-bold text-[#f9f8ff]">Yeni TSI Davetiyesi Oluştur</h2>
                        <p className="text-[12px] text-[#959ca3] mt-0.5">
                            Oluşturulan kodlar varsayılan olarak {policy.default_max_uses} kullanımlık ve {policy.default_validity_days} gün geçerlidir. Maksimum aktif davetiye limiti: {policy.max_active_invitations}.
                        </p>
                    </div>
                </div>

                {!policy.generation_enabled ? (
                    <div className="rounded-[12px] bg-[#0e1518]/70 border border-[#2a343c]/60 px-4 py-3 text-[13px] text-[#959ca3]">
                        Davetiye üretimi şu anda sistem yöneticisi tarafından kapalı tutulmaktadır.
                    </div>
                ) : (
                    <form onSubmit={handleCreate} className="flex flex-col sm:flex-row gap-3">
                        <input
                            type="email"
                            value={emailConstraint}
                            onChange={(e) => setEmailConstraint(e.target.value)}
                            placeholder="Opsiyonel: Sadece belirli e-posta adresi için kısıtla"
                            className="flex-1 bg-[#1f2830] border border-[#2a343c] focus:border-[#f5c518]/50 rounded-[12px] px-3.5 py-2.5 text-[13px] text-[#f9f8ff] placeholder-[#959ca3] outline-none transition-colors"
                        />
                        <button
                            type="submit"
                            disabled={creating || balance.available < 1 || balance.is_blocked}
                            className="inline-flex items-center justify-center gap-2 bg-[#f5c518] hover:brightness-105 disabled:opacity-50 text-[#0e1518] font-bold text-[13px] px-5 py-2.5 rounded-[12px] cursor-pointer transition-all shrink-0"
                        >
                            <Plus className="size-4" />
                            {creating ? 'Oluşturuluyor...' : 'Davetiye Oluştur'}
                        </button>
                    </form>
                )}

                {createdResult && (
                    <div className="rounded-[14px] border border-[#f5c518]/40 bg-[#0e1518]/70 p-4 flex flex-col gap-3">
                        <div className="text-[13px] font-semibold text-[#f5c518]">
                            Yeni Davetiye Kodunuz Hazır — Güvenlik nedeniyle tam kod yalnızca şimdi gösterilir, lütfen kopyalayın:
                        </div>
                        <div className="flex flex-col sm:flex-row gap-2">
                            <div className="flex-1 bg-[#161e24] border border-[#2a343c] rounded-[10px] px-3 py-2 font-mono text-[13px] text-[#f9f8ff] flex items-center justify-between gap-2">
                                <span className="truncate">{createdResult.raw_code}</span>
                                <button
                                    type="button"
                                    onClick={() => handleCopy(createdResult.raw_code, 'raw')}
                                    className="text-[#f5c518] hover:underline text-[12px] inline-flex items-center gap-1 shrink-0 cursor-pointer"
                                >
                                    {copiedKey === 'raw' ? <Check className="size-3.5" /> : <Copy className="size-3.5" />}
                                    Kodu Kopyala
                                </button>
                            </div>
                            <button
                                type="button"
                                onClick={() => handleCopy(createdResult.invite_url, 'url')}
                                className="bg-[#1f2830] hover:bg-[#263038] border border-[#2a343c] rounded-[10px] px-3.5 py-2 text-[12px] font-medium text-[#f9f8ff] inline-flex items-center justify-center gap-1.5 cursor-pointer shrink-0 transition-colors"
                            >
                                {copiedKey === 'url' ? <Check className="size-3.5 text-emerald-400" /> : <Copy className="size-3.5 text-[#f5c518]" />}
                                Kayıt Bağlantısını Kopyala
                            </button>
                        </div>
                    </div>
                )}
            </div>

            {/* My Invitations List */}
            <div className="rounded-[18px] bg-[#161e24] border border-[#2a343c] overflow-hidden">
                <div className="px-5 py-4 border-b border-[#2a343c] flex items-center justify-between">
                    <h2 className="text-[15px] font-bold text-[#f9f8ff]">Davetiyelerim</h2>
                    <span className="bg-[#1f2830] px-[10px] py-[3px] rounded-[10px] text-[12px] font-semibold text-[#f5c518]">{invitations.length} kayıt</span>
                </div>
                <div className="overflow-x-auto">
                    <table className="w-full text-left text-[13px]">
                        <thead className="bg-[#12191e] text-[#959ca3] text-[12px] border-b border-[#2a343c]/60">
                            <tr>
                                <th className="px-4 py-3 font-medium">Kod</th>
                                <th className="px-4 py-3 font-medium">Durum</th>
                                <th className="px-4 py-3 font-medium">Kullanım</th>
                                <th className="px-4 py-3 font-medium">Oluşturulma</th>
                                <th className="px-4 py-3 font-medium">Son Geçerlilik</th>
                                <th className="px-4 py-3 font-medium">Davet Edilen Üye</th>
                                <th className="px-4 py-3 font-medium text-right">İşlem</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-[#2a343c]/60 text-[#f9f8ff]">
                            {invitations.length === 0 ? (
                                <tr>
                                    <td colSpan={7} className="px-4 py-8 text-center text-[#959ca3]">
                                        Henüz oluşturulmuş davetiyeniz bulunmuyor.
                                    </td>
                                </tr>
                            ) : (
                                invitations.map((inv) => {
                                    const badge = STATUS_BADGES[inv.status] || { label: inv.status, cls: 'bg-slate-500/15 text-slate-300 border-slate-500/30' };
                                    return (
                                        <tr key={inv.id} className="hover:bg-[#1f2830]/40 transition-colors">
                                            <td className="px-4 py-3 font-mono text-[12px]">{inv.code_masked}</td>
                                            <td className="px-4 py-3">
                                                <span className={`inline-flex items-center px-2.5 py-0.5 rounded-full text-[11px] font-medium border ${badge.cls}`}>
                                                    {badge.label}
                                                </span>
                                            </td>
                                            <td className="px-4 py-3">{inv.used_count} / {inv.max_uses} (Kalan: {inv.remaining_uses})</td>
                                            <td className="px-4 py-3 text-[#959ca3]">{inv.created_at ? new Date(inv.created_at).toLocaleDateString('tr-TR') : '-'}</td>
                                            <td className="px-4 py-3 text-[#959ca3]">{inv.expires_at ? new Date(inv.expires_at).toLocaleDateString('tr-TR') : 'Süresiz'}</td>
                                            <td className="px-4 py-3">
                                                {inv.redemptions?.length > 0 ? (
                                                    <div className="flex flex-wrap gap-1">
                                                        {inv.redemptions.map((r) => (
                                                            <span key={r.id} className="px-2 py-0.5 rounded bg-[#1f2830] text-[11px]">
                                                                {r.invited_user?.name || 'Silinmiş Üye'}
                                                            </span>
                                                        ))}
                                                    </div>
                                                ) : (
                                                    <span className="text-[#959ca3]">-</span>
                                                )}
                                            </td>
                                            <td className="px-4 py-3 text-right">
                                                {inv.can_revoke && policy.allow_user_revoke ? (
                                                    <button
                                                        type="button"
                                                        onClick={() => handleRevoke(inv.id)}
                                                        disabled={revokingId === inv.id}
                                                        className="inline-flex items-center gap-1 px-2.5 py-1 rounded-[10px] bg-red-500/15 hover:bg-red-500/25 text-red-400 text-[12px] font-medium cursor-pointer transition-colors"
                                                    >
                                                        <Ban className="size-3.5" />
                                                        İptal Et
                                                    </button>
                                                ) : (
                                                    <span className="text-[#959ca3] text-[12px]">-</span>
                                                )}
                                            </td>
                                        </tr>
                                    );
                                })
                            )}
                        </tbody>
                    </table>
                </div>
            </div>

            {/* Balance Transaction History */}
            <div className="rounded-[18px] bg-[#161e24] border border-[#2a343c] overflow-hidden">
                <div className="px-5 py-4 border-b border-[#2a343c] flex items-center gap-2">
                    <History className="size-4 text-[#f5c518]" />
                    <h2 className="text-[15px] font-bold text-[#f9f8ff]">Bakiye Hareket Geçmişi</h2>
                </div>
                <div className="overflow-x-auto">
                    <table className="w-full text-left text-[13px]">
                        <thead className="bg-[#12191e] text-[#959ca3] text-[12px] border-b border-[#2a343c]/60">
                            <tr>
                                <th className="px-4 py-3 font-medium">Tarih</th>
                                <th className="px-4 py-3 font-medium">İşlem</th>
                                <th className="px-4 py-3 font-medium">Değişim</th>
                                <th className="px-4 py-3 font-medium">Bakiye (K/R/T)</th>
                                <th className="px-4 py-3 font-medium">Açıklama</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-[#2a343c]/60 text-[#f9f8ff]">
                            {transactions.length === 0 ? (
                                <tr>
                                    <td colSpan={5} className="px-4 py-6 text-center text-[#959ca3]">
                                        Henüz bakiye hareketi bulunmuyor.
                                    </td>
                                </tr>
                            ) : (
                                transactions.map((tx) => (
                                    <tr key={tx.id} className="hover:bg-[#1f2830]/40 transition-colors">
                                        <td className="px-4 py-2.5 text-[#959ca3] text-[12px]">
                                            {tx.created_at ? new Date(tx.created_at).toLocaleString('tr-TR') : '-'}
                                        </td>
                                        <td className="px-4 py-2.5 font-mono text-[12px]">{tx.type}</td>
                                        <td className="px-4 py-2.5 text-[12px]">
                                            {tx.delta_available !== 0 && <span className={tx.delta_available > 0 ? 'text-emerald-400 mr-2' : 'text-red-400 mr-2'}>K: {tx.delta_available > 0 ? `+${tx.delta_available}` : tx.delta_available}</span>}
                                            {tx.delta_reserved !== 0 && <span className="text-amber-300 mr-2">R: {tx.delta_reserved > 0 ? `+${tx.delta_reserved}` : tx.delta_reserved}</span>}
                                            {tx.delta_consumed !== 0 && <span className="text-sky-300">T: +{tx.delta_consumed}</span>}
                                        </td>
                                        <td className="px-4 py-2.5 text-[12px] text-[#959ca3]">
                                            {tx.balance_available_after} / {tx.balance_reserved_after} / {tx.balance_consumed_after}
                                        </td>
                                        <td className="px-4 py-2.5 text-[12px]">{tx.reason || '-'}</td>
                                    </tr>
                                ))
                            )}
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    );
}
