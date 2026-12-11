import React, { useEffect, useState } from 'react';
import { useNavigate, useParams } from 'react-router-dom';
import AudioPackCard from '../components/AudioPackCard';
import { useApp } from '../context/AppContext';
import { api } from '../lib/api';

export default function MediaDetailPage() {
    const { slug } = useParams();
    const navigate = useNavigate();
    const { notify, refreshRecentDownloads } = useApp();

    const [media, setMedia] = useState(null);
    const [similar, setSimilar] = useState([]);
    const [selectedSeason, setSelectedSeason] = useState(2);
    const [loading, setLoading] = useState(true);

    useEffect(() => {
        setLoading(true);
        api.get(`/media/${slug}`)
            .then((res) => {
                setMedia(res.data);
                setSimilar(res.similar || []);
                if (res.data?.type === 'series' && res.data?.tracks?.length) {
                    const seasons = [...new Set(res.data.tracks.map((t) => t.season_number).filter(Boolean))];
                    if (seasons.length > 0) {
                        setSelectedSeason(Math.max(...seasons));
                    }
                }
            })
            .finally(() => setLoading(false));
    }, [slug]);

    if (loading) {
        return <div className="h-[400px] rounded-[22px] bg-[#161e24] animate-pulse w-full" />;
    }

    if (!media) {
        return (
            <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-10 text-center text-[#959ca3]">
                Ses paketi bulunamadı.
            </div>
        );
    }

    const isSeries = media.type === 'series';
    const tracks = media.tracks || [];
    const seasons = isSeries
        ? [...new Set(tracks.map((t) => t.season_number).filter(Boolean))].sort((a, b) => a - b)
        : [];
    const visibleTracks = isSeries
        ? tracks.filter((t) => t.season_number === selectedSeason)
        : tracks;

    const handleDownloadTrack = async (track) => {
        try {
            const res = await api.post(`/tracks/${track.id}/download`);
            notify(res.message);
            refreshRecentDownloads();
            window.open(res.cdn_url, '_blank');
        } catch (err) {
            notify(err.message, 'error');
        }
    };

    const handleSeasonZip = async () => {
        try {
            const res = await api.post(`/media/${media.id}/seasons/${selectedSeason}/zip`);
            notify(res.message);
            refreshRecentDownloads();
        } catch (err) {
            notify(err.message, 'error');
        }
    };

    const handleToggleFav = async () => {
        try {
            const res = await api.post(`/favorites/${media.id}/toggle`);
            setMedia((prev) => ({ ...prev, is_favorited: res.favorited }));
            notify(res.message);
        } catch (err) {
            notify(err.message, 'error');
        }
    };

    const handleConvertTrack = (track) => {
        navigate('/converter', {
            state: {
                sourceTrack: {
                    ...track,
                    media_item: media,
                },
            },
        });
    };

    const genresText = Array.isArray(media.genres) ? media.genres.slice(0, 2).join(', ') : 'Aksiyon';

    return (
        <div className="flex flex-col gap-[22px] w-full">
            {/* Backdrop Hero */}
            <div className="relative min-h-[270px] rounded-[22px] overflow-hidden w-full bg-[#161e24] border border-[#2a343c]/50">
                <img
                    src={media.backdrop_url || media.poster_url}
                    alt={media.title}
                    className="absolute inset-0 size-full object-cover"
                />
                <div className="absolute inset-0 bg-gradient-to-r from-[#0d141af0] via-[#0d141ac7] to-[#0d141a4d]" />

                <div className="relative z-10 flex flex-col gap-[10px] items-start p-[32px] max-w-[760px]">
                    <p className="font-medium text-[#f5c518] text-[13px]">
                        {isSeries
                            ? `${media.release_year}  •  2 Sezon  •  18 Bölüm  •  ${media.primary_format} / AC3  •  ${media.fps}  •  IMDB ★ ${Number(media.imdb_rating).toFixed(1)}`
                            : `${media.release_year}  •  ${media.duration_text || '1s 56dk'}  •  ${genresText}  •  ${media.fps}  •  IMDB ★ ${Number(media.imdb_rating).toFixed(1)}`}
                    </p>
                    <h1 className="font-bold text-[#f9f8ff] text-[26px] md:text-[28px] leading-tight">
                        {media.title} — {isSeries ? 'Dizi Ses Paketleri' : 'Türkçe Ses Paketi'}
                    </h1>
                    <p className="text-[#d1d5db] text-[13px] leading-[20px] max-w-[580px]">
                        {media.description}
                    </p>
                    <div className="flex flex-wrap gap-[12px] items-center pt-1">
                        {isSeries ? (
                            <button
                                onClick={handleSeasonZip}
                                className="bg-[#f5c518] hover:brightness-105 px-[20px] py-[11px] rounded-[14px] font-bold text-[#0e1518] text-[13px] cursor-pointer transition-all"
                            >
                                {selectedSeason}. Sezonu Toplu İndir (ZIP • {media.file_size_text})
                            </button>
                        ) : (
                            <button
                                onClick={() => visibleTracks[0] && handleDownloadTrack(visibleTracks[0])}
                                className="bg-[#f5c518] hover:brightness-105 px-[20px] py-[11px] rounded-[14px] font-bold text-[#0e1518] text-[13px] cursor-pointer transition-all"
                            >
                                Hızlı İndir ({media.primary_format} • {media.file_size_text})
                            </button>
                        )}
                        <button
                            onClick={() => notify(`${media.title} fragmanı oynatılıyor (${media.trailer_duration}).`)}
                            className="bg-[#ffffff29] hover:bg-[#ffffff3d] px-[16px] py-[11px] rounded-[14px] font-medium text-[#f9f8ff] text-[13px] cursor-pointer transition-colors"
                        >
                            Fragmanı İzle ({media.trailer_duration})
                        </button>
                        <button
                            onClick={() => visibleTracks[0] && handleConvertTrack(visibleTracks[0])}
                            className="bg-[#ffffff29] hover:bg-[#ffffff3d] px-[16px] py-[11px] rounded-[14px] font-medium text-[#f9f8ff] text-[13px] cursor-pointer transition-colors"
                        >
                            {isSeries ? 'Toplu Format Dönüştür' : 'Format Dönüştür (FFmpeg)'}
                        </button>
                        <button
                            onClick={handleToggleFav}
                            className={`px-[16px] py-[11px] rounded-[14px] font-medium text-[13px] cursor-pointer transition-colors ${
                                media.is_favorited
                                    ? 'bg-[#f5c518]/25 text-[#f5c518] border border-[#f5c518]/50'
                                    : 'bg-[#ffffff29] hover:bg-[#ffffff3d] text-[#f9f8ff]'
                            }`}
                        >
                            {media.is_favorited ? 'Favorilerde ✓' : 'Favorilere Ekle'}
                        </button>
                    </div>
                </div>
            </div>

            {/* Season Selector Bar (Series Only) */}
            {isSeries && seasons.length > 0 && (
                <div className="flex flex-wrap gap-[10px] items-center justify-between w-full">
                    <div className="flex gap-[10px] items-center">
                        {seasons.map((s) => {
                            const active = selectedSeason === s;
                            const count = tracks.filter((t) => t.season_number === s).length;
                            return (
                                <button
                                    key={s}
                                    onClick={() => setSelectedSeason(s)}
                                    className={`px-[20px] py-[8px] rounded-[20px] text-[13px] cursor-pointer transition-colors ${
                                        active
                                            ? 'bg-[#f9f8ff] text-[#0e1518] font-semibold'
                                            : 'bg-[#1f2830] text-[#f9f8ff] font-medium hover:bg-[#263038]'
                                    }`}
                                >
                                    Sezon {s} ({count} Bölüm)
                                </button>
                            );
                        })}
                    </div>
                    <div className="bg-[#1f2830] px-[16px] py-[8px] rounded-[14px]">
                        <span className="font-medium text-[#f5c518] text-[12px]">
                            Seçili Format: {media.primary_format} (640 kbps) • {media.fps}
                        </span>
                    </div>
                </div>
            )}

            {/* Detail Columns */}
            <div className="flex flex-col lg:flex-row gap-[20px] items-start w-full">
                {/* Left Column: Audio Tracks or Episodes */}
                <div className="bg-[#161e24] border border-[#2a343c]/50 flex-1 w-full flex flex-col gap-[12px] p-[20px] rounded-[18px]">
                    {!isSeries && (
                        <h3 className="font-semibold text-[#f9f8ff] text-[16px]">
                            Mevcut Ses Sürümleri (İndirme Tablosu)
                        </h3>
                    )}

                    {visibleTracks.map((track) => (
                        <div
                            key={track.id}
                            className="bg-[#1f2830] flex flex-wrap sm:flex-nowrap gap-[12px] items-center px-[14px] py-[10px] rounded-[12px] w-full hover:bg-[#242e38] transition-colors"
                        >
                            {isSeries && track.episode_code && (
                                <div className="bg-[#263038] px-[10px] py-[5px] rounded-[8px] shrink-0">
                                    <span className="font-bold text-[#f5c518] text-[11px]">
                                        {track.episode_code}
                                    </span>
                                </div>
                            )}
                            <div className="flex-1 min-w-0 flex flex-col gap-[2px]">
                                <p className="font-semibold text-[#f9f8ff] text-[13px] truncate">
                                    {track.title}
                                </p>
                                <p className="text-[#959ca3] text-[11px] truncate">
                                    {isSeries
                                        ? `${track.duration_minutes || 41}dk  •  ${track.codec} ${track.channels}  •  ${track.file_size_text}  •  ${track.fps}`
                                        : `${track.source_release} ${track.fps} • ${track.sample_rate}  •  ${track.file_size_text}`}
                                </p>
                            </div>
                            <button
                                onClick={() => handleConvertTrack(track)}
                                className="bg-[#2a343c] hover:bg-[#35424c] px-[12px] py-[6px] rounded-[10px] font-medium text-[#f9f8ff] text-[11px] cursor-pointer shrink-0 transition-colors"
                            >
                                Dönüştür
                            </button>
                            <button
                                onClick={() => handleDownloadTrack(track)}
                                className="bg-[#f5c518] hover:brightness-105 px-[14px] py-[6px] rounded-[10px] font-bold text-[#0e1518] text-[11px] cursor-pointer shrink-0 transition-all"
                            >
                                İndir
                            </button>
                        </div>
                    ))}
                </div>

                {/* Right Column: Technical Specs */}
                <div className="bg-[#161e24] border border-[#2a343c]/50 w-full lg:w-[390px] shrink-0 flex flex-col gap-[12px] p-[20px] rounded-[18px]">
                    <h3 className="font-semibold text-[#f9f8ff] text-[16px]">
                        {isSeries ? 'Sezon Paketi Özellikleri' : 'Teknik & Dublaj Künyesi'}
                    </h3>
                    {(isSeries
                        ? [
                              ['Toplam Bölüm', `${visibleTracks.length} Bölüm (Sezon ${selectedSeason})`],
                              ['Toplam Boyut', `${media.file_size_text} (ZIP Arşiv)`],
                              ['Uyumlu Sürümler', media.compatible_releases],
                              ['Zorunlu Altyazı', media.forced_subtitle],
                              ['Toplu Dönüştürme', 'FFmpeg ile AC3/AAC'],
                          ]
                        : [
                              ['Dublaj Stüdyosu', media.dubbing_studio],
                              ['Senkron & Düzenleme', media.sync_team],
                              ['Uyumlu Sürümler', media.compatible_releases],
                              ['Zorunlu Altyazı', media.forced_subtitle],
                              ['Ses Doğrulama', media.verification_status],
                          ]
                    ).map(([label, val]) => (
                        <div
                            key={label}
                            className="bg-[#1f2830] flex items-center justify-between gap-3 px-[12px] py-[9px] rounded-[10px] text-[12px]"
                        >
                            <span className="text-[#959ca3]">{label}</span>
                            <span className="font-semibold text-[#f9f8ff] text-right">{val}</span>
                        </div>
                    ))}
                </div>
            </div>

            {/* Similar Audio Packs */}
            {!isSeries && similar.length > 0 && (
                <div className="flex flex-col gap-[16px] pt-2">
                    <h3 className="font-semibold text-[#f9f8ff] text-[16px]">Benzer Türkçe Ses Paketleri</h3>
                    <div className="grid grid-cols-2 sm:grid-cols-3 md:grid-cols-4 lg:grid-cols-5 xl:grid-cols-6 gap-[20px] w-full">
                        {similar.map((item) => (
                            <AudioPackCard key={item.id} item={item} />
                        ))}
                    </div>
                </div>
            )}
        </div>
    );
}
