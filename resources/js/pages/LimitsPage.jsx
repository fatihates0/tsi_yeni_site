import React, { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { Gauge, AudioWaveform, Download, MessageSquare, Clock, Infinity as InfinityIcon, Crown, Info } from 'lucide-react';
import { api } from '../lib/api';
import { useApp } from '../context/AppContext';

function formatResetAt(iso) {
    if (!iso) return null;
    const d = new Date(new Date(iso).getTime() + 1000);
    return d.toLocaleString('tr-TR', {
        day: 'numeric',
        month: 'long',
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

function buildPeriodRows(group, labels, isAdmin, extraRows = []) {
    if (isAdmin) {
        return [{ key: 'unlimited', label: labels.unlimited, unlimited: true }];
    }

    const daily = hasLimit(group?.daily) ? group.daily : null;
    const weekly = hasLimit(group?.weekly) ? group.weekly : null;
    const monthly = hasLimit(group?.monthly) ? group.monthly : null;

    const rows = [];

    if (daily) {
        let effectiveRemaining = Number(daily.remaining ?? 0);
        let cappedBy = null;
        if (weekly && Number(weekly.remaining ?? 0) < effectiveRemaining) {
            effectiveRemaining = Number(weekly.remaining ?? 0);
            cappedBy = 'Haftalık kalan hak ile sınırlı';
        }
        if (monthly && Number(monthly.remaining ?? 0) < effectiveRemaining) {
            effectiveRemaining = Number(monthly.remaining ?? 0);
            cappedBy = 'Aylık kalan hak ile sınırlı';
        }
        rows.push({
            key: 'daily',
            label: labels.daily,
            used: Number(daily.used ?? 0),
            total: Number(daily.effective_limit ?? 0),
            remaining: effectiveRemaining,
            resetsAt: daily.resets_at,
            bonus: Number(daily.bonus ?? 0),
            rollover: Number(daily.rollover ?? 0),
            cappedBy,
        });
    }

    if (weekly) {
        let effectiveRemaining = Number(weekly.remaining ?? 0);
        let cappedBy = null;
        if (monthly && Number(monthly.remaining ?? 0) < effectiveRemaining) {
            effectiveRemaining = Number(monthly.remaining ?? 0);
            cappedBy = 'Aylık kalan hak ile sınırlı';
        }
        rows.push({
            key: 'weekly',
            label: labels.weekly,
            used: Number(weekly.used ?? 0),
            total: Number(weekly.effective_limit ?? 0),
            remaining: effectiveRemaining,
            resetsAt: weekly.resets_at,
            bonus: Number(weekly.bonus ?? 0),
            rollover: Number(weekly.rollover ?? 0),
            cappedBy,
        });
    }

    if (monthly) {
        rows.push({
            key: 'monthly',
            label: labels.monthly,
            used: Number(monthly.used ?? 0),
            total: Number(monthly.effective_limit ?? 0),
            remaining: Number(monthly.remaining ?? 0),
            resetsAt: monthly.resets_at,
            bonus: Number(monthly.bonus ?? 0),
            rollover: Number(monthly.rollover ?? 0),
            cappedBy: null,
        });
    }

    if (rows.length === 0) {
        rows.push({ key: 'unlimited', label: labels.unlimited, unlimited: true });
    }

    return [...rows, ...extraRows];
}

function LimitCard({ row }) {
    if (row.unlimited) {
        return (
            <div className="bg-[#161e24] border border-[#2a343c] rounded-[16px] p-4 flex items-center justify-between gap-3">
                <p className="text-[14px] font-semibold text-[#f9f8ff]">{row.label}</p>
                <span className="bg-[#22c55e]/15 text-[#4ade80] text-[12px] font-bold px-2.5 py-1 rounded-full flex items-center gap-1 shrink-0">
                    <InfinityIcon className="size-3.5" />
                    Sınırsız
                </span>
            </div>
        );
    }

    const total = Number(row.total ?? 0);
    const used = Number(row.used ?? 0);
    const remaining = Math.max(0, Number(row.remaining ?? 0));
    const pct = total > 0 ? Math.min(100, Math.round((used / total) * 100)) : 0;
    const isExhausted = remaining <= 0;
    const isLow = !isExhausted && total > 0 && remaining / total <= 0.25;
    const resetLabel = row.isConcurrent ? null : formatResetAt(row.resetsAt);

    return (
        <div className="bg-[#161e24] border border-[#2a343c] rounded-[16px] p-4 flex flex-col gap-3">
            <div className="flex items-start justify-between gap-3">
                <div className="min-w-0">
                    <p className="text-[14px] font-semibold text-[#f9f8ff]">{row.label}</p>
                    {resetLabel && (
                        <p className="text-[11px] text-[#959ca3] mt-0.5 flex items-center gap-1">
                            <Clock className="size-3 shrink-0" />
                            <span>Sıfırlanma: {resetLabel}</span>
                        </p>
                    )}
                </div>

                <span
                    className={`text-[12px] font-bold px-2.5 py-1 rounded-full shrink-0 ${
                        isExhausted
                            ? 'bg-[#ef4444]/15 text-[#f87171]'
                            : isLow
                            ? 'bg-[#f59e0b]/15 text-[#fbbf24]'
                            : 'bg-[#f5c518]/15 text-[#f5c518]'
                    }`}
                >
                    Kalan: {remaining}
                </span>
            </div>

            <div className="w-full h-[7px] bg-[#263038] rounded-full overflow-hidden">
                <div
                    className={`h-full rounded-full transition-all ${
                        isExhausted ? 'bg-[#ef4444]' : isLow ? 'bg-[#f59e0b]' : 'bg-[#f5c518]'
                    }`}
                    style={{ width: `${pct}%` }}
                />
            </div>

            <div className="flex items-center justify-between gap-2 text-[11px] text-[#959ca3] flex-wrap">
                <span>
                    {row.isConcurrent ? `Aktif: ${used}` : `Kullanılan: ${used}`} / {total}
                </span>
                {(row.bonus > 0 || row.rollover > 0) && (
                    <span className="text-[#f5c518]">
                        {[
                            row.bonus > 0 ? `+${row.bonus} bonus` : null,
                            row.rollover > 0 ? `+${row.rollover} devir` : null,
                        ]
                            .filter(Boolean)
                            .join(' • ')}
                    </span>
                )}
            </div>

            {row.cappedBy && (
                <p className="text-[11px] text-[#fbbf24] flex items-center gap-1">
                    <Info className="size-3 shrink-0" />
                    <span>{row.cappedBy}</span>
                </p>
            )}
        </div>
    );
}

function gridClass(count) {
    if (count === 1) return 'grid grid-cols-1 md:grid-cols-2 gap-3.5';
    if (count === 2) return 'grid grid-cols-1 md:grid-cols-2 gap-3.5';
    if (count === 3) return 'grid grid-cols-1 md:grid-cols-3 gap-3.5';
    return 'grid grid-cols-1 md:grid-cols-2 xl:grid-cols-4 gap-3.5';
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
            .catch(() => {})
            .finally(() => {
                if (active) setLoading(false);
            });
        return () => {
            active = false;
        };
    }, [user, authLoading]);

    if (!authLoading && !user) {
        return (
            <div className="bg-[#161e24] border border-[#2a343c] rounded-[20px] p-10 text-center flex flex-col items-center gap-4 max-w-lg mx-auto mt-8">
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
    const planName = isAdmin ? 'Yönetici (Admin)' : summary?.plan?.name || 'Ücretsiz';
    const usage = summary?.usage || {};

    const concurrentExtra =
        !isAdmin && hasLimit(usage.convert?.concurrent, true)
            ? [
                  {
                      key: 'concurrent',
                      label: 'Eşzamanlı İşlem',
                      used: Number(usage.convert.concurrent.active ?? 0),
                      total: Number(usage.convert.concurrent.limit ?? 0),
                      remaining: Number(usage.convert.concurrent.remaining ?? 0),
                      isConcurrent: true,
                      bonus: 0,
                      rollover: 0,
                  },
              ]
            : [];

    const convertRows = buildPeriodRows(
        usage.convert,
        {
            daily: 'Günlük Dönüştürme',
            weekly: 'Haftalık Dönüştürme',
            monthly: 'Aylık Dönüştürme',
            unlimited: 'Dönüştürme Hakkı',
        },
        isAdmin,
        concurrentExtra
    );

    const downloadRows = buildPeriodRows(
        usage.download,
        {
            daily: 'Günlük İndirme',
            monthly: 'Aylık İndirme',
            unlimited: 'İndirme Hakkı',
        },
        isAdmin
    );

    const zipRows = buildPeriodRows(
        usage.zip,
        {
            monthly: 'Aylık Sezon ZIP Oluşturma',
            unlimited: 'Sezon ZIP Oluşturma',
        },
        isAdmin
    );

    const zipDownloadRows = buildPeriodRows(
        usage.zip_download,
        {
            daily: 'Günlük ZIP İndirme',
            monthly: 'Aylık ZIP İndirme',
            unlimited: 'ZIP İndirme Hakkı',
        },
        isAdmin
    );

    const requestRows = buildPeriodRows(
        usage.request,
        {
            daily: 'Günlük Talep',
            weekly: 'Haftalık Talep',
            monthly: 'Aylık Talep',
            unlimited: 'Talep Hakkı',
        },
        isAdmin
    );

    return (
        <div className="flex flex-col gap-[24px] w-full">
            <div className="flex flex-wrap items-center justify-between gap-4">
                <div>
                    <h1 className="font-bold text-[#f9f8ff] text-[20px] sm:text-[26px] flex items-center gap-2.5">
                        <Gauge className="size-6 text-[#f5c518]" />
                        Limitlerim
                    </h1>
                    <p className="text-[13px] text-[#959ca3] mt-0.5">
                        Paketinize göre tanımlı kalan kullanım haklarınız ve limit sıfırlanma tarihleri.
                    </p>
                </div>

                {!loading && summary && (
                    <div className="flex items-center gap-3 flex-wrap">
                        <span className="bg-[#1f2830] border border-[#f5c518]/40 text-[#f5c518] text-[13px] font-bold px-3.5 py-2 rounded-[12px] flex items-center gap-1.5">
                            <Crown className="size-4" />
                            {planName}
                        </span>
                        {!isAdmin && (
                            <Link
                                to="/vip"
                                className="bg-[#f5c518] hover:brightness-105 text-[#0e1518] font-bold text-[13px] px-4 py-2 rounded-[12px]"
                            >
                                Paketi Yükselt
                            </Link>
                        )}
                    </div>
                )}
            </div>

            {!loading && summary?.installment?.is_active && (
                <div className="bg-[#161e24] border border-[#f5c518]/40 rounded-[16px] px-5 py-3.5 flex flex-col gap-3">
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
                                Hedef Paket:{' '}
                                <strong className="text-[#f9f8ff]">
                                    {summary.installment.target_plan_name}
                                </strong>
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
                                        className="bg-[#1f2830] border border-[#2a343c]/70 rounded-[10px] px-3 py-2 flex items-center justify-between gap-2 text-[12px]"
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

            {loading ? (
                <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4">
                    {Array.from({ length: 4 }).map((_, i) => (
                        <div key={i} className="h-[116px] rounded-[16px] bg-[#161e24] animate-pulse" />
                    ))}
                </div>
            ) : !summary ? (
                <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-10 text-center text-[#959ca3]">
                    Limit bilgileri yüklenemedi.
                </div>
            ) : (
                <div className="flex flex-col gap-6">
                    <section className="flex flex-col gap-3">
                        <h2 className="font-bold text-[16px] text-[#f9f8ff] flex items-center gap-2">
                            <AudioWaveform className="size-4 text-[#f5c518]" />
                            Ses Dönüştürme
                        </h2>
                        <div className={gridClass(convertRows.length)}>
                            {convertRows.map((row) => (
                                <LimitCard key={row.key} row={row} />
                            ))}
                        </div>
                    </section>

                    <section className="flex flex-col gap-3">
                        <h2 className="font-bold text-[16px] text-[#f9f8ff] flex items-center gap-2">
                            <Download className="size-4 text-[#f5c518]" />
                            Dosya İndirme & Sezon ZIP
                        </h2>
                        <div className={gridClass(downloadRows.length + zipRows.length + zipDownloadRows.length)}>
                            {[...downloadRows, ...zipRows, ...zipDownloadRows].map((row) => (
                                <LimitCard key={row.key} row={row} />
                            ))}
                        </div>
                    </section>

                    <section className="flex flex-col gap-3">
                        <h2 className="font-bold text-[16px] text-[#f9f8ff] flex items-center gap-2">
                            <MessageSquare className="size-4 text-[#f5c518]" />
                            Talep / İstek
                        </h2>
                        <div className={gridClass(requestRows.length)}>
                            {requestRows.map((row) => (
                                <LimitCard key={row.key} row={row} />
                            ))}
                        </div>
                    </section>
                </div>
            )}
        </div>
    );
}
