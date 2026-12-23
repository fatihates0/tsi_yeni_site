import React, { useMemo, useState } from 'react';
import { Link } from 'react-router-dom';
import { posterThumbUrl } from '../lib/posterUrl';
import {
    FolderArchive,
    Trash2,
    Download,
    Film,
    Tv,
    Subtitles,
    AlertTriangle,
    CheckCircle2,
    Loader2,
    X,
    Crown,
    HardDrive,
    Files,
    Gauge,
    Infinity as InfinityIcon,
} from 'lucide-react';
import { useApp } from '../context/AppContext';
import { useDownloadList } from '../context/DownloadListContext';

export default function DownloadListPage() {
    const { user, notify } = useApp();
    const { items, summary, loading, removeItem, clearList, checkout } = useDownloadList();
    const [filter, setFilter] = useState('all');
    const [confirmOpen, setConfirmOpen] = useState(false);
    const [downloading, setDownloading] = useState(false);
    const [clearing, setClearing] = useState(false);
    const [removingId, setRemovingId] = useState(null);

    const counts = useMemo(() => {
        const movie = items.filter((i) => i.media_type !== 'series').length;
        const series = items.filter((i) => i.media_type === 'series').length;
        return { all: items.length, movie, series };
    }, [items]);

    const visibleItems = useMemo(() => {
        if (filter === 'movie') return items.filter((i) => i.media_type !== 'series');
        if (filter === 'series') return items.filter((i) => i.media_type === 'series');
        return items;
    }, [items, filter]);

    const tabs = [
        { id: 'all', label: `Tümü (${counts.all})` },
        { id: 'movie', label: `Filmler (${counts.movie})` },
        { id: 'series', label: `Diziler (${counts.series})` },
    ];

    if (!user) {
        return (
            <div className="flex flex-col gap-[22px] w-full">
                <div className="flex gap-[16px] items-center flex-wrap">
                    <h1 className="font-bold text-[#f9f8ff] text-[20px] sm:text-[26px]">İndirme Listem</h1>
                </div>
                <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-10 text-center flex flex-col items-center gap-4">
                    <div className="size-12 rounded-[14px] bg-[#f5c518]/15 text-[#f5c518] flex items-center justify-center">
                        <FolderArchive className="size-6" />
                    </div>
                    <div className="flex flex-col gap-1">
                        <h2 className="font-bold text-[17px] text-[#f9f8ff]">Giriş Yapmanız Gerekiyor</h2>
                        <p className="text-[#959ca3] text-[13px] max-w-md">
                            Film ses dosyalarını ve dizi sezonlarını/bölümlerini tek bir ZIP paketinde indirmek için giriş yapın.
                        </p>
                    </div>
                    <Link
                        to="/login"
                        className="px-[22px] py-[10px] rounded-[14px] bg-[#f5c518] text-[#0e1518] font-bold text-[13px] hover:brightness-105 transition"
                    >
                        Giriş Yap
                    </Link>
                </div>
            </div>
        );
    }

    const handleRemove = async (id) => {
        setRemovingId(id);
        await removeItem(id);
        setRemovingId(null);
    };

    const handleClear = async () => {
        setClearing(true);
        await clearList();
        setClearing(false);
    };

    const canZipDownload = summary.can_zip_download !== false;
    const zipFileCountExceeded =
        summary.max_zip_file_count !== null &&
        summary.max_zip_file_count !== undefined &&
        summary.total_files > summary.max_zip_file_count;
    const zipSizeExceeded =
        summary.max_zip_size_mb !== null &&
        summary.max_zip_size_mb !== undefined &&
        summary.total_bytes > summary.max_zip_size_mb * 1024 * 1024;
    const canStartZip = canZipDownload && summary.has_sufficient_quota && !zipFileCountExceeded && !zipSizeExceeded;

    const handleOpenConfirm = () => {
        if (!canZipDownload) {
            notify(summary.zip_denial_message || 'Mevcut paketinizde toplu ZIP indirme yetkisi bulunmuyor.', 'error');
            return;
        }
        if (zipFileCountExceeded) {
            notify(`Toplu ZIP paketi en fazla ${summary.max_zip_file_count} dosya içerebilir.`, 'error');
            return;
        }
        if (zipSizeExceeded) {
            notify(`Toplu ZIP paketi en fazla ${summary.max_zip_size_mb} MB olabilir.`, 'error');
            return;
        }
        if (!summary.has_sufficient_quota) {
            notify('İndirme kotanız yetersiz.', 'error');
            return;
        }
        setConfirmOpen(true);
    };

    const handleConfirmDownload = async () => {
        if (downloading) return;
        setDownloading(true);
        try {
            const res = await checkout();
            setConfirmOpen(false);
            notify(`${res.archive_name || 'ZIP paketi'} indiriliyor...`);
            if (res.download_url) {
                const a = document.createElement('a');
                a.href = res.download_url;
                a.download = res.archive_name || 'TSI_Indirme_Listesi.zip';
                document.body.appendChild(a);
                a.click();
                a.remove();
            }
        } catch (error) {
            notify(error.message || 'ZIP indirme başlatılamadı.', 'error');
        } finally {
            setDownloading(false);
        }
    };

    const formatQuota = (val) => (val === null || val === undefined ? 'Sınırsız' : String(val));
    const capacityPct =
        summary.max_items !== null && summary.max_items > 0
            ? Math.min(100, Math.round((summary.total_items / summary.max_items) * 100))
            : 0;

    return (
        <div className="flex flex-col gap-[22px] w-full">
            {/* Page Header (matching FavoritesPage & LimitsPage) */}
            <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                <div className="flex gap-[16px] items-center flex-wrap">
                    <h1 className="font-bold text-[#f9f8ff] text-[20px] sm:text-[26px]">İndirme Listem</h1>
                    <div className="bg-[#1f2830] px-[12px] py-[4px] rounded-[12px]">
                        <span className="font-semibold text-[#f5c518] text-[13px]">
                            {summary.total_items} içerik • {summary.total_files} dosya
                        </span>
                    </div>
                </div>

                {items.length > 0 && (
                    <div className="flex items-center gap-[10px] flex-wrap">
                        <button
                            type="button"
                            onClick={handleClear}
                            disabled={clearing}
                            className="bg-[#1f2830] hover:bg-[#263038] px-[16px] py-[9px] rounded-[20px] text-[13px] font-medium text-[#f9f8ff] inline-flex items-center gap-2 cursor-pointer transition-colors disabled:opacity-60"
                        >
                            {clearing ? (
                                <Loader2 className="size-4 animate-spin" />
                            ) : (
                                <Trash2 className="size-4 text-red-400" />
                            )}
                            Listeyi Temizle
                        </button>
                        <button
                            type="button"
                            onClick={handleOpenConfirm}
                            className={`px-[20px] py-[9px] rounded-[20px] text-[13px] font-bold inline-flex items-center gap-2 transition cursor-pointer ${
                                canStartZip
                                    ? 'bg-[#f5c518] text-[#0e1518] hover:brightness-105'
                                    : 'bg-[#2a343c] text-[#959ca3] hover:bg-[#323d46]'
                            }`}
                        >
                            <Download className="size-4" />
                            ZIP Olarak İndir
                        </button>
                    </div>
                )}
            </div>

            {/* Filter Pills (matching FavoritesPage) */}
            <div className="flex gap-[10px] items-center flex-wrap">
                {tabs.map((tab) => {
                    const active = filter === tab.id;
                    return (
                        <button
                            key={tab.id}
                            type="button"
                            onClick={() => setFilter(tab.id)}
                            className={`px-[20px] py-[8px] rounded-[20px] text-[13px] cursor-pointer transition-colors ${
                                active
                                    ? 'bg-[#f9f8ff] text-[#0e1518] font-semibold'
                                    : 'bg-[#1f2830] text-[#f9f8ff] font-medium hover:bg-[#263038]'
                            }`}
                        >
                            {tab.label}
                        </button>
                    );
                })}
            </div>

            {/* Summary Cards (matching LimitsPage FeatureLimitCard) */}
            <div className="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-4">
                <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-5 flex flex-col gap-3.5">
                    <div className="flex items-start justify-between gap-3">
                        <div className="flex items-center gap-3 min-w-0">
                            <div className="size-10 rounded-[12px] bg-[#38bdf8]/15 text-[#38bdf8] flex items-center justify-center shrink-0">
                                <Files className="size-5" />
                            </div>
                            <div className="min-w-0">
                                <h3 className="font-bold text-[15px] text-[#f9f8ff] truncate">Dosya & Kapasite</h3>
                                <p className="text-[11px] text-[#959ca3] truncate">
                                    {summary.total_audio_files} Ses
                                    {summary.total_subtitle_files > 0 ? ` + ${summary.total_subtitle_files} Altyazı` : ''}
                                </p>
                            </div>
                        </div>
                        <span className="bg-[#1f2830] text-[#f9f8ff] text-[11px] font-bold px-2.5 py-1 rounded-full shrink-0">
                            {summary.total_files} Dosya
                        </span>
                    </div>
                    {summary.max_items !== null ? (
                        <div className="flex flex-col gap-2">
                            <div className="w-full h-[7px] bg-[#0e1518] border border-[#2a343c]/50 rounded-full overflow-hidden">
                                <div
                                    className="h-full rounded-full bg-[#38bdf8] transition-all"
                                    style={{ width: `${capacityPct}%` }}
                                />
                            </div>
                            <div className="flex items-center justify-between text-[11.5px] text-[#959ca3]">
                                <span>
                                    Liste: <strong className="text-[#f9f8ff]">{summary.total_items}</strong> / {summary.max_items}
                                </span>
                                <span>Paket limiti</span>
                            </div>
                        </div>
                    ) : (
                        <div className="bg-[#0e1518]/70 border border-[#2a343c]/60 rounded-[12px] px-3.5 py-2.5 text-[12px] text-emerald-400/90 font-medium flex items-center gap-1.5">
                            <InfinityIcon className="size-3.5" />
                            Sınırsız liste kapasitesi
                        </div>
                    )}
                </div>

                <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-5 flex flex-col gap-3.5">
                    <div className="flex items-start justify-between gap-3">
                        <div className="flex items-center gap-3 min-w-0">
                            <div className="size-10 rounded-[12px] bg-[#a855f7]/15 text-[#c084fc] flex items-center justify-center shrink-0">
                                <HardDrive className="size-5" />
                            </div>
                            <div className="min-w-0">
                                <h3 className="font-bold text-[15px] text-[#f9f8ff] truncate">Toplam Boyut</h3>
                                <p className="text-[11px] text-[#959ca3] truncate">Anlık ZIP64 (Store) akışı</p>
                            </div>
                        </div>
                    </div>
                    <div className="bg-[#0e1518]/70 border border-[#2a343c]/60 rounded-[12px] px-3.5 py-2.5 flex items-center justify-between">
                        <span className="text-[12px] text-[#959ca3]">Tahmini paket</span>
                        <span className="text-[15px] font-bold text-[#f9f8ff]">{summary.total_size_text}</span>
                    </div>
                </div>

                <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-5 flex flex-col gap-3.5">
                    <div className="flex items-start justify-between gap-3">
                        <div className="flex items-center gap-3 min-w-0">
                            <div className="size-10 rounded-[12px] bg-[#f5c518]/15 text-[#f5c518] flex items-center justify-center shrink-0">
                                <Gauge className="size-5" />
                            </div>
                            <div className="min-w-0">
                                <h3 className="font-bold text-[15px] text-[#f9f8ff] truncate">Kullanılacak Kota</h3>
                                <p className="text-[11px] text-[#959ca3] truncate">Film sesi: 1 • Dizi: 1 • Altyazı: 0</p>
                            </div>
                        </div>
                    </div>
                    <div className="bg-[#0e1518]/70 border border-[#2a343c]/60 rounded-[12px] px-3.5 py-2.5 flex items-center justify-between">
                        <span className="text-[12px] text-[#959ca3]">ZIP başlatıldığında</span>
                        <span className="text-[15px] font-bold text-[#f5c518]">{summary.required_quota} Kota</span>
                    </div>
                </div>

                <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-5 flex flex-col gap-3.5">
                    <div className="flex items-start justify-between gap-3">
                        <div className="flex items-center gap-3 min-w-0">
                            <div
                                className={`size-10 rounded-[12px] flex items-center justify-center shrink-0 ${
                                    summary.has_sufficient_quota
                                        ? 'bg-emerald-500/15 text-emerald-400'
                                        : 'bg-red-500/15 text-red-400'
                                }`}
                            >
                                <Crown className="size-5" />
                            </div>
                            <div className="min-w-0">
                                <h3 className="font-bold text-[15px] text-[#f9f8ff] truncate">Mevcut İndirme Kotanız</h3>
                                <p className="text-[11px] text-[#959ca3] truncate">
                                    {summary.remaining_quota === null
                                        ? 'Sınırsız indirme hakkı'
                                        : `İşlem sonrası: ${formatQuota(summary.after_quota)}`}
                                </p>
                            </div>
                        </div>
                    </div>
                    <div className="bg-[#0e1518]/70 border border-[#2a343c]/60 rounded-[12px] px-3.5 py-2.5 flex items-center justify-between">
                        <span className="text-[12px] text-[#959ca3]">Kalan hak</span>
                        <span
                            className={`text-[15px] font-bold ${
                                summary.has_sufficient_quota ? 'text-emerald-400' : 'text-red-400'
                            }`}
                        >
                            {formatQuota(summary.remaining_quota)}
                        </span>
                    </div>
                </div>
            </div>

            {/* ZIP Permission / Quota Exhausted Alert */}
            {items.length > 0 && !canZipDownload && (
                <div className="bg-[#161e24] border border-red-500/40 rounded-[18px] p-4 sm:p-5 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                    <div className="flex items-start gap-3">
                        <div className="size-9 rounded-[10px] bg-red-500/15 text-red-400 flex items-center justify-center shrink-0">
                            <AlertTriangle className="size-5" />
                        </div>
                        <div className="text-[13px] text-[#f9f8ff]">
                            <p className="font-bold text-red-400">
                                {summary.zip_denial_reason === 'zip_download_limit_reached'
                                    ? 'ZIP indirme hakkınız doldu'
                                    : 'Toplu ZIP indirme yetkiniz bulunmuyor'}
                            </p>
                            <p className="text-[12px] text-[#959ca3] mt-0.5">
                                {summary.zip_denial_message ||
                                    'Mevcut paketinizde toplu ZIP indirme yetkisi bulunmuyor.'}{' '}
                                İçerikleri listenizde tutmaya devam edebilir veya VIP paketinizi yükseltebilirsiniz.
                            </p>
                        </div>
                    </div>
                    <Link
                        to="/vip"
                        className="px-[18px] py-[9px] rounded-[12px] bg-[#f5c518] text-[#0e1518] text-[12px] font-bold whitespace-nowrap self-start sm:self-center hover:brightness-105 transition"
                    >
                        VIP Paketleri İncele
                    </Link>
                </div>
            )}

            {/* ZIP Size / File Count Limit Alert */}
            {items.length > 0 && canZipDownload && (zipFileCountExceeded || zipSizeExceeded) && (
                <div className="bg-[#161e24] border border-red-500/40 rounded-[18px] p-4 sm:p-5 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                    <div className="flex items-start gap-3">
                        <div className="size-9 rounded-[10px] bg-red-500/15 text-red-400 flex items-center justify-center shrink-0">
                            <AlertTriangle className="size-5" />
                        </div>
                        <div className="text-[13px] text-[#f9f8ff]">
                            <p className="font-bold text-red-400">Paket ZIP sınırını aşıyor</p>
                            <p className="text-[12px] text-[#959ca3] mt-0.5">
                                {zipFileCountExceeded
                                    ? `Toplu ZIP paketi en fazla ${summary.max_zip_file_count} dosya içerebilir (mevcut: ${summary.total_files}).`
                                    : `Toplu ZIP paketi en fazla ${summary.max_zip_size_mb} MB olabilir (mevcut: ${summary.total_size_text}).`}{' '}
                                Listenizden öğe çıkarabilir veya VIP paketinizi yükseltebilirsiniz.
                            </p>
                        </div>
                    </div>
                    <Link
                        to="/vip"
                        className="px-[18px] py-[9px] rounded-[12px] bg-[#f5c518] text-[#0e1518] text-[12px] font-bold whitespace-nowrap self-start sm:self-center hover:brightness-105 transition"
                    >
                        VIP Paketleri İncele
                    </Link>
                </div>
            )}

            {/* Insufficient Quota Alert */}
            {items.length > 0 && !summary.has_sufficient_quota && (
                <div className="bg-[#161e24] border border-red-500/40 rounded-[18px] p-4 sm:p-5 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                    <div className="flex items-start gap-3">
                        <div className="size-9 rounded-[10px] bg-red-500/15 text-red-400 flex items-center justify-center shrink-0">
                            <AlertTriangle className="size-5" />
                        </div>
                        <div className="text-[13px] text-[#f9f8ff]">
                            <p className="font-bold text-red-400">İndirme kotanız yetersiz</p>
                            <p className="text-[12px] text-[#959ca3] mt-0.5">
                                Gerekli kota: <strong className="text-[#f9f8ff]">{summary.required_quota}</strong>, mevcut kalan
                                kotanız: <strong className="text-red-400">{summary.remaining_quota}</strong>. Listenizden öğe
                                çıkarabilir veya VIP paketinizi yükseltebilirsiniz.
                            </p>
                        </div>
                    </div>
                    <Link
                        to="/vip"
                        className="px-[18px] py-[9px] rounded-[12px] bg-[#f5c518] text-[#0e1518] text-[12px] font-bold whitespace-nowrap self-start sm:self-center hover:brightness-105 transition"
                    >
                        VIP Paketleri İncele
                    </Link>
                </div>
            )}

            {/* Items Container (matching MediaDetailPage track list) */}
            {loading && items.length === 0 ? (
                <div className="bg-[#161e24] border border-[#2a343c]/50 rounded-[18px] p-5 flex flex-col gap-3">
                    {Array.from({ length: 3 }).map((_, idx) => (
                        <div key={idx} className="h-[76px] rounded-[12px] bg-[#1f2830] animate-pulse" />
                    ))}
                </div>
            ) : visibleItems.length === 0 ? (
                <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-10 text-center flex flex-col items-center gap-3 text-[#959ca3]">
                    <FolderArchive className="size-10 text-[#6c757d]" />
                    <p className="text-[14px] text-[#d5dbe0] font-medium">
                        {items.length === 0
                            ? 'İndirme listenizde henüz içerik bulunmuyor.'
                            : 'Bu filtrede indirme listenize eklenmiş içerik bulunmuyor.'}
                    </p>
                    {items.length === 0 && (
                        <Link
                            to="/movies"
                            className="mt-1 px-[20px] py-[8px] rounded-[20px] bg-[#1f2830] hover:bg-[#263038] text-[#f9f8ff] text-[13px] font-medium transition-colors"
                        >
                            Kataloğa Göz At
                        </Link>
                    )}
                </div>
            ) : (
                <div className="bg-[#161e24] border border-[#2a343c]/50 w-full p-3 sm:p-[20px] rounded-[18px] flex flex-col gap-[12px]">
                    {visibleItems.map((item) => (
                        <div
                            key={item.id}
                            className="bg-[#1f2830] hover:bg-[#242e38] transition-colors flex flex-col sm:flex-row sm:items-center justify-between gap-3 px-3 sm:px-[14px] py-3 sm:py-[12px] rounded-[12px] w-full"
                        >
                            <div className="flex items-center gap-3 min-w-0 flex-1">
                                {item.poster_url ? (
                                    <img
                                        src={posterThumbUrl(item.poster_url)}
                                        alt={item.media_title}
                                        className="w-[44px] h-[64px] object-cover rounded-[8px] shrink-0 bg-[#0e1518]"
                                    />
                                ) : (
                                    <div className="w-[44px] h-[64px] rounded-[8px] bg-[#263038] flex items-center justify-center shrink-0">
                                        {item.media_type === 'series' ? (
                                            <Tv className="size-5 text-[#959ca3]" />
                                        ) : (
                                            <Film className="size-5 text-[#959ca3]" />
                                        )}
                                    </div>
                                )}

                                <div className="min-w-0 flex-1 flex flex-col gap-[4px]">
                                    <div className="flex items-center gap-2 flex-wrap">
                                        <span className="bg-[#263038] px-[10px] py-[4px] rounded-[8px] font-bold text-[#f5c518] text-[11px] shrink-0">
                                            {item.item_type === 'season'
                                                ? `Sezon ${item.season_number}`
                                                : item.episode_code || (item.media_type === 'series' ? 'Bölüm' : 'Film Sesi')}
                                        </span>
                                        <Link
                                            to={`/${item.media_type === 'series' ? 'series' : 'movie'}/${item.media_slug}`}
                                            className="font-semibold text-[#f9f8ff] hover:text-[#f5c518] text-[13.5px] truncate transition-colors"
                                        >
                                            {item.media_title}
                                            {item.release_year ? ` (${item.release_year})` : ''}
                                        </Link>
                                    </div>

                                    <p className="text-[12px] text-[#d5dbe0] truncate font-mono">{item.file_name}</p>

                                    <div className="flex items-center flex-wrap gap-x-2 gap-y-0.5 text-[11px] text-[#959ca3]">
                                        <span>
                                            Ses: <strong className="text-[#f9f8ff]">{item.audio_count}</strong>
                                        </span>
                                        {item.subtitle_count > 0 && (
                                            <>
                                                <span className="text-[#4b5563]">•</span>
                                                <span className="inline-flex items-center gap-1 text-[#38bdf8]">
                                                    <Subtitles className="size-3" />+{item.subtitle_count} Altyazı (Ücretsiz)
                                                </span>
                                            </>
                                        )}
                                        <span className="text-[#4b5563]">•</span>
                                        <span>
                                            Boyut: <strong className="text-[#f9f8ff]">{item.total_size_text}</strong>
                                        </span>
                                        {item.codec && (
                                            <>
                                                <span className="text-[#4b5563]">•</span>
                                                <span>
                                                    Codec: <strong className="text-[#f9f8ff]">{item.codec}</strong>
                                                </span>
                                            </>
                                        )}
                                    </div>
                                </div>
                            </div>

                            <div className="flex items-center justify-end gap-2 shrink-0 pt-2 sm:pt-0 border-t sm:border-t-0 border-[#2a343c]/50">
                                <button
                                    type="button"
                                    onClick={() => handleRemove(item.id)}
                                    disabled={removingId === item.id}
                                    className="bg-[#2a343c] hover:bg-red-500/20 hover:text-red-300 px-[12px] py-[7px] rounded-[10px] font-medium text-[#f9f8ff] text-[11.5px] inline-flex items-center gap-1.5 cursor-pointer transition-colors disabled:opacity-50"
                                >
                                    {removingId === item.id ? (
                                        <Loader2 className="size-3.5 animate-spin" />
                                    ) : (
                                        <Trash2 className="size-3.5" />
                                    )}
                                    Kaldır
                                </button>
                            </div>
                        </div>
                    ))}
                </div>
            )}

            {/* Confirmation Modal */}
            {confirmOpen && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/75 backdrop-blur-sm p-4">
                    <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] max-w-lg w-full p-6 flex flex-col gap-5 shadow-2xl">
                        <div className="flex items-start justify-between gap-3">
                            <div className="flex items-center gap-3">
                                <div className="size-10 rounded-[12px] bg-[#f5c518]/15 text-[#f5c518] flex items-center justify-center shrink-0">
                                    <FolderArchive className="size-5" />
                                </div>
                                <div>
                                    <h2 className="text-[17px] font-bold text-[#f9f8ff]">Toplu ZIP İndirme Onayı</h2>
                                    <p className="text-[12px] text-[#959ca3]">İşlem onaylandığında kota düşümü yapılır.</p>
                                </div>
                            </div>
                            <button
                                type="button"
                                onClick={() => !downloading && setConfirmOpen(false)}
                                className="text-[#959ca3] hover:text-[#f9f8ff] cursor-pointer"
                            >
                                <X className="size-5" />
                            </button>
                        </div>

                        <div className="bg-[#1f2830] border border-[#f5c518]/30 rounded-[12px] p-4 text-[13px] text-[#f9f8ff] leading-relaxed">
                            “İndirme listenizde bulunan içerikler için toplam{' '}
                            <strong className="text-[#f5c518]">{summary.required_quota}</strong> adet indirme kotanız
                            kullanılacaktır. İndirme başlatılır başlatılmaz indirme kotanızdan düşülecektir. İndirme işlemini başlatmak istediğinizden emin misiniz?”
                        </div>

                        <div className="grid grid-cols-2 gap-2.5 text-[12px]">
                            <div className="bg-[#0e1518]/70 border border-[#2a343c]/60 rounded-[12px] p-3 flex flex-col gap-0.5">
                                <span className="text-[#959ca3]">Toplam içerik sayısı</span>
                                <span className="text-[14px] font-bold text-[#f9f8ff]">{summary.total_items}</span>
                            </div>
                            <div className="bg-[#0e1518]/70 border border-[#2a343c]/60 rounded-[12px] p-3 flex flex-col gap-0.5">
                                <span className="text-[#959ca3]">Toplam dosya sayısı</span>
                                <span className="text-[14px] font-bold text-[#f9f8ff]">{summary.total_files}</span>
                            </div>
                            <div className="bg-[#0e1518]/70 border border-[#2a343c]/60 rounded-[12px] p-3 flex flex-col gap-0.5">
                                <span className="text-[#959ca3]">Toplam indirme boyutu</span>
                                <span className="text-[14px] font-bold text-[#f9f8ff]">{summary.total_size_text}</span>
                            </div>
                            <div className="bg-[#0e1518]/70 border border-[#2a343c]/60 rounded-[12px] p-3 flex flex-col gap-0.5">
                                <span className="text-[#959ca3]">Kullanılacak indirme kotası</span>
                                <span className="text-[14px] font-bold text-[#f5c518]">{summary.required_quota}</span>
                            </div>
                            <div className="bg-[#0e1518]/70 border border-[#2a343c]/60 rounded-[12px] p-3 flex flex-col gap-0.5">
                                <span className="text-[#959ca3]">Mevcut indirme kotası</span>
                                <span className="text-[14px] font-bold text-emerald-400">
                                    {formatQuota(summary.remaining_quota)}
                                </span>
                            </div>
                            <div className="bg-[#0e1518]/70 border border-[#2a343c]/60 rounded-[12px] p-3 flex flex-col gap-0.5">
                                <span className="text-[#959ca3]">İşlem sonrasında kalan kota</span>
                                <span className="text-[14px] font-bold text-[#38bdf8]">
                                    {formatQuota(summary.after_quota)}
                                </span>
                            </div>
                        </div>

                        <div className="flex items-center justify-end gap-2.5 pt-1">
                            <button
                                type="button"
                                onClick={() => setConfirmOpen(false)}
                                disabled={downloading}
                                className="px-[18px] py-[9px] rounded-[12px] bg-[#1f2830] hover:bg-[#263038] text-[#f9f8ff] text-[12.5px] font-semibold cursor-pointer disabled:opacity-60"
                            >
                                Vazgeç
                            </button>
                            <button
                                type="button"
                                onClick={handleConfirmDownload}
                                disabled={downloading || !summary.has_sufficient_quota}
                                className="px-[20px] py-[9px] rounded-[12px] bg-[#f5c518] hover:brightness-105 text-[#0e1518] text-[12.5px] font-bold inline-flex items-center gap-2 cursor-pointer disabled:opacity-60"
                            >
                                {downloading ? (
                                    <Loader2 className="size-4 animate-spin" />
                                ) : (
                                    <CheckCircle2 className="size-4" />
                                )}
                                Onayla ve İndir
                            </button>
                        </div>
                    </div>
                </div>
            )}
        </div>
    );
}
