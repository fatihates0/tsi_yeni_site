import React, { useCallback, useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import {
    BarChart3,
    AudioWaveform,
    FileCode2,
    Film,
    Tv,
    TreePine,
    Captions,
    Sparkles,
    HardDrive,
    Clock,
    Download,
    Users,
    MessageSquare,
    PlusCircle,
    CheckCircle2,
    CalendarClock,
    Star,
    Sliders,
    Layers,
    Radio,
    RefreshCw,
} from 'lucide-react';
import { api } from '../lib/api';

function formatNumber(val) {
    return Number(val ?? 0).toLocaleString('tr-TR');
}

function formatLastUpdated(iso) {
    if (!iso) return '—';
    const d = new Date(iso);
    if (Number.isNaN(d.getTime())) return '—';
    return d.toLocaleString('tr-TR', {
        day: 'numeric',
        month: 'long',
        year: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
    });
}

function formatDurationHours(minutes) {
    const mins = Number(minutes ?? 0);
    if (mins <= 0) return '0 dk';
    const hours = Math.floor(mins / 60);
    const days = Math.floor(hours / 24);
    if (days >= 1) {
        return `${formatNumber(hours)} saat (~${formatNumber(days)} gün)`;
    }
    if (hours >= 1) {
        return `${formatNumber(hours)} saat ${mins % 60} dk`;
    }
    return `${formatNumber(mins)} dk`;
}

function StatCard({ title, value, subtitle, icon: Icon, accent = 'yellow', to = null }) {
    const accentClasses = {
        yellow: 'bg-[#f5c518]/15 text-[#f5c518]',
        emerald: 'bg-emerald-500/15 text-emerald-400',
        sky: 'bg-sky-500/15 text-sky-400',
        purple: 'bg-purple-500/15 text-purple-400',
        amber: 'bg-amber-500/15 text-amber-400',
        rose: 'bg-rose-500/15 text-rose-400',
    }[accent] || 'bg-[#f5c518]/15 text-[#f5c518]';

    const content = (
        <div
            className={`bg-[#161e24] border border-[#2a343c] rounded-[18px] p-5 flex flex-col gap-3 h-full transition-colors ${
                to ? 'hover:border-[#f5c518]/50 hover:bg-[#1a242b]' : ''
            }`}
        >
            <div className="flex items-start justify-between gap-3">
                <div className="min-w-0">
                    <p className="text-[12px] font-semibold text-[#959ca3] uppercase tracking-wider truncate">
                        {title}
                    </p>
                    <p className="text-[28px] font-extrabold text-[#f9f8ff] leading-tight mt-1 tabular-nums">
                        {formatNumber(value)}
                    </p>
                </div>
                <div className={`size-10 rounded-[12px] flex items-center justify-center shrink-0 ${accentClasses}`}>
                    <Icon className="size-5" />
                </div>
            </div>
            {subtitle && (
                <p className="text-[12px] text-[#959ca3] leading-relaxed mt-auto">{subtitle}</p>
            )}
        </div>
    );

    if (to) {
        return <Link to={to} className="block h-full">{content}</Link>;
    }
    return content;
}

function BreakdownBarCard({ title, icon: Icon, badge, items, labelKey = 'name', prefix = '', emptyText = 'Veri bulunamadı.', barColor = 'bg-[#f5c518]' }) {
    const maxCount = items.length > 0 ? Math.max(...items.map((i) => Number(i.count ?? 0)), 1) : 1;
    const total = items.reduce((acc, i) => acc + Number(i.count ?? 0), 0);

    return (
        <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-5 flex flex-col gap-4">
            <div className="flex items-center justify-between gap-3">
                <div className="flex items-center gap-2.5 min-w-0">
                    <div className="size-9 rounded-[10px] bg-[#212b33] text-[#f5c518] flex items-center justify-center shrink-0">
                        <Icon className="size-4.5" />
                    </div>
                    <h2 className="text-[16px] font-bold text-[#f9f8ff] truncate">{title}</h2>
                </div>
                {badge !== undefined && badge !== null && (
                    <span className="bg-[#212b33] text-[#959ca3] text-[11px] font-bold px-2.5 py-1 rounded-full shrink-0">
                        {badge}
                    </span>
                )}
            </div>

            {items.length === 0 ? (
                <p className="text-[13px] text-[#959ca3] py-4 text-center">{emptyText}</p>
            ) : (
                <div className="flex flex-col gap-3 max-h-[340px] overflow-y-auto pr-1">
                    {items.map((item) => {
                        const count = Number(item.count ?? 0);
                        const pct = total > 0 ? Math.round((count / total) * 1000) / 10 : 0;
                        const widthPct = Math.max(4, Math.round((count / maxCount) * 100));
                        const label = `${prefix}${item[labelKey]}`;
                        return (
                            <div key={label} className="flex flex-col gap-1.5">
                                <div className="flex items-center justify-between gap-2 text-[13px]">
                                    <span className="font-semibold text-[#f9f8ff] truncate">{label}</span>
                                    <span className="text-[#959ca3] tabular-nums shrink-0">
                                        <strong className="text-[#f9f8ff]">{formatNumber(count)}</strong>
                                        <span className="ml-1.5 text-[11px]">({pct}%)</span>
                                    </span>
                                </div>
                                <div className="h-2 rounded-full bg-[#0e1518] overflow-hidden">
                                    <div
                                        className={`h-full rounded-full ${barColor} transition-all duration-500`}
                                        style={{ width: `${widthPct}%` }}
                                    />
                                </div>
                            </div>
                        );
                    })}
                </div>
            )}
        </div>
    );
}

export default function StatisticsPage() {
    const [stats, setStats] = useState(null);
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState('');

    const fetchStats = useCallback(async () => {
        setLoading(true);
        setError('');
        try {
            const res = await api.get('/statistics');
            setStats(res.data || null);
        } catch (err) {
            setError(err?.message || 'İstatistikler yüklenirken bir hata oluştu.');
        } finally {
            setLoading(false);
        }
    }, []);

    useEffect(() => {
        fetchStats();
    }, [fetchStats]);

    if (loading) {
        return (
            <div className="w-full max-w-7xl mx-auto px-4 sm:px-6 py-6 sm:py-8">
                <div className="animate-pulse flex flex-col gap-6">
                    <div className="h-24 w-full bg-[#161e24] rounded-[20px] border border-[#2a343c]" />
                    <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
                        {[...Array(8)].map((_, idx) => (
                            <div key={idx} className="h-32 bg-[#161e24] rounded-[18px] border border-[#2a343c]" />
                        ))}
                    </div>
                </div>
            </div>
        );
    }

    if (error || !stats) {
        return (
            <div className="w-full max-w-3xl mx-auto px-4 py-16 text-center">
                <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-8 flex flex-col items-center gap-4">
                    <BarChart3 className="size-10 text-red-400" />
                    <p className="text-[15px] text-[#f9f8ff] font-semibold">
                        {error || 'İstatistik verisi alınamadı.'}
                    </p>
                    <button
                        type="button"
                        onClick={fetchStats}
                        className="px-4 py-2 rounded-xl bg-[#f5c518] text-[#0e1518] font-bold text-[13px] hover:bg-[#ffd633] transition-colors inline-flex items-center gap-2 cursor-pointer"
                    >
                        <RefreshCw className="size-4" />
                        Tekrar Dene
                    </button>
                </div>
            </div>
        );
    }

    const { media, audio, subtitles, community } = stats;
    const forcedPct = subtitles.total > 0 ? Math.round((subtitles.forced / subtitles.total) * 1000) / 10 : 0;
    const normalPct = subtitles.total > 0 ? Math.round((subtitles.normal / subtitles.total) * 1000) / 10 : 0;

    return (
        <div className="w-full max-w-7xl mx-auto px-4 sm:px-6 py-6 sm:py-8 flex flex-col gap-6">
            {/* Header */}
            <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4 bg-[#161e24] border border-[#2a343c] rounded-[20px] p-5 sm:p-6">
                <div className="flex items-start sm:items-center gap-4">
                    <div className="size-12 rounded-[14px] bg-[#f5c518]/15 text-[#f5c518] flex items-center justify-center shrink-0">
                        <BarChart3 className="size-6" />
                    </div>
                    <div>
                        <h1 className="text-[22px] sm:text-[26px] font-extrabold text-[#f9f8ff] tracking-tight">
                            Arşiv İstatistikleri
                        </h1>
                        <p className="text-[13px] text-[#959ca3] mt-0.5">
                            Platformdaki içerikler, Türkçe ses dosyaları, uzantılar, altyazılar ve topluluk verileri.
                        </p>
                    </div>
                </div>

                <div className="flex flex-wrap items-center gap-2.5">
                    <div className="bg-[#0e1518] border border-[#2a343c] rounded-xl px-3.5 py-2 flex items-center gap-2 text-[12px]">
                        <HardDrive className="size-4 text-[#f5c518]" />
                        <span className="text-[#959ca3]">Ses Arşivi:</span>
                        <strong className="text-[#f9f8ff]">{audio.total_size_text}</strong>
                    </div>
                    <div className="bg-[#0e1518] border border-[#2a343c] rounded-xl px-3.5 py-2 flex items-center gap-2 text-[12px]">
                        <Clock className="size-4 text-sky-400" />
                        <span className="text-[#959ca3]">Toplam Süre:</span>
                        <strong className="text-[#f9f8ff]">{formatDurationHours(audio.total_duration_minutes)}</strong>
                    </div>
                </div>
            </div>

            {/* Core Stats Grid */}
            <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
                <StatCard
                    title="Toplam Ses Dosyası"
                    value={audio.total_tracks}
                    subtitle={`Film: ${formatNumber(audio.by_media_type.movie)} · Dizi: ${formatNumber(audio.by_media_type.series)} · Belgesel: ${formatNumber(audio.by_media_type.documentary)}`}
                    icon={AudioWaveform}
                    accent="yellow"
                />
                <StatCard
                    title="Ses Uzantısı Çeşidi"
                    value={audio.distinct_extensions_count}
                    subtitle={
                        audio.extensions.length > 0
                            ? `En yaygın: ${audio.extensions.slice(0, 3).map((e) => `.${e.extension}`).join(', ')}`
                            : 'Henüz uzantı yok'
                    }
                    icon={FileCode2}
                    accent="purple"
                />
                <StatCard
                    title="Toplam Altyazı"
                    value={subtitles.total}
                    subtitle={`Normal: ${formatNumber(subtitles.normal)} · Boyut: ${subtitles.total_size_text}`}
                    icon={Captions}
                    accent="sky"
                />
                <StatCard
                    title="Forced Altyazı"
                    value={subtitles.forced}
                    subtitle={`Tüm altyazıların %${forcedPct}'i forced`}
                    icon={Sparkles}
                    accent="amber"
                />
            </div>

            {/* Media Types Row */}
            <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
                <StatCard
                    title="Toplam Yayınlanan İçerik"
                    value={media.total_published}
                    subtitle={
                        media.coming_soon > 0
                            ? `+${formatNumber(media.coming_soon)} içerik yakında eklenecek`
                            : 'Tüm katalog yayında'
                    }
                    icon={Layers}
                    accent="emerald"
                />
                <StatCard
                    title="Film Sayısı"
                    value={media.movies}
                    subtitle={`${formatNumber(audio.by_media_type.movie)} ses dosyası · ${formatNumber(subtitles.by_media_type.movie)} altyazı`}
                    icon={Film}
                    accent="yellow"
                    to="/movies"
                />
                <StatCard
                    title="Dizi Sayısı"
                    value={media.series}
                    subtitle={`${formatNumber(audio.by_media_type.series)} bölüm sesi · ${formatNumber(subtitles.by_media_type.series)} altyazı`}
                    icon={Tv}
                    accent="sky"
                    to="/series"
                />
                <StatCard
                    title="Belgesel Sayısı"
                    value={media.documentaries}
                    subtitle={`${formatNumber(audio.by_media_type.documentary)} ses dosyası · ${formatNumber(subtitles.by_media_type.documentary)} altyazı`}
                    icon={TreePine}
                    accent="emerald"
                    to="/documentaries"
                />
            </div>

            {/* Extensions & Subtitles Detail Row */}
            <div className="grid grid-cols-1 lg:grid-cols-2 gap-4">
                <BreakdownBarCard
                    title="Ses Dosyası Uzantıları"
                    icon={FileCode2}
                    badge={`${formatNumber(audio.distinct_extensions_count)} uzantı`}
                    items={audio.extensions}
                    labelKey="extension"
                    prefix="."
                    barColor="bg-purple-400"
                    emptyText="Henüz ses dosyası uzantısı bulunmuyor."
                />

                {/* Subtitles Breakdown Panel */}
                <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-5 flex flex-col gap-4">
                    <div className="flex items-center justify-between gap-3">
                        <div className="flex items-center gap-2.5">
                            <div className="size-9 rounded-[10px] bg-[#212b33] text-sky-400 flex items-center justify-center shrink-0">
                                <Captions className="size-4.5" />
                            </div>
                            <h2 className="text-[16px] font-bold text-[#f9f8ff]">Altyazı &amp; Forced Dağılımı</h2>
                        </div>
                        <span className="bg-[#212b33] text-[#959ca3] text-[11px] font-bold px-2.5 py-1 rounded-full">
                            {formatNumber(subtitles.distinct_extensions_count)} uzantı
                        </span>
                    </div>

                    {/* Forced vs Normal progress bar */}
                    <div className="bg-[#0e1518] border border-[#2a343c] rounded-xl p-4 flex flex-col gap-2.5">
                        <div className="flex items-center justify-between text-[12px]">
                            <span className="text-amber-400 font-semibold">
                                Forced: {formatNumber(subtitles.forced)} ({forcedPct}%)
                            </span>
                            <span className="text-sky-400 font-semibold">
                                Normal: {formatNumber(subtitles.normal)} ({normalPct}%)
                            </span>
                        </div>
                        <div className="h-2.5 rounded-full bg-[#1a242b] overflow-hidden flex">
                            {subtitles.total > 0 && (
                                <>
                                    <div
                                        className="bg-amber-400 h-full transition-all duration-500"
                                        style={{ width: `${forcedPct}%` }}
                                    />
                                    <div
                                        className="bg-sky-400 h-full transition-all duration-500"
                                        style={{ width: `${normalPct}%` }}
                                    />
                                </>
                            )}
                        </div>
                    </div>

                    {/* Subtitle extensions table */}
                    {subtitles.extensions.length === 0 ? (
                        <p className="text-[13px] text-[#959ca3] py-4 text-center">Henüz altyazı bulunmuyor.</p>
                    ) : (
                        <div className="flex flex-col gap-2.5 max-h-[240px] overflow-y-auto pr-1">
                            {subtitles.extensions.map((ext) => (
                                <div
                                    key={ext.extension}
                                    className="flex items-center justify-between gap-3 bg-[#0e1518] border border-[#2a343c]/70 rounded-xl px-3.5 py-2.5 text-[13px]"
                                >
                                    <span className="font-bold text-[#f9f8ff]">.{ext.extension}</span>
                                    <div className="flex items-center gap-3 text-[12px] tabular-nums">
                                        <span className="text-amber-400">
                                            {formatNumber(ext.forced)} forced
                                        </span>
                                        <span className="text-[#959ca3]">
                                            Toplam: <strong className="text-[#f9f8ff]">{formatNumber(ext.total)}</strong>
                                        </span>
                                    </div>
                                </div>
                            ))}
                        </div>
                    )}
                </div>
            </div>

            {/* Technical Audio Breakdown */}
            <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4">
                <BreakdownBarCard
                    title="Ses Kodekleri"
                    icon={Sliders}
                    badge={`${formatNumber(audio.distinct_codecs_count)} kodek`}
                    items={audio.codecs}
                    barColor="bg-[#f5c518]"
                />
                <BreakdownBarCard
                    title="Kanal Yapıları"
                    icon={Radio}
                    badge={`${formatNumber(audio.channels.length)} çeşit`}
                    items={audio.channels}
                    barColor="bg-emerald-400"
                />
                <BreakdownBarCard
                    title="Ses Kaynakları"
                    icon={Layers}
                    badge={`${formatNumber(audio.sources.length)} kaynak`}
                    items={audio.sources}
                    barColor="bg-sky-400"
                />
            </div>

            {/* FPS, Editions & Genres */}
            <div className="grid grid-cols-1 lg:grid-cols-3 gap-4">
                <BreakdownBarCard
                    title="FPS Profilleri"
                    icon={Clock}
                    badge={`${formatNumber(audio.fps_profiles.length)} profil`}
                    items={audio.fps_profiles}
                    barColor="bg-amber-400"
                />

                {audio.editions.length > 0 && (
                    <BreakdownBarCard
                        title="Ses Sürümleri (Edition)"
                        icon={Sparkles}
                        badge={`${formatNumber(audio.editions.length)} sürüm`}
                        items={audio.editions}
                        barColor="bg-rose-400"
                    />
                )}

                <div className={`bg-[#161e24] border border-[#2a343c] rounded-[18px] p-5 flex flex-col gap-4 ${audio.editions.length === 0 ? 'lg:col-span-2' : ''}`}>
                    <div className="flex items-center justify-between gap-3">
                        <div className="flex items-center gap-2.5">
                            <div className="size-9 rounded-[10px] bg-[#212b33] text-[#f5c518] flex items-center justify-center shrink-0">
                                <Film className="size-4.5" />
                            </div>
                            <h2 className="text-[16px] font-bold text-[#f9f8ff]">Öne Çıkan Türler</h2>
                        </div>
                        <span className="bg-[#212b33] text-[#959ca3] text-[11px] font-bold px-2.5 py-1 rounded-full">
                            {formatNumber(media.total_genres)} tür
                        </span>
                    </div>

                    {media.top_genres.length === 0 ? (
                        <p className="text-[13px] text-[#959ca3] py-4 text-center">Henüz tür verisi bulunmuyor.</p>
                    ) : (
                        <div className="flex flex-wrap gap-2">
                            {media.top_genres.map((g) => (
                                <Link
                                    key={g.name}
                                    to={`/movies?genre=${encodeURIComponent(g.name)}`}
                                    className="inline-flex items-center gap-2 bg-[#0e1518] hover:bg-[#1a242b] border border-[#2a343c] hover:border-[#f5c518]/50 rounded-xl px-3 py-2 text-[13px] transition-colors"
                                >
                                    <span className="font-semibold text-[#f9f8ff]">{g.name}</span>
                                    <span className="text-[11px] font-bold text-[#f5c518] bg-[#f5c518]/10 px-2 py-0.5 rounded-full tabular-nums">
                                        {formatNumber(g.count)}
                                    </span>
                                </Link>
                            ))}
                        </div>
                    )}
                </div>
            </div>

            {/* Community & Platform Activity */}
            <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-5 sm:p-6 flex flex-col gap-4">
                <h2 className="text-[16px] font-bold text-[#f9f8ff]">Platform &amp; Topluluk Özeti</h2>
                <div className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-3">
                    <div className="bg-[#0e1518] border border-[#2a343c] rounded-xl p-3.5 flex flex-col gap-1">
                        <div className="flex items-center gap-1.5 text-[11px] text-[#959ca3] font-semibold">
                            <Download className="size-3.5 text-[#f5c518]" />
                            Toplam İndirme
                        </div>
                        <span className="text-[20px] font-extrabold text-[#f9f8ff] tabular-nums">
                            {formatNumber(community.total_downloads)}
                        </span>
                    </div>

                    <div className="bg-[#0e1518] border border-[#2a343c] rounded-xl p-3.5 flex flex-col gap-1">
                        <div className="flex items-center gap-1.5 text-[11px] text-[#959ca3] font-semibold">
                            <CalendarClock className="size-3.5 text-sky-400" />
                            Yakında
                        </div>
                        <span className="text-[20px] font-extrabold text-[#f9f8ff] tabular-nums">
                            {formatNumber(media.coming_soon)}
                        </span>
                    </div>

                    <div className="bg-[#0e1518] border border-[#2a343c] rounded-xl p-3.5 flex flex-col gap-1">
                        <div className="flex items-center gap-1.5 text-[11px] text-[#959ca3] font-semibold">
                            <Star className="size-3.5 text-[#f5c518]" />
                            Ort. IMDb
                        </div>
                        <span className="text-[20px] font-extrabold text-[#f9f8ff] tabular-nums">
                            {media.avg_imdb_rating !== null ? media.avg_imdb_rating : '—'}
                        </span>
                    </div>

                    <div className="bg-[#0e1518] border border-[#2a343c] rounded-xl p-3.5 flex flex-col gap-1">
                        <div className="flex items-center gap-1.5 text-[11px] text-[#959ca3] font-semibold">
                            <Users className="size-3.5 text-emerald-400" />
                            Üye Sayısı
                        </div>
                        <span className="text-[20px] font-extrabold text-[#f9f8ff] tabular-nums">
                            {formatNumber(community.total_users)}
                        </span>
                    </div>

                    <div className="bg-[#0e1518] border border-[#2a343c] rounded-xl p-3.5 flex flex-col gap-1">
                        <div className="flex items-center gap-1.5 text-[11px] text-[#959ca3] font-semibold">
                            <MessageSquare className="size-3.5 text-purple-400" />
                            Yorumlar
                        </div>
                        <span className="text-[20px] font-extrabold text-[#f9f8ff] tabular-nums">
                            {formatNumber(community.total_comments)}
                        </span>
                    </div>

                    <div className="bg-[#0e1518] border border-[#2a343c] rounded-xl p-3.5 flex flex-col gap-1">
                        <div className="flex items-center gap-1.5 text-[11px] text-[#959ca3] font-semibold">
                            {community.completed_audio_requests > 0 ? (
                                <CheckCircle2 className="size-3.5 text-emerald-400" />
                            ) : (
                                <PlusCircle className="size-3.5 text-amber-400" />
                            )}
                            Ses İstekleri
                        </div>
                        <span className="text-[20px] font-extrabold text-[#f9f8ff] tabular-nums">
                            {formatNumber(community.total_audio_requests)}
                            {community.completed_audio_requests > 0 && (
                                <span className="text-[11px] text-emerald-400 font-semibold ml-1.5">
                                    ({formatNumber(community.completed_audio_requests)} tamam)
                                </span>
                            )}
                        </span>
                    </div>
                </div>
            </div>

            {/* Last Updated Footer */}
            <div className="flex flex-col sm:flex-row items-center justify-between gap-2 text-[12px] text-[#959ca3] bg-[#161e24]/60 border border-[#2a343c]/80 rounded-2xl px-5 py-3.5">
                <div className="flex items-center gap-2">
                    <Clock className="size-4 text-[#f5c518] shrink-0" />
                    <span>
                        Son güncelleme:{' '}
                        <strong className="text-[#f9f8ff]">{formatLastUpdated(stats.generated_at)}</strong>
                    </span>
                </div>
                <span className="text-[11px] text-[#959ca3]/80">
                    İstatistikler her saat başı otomatik olarak güncellenir.
                </span>
            </div>
        </div>
    );
}
