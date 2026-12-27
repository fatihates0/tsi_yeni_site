import React, { useEffect, useMemo, useState } from 'react';
import { Link } from 'react-router-dom';
import { AlertCircle, CheckCircle2, Download, HardDrive, Loader2, Search, Users, X } from 'lucide-react';
import { api } from '../lib/api';
import { useApp } from '../context/AppContext';

function formatBytes(bytes) {
    if (!bytes || bytes <= 0) return 'Bilinmiyor';
    const gb = bytes / (1024 * 1024 * 1024);
    if (gb >= 1) return `${gb.toFixed(2)} GB`;
    const mb = bytes / (1024 * 1024);
    return `${mb.toFixed(0)} MB`;
}

const QUALITY_ORDER = ['2160p', '4K', '1080p', '720p', '480p', 'Bilinmiyor'];

export default function TorrentSearchModal({ track, media, onClose }) {
    const { notify } = useApp();
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState(null);
    const [results, setResults] = useState([]);
    const [vipSummary, setVipSummary] = useState(null);
    const [requestingHash, setRequestingHash] = useState(null);
    const [requestedSuccess, setRequestedSuccess] = useState(false);

    const [searchQuery, setSearchQuery] = useState('');
    const [selectedQuality, setSelectedQuality] = useState('all');

    useEffect(() => {
        if (!track) return undefined;
        const onKeyDown = (e) => {
            if (e.key === 'Escape') {
                onClose?.();
            }
        };
        window.addEventListener('keydown', onKeyDown);
        return () => window.removeEventListener('keydown', onKeyDown);
    }, [track, onClose]);

    useEffect(() => {
        if (!track) return;
        let cancelled = false;
        setLoading(true);
        setError(null);
        setRequestedSuccess(false);
        setSearchQuery('');
        setSelectedQuality('all');

        api.get(`/torrents/search?audio_track_id=${track.id}`)
            .then((res) => {
                if (cancelled) return;
                setResults(res.results || []);
                setVipSummary(res.vip_torrent_summary || null);
            })
            .catch((err) => {
                if (!cancelled) setError(err.message || 'Torrent araması başarısız oldu.');
            })
            .finally(() => {
                if (!cancelled) setLoading(false);
            });

        return () => {
            cancelled = true;
        };
    }, [track]);

    const nonZeroResults = useMemo(
        () => results.filter((item) => (item.seeders || 0) >= 1),
        [results]
    );

    const availableQualities = useMemo(() => {
        const set = new Set(nonZeroResults.map((r) => r.quality).filter(Boolean));
        return Array.from(set).sort((a, b) => {
            const ia = QUALITY_ORDER.indexOf(a);
            const ib = QUALITY_ORDER.indexOf(b);
            return (ia === -1 ? 99 : ia) - (ib === -1 ? 99 : ib);
        });
    }, [nonZeroResults]);

    const filteredResults = useMemo(() => {
        const q = searchQuery.trim().toLowerCase();
        return nonZeroResults
            .filter((item) => {
                if (selectedQuality !== 'all' && item.quality !== selectedQuality) {
                    return false;
                }
                if (q !== '' && !String(item.title || '').toLowerCase().includes(q)) {
                    return false;
                }
                return true;
            })
            .sort((a, b) => {
                const sa = a.size_bytes ?? Number.MAX_SAFE_INTEGER;
                const sb = b.size_bytes ?? Number.MAX_SAFE_INTEGER;
                if (sa !== sb) return sa - sb;
                return (b.seeders || 0) - (a.seeders || 0);
            });
    }, [nonZeroResults, searchQuery, selectedQuality]);

    if (!track) return null;

    const handleRequest = async (item) => {
        setRequestingHash(`${item.info_hash}:${item.file_index}`);
        try {
            const res = await api.post('/torrents/request', {
                info_hash: item.info_hash,
                file_index: item.file_index,
                title: item.title,
                quality: item.quality,
                size_bytes: item.size_bytes,
                media_item_id: media?.id,
                audio_track_id: track.id,
                imdb_id: media?.imdb_id,
            });
            setRequestedSuccess(true);
            window.dispatchEvent(new Event('tsi:torrents-changed'));
            notify(
                res.deduplicated
                    ? 'Bu dosya zaten önbellekte/kuyrukta; Aktif Torrentlerim listene eklendi.'
                    : 'Torrent Gateway sunucusuna indiriliyor! Aktif Torrentlerim sayfasından takip edebilirsiniz.',
                'success'
            );
        } catch (err) {
            notify(err.message || 'Torrent talebi başlatılamadı.', 'error');
        } finally {
            setRequestingHash(null);
        }
    };

    return (
        <div
            onClick={onClose}
            className="fixed inset-0 z-50 flex items-center justify-center bg-black/75 p-4 backdrop-blur-sm"
        >
            <div
                onClick={(e) => e.stopPropagation()}
                className="bg-[#161e24] border border-[#2a343c] rounded-2xl w-full max-w-3xl max-h-[85vh] flex flex-col overflow-hidden shadow-2xl"
            >
                <div className="px-5 py-4 border-b border-[#2a343c] flex items-center justify-between gap-3">
                    <div>
                        <h2 className="text-base font-bold text-[#f9f8ff] flex items-center gap-2">
                            <HardDrive className="size-4 text-[#f5c518]" />
                            Uyumlu Torrent Bul ({media?.imdb_id})
                        </h2>
                        <p className="text-xs text-[#959ca3] mt-0.5 truncate max-w-xl">
                            {track.file_name}
                            {vipSummary?.max_size_gb != null ? ` • Paket Sınırı: Maks. ${vipSummary.max_size_gb} GB` : ''}
                        </p>
                    </div>
                    <button
                        type="button"
                        onClick={onClose}
                        className="p-1.5 rounded-lg bg-[#2a343c] hover:bg-[#35424c] text-[#959ca3] hover:text-white cursor-pointer"
                    >
                        <X className="size-4" />
                    </button>
                </div>

                {!loading && !error && results.length > 0 && (
                    <div className="px-5 pt-3.5 pb-2 border-b border-[#2a343c]/60 flex flex-col gap-2.5 bg-[#12191f]">
                        <div className="relative">
                            <Search className="size-3.5 text-[#959ca3] absolute left-3 top-1/2 -translate-y-1/2 pointer-events-none" />
                            <input
                                type="text"
                                value={searchQuery}
                                onChange={(e) => setSearchQuery(e.target.value)}
                                placeholder="Torrent adında ara (örn. WEB-DL, BluRay, YTS, x265)..."
                                className="w-full bg-[#0e1518] border border-[#2a343c] focus:border-[#f5c518]/60 rounded-xl pl-8 pr-8 py-2 text-xs text-[#f9f8ff] placeholder-[#6c757d] outline-none"
                            />
                            {searchQuery && (
                                <button
                                    type="button"
                                    onClick={() => setSearchQuery('')}
                                    className="absolute right-2.5 top-1/2 -translate-y-1/2 text-[#959ca3] hover:text-white cursor-pointer"
                                >
                                    <X className="size-3.5" />
                                </button>
                            )}
                        </div>
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <div className="flex flex-wrap items-center gap-1.5">
                                <button
                                    type="button"
                                    onClick={() => setSelectedQuality('all')}
                                    className={`px-2.5 py-1 rounded-lg text-[11px] font-medium cursor-pointer transition-colors ${
                                        selectedQuality === 'all'
                                            ? 'bg-[#f5c518] text-[#0e1518] font-bold'
                                            : 'bg-[#2a343c] text-[#d6dce2] hover:bg-[#35424c]'
                                    }`}
                                >
                                    Tümü ({nonZeroResults.length})
                                </button>
                                {availableQualities.map((q) => (
                                    <button
                                        key={q}
                                        type="button"
                                        onClick={() => setSelectedQuality(q)}
                                        className={`px-2.5 py-1 rounded-lg text-[11px] font-medium cursor-pointer transition-colors ${
                                            selectedQuality === q
                                                ? 'bg-[#f5c518] text-[#0e1518] font-bold'
                                                : 'bg-[#2a343c] text-[#d6dce2] hover:bg-[#35424c]'
                                        }`}
                                    >
                                        {q}
                                    </button>
                                ))}
                            </div>
                            <span className="text-[11px] text-[#959ca3]">
                                {filteredResults.length} sonuç • Boyut: küçükten büyüğe
                            </span>
                        </div>
                    </div>
                )}

                {requestedSuccess && (
                    <div className="mx-5 mt-4 bg-emerald-500/10 border border-emerald-500/30 rounded-xl px-4 py-2.5 flex items-center justify-between gap-3">
                        <span className="text-xs text-emerald-400 flex items-center gap-2">
                            <CheckCircle2 className="size-4 shrink-0" />
                            Talebiniz alındı! İlerlemeyi Aktif Torrentlerim bölümünden izleyebilirsiniz.
                        </span>
                        <Link
                            to="/my-torrents"
                            onClick={onClose}
                            className="bg-emerald-500 text-[#0e1518] font-bold px-3 py-1 rounded-lg text-xs shrink-0"
                        >
                            Aktif Torrentlerim
                        </Link>
                    </div>
                )}

                <div className="p-5 overflow-y-auto flex-1">
                    {loading ? (
                        <div className="py-12 flex flex-col items-center justify-center gap-2 text-[#959ca3] text-xs">
                            <Loader2 className="size-6 animate-spin text-[#f5c518]" />
                            <span>Torrentio üzerinden eşleşen video kaynakları taranıyor...</span>
                        </div>
                    ) : error ? (
                        <div className="bg-rose-500/10 border border-rose-500/30 rounded-xl p-4 text-xs text-rose-400 flex items-center gap-2">
                            <AlertCircle className="size-4 shrink-0" />
                            <span>{error}</span>
                        </div>
                    ) : filteredResults.length === 0 ? (
                        <div className="py-10 text-center text-xs text-[#959ca3]">
                            {results.length === 0
                                ? 'Bu içerik için uygun video torrenti bulunamadı.'
                                : 'Seçili filtre veya arama kriterine uyan torrent bulunamadı.'}
                        </div>
                    ) : (
                        <div className="flex flex-col gap-2.5">
                            {filteredResults.map((item) => {
                                const key = `${item.info_hash}:${item.file_index}`;
                                const isBusy = requestingHash === key;
                                return (
                                    <div
                                        key={key}
                                        className="bg-[#0e1518] border border-[#2a343c] rounded-xl p-3.5 flex flex-col sm:flex-row sm:items-center justify-between gap-3"
                                    >
                                        <div className="min-w-0 flex-1">
                                            <div className="flex flex-wrap items-center gap-1.5 mb-1">
                                                <span className="px-2 py-0.5 rounded bg-[#2a343c] text-[#f9f8ff] text-[10px] font-semibold">
                                                    {item.quality}
                                                </span>
                                                {item.is_cached && (
                                                    <span className="px-2 py-0.5 rounded bg-emerald-500/15 text-emerald-400 border border-emerald-500/30 text-[10px] font-semibold">
                                                        Anında Hazır (Önbellekte)
                                                    </span>
                                                )}
                                                <span className="px-2 py-0.5 rounded bg-emerald-500/10 text-emerald-400 border border-emerald-500/20 text-[10px] font-semibold inline-flex items-center gap-1">
                                                    <Users className="size-3" /> {item.seeders} Seed
                                                </span>
                                                <span className="text-[11px] text-[#959ca3] font-medium">• {formatBytes(item.size_bytes)}</span>
                                            </div>
                                            <p className="text-xs text-[#d6dce2] break-all font-medium">{item.title}</p>
                                        </div>

                                        <button
                                            type="button"
                                            disabled={item.exceeds_limit || isBusy}
                                            onClick={() => handleRequest(item)}
                                            className={`px-3.5 py-2 rounded-xl text-xs font-bold shrink-0 inline-flex items-center gap-1.5 transition-all ${
                                                item.exceeds_limit
                                                    ? 'bg-[#2a343c]/60 text-[#6c757d] cursor-not-allowed'
                                                    : 'bg-[#f5c518] hover:brightness-105 text-[#0e1518] cursor-pointer'
                                            }`}
                                        >
                                            {isBusy ? (
                                                <Loader2 className="size-3.5 animate-spin" />
                                            ) : (
                                                <Download className="size-3.5" />
                                            )}
                                            {item.exceeds_limit ? 'Boyut Sınırını Aşıyor' : "Gateway'e İndir"}
                                        </button>
                                    </div>
                                );
                            })}
                        </div>
                    )}
                </div>
            </div>
        </div>
    );
}
