import React, { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import {
    Gauge,
    AudioWaveform,
    Download,
    MessageSquare,
    Clock,
    Infinity as InfinityIcon,
    Crown,
    Archive,
    FolderDown,
    HardDrive,
    Lock,
    Sparkles,
} from 'lucide-react';
import { api } from '../lib/api';
import { useApp } from '../context/AppContext';

function formatResetAt(iso) {
    if (!iso) return null;
    const d = new Date(new Date(iso).getTime() + 1000);
    return d.toLocaleString('tr-TR', {
        day: 'numeric',
        month: 'short',
        year: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
    });
}

function hasLimit(metric, isConcurrent = false) {
    if (!metric) return false;
    const cap = isConcurrent ? metric.limit : metric.effective_limit;
    return cap !== null && cap !== undefined;
}

/**
 * Resolve the single active quota row using Günlük > Haftalık > Aylık precedence.
 */
function buildActiveQuota(group, labels, isAdmin) {
    if (isAdmin) {
        return { key: 'unlimited', label: labels.unlimited, unlimited: true };
    }

    const candidates = [
        { key: 'daily', metric: group?.daily, label: labels.daily },
        { key: 'weekly', metric: group?.weekly, label: labels.weekly },
        { key: 'monthly', metric: group?.monthly, label: labels.monthly },
    ];

    const active = candidates.find((c) => c.label && hasLimit(c.metric));
    if (!active) {
        return { key: 'unlimited', label: labels.unlimited, unlimited: true };
    }

    const total = Number(active.metric.effective_limit ?? 0);
    if (total <= 0) {
        return { key: active.key, label: active.label, disabled: true };
    }

    return {
        key: active.key,
        label: active.label,
        used: Number(active.metric.used ?? 0),
        total,
        remaining: Math.max(0, Number(active.metric.remaining ?? 0)),
        resetsAt: active.metric.resets_at,
        bonus: Number(active.metric.bonus ?? 0),
        rollover: Number(active.metric.rollover ?? 0),
    };
}

function FeatureLimitCard({ title, icon: Icon, row, extraConcurrent = null, extraMeta = null }) {
    const isUnlimited = Boolean(row.unlimited);
    const isDisabled = Boolean(row.disabled);
    const total = Number(row.total ?? 0);
    const used = Number(row.used ?? 0);
    const remaining = Math.max(0, Number(row.remaining ?? 0));
    const pct = total > 0 ? Math.min(100, Math.round((used / total) * 100)) : 0;
    const isExhausted = !isUnlimited && !isDisabled && remaining <= 0;
    const isLow = !isUnlimited && !isDisabled && !isExhausted && total > 0 && remaining / total <= 0.25;
    const resetLabel = formatResetAt(row.resetsAt);

    return (
        <div
            className={`bg-[#161e24] border rounded-[18px] p-5 flex flex-col gap-3.5 transition-colors ${isDisabled ? 'border-[#2a343c]/60 opacity-80' : 'border-[#2a343c]'
                }`}
        >
            <div className="flex items-start justify-between gap-3">
                <div className="flex items-center gap-3 min-w-0">
                    <div
                        className={`size-10 rounded-[12px] flex items-center justify-center shrink-0 ${isDisabled
                            ? 'bg-red-500/10 text-red-400'
                            : isUnlimited
                                ? 'bg-emerald-500/15 text-emerald-400'
                                : 'bg-[#f5c518]/15 text-[#f5c518]'
                            }`}
                    >
                        <Icon className="size-5" />
                    </div>
                    <div className="min-w-0">
                        <h3 className="font-bold text-[15px] text-[#f9f8ff] truncate">{title}</h3>
                        <p className="text-[11px] text-[#959ca3] truncate">{row.label}</p>
                    </div>
                </div>

                {isDisabled ? (
                    <span className="bg-red-500/15 text-red-400 text-[11px] font-bold px-2.5 py-1 rounded-full flex items-center gap-1 shrink-0">
                        <Lock className="size-3" />
                        Kapalı
                    </span>
                ) : isUnlimited ? (
                    <span className="bg-emerald-500/15 text-emerald-400 text-[11px] font-bold px-2.5 py-1 rounded-full flex items-center gap-1 shrink-0">
                        <InfinityIcon className="size-3.5" />
                        Sınırsız
                    </span>
                ) : (
                    <span
                        className={`text-[11px] font-bold px-2.5 py-1 rounded-full shrink-0 ${isExhausted
                            ? 'bg-red-500/15 text-red-400'
                            : isLow
                                ? 'bg-amber-500/15 text-amber-400'
                                : 'bg-[#f5c518]/15 text-[#f5c518]'
                            }`}
                    >
                        Kalan: {remaining}
                    </span>
                )}
            </div>

            {isDisabled ? (
                <div className="bg-[#0e1518]/70 border border-[#2a343c]/60 rounded-[12px] px-3.5 py-2.5 text-[12px] text-[#959ca3]">
                    Mevcut paketinizde bu özellik kapalıdır.
                </div>
            ) : isUnlimited ? (
                <div className="bg-[#0e1518]/70 border border-[#2a343c]/60 rounded-[12px] px-3.5 py-2.5 text-[12px] text-emerald-400/90 font-medium">
                    Kota sınırı olmadan kullanabilirsiniz.
                </div>
            ) : (
                <div className="flex flex-col gap-2">
                    <div className="w-full h-[7px] bg-[#0e1518] border border-[#2a343c]/50 rounded-full overflow-hidden">
                        <div
                            className={`h-full rounded-full transition-all ${isExhausted ? 'bg-red-500' : isLow ? 'bg-amber-400' : 'bg-[#f5c518]'
                                }`}
                            style={{ width: `${pct}%` }}
                        />
                    </div>
                    <div className="flex items-center justify-between gap-2 text-[11.5px] text-[#959ca3] flex-wrap">
                        <span>
                            Kullanılan: <strong className="text-[#f9f8ff]">{used}</strong> / {total}
                        </span>
                        {(row.bonus > 0 || row.rollover > 0) && (
                            <span className="text-[#f5c518] font-medium">
                                {[
                                    row.bonus > 0 ? `+${row.bonus} bonus` : null,
                                    row.rollover > 0 ? `+${row.rollover} devir` : null,
                                ]
                                    .filter(Boolean)
                                    .join(' • ')}
                            </span>
                        )}
                    </div>
                    {resetLabel && (
                        <p className="text-[11px] text-[#959ca3] flex items-center gap-1.5 pt-0.5">
                            <Clock className="size-3 shrink-0" />
                            <span>Sıfırlanma: {resetLabel}</span>
                        </p>
                    )}
                </div>
            )}

            {extraConcurrent && !isDisabled && (
                <div className="pt-2.5 border-t border-[#2a343c]/60 flex items-center justify-between text-[12px]">
                    <span className="text-[#959ca3]">Eşzamanlı Dönüştürme</span>
                    <span className="font-semibold text-[#f9f8ff]">
                        {extraConcurrent.active} / {extraConcurrent.limit} aktif
                    </span>
                </div>
            )}
            {extraMeta && !isDisabled && (
                <div className="pt-2.5 border-t border-[#2a343c]/60 flex items-center justify-between text-[12px]">
                    <span className="text-[#959ca3]">{extraMeta.label}</span>
                    <span className="font-semibold text-[#f9f8ff]">{extraMeta.value}</span>
                </div>
            )}
        </div>
    );
}

export default function LimitsPage() {
    const { user, authLoading } = useApp();
    const [summary, setSummary] = useState(null);
    const [loading, setLoading] = useState(true);

    useEffect(() => {
        if (authLoading) return;
        if (!user) {
            setLoading(false);
            return;
        }
        let active = true;
        setLoading(true);
        api.get('/profile')
            .then((res) => {
                if (active) setSummary(res.vip_summary || null);
            })
            .catch(() => { })
            .finally(() => {
                if (active) setLoading(false);
            });
        return () => {
            active = false;
        };
    }, [user, authLoading]);

    if (!authLoading && !user) {
        return (
            <div className="bg-[#161e24] border border-[#2a343c] rounded-[22px] p-10 text-center flex flex-col items-center gap-4 max-w-lg mx-auto mt-8">
                <div className="size-12 rounded-[14px] bg-[#f5c518]/15 flex items-center justify-center">
                    <Gauge className="size-6 text-[#f5c518]" />
                </div>
                <h1 className="font-bold text-[22px] text-[#f9f8ff]">Limitlerim</h1>
                <p className="text-[13px] text-[#959ca3]">
                    Kalan dönüştürme, indirme ve talep limitlerinizi görmek için lütfen giriş yapın.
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

    const isAdmin = summary?.status === 'admin';
    const planName = isAdmin ? 'Yönetici (Admin)' : summary?.plan?.name || 'Standart Üye';
    const usage = summary?.usage || {};
    const limits = summary?.limits || {};

    const queueName = limits.queue_name || summary?.plan?.queue_name;
    const queueLabel =
        queueName === 'admin_convert'
            ? 'Admin Öncelikli'
            : queueName === 'vip_convert'
                ? 'VIP Öncelikli'
                : 'Standart';

    const codecAccessLabel =
        isAdmin || limits.all_codecs_allowed
            ? 'Tüm Formatlar'
            : Array.isArray(summary?.allowed_codec_ids) && summary.allowed_codec_ids.length > 0
                ? `${summary.allowed_codec_ids.length} Seçili Format`
                : 'Temel Formatlar';

    const channelsLabel =
        Array.isArray(limits.allowed_channels) && limits.allowed_channels.length > 0
            ? limits.allowed_channels.join(', ')
            : 'Tümü (2.0 / 5.1 / 7.1)';

    const durationSub = isAdmin
        ? 'Tam Yetkili (Sınırsız)'
        : summary?.is_lifetime
            ? 'Süresiz (Lifetime)'
            : summary?.expires_at
                ? `Kalan: ${summary.days_remaining} gün`
                : 'Süresiz / Standart';

    const downloadQuota = buildActiveQuota(
        usage.download,
        {
            daily: 'Günlük İndirme',
            weekly: 'Haftalık İndirme',
            monthly: 'Aylık İndirme',
            unlimited: 'Sınırsız İndirme',
        },
        isAdmin
    );

    const convertQuota = buildActiveQuota(
        usage.convert,
        {
            daily: 'Günlük Dönüştürme',
            weekly: 'Haftalık Dönüştürme',
            monthly: 'Aylık Dönüştürme',
            unlimited: 'Sınırsız Dönüştürme',
        },
        isAdmin
    );

    const requestQuota = buildActiveQuota(
        usage.request,
        {
            daily: 'Günlük Ses Talebi',
            weekly: 'Haftalık Ses Talebi',
            monthly: 'Aylık Ses Talebi',
            unlimited: 'Sınırsız Ses Talebi',
        },
        isAdmin
    );

    const zipDownloadQuota = buildActiveQuota(
        usage.zip_download,
        {
            daily: 'Günlük ZIP Dosya İndirme',
            weekly: 'Haftalık ZIP Dosya İndirme',
            monthly: 'Aylık ZIP Dosya İndirme',
            unlimited: 'Sınırsız ZIP Dosya İndirme',
        },
        isAdmin
    );

    const torrentQuota = buildActiveQuota(
        usage.torrent,
        {
            daily: 'Günlük Torrent İndirme',
            weekly: 'Haftalık Torrent İndirme',
            monthly: 'Aylık Torrent İndirme',
            unlimited: 'Sınırsız Torrent İndirme',
        },
        isAdmin
    );

    const maxTorrentSizeGb = limits.max_torrent_size_gb;
    const torrentSizeMeta = {
        label: 'Maks. Dosya Boyutu',
        value: isAdmin || maxTorrentSizeGb === null || maxTorrentSizeGb === undefined
            ? 'Sınırsız'
            : `${maxTorrentSizeGb} GB`,
    };

    const concurrentExtra =
        !isAdmin && hasLimit(usage.convert?.concurrent, true)
            ? {
                active: Number(usage.convert.concurrent.active ?? 0),
                limit: Number(usage.convert.concurrent.limit ?? 0),
            }
            : null;

    return (
        <div className="flex flex-col gap-[20px] w-full">
            {/* Hero Header */}
            <div>
                <h1 className="font-bold text-[#f9f8ff] text-[20px] sm:text-[26px] flex items-center gap-2.5">
                    Limitlerim
                </h1>
                <p className="text-[13px] text-[#959ca3] mt-0.5">
                    Üyelik paketinize tanımlı güncel kullanım hakları ve sıfırlanma zamanları.
                </p>
            </div>

            {/* 4-Tile Account Summary */}
            {!loading && summary && (
                <div className="grid grid-cols-2 lg:grid-cols-4 gap-[14px]">
                    <div className="bg-[#161e24] border border-[#2a343c] rounded-[16px] p-[16px]">
                        <div className="text-[11px] text-[#959ca3] flex items-center gap-1.5">
                            <Crown className="size-3.5 text-[#f5c518]" />
                            Mevcut Paket
                        </div>
                        <div className="font-bold text-[17px] text-[#f5c518] mt-1 truncate">{planName}</div>
                        <div className="text-[11px] text-[#959ca3] mt-0.5">{durationSub}</div>
                    </div>
                    <div className="bg-[#161e24] border border-[#2a343c] rounded-[16px] p-[16px]">
                        <div className="text-[11px] text-[#959ca3]">Kuyruk Önceliği</div>
                        <div className="font-bold text-[17px] text-emerald-400 mt-1">{queueLabel}</div>
                        <div className="text-[11px] text-[#959ca3] mt-0.5">Dönüştürme sırası</div>
                    </div>
                    <div className="bg-[#161e24] border border-[#2a343c] rounded-[16px] p-[16px]">
                        <div className="text-[11px] text-[#959ca3]">Ses Codec Erişimi</div>
                        <div className="font-bold text-[17px] text-[#f9f8ff] mt-1 truncate">{codecAccessLabel}</div>
                        <div className="text-[11px] text-[#959ca3] mt-0.5">İndirme &amp; Dönüştürme</div>
                    </div>
                    <div className="bg-[#161e24] border border-[#2a343c] rounded-[16px] p-[16px]">
                        <div className="text-[11px] text-[#959ca3]">İzinli Kanallar</div>
                        <div className="font-bold text-[17px] text-[#f9f8ff] mt-1 truncate">{channelsLabel}</div>
                        <div className="text-[11px] text-[#959ca3] mt-0.5">Ses kanal desteği</div>
                    </div>
                </div>
            )}

            {/* Installment Banner */}
            {!loading && summary?.installment?.is_active && (
                <div className="bg-[#161e24] border border-[#f5c518]/40 rounded-[18px] px-5 py-4 flex flex-col gap-3">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <div className="flex flex-wrap items-center gap-2.5">
                            <span className="px-2.5 py-0.5 rounded bg-[#f5c518]/15 text-[#f5c518] text-[11px] font-bold">
                                Taksitli Üyelik
                            </span>
                            <span className="text-[13px] font-semibold text-[#f9f8ff]">
                                Kalan Taksit: {summary.installment.remaining} / {summary.installment.total}
                            </span>
                            {summary.installment.overdue_count > 0 && (
                                <span className="px-2 py-0.5 rounded bg-red-500/15 text-red-400 text-[11px] font-bold">
                                    {summary.installment.overdue_count} Gecikmiş
                                </span>
                            )}
                        </div>
                        {summary.installment.target_plan_name && (
                            <span className="text-[12px] text-[#959ca3]">
                                Hedef Paket: <strong className="text-[#f9f8ff]">{summary.installment.target_plan_name}</strong>
                            </span>
                        )}
                    </div>
                    {Array.isArray(summary.installment.schedule) && summary.installment.schedule.length > 0 && (
                        <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-2 pt-2.5 border-t border-[#2a343c]/60">
                            {summary.installment.schedule.map((row) => {
                                const isPaid = row.status === 'paid';
                                const isOverdue = row.status === 'pending' && Boolean(row.is_overdue);
                                return (
                                    <div
                                        key={row.id}
                                        className="bg-[#0e1518] border border-[#2a343c]/70 rounded-[10px] px-3 py-2 flex items-center justify-between gap-2 text-[12px]"
                                    >
                                        <div className="flex flex-col">
                                            <span className="font-semibold text-[#f9f8ff]">
                                                {row.installment_number}/{summary.installment.total} Taksit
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

            {/* Feature Quota Cards */}
            {loading ? (
                <div className="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-4">
                    {Array.from({ length: 5 }).map((_, i) => (
                        <div key={i} className="h-[132px] rounded-[18px] bg-[#161e24] animate-pulse" />
                    ))}
                </div>
            ) : !summary ? (
                <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-10 text-center text-[#959ca3]">
                    Limit bilgileri yüklenemedi.
                </div>
            ) : (
                <div className="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-4">
                    <FeatureLimitCard title="Ses İndirme" icon={Download} row={downloadQuota} />
                    <FeatureLimitCard
                        title="Ses Dönüştürme"
                        icon={AudioWaveform}
                        row={convertQuota}
                        extraConcurrent={concurrentExtra}
                    />
                    <FeatureLimitCard title="Ses Talebi" icon={MessageSquare} row={requestQuota} />
                    <FeatureLimitCard title="ZIP Dosya İndirme" icon={FolderDown} row={zipDownloadQuota} />
                    <FeatureLimitCard
                        title="Torrent İndirme"
                        icon={HardDrive}
                        row={torrentQuota}
                        extraMeta={torrentSizeMeta}
                    />
                </div>
            )}
        </div>
    );
}
