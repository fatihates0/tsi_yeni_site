import React, { useCallback, useEffect, useMemo, useState } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import {
    AudioWaveform,
    CheckCircle2,
    Clock,
    Download,
    HardDrive,
    Loader2,
    RefreshCw,
    Trash2,
    AlertTriangle,
    Film,
} from 'lucide-react';
import { api } from '../lib/api';
import { useApp } from '../context/AppContext';
import { useMediaCache } from '../context/MediaCacheContext';

function formatBytes(bytes) {
    if (!bytes || bytes <= 0) return '—';
    const gb = bytes / (1024 * 1024 * 1024);
    if (gb >= 1) return `${gb.toFixed(2)} GB`;
    const mb = bytes / (1024 * 1024);
    if (mb >= 1) return `${mb.toFixed(1)} MB`;
    return `${Math.round(bytes / 1024)} KB`;
}

function formatSpeed(bps) {
    if (!bps || bps <= 0) return '0 KB/s';
    const mbps = bps / (1024 * 1024);
    if (mbps >= 1) return `${mbps.toFixed(2)} MB/s`;
    return `${Math.round(bps / 1024)} KB/s`;
}

function formatRemaining(expiresAt) {
    if (!expiresAt) return null;
    const diffMs = new Date(expiresAt).getTime() - Date.now();
    if (diffMs <= 0) return 'Süresi doldu';
    const hours = Math.floor(diffMs / (1000 * 60 * 60));
    const days = Math.floor(hours / 24);
    const remHours = hours % 24;
    if (days > 0) return `${days} gün ${remHours} sa kaldı`;
    return `${hours} saat kaldı`;
}

const STATUS_BADGE = {
    queued: { label: 'Sırada', cls: 'bg-[#f5c518]/15 text-[#f5c518] border-[#f5c518]/30' },
    downloading: { label: 'İndiriliyor', cls: 'bg-sky-500/15 text-sky-400 border-sky-500/30' },
    completed: { label: 'Hazır', cls: 'bg-emerald-500/15 text-emerald-400 border-emerald-500/30' },
    failed: { label: 'Hata', cls: 'bg-rose-500/15 text-rose-400 border-rose-500/30' },
    cancelled: { label: 'İptal', cls: 'bg-[#2a343c] text-[#959ca3] border-[#2a343c]' },
    expired: { label: 'Süresi Doldu', cls: 'bg-[#2a343c] text-[#959ca3] border-[#2a343c]' },
};

export default function MyTorrentsPage() {
    const { user, notify } = useApp();
    const { torrentEnabled = true } = useMediaCache() || {};
    const navigate = useNavigate();

    const [torrents, setTorrents] = useState([]);
    const [vipSummary, setVipSummary] = useState(null);
    const [loading, setLoading] = useState(true);
    const [busyId, setBusyId] = useState(null);

    const fetchTorrents = useCallback(async (silent = false) => {
        if (!user || !torrentEnabled) {
            setLoading(false);
            return;
        }
        if (!silent) setLoading(true);
        try {
            const res = await api.get('/torrents/my');
            const list = res.torrents || [];
            setTorrents(list);
            setVipSummary(res.vip_torrent_summary || null);
            window.dispatchEvent(new CustomEvent('tsi:torrents-count', {
                detail: list.filter((t) => t.status === 'queued' || t.status === 'downloading').length,
            }));
        } catch (err) {
            if (!silent) notify(err.message || 'Torrent listesi yüklenemedi.', 'error');
        } finally {
            if (!silent) setLoading(false);
        }
    }, [user, torrentEnabled, notify]);

    useEffect(() => {
        fetchTorrents(false);
    }, [fetchTorrents]);

    const hasActive = useMemo(
        () => torrents.some((t) => t.status === 'queued' || t.status === 'downloading'),
        [torrents]
    );

    useEffect(() => {
        if (!hasActive) return undefined;
        const timer = setInterval(() => fetchTorrents(true), 3000);
        return () => clearInterval(timer);
    }, [hasActive, fetchTorrents]);

    const handleDownloadFile = async (item) => {
        setBusyId(item.uuid);
        try {
            const res = await api.post(`/torrents/${item.uuid}/download`);
            const a = document.createElement('a');
            a.href = res.url;
            a.download = item.file_name || '';
            document.body.appendChild(a);
            a.click();
            a.remove();
            notify('Video indirme başlatıldı.', 'success');
            fetchTorrents(true);
        } catch (err) {
            notify(err.message || 'İndirme bağlantısı oluşturulamadı.', 'error');
        } finally {
            setBusyId(null);
        }
    };

    const handleSyncAndConvert = async (item) => {
        if (!item.audio_track?.id) {
            notify('Bu torrent ile ilişkili ses dosyası bulunamadı.', 'error');
            return;
        }
        setBusyId(`sync-${item.uuid}`);
        try {
            const res = await api.post('/converter/session', {
                audio_track_id: item.audio_track.id,
            });
            navigate(`/converter/${res.uuid}`, {
                state: {
                    targetFps: item.video_fps || undefined,
                    torrentUuid: item.uuid,
                    torrentTitle: item.file_name || item.title,
                    sourceTrack: {
                        ...item.audio_track,
                        media_item: item.media,
                    },
                },
            });
        } catch (err) {
            notify(err.message || 'Dönüştürme oturumu açılamadı.', 'error');
        } finally {
            setBusyId(null);
        }
    };

    const handleDelete = async (item) => {
        setBusyId(`del-${item.uuid}`);
        try {
            await api.delete(`/torrents/${item.uuid}`);
            setTorrents((prev) => prev.filter((t) => t.uuid !== item.uuid));
            window.dispatchEvent(new Event('tsi:torrents-changed'));
            notify('Torrent kaydı kaldırıldı.', 'success');
        } catch (err) {
            notify(err.message || 'Kayıt silinemedi.', 'error');
        } finally {
            setBusyId(null);
        }
    };

    if (!torrentEnabled) {
        return (
            <div className="bg-[#161e24] border border-[#2a343c] rounded-2xl p-8 text-center">
                <p className="text-[#959ca3] text-sm">Torrent özelliği şu anda yönetici tarafından devre dışı bırakılmıştır.</p>
            </div>
        );
    }

    if (!user) {
        return (
            <div className="bg-[#161e24] border border-[#2a343c] rounded-2xl p-8 text-center">
                <p className="text-[#959ca3] text-sm mb-4">Aktif torrentlerinizi görmek için giriş yapmalısınız.</p>
                <Link to="/login" className="inline-flex bg-[#f5c518] text-[#0e1518] font-bold px-5 py-2 rounded-xl text-sm">
                    Giriş Yap
                </Link>
            </div>
        );
    }

    const activeQuota = ['daily', 'weekly', 'monthly']
        .map((p) => ({ key: p, label: p === 'daily' ? 'Günlük' : p === 'weekly' ? 'Haftalık' : 'Aylık', data: vipSummary?.[p] }))
        .find((x) => x.data && x.data.effective_limit !== null);

    return (
        <div className="flex flex-col gap-5 w-full">
            <div className="bg-[#161e24] border border-[#2a343c] rounded-2xl p-5 flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                <div>
                    <h1 className="text-xl font-bold text-[#f9f8ff] flex items-center gap-2">
                        <HardDrive className="size-5 text-[#f5c518]" />
                        Aktif Torrentlerim
                    </h1>
                    <p className="text-xs text-[#959ca3] mt-1">
                        Gateway sunucusunda hazırlanan videolar 3 gün boyunca saklanır. Aynı dosyayı isteyen kullanıcılar tek dosya üzerinden gruplanır.
                    </p>
                </div>
                <div className="flex flex-wrap items-center gap-3">
                    {vipSummary && (
                        <div className="bg-[#0e1518] border border-[#2a343c] rounded-xl px-3.5 py-2 text-xs text-[#d6dce2]">
                            <span className="text-[#959ca3]">Kota: </span>
                            {activeQuota ? (
                                <strong className="text-[#f5c518]">
                                    {activeQuota.label} {activeQuota.data.used}/{activeQuota.data.effective_limit}
                                </strong>
                            ) : (
                                <strong className="text-emerald-400">Sınırsız</strong>
                            )}
                            <span className="mx-2 text-[#2a343c]">|</span>
                            <span className="text-[#959ca3]">Maks. Boyut: </span>
                            <strong className="text-[#f9f8ff]">
                                {vipSummary.max_size_gb != null ? `${vipSummary.max_size_gb} GB` : 'Sınırsız'}
                            </strong>
                        </div>
                    )}
                    <button
                        type="button"
                        onClick={() => fetchTorrents(false)}
                        className="bg-[#2a343c] hover:bg-[#35424c] text-[#f9f8ff] px-3 py-2 rounded-xl text-xs font-medium inline-flex items-center gap-1.5 cursor-pointer"
                    >
                        <RefreshCw className={`size-3.5 ${loading ? 'animate-spin' : ''}`} />
                        Yenile
                    </button>
                </div>
            </div>

            {loading ? (
                <div className="bg-[#161e24] border border-[#2a343c] rounded-2xl p-12 flex items-center justify-center">
                    <Loader2 className="size-6 animate-spin text-[#f5c518]" />
                </div>
            ) : torrents.length === 0 ? (
                <div className="bg-[#161e24] border border-[#2a343c] rounded-2xl p-10 text-center">
                    <Film className="size-10 text-[#6c757d] mx-auto mb-3" />
                    <p className="text-[#f9f8ff] font-medium text-sm">Henüz aktif veya tamamlanmış torrent talebiniz yok.</p>
                    <p className="text-[#959ca3] text-xs mt-1">Film veya dizi detay sayfasından ses dosyalarının yanındaki "Torrent Bul" butonunu kullanabilirsiniz.</p>
                </div>
            ) : (
                <div className="flex flex-col gap-3">
                    {torrents.map((item) => {
                        const badge = STATUS_BADGE[item.status] || STATUS_BADGE.queued;
                        const remainingTtl = formatRemaining(item.expires_at);
                        const trackFps = item.audio_track?.fps ? parseFloat(String(item.audio_track.fps)) : null;
                        const fpsMismatch = Boolean(
                            item.video_fps && trackFps && Math.abs(Number(item.video_fps) - trackFps) > 0.05
                        );

                        return (
                            <div
                                key={item.uuid}
                                className="bg-[#161e24] border border-[#2a343c] rounded-2xl p-4 flex flex-col gap-3"
                            >
                                <div className="flex flex-col sm:flex-row sm:items-start justify-between gap-3">
                                    <div className="min-w-0 flex-1">
                                        <div className="flex flex-wrap items-center gap-2">
                                            <span className={`px-2 py-0.5 rounded-md text-[11px] font-semibold border ${badge.cls}`}>
                                                {badge.label}
                                            </span>
                                            {item.quality && (
                                                <span className="px-2 py-0.5 rounded-md text-[11px] font-medium bg-[#0e1518] text-[#d6dce2] border border-[#2a343c]">
                                                    {item.quality}
                                                </span>
                                            )}
                                            {item.video_fps > 0 && (
                                                <span className="px-2 py-0.5 rounded-md text-[11px] font-medium bg-[#0e1518] text-[#959ca3] border border-[#2a343c]">
                                                    Video: {item.video_fps} FPS
                                                </span>
                                            )}
                                            {remainingTtl && item.status === 'completed' && (
                                                <span className="inline-flex items-center gap-1 text-[11px] text-[#959ca3]">
                                                    <Clock className="size-3 text-[#f5c518]" />
                                                    {remainingTtl}
                                                </span>
                                            )}
                                        </div>
                                        <h3 className="text-sm font-semibold text-[#f9f8ff] mt-1.5 break-all">
                                            {item.file_name || item.title}
                                        </h3>
                                        <div className="flex flex-wrap items-center gap-3 text-xs text-[#959ca3] mt-1">
                                            {item.media && (
                                                <Link
                                                    to={`/${item.media.type === 'series' ? 'series' : 'movie'}/${item.media.slug}`}
                                                    className="text-[#f5c518] hover:underline"
                                                >
                                                    {item.media.title}
                                                </Link>
                                            )}
                                            <span>Boyut: {formatBytes(item.file_size_bytes)}</span>
                                            {(item.status === 'downloading' || item.status === 'queued') && (
                                                <>
                                                    <span>Hız: {formatSpeed(item.speed_bps)}</span>
                                                    <span>Peer: {item.peers}</span>
                                                </>
                                            )}
                                        </div>
                                    </div>

                                    <div className="flex flex-wrap items-center gap-2 shrink-0">
                                        {item.status === 'completed' && (
                                            <button
                                                type="button"
                                                disabled={busyId === item.uuid}
                                                onClick={() => handleDownloadFile(item)}
                                                className="bg-[#f5c518] hover:brightness-105 text-[#0e1518] font-bold px-3.5 py-2 rounded-xl text-xs inline-flex items-center gap-1.5 cursor-pointer disabled:opacity-60"
                                            >
                                                {busyId === item.uuid ? <Loader2 className="size-3.5 animate-spin" /> : <Download className="size-3.5" />}
                                                Videoyu İndir
                                            </button>
                                        )}
                                        {item.status === 'completed' && item.audio_track?.id && (
                                            <button
                                                type="button"
                                                disabled={busyId === `sync-${item.uuid}`}
                                                onClick={() => handleSyncAndConvert(item)}
                                                className="bg-[#2a343c] hover:bg-[#35424c] text-[#f9f8ff] font-medium px-3 py-2 rounded-xl text-xs inline-flex items-center gap-1.5 cursor-pointer disabled:opacity-60"
                                            >
                                                <AudioWaveform className="size-3.5 text-[#f5c518]" />
                                                Sesi Senkronla & Dönüştür
                                            </button>
                                        )}
                                        <button
                                            type="button"
                                            disabled={busyId === `del-${item.uuid}`}
                                            onClick={() => handleDelete(item)}
                                            title="Kaldır"
                                            className="bg-[#2a343c]/70 hover:bg-rose-500/20 text-[#959ca3] hover:text-rose-400 p-2 rounded-xl transition-colors cursor-pointer"
                                        >
                                            <Trash2 className="size-4" />
                                        </button>
                                    </div>
                                </div>

                                {(item.status === 'queued' || item.status === 'downloading') && (
                                    <div className="w-full">
                                        <div className="flex justify-between text-[11px] text-[#959ca3] mb-1">
                                            <span>{formatBytes(item.downloaded_bytes)} / {formatBytes(item.file_size_bytes)}</span>
                                            <span className="text-[#f5c518] font-semibold">%{item.progress}</span>
                                        </div>
                                        <div className="w-full h-2 bg-[#0e1518] rounded-full overflow-hidden border border-[#2a343c]">
                                            <div
                                                className="h-full bg-[#f5c518] transition-all duration-300"
                                                style={{ width: `${Math.min(100, Math.max(0, item.progress || 0))}%` }}
                                            />
                                        </div>
                                    </div>
                                )}

                                {item.status === 'completed' && fpsMismatch && (
                                    <div className="bg-[#f5c518]/10 border border-[#f5c518]/30 rounded-xl px-3 py-2 text-xs text-[#f5c518] flex items-center gap-2">
                                        <AlertTriangle className="size-4 shrink-0" />
                                        <span>
                                            Ses dosyası ({trackFps} FPS) ile indirilen video ({item.video_fps} FPS) farklı FPS değerine sahip. Yukarıdaki "Sesi Senkronla & Dönüştür" butonuyla sesi videoya uyarlayabilirsiniz.
                                        </span>
                                    </div>
                                )}

                                {item.status === 'failed' && item.error_message && (
                                    <div className="bg-rose-500/10 border border-rose-500/30 rounded-xl px-3 py-2 text-xs text-rose-400">
                                        {item.error_message}
                                    </div>
                                )}

                                {item.downloaded_at && item.status === 'completed' && (
                                    <div className="text-[11px] text-emerald-400 inline-flex items-center gap-1">
                                        <CheckCircle2 className="size-3.5" />
                                        İndirme başlatıldı ({new Date(item.downloaded_at).toLocaleString('tr-TR')})
                                    </div>
                                )}
                            </div>
                        );
                    })}
                </div>
            )}
        </div>
    );
}
