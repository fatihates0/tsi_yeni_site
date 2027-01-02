import React, { useEffect, useRef, useState } from 'react';
import { Link, useNavigate, useParams } from 'react-router-dom';
import { ChevronDown, ChevronLeft, ChevronRight, ChevronUp, Clock, ExternalLink, Flag, Loader2, Settings, Subtitles, ThumbsUp, X, ListPlus, Check, StickyNote } from 'lucide-react';
import AudioPackCard from '../components/AudioPackCard';
import CommentsSection from '../components/CommentsSection';
import TrailerModal from '../components/TrailerModal';
import MediaListPickerModal from '../components/MediaListPickerModal';
import TorrentSearchModal from '../components/TorrentSearchModal';
import { TRACK_ISSUES } from '../components/TrackIssueContext';
import { useApp } from '../context/AppContext';
import { useDownloadList } from '../context/DownloadListContext';
import { useMediaCache } from '../context/MediaCacheContext';
import { usePermission } from '../hooks/usePermission';
import { api } from '../lib/api';
import { posterThumbUrl } from '../lib/posterUrl';
import { applySeoMeta, formatSeoTitle } from '../lib/seo';
import { usePolling } from '../lib/usePolling';
import NotFoundPage from './NotFoundPage';

export default function MediaDetailPage() {
    const { slug } = useParams();
    const navigate = useNavigate();
    const { user, authLoading, notify, refreshRecentDownloads } = useApp();
    const { isAdmin, hasPermission } = usePermission();
    const canManageMedia = isAdmin && hasPermission('media.view');
    const { torrentEnabled = true } = useMediaCache() || {};
    const { toggleTrack, toggleSeason, isTrackInList, isSeasonInList } = useDownloadList();

    const [media, setMedia] = useState(null);
    const [similar, setSimilar] = useState([]);
    const [selectedSeason, setSelectedSeason] = useState(1);
    const [selectedSource, setSelectedSource] = useState('all');
    const [seasons, setSeasons] = useState([]);
    const [downloadingSeasonZip, setDownloadingSeasonZip] = useState(false);
    const [loading, setLoading] = useState(true);
    const [trailerOpen, setTrailerOpen] = useState(false);
    const [listModalOpen, setListModalOpen] = useState(false);
    const [torrentSearchTrack, setTorrentSearchTrack] = useState(null);
    const [reportOpen, setReportOpen] = useState(false);
    const [reportTrackId, setReportTrackId] = useState('');
    const [reportIssue, setReportIssue] = useState('sync');
    const [reportTitle, setReportTitle] = useState('');
    const [reportDescription, setReportDescription] = useState('');
    const [reportSubmitting, setReportSubmitting] = useState(false);
    const [userListCount, setUserListCount] = useState(0);
    const [liking, setLiking] = useState(false);
    const [posterState, setPosterState] = useState(null); // { transform: string | null, open: boolean, animate: boolean }
    const [descriptionExpanded, setDescriptionExpanded] = useState(false);
    const [descriptionOverflowing, setDescriptionOverflowing] = useState(false);
    const [nowMs, setNowMs] = useState(() => Date.now());
    const castScrollRef = useRef(null);
    const posterRef = useRef(null);
    const modalPosterRef = useRef(null);
    const closeTimerRef = useRef(null);
    const descriptionRef = useRef(null);

    const hasActiveDelayCountdown = Boolean(
        media?.tracks?.some((t) => t.is_download_delayed && t.download_available_at)
    );

    useEffect(() => {
        if (!hasActiveDelayCountdown) return;
        setNowMs(Date.now());
        const timer = setInterval(() => setNowMs(Date.now()), 1000);
        return () => clearInterval(timer);
    }, [hasActiveDelayCountdown]);

    const formatDelayCountdown = (availableAtIso) => {
        if (!availableAtIso) return null;
        const targetMs = Date.parse(availableAtIso);
        if (!Number.isFinite(targetMs)) return null;
        const diffSec = Math.floor((targetMs - nowMs) / 1000);
        if (diffSec <= 0) return null;
        const days = Math.floor(diffSec / 86400);
        const hours = Math.floor((diffSec % 86400) / 3600);
        const minutes = Math.floor((diffSec % 3600) / 60);
        const seconds = diffSec % 60;
        const hms = `${String(hours).padStart(2, '0')}:${String(minutes).padStart(2, '0')}:${String(seconds).padStart(2, '0')}`;
        return days > 0 ? `${days} gün ${hms}` : hms;
    };

    const getPosterInvertTransform = () => {
        const from = posterRef.current?.getBoundingClientRect();
        const el = modalPosterRef.current;
        if (!from || !el) return 'scale(0.85)';
        const prevTransform = el.style.transform;
        el.style.transform = 'none';
        const to = el.getBoundingClientRect();
        el.style.transform = prevTransform;
        if (!to.width || !to.height) return 'scale(0.85)';
        const dx = from.left + from.width / 2 - (to.left + to.width / 2);
        const dy = from.top + from.height / 2 - (to.top + to.height / 2);
        const scale = from.width / to.width;
        return `translate3d(${dx}px, ${dy}px, 0) scale(${scale})`;
    };

    const openPoster = () => {
        if (closeTimerRef.current) {
            clearTimeout(closeTimerRef.current);
            closeTimerRef.current = null;
        }
        setPosterState({ transform: null, open: false, animate: false });
        requestAnimationFrame(() => {
            const invert = getPosterInvertTransform();
            setPosterState({ transform: invert, open: false, animate: false });
            requestAnimationFrame(() => {
                setPosterState({ transform: 'translate3d(0, 0, 0) scale(1)', open: true, animate: true });
            });
        });
    };

    const closePoster = () => {
        if (closeTimerRef.current) clearTimeout(closeTimerRef.current);
        const invert = getPosterInvertTransform();
        setPosterState({ transform: invert, open: false, animate: true });
        closeTimerRef.current = setTimeout(() => {
            setPosterState(null);
            closeTimerRef.current = null;
        }, 280);
    };

    useEffect(() => {
        if (!posterState) return;
        const prevOverflow = document.body.style.overflow;
        document.body.style.overflow = 'hidden';
        const onKeyDown = (e) => {
            if (e.key === 'Escape') closePoster();
        };
        window.addEventListener('keydown', onKeyDown);
        return () => {
            document.body.style.overflow = prevOverflow;
            window.removeEventListener('keydown', onKeyDown);
        };
    }, [Boolean(posterState)]);

    useEffect(() => () => {
        if (closeTimerRef.current) clearTimeout(closeTimerRef.current);
    }, []);

    const scrollCast = (dir) => {
        if (!castScrollRef.current) return;
        castScrollRef.current.scrollBy({ left: dir * 460, behavior: 'smooth' });
    };

    const hasRenamingTrack = Boolean(
        media?.tracks?.some((t) => t.is_renaming) ||
        seasons.some((s) => (s.tracks || []).some((t) => t.is_renaming))
    );

    const hasAnalyzingTrack = Boolean(
        media?.tracks?.some((t) => t.probe_status === 'pending' || t.probe_status === 'scanning') ||
        seasons.some((s) => (s.tracks || []).some((t) => t.probe_status === 'pending' || t.probe_status === 'scanning'))
    );

    usePolling(async () => {
        try {
            const res = await api.get(`/media/${slug}`);
            if (res.data) {
                setMedia(res.data);
                setSeasons(res.seasons || []);
            }
        } catch {
            // ignore transient polling error
        }
    }, 3000, hasRenamingTrack || hasAnalyzingTrack);

    useEffect(() => {
        setDescriptionExpanded(false);
        setDescriptionOverflowing(false);
    }, [slug]);

    useEffect(() => {
        const el = descriptionRef.current;
        if (!el || descriptionExpanded) return;

        const checkOverflow = () => {
            setDescriptionOverflowing(el.scrollHeight > el.clientHeight + 1);
        };

        checkOverflow();

        if (typeof ResizeObserver === 'undefined') return;
        const observer = new ResizeObserver(checkOverflow);
        observer.observe(el);
        return () => observer.disconnect();
    }, [media?.description, descriptionExpanded]);

    useEffect(() => {
        if (authLoading) return;

        let active = true;
        setLoading(true);
        setMedia(null);
        api.get(`/media/${slug}`)
            .then((res) => {
                if (!active) return;
                setMedia(res.data);
                setSimilar(res.similar || []);
                const seasons = res.seasons || [];
                setSeasons(seasons);
                setSelectedSeason(seasons[0]?.season ?? 1);
                setSelectedSource('all');
                if (user?.id) {
                    window.dispatchEvent(new Event('notifications:updated'));
                }
            })
            .catch((error) => {
                if (active && error?.status !== 404) {
                    notify(error.message || 'İçerik yüklenemedi.', 'error');
                }
            })
            .finally(() => { if (active) setLoading(false); });
        return () => { active = false; };
    }, [authLoading, slug, user?.id, notify]);

    useEffect(() => {
        if (!media) return;
        const origin = window.location.origin;
        const prefix = media.type === 'series' ? '/series/' : '/movie/';
        const canonical = `${origin}${prefix}${media.slug}`;
        const yearPart = media.release_year ? ` (${media.release_year})` : '';
        const typeLabel = media.type === 'series' ? 'Dizi' : media.type === 'documentary' ? 'Belgesel' : 'Film';
        const rawDesc = String(media.description || '').replace(/<[^>]*>/g, '').trim();
        const description = rawDesc
            ? (rawDesc.length > 158 ? `${rawDesc.slice(0, 155)}...` : rawDesc)
            : `${media.title}${yearPart} ${typeLabel} için senkronize Türkçe dublaj ses dosyalarını ve altyazıları indirin.`;

        applySeoMeta({
            title: formatSeoTitle('media_detail', { title: media.title, year: yearPart }),
            description,
            canonical,
            ogType: media.type === 'series' ? 'video.tv_show' : 'video.movie',
            ogImage: media.poster_url || media.backdrop_url || null,
        });
    }, [media]);

    useEffect(() => {
        if (!user?.id || !media?.id) {
            setUserListCount(0);
            return;
        }
        let active = true;
        api.get(`/lists?media_item_id=${media.id}`)
            .then((res) => {
                if (!active) return;
                const count = (res.data || []).filter((l) => l.contains_media).length;
                setUserListCount(count);
            })
            .catch(() => { });
        return () => { active = false; };
    }, [user?.id, media?.id]);

    if (loading) {
        return <div className="h-[400px] rounded-[22px] bg-[#161e24] animate-pulse w-full" />;
    }

    if (!media) {
        return <NotFoundPage />;
    }

    const tracks = media.tracks || [];
    const isSeries = media.type === 'series' || seasons.length > 0;
    const castList = Array.isArray(media.cast_list) ? media.cast_list : [];

    const getTrackSourceLabel = (track) => (track.audio_source_ref?.name || track.audio_source || '').trim();
    const getTrackSourceKey = (track) => {
        const label = getTrackSourceLabel(track);
        return label ? label.toLowerCase() : '__other__';
    };

    const seasonTracks = isSeries && seasons.length > 0
        ? tracks.filter((track) => track.season_number === selectedSeason)
        : tracks;

    const availableSources = isSeries
        ? Array.from(
            seasonTracks.reduce((map, track) => {
                const key = getTrackSourceKey(track);
                const label = getTrackSourceLabel(track) || 'Diğer';
                const existing = map.get(key);
                if (existing) {
                    existing.count += 1;
                    if (!existing.ref && track.audio_source_ref) {
                        existing.ref = track.audio_source_ref;
                    }
                } else {
                    map.set(key, { key, label, ref: track.audio_source_ref || null, count: 1 });
                }
                return map;
            }, new Map()).values()
        )
        : [];

    const effectiveSource = isSeries && selectedSource !== 'all' && availableSources.some((s) => s.key === selectedSource)
        ? selectedSource
        : 'all';
    const activeSourceObj = availableSources.find((s) => s.key === effectiveSource) || null;

    const visibleTracks = isSeries && effectiveSource !== 'all'
        ? seasonTracks.filter((track) => getTrackSourceKey(track) === effectiveSource)
        : seasonTracks;

    const allSeasonPackageIds = seasons.find((season) => season.season === selectedSeason)?.archive_track_ids || [];
    const visibleTrackIdSet = new Set(visibleTracks.map((t) => t.id));
    const packageTrackIds = effectiveSource === 'all'
        ? allSeasonPackageIds
        : allSeasonPackageIds.filter((id) => visibleTrackIdSet.has(id));

    const episodeGroups = isSeries
        ? Array.from(
            visibleTracks.reduce((map, track, index) => {
                const epNum = Number(track.episode_number || 0);
                const seasonNum = Number(track.season_number || selectedSeason || 0);
                const epKey = epNum > 0 ? `s${seasonNum}-ep-${epNum}` : (track.episode_code || `track-${track.id}`);
                const existing = map.get(epKey);
                if (existing) {
                    existing.tracks.push(track);
                } else {
                    map.set(epKey, {
                        key: epKey,
                        episodeNumber: epNum,
                        episodeCode: track.episode_code || (epNum > 0 ? `S${String(selectedSeason).padStart(2, '0')}E${String(epNum).padStart(2, '0')}` : null),
                        order: index,
                        tracks: [track],
                    });
                }
                return map;
            }, new Map()).values()
        ).sort((a, b) => {
            if (a.episodeNumber > 0 && b.episodeNumber > 0) {
                return a.episodeNumber - b.episodeNumber;
            }
            if (a.episodeNumber > 0) return -1;
            if (b.episodeNumber > 0) return 1;
            return a.order - b.order;
        })
        : visibleTracks.map((track) => ({
            key: `track-${track.id}`,
            episodeNumber: 0,
            episodeCode: null,
            tracks: [track],
        }));

    const totalBytes = tracks.reduce((sum, t) => {
        const m = String(t.file_size_text || '').match(/([0-9]+(?:[.,][0-9]+)?)\s*(TB|GB|MB|KB|B)/i);
        if (!m) return sum;
        const val = parseFloat(m[1].replace(',', '.'));
        const unit = m[2].toUpperCase();
        const mult = unit === 'TB' ? 1099511627776 : unit === 'GB' ? 1073741824 : unit === 'MB' ? 1048576 : unit === 'KB' ? 1024 : 1;
        return sum + val * mult;
    }, 0);
    const totalSeriesSizeText =
        totalBytes >= 1073741824
            ? `${(totalBytes / 1073741824).toFixed(2)} GB`
            : totalBytes >= 1048576
                ? `${(totalBytes / 1048576).toFixed(1)} MB`
                : totalBytes >= 1024
                    ? `${Math.round(totalBytes / 1024)} KB`
                    : media.file_size_text || '';

    const handleToggleFav = async () => {
        try {
            const res = await api.post(`/favorites/${media.id}/toggle`);
            setMedia((prev) => ({ ...prev, is_favorited: res.favorited }));
            notify(res.message);
        } catch (err) {
            notify(err.message, 'error');
        }
    };

    const handleToggleLike = async () => {
        if (!user) {
            notify('Beğenmek için giriş yapmalısınız.', 'error');
            navigate('/login');
            return;
        }
        if (liking || !media) return;
        setLiking(true);
        try {
            const res = await api.post(`/media/${media.id}/like`);
            setMedia((prev) => ({
                ...prev,
                is_liked: Boolean(res.liked),
                likes_count: Number(res.likes_count ?? 0),
            }));
            notify(res.message);
        } catch (err) {
            notify(err.message, 'error');
        } finally {
            setLiking(false);
        }
    };

    const handleOpenListPicker = () => {
        if (!user) {
            notify('Listeye eklemek için giriş yapmalısınız.', 'error');
            navigate('/login');
            return;
        }
        setListModalOpen(true);
    };

    const handleTrackDownload = async (track) => {
        if (!user) {
            navigate('/login');
            return;
        }
        try {
            const download = await api.post('/tracks/' + track.id + '/download');
            window.location.assign(download.cdn_url);
            notify(download.message);
            setTimeout(refreshRecentDownloads, 800);
        } catch (error) {
            notify(error.message, 'error');
        }
    };

    const handleSeasonZipDownload = async () => {
        if (!user) {
            navigate('/login');
            return;
        }
        if (downloadingSeasonZip) return;
        setDownloadingSeasonZip(true);
        try {
            const payload = { track_ids: packageTrackIds };
            if (effectiveSource !== 'all' && activeSourceObj) {
                payload.audio_source = effectiveSource === '__other__' ? '__other__' : activeSourceObj.label;
            }
            const res = await api.post(`/media/${media.id}/seasons/${selectedSeason}/zip`, payload);
            if (res?.download_url) {
                window.location.assign(res.download_url);
                setTimeout(refreshRecentDownloads, 800);
            } else {
                notify('Sezon ZIP akışı başlatılamadı.', 'error');
            }
        } catch (error) {
            notify(error.message || 'Sezon ZIP indirilemedi.', 'error');
        } finally {
            setDownloadingSeasonZip(false);
        }
    };

    const handleConvertTrack = async (track) => {
        if (!user) {
            navigate('/login');
            return;
        }
        try {
            const res = await api.post('/converter/session', {
                audio_track_id: track.id,
            });
            navigate(`/converter/${res.uuid}`, {
                state: {
                    sourceTrack: {
                        ...track,
                        media_item: media,
                    },
                },
            });
        } catch (err) {
            notify(err.message || 'Dönüştürme oturumu oluşturulamadı.', 'error');
        }
    };

    const handleConvertSubtitle = async (sub, track) => {
        if (!user) {
            navigate('/login');
            return;
        }
        try {
            const res = await api.post('/subtitle-converter/session', {
                track_subtitle_id: sub.id,
            });
            navigate(`/subtitle-converter/${res.uuid}`, {
                state: {
                    sourceSubtitle: {
                        ...sub,
                        audio_track: {
                            ...track,
                            media_item: media,
                        },
                    },
                },
            });
        } catch (err) {
            notify(err.message || 'Altyazı dönüştürme oturumu oluşturulamadı.', 'error');
        }
    };

    const genresText = Array.isArray(media.genres) ? media.genres.slice(0, 3).join(', ') : 'Aksiyon';
    const leadVoiceCast = castList.slice(0, 2).map((c) => c.name).filter(Boolean).join(', ');
    const reportableTracks = tracks.filter((t) => !t.probe_status || t.probe_status === 'done');

    const openReportModal = () => {
        if (!user) {
            notify('Sorun bildirmek için lütfen giriş yapın.', 'error');
            navigate('/login');
            return;
        }
        setReportTrackId('');
        setReportIssue('sync');
        setReportTitle('');
        setReportDescription('');
        setReportOpen(true);
    };

    const handleSubmitReport = async (e) => {
        e.preventDefault();
        const trimmedTitle = reportTitle.trim();
        if (trimmedTitle.length > 0 && trimmedTitle.length < 3) {
            notify('Başlık en az 3 karakter olmalıdır (veya boş bırakabilirsiniz).', 'error');
            return;
        }
        const trimmedDesc = reportDescription.trim();
        if (trimmedDesc.length < 5) {
            notify('Lütfen en az 5 karakterlik bir açıklama yazın.', 'error');
            return;
        }
        const computedTitle =
            trimmedTitle ||
            (reportTrackId ? `${media.title} — Ses Sorunu` : `${media.title} — İçerik Sorunu`);

        setReportSubmitting(true);
        try {
            await api.post('/support', {
                title: computedTitle,
                description: trimmedDesc,
                media_item_id: media.id,
                ...(reportTrackId
                    ? {
                          audio_track_id: Number(reportTrackId),
                          audio_issue: reportIssue,
                      }
                    : {}),
            });
            notify('Sorun bildiriminiz destek talebi olarak oluşturuldu.');
            setReportOpen(false);
        } catch (err) {
            notify(err.message || 'Destek talebi oluşturulamadı.', 'error');
        } finally {
            setReportSubmitting(false);
        }
    };

    return (
        <div className="flex flex-col gap-[20px] w-full">
            {/* Backdrop Hero with Left Poster (Figma 26:173 & 26:457) */}
            <div className="relative min-h-[240px] sm:min-h-[270px] rounded-[20px] sm:rounded-[22px] overflow-hidden w-full bg-[#161e24] border border-[#2a343c]/50 p-4 sm:p-[28px] flex flex-col md:flex-row items-start md:items-center gap-4 sm:gap-[28px]">
                <img
                    src={media.backdrop_url || media.poster_url}
                    alt={media.title}
                    className="absolute inset-0 size-full object-cover"
                />
                <div className="absolute inset-0 bg-gradient-to-r from-[#0d141af5] via-[#0d141ae6] to-[#0d141ab3]" />

                <div className="absolute top-4 right-4 sm:top-[24px] sm:right-[28px] z-20 flex items-center gap-2">
                    <button
                        type="button"
                        onClick={openReportModal}
                        className="inline-flex items-center gap-1.5 px-3 py-2 sm:px-[14px] sm:py-[9px] rounded-[12px] font-medium text-[12px] sm:text-[13px] bg-[#0e1518]/75 hover:bg-[#ef4444]/20 backdrop-blur-sm text-[#d1d5db] hover:text-[#fca5a5] border border-[#ffffff1f] hover:border-[#ef4444]/40 cursor-pointer transition-colors"
                    >
                        <Flag className="size-3.5" />
                        <span>Sorun Bildir</span>
                    </button>
                    {canManageMedia && (
                        <a
                            href={`/admin/media?tracks=${media.id}`}
                            target="_blank"
                            rel="noopener noreferrer"
                            className="inline-flex items-center gap-1.5 px-3 py-2 sm:px-[14px] sm:py-[9px] rounded-[12px] font-medium text-[12px] sm:text-[13px] bg-[#0e1518]/75 hover:bg-[#f5c518]/15 backdrop-blur-sm text-[#d1d5db] hover:text-[#f5c518] border border-[#ffffff1f] hover:border-[#f5c518]/40 cursor-pointer transition-colors"
                        >
                            <Settings className="size-3.5" />
                            <span>İçeriği Yönet</span>
                        </a>
                    )}
                </div>

                {/* Hero Poster */}
                <button
                    type="button"
                    onClick={openPoster}
                    aria-label={`${media.title} posterini büyüt`}
                    className="relative z-10 w-[110px] sm:w-[160px] aspect-[2/3] rounded-[14px] sm:rounded-[16px] border-[1.5px] border-[#ffffff38] hover:border-[#f5c518]/70 overflow-hidden shrink-0 shadow-2xl cursor-zoom-in transition-all duration-200 hover:scale-[1.03] focus:outline-none focus:ring-2 focus:ring-[#f5c518]/60 p-0 bg-transparent"
                >
                    <img
                        ref={posterRef}
                        src={posterThumbUrl(media.poster_url || media.backdrop_url)}
                        alt={media.title}
                        className="size-full object-cover object-center"
                    />
                </button>

                {/* Hero Info */}
                <div className="relative z-10 flex flex-col gap-[10px] items-start flex-1 min-w-0">
                    <div className={`flex flex-wrap items-center gap-3 ${canManageMedia ? 'md:pr-72' : 'md:pr-36'}`}>
                        <p className="font-medium text-[#f5c518] text-[13px]">
                            {isSeries
                                ? `${media.release_year}  •  ${seasons.length} sezon   •  ${genresText}  •  IMDb ★ ${Number(media.imdb_rating).toFixed(1)} / 10`
                                : `${media.release_year}  •  ${media.duration_text || '2s 05dk'}${media.runtime_minutes ? ` (${media.runtime_minutes} dk)` : ''}  •  ${genresText}  •  IMDb ★ ${Number(media.imdb_rating).toFixed(1)} / 10`}
                        </p>
                        {media.imdb_id && (
                            <a
                                href={`https://www.imdb.com/title/${media.imdb_id}/`}
                                target="_blank"
                                rel="noreferrer"
                                className="inline-flex items-center gap-1 bg-[#f5c518]/15 hover:bg-[#f5c518]/25 border border-[#f5c518]/40 text-[#f5c518] text-[11px] font-bold px-2.5 py-0.5 rounded-[8px] transition-colors"
                            >
                                <span>IMDb</span>
                                <ExternalLink className="size-3" />
                            </a>
                        )}
                    </div>

                    <h1 className="font-bold text-[#f9f8ff] text-[20px] sm:text-[26px] leading-tight">
                        {media.title}
                    </h1>
                    {media.original_title && media.original_title !== media.title && (
                        <p className="text-[13px] text-[#d1d5db]">{media.original_title}</p>
                    )}
                    {media.description && (
                        <div className="flex flex-col items-start gap-1.5 w-full">
                            <p
                                ref={descriptionRef}
                                className={`text-[#d1d5db] text-[13px] leading-[20px] drop-shadow-[0_1px_2px_rgba(0,0,0,0.8)] ${
                                    descriptionExpanded ? '' : 'line-clamp-5'
                                }`}
                            >
                                {media.description}
                            </p>
                            {(descriptionOverflowing || descriptionExpanded) && (
                                <button
                                    type="button"
                                    onClick={() => setDescriptionExpanded((prev) => !prev)}
                                    className="inline-flex items-center gap-1 text-[12px] font-semibold text-[#f5c518] hover:text-[#ffd54f] cursor-pointer transition-colors"
                                >
                                    <span>{descriptionExpanded ? 'Daha az göster' : 'Devamını oku'}</span>
                                    {descriptionExpanded ? (
                                        <ChevronUp className="size-3.5" />
                                    ) : (
                                        <ChevronDown className="size-3.5" />
                                    )}
                                </button>
                            )}
                        </div>
                    )}
                    <div className="flex flex-wrap gap-[12px] items-center pt-1">
                        <button
                            onClick={() => setTrailerOpen(true)}
                            className="bg-[#ffffff29] hover:bg-[#ffffff3d] px-[16px] py-[11px] rounded-[14px] font-medium text-[#f9f8ff] text-[13px] cursor-pointer transition-colors"
                        >
                            Fragmanı İzle
                        </button>
                        <button
                            onClick={handleToggleFav}
                            className={`px-[16px] py-[11px] rounded-[14px] font-medium text-[13px] cursor-pointer transition-colors ${media.is_favorited
                                ? 'bg-[#f5c518]/25 text-[#f5c518] border border-[#f5c518]/50'
                                : 'bg-[#ffffff29] hover:bg-[#ffffff3d] text-[#f9f8ff]'
                                }`}
                        >
                            {media.is_favorited ? 'Favorilerde ✓' : 'Favorilere Ekle'}
                        </button>
                        {(() => {
                            const likesCount = Number(media.likes_count || 0);
                            const likeLabel = likesCount > 0
                                ? (media.is_liked ? `Beğenildi (${likesCount})` : `Beğen (${likesCount})`)
                                : 'Beğen';

                            return (
                                <button
                                    type="button"
                                    onClick={handleToggleLike}
                                    disabled={liking}
                                    aria-pressed={Boolean(media.is_liked)}
                                    className={`inline-flex items-center gap-1.5 px-[16px] py-[11px] rounded-[14px] font-medium text-[13px] cursor-pointer transition-colors disabled:opacity-60 ${media.is_liked
                                        ? 'bg-[#f5c518]/25 text-[#f5c518] border border-[#f5c518]/50'
                                        : 'bg-[#ffffff29] hover:bg-[#ffffff3d] text-[#f9f8ff]'
                                        }`}
                                >
                                    <ThumbsUp className={`size-4 ${media.is_liked ? 'fill-current' : ''}`} />
                                    <span>{likeLabel}</span>
                                </button>
                            );
                        })()}
                        <button
                            type="button"
                            onClick={handleOpenListPicker}
                            className={`inline-flex items-center gap-1.5 px-[16px] py-[11px] rounded-[14px] font-medium text-[13px] cursor-pointer transition-colors ${userListCount > 0
                                ? 'bg-[#f5c518]/25 text-[#f5c518] border border-[#f5c518]/50'
                                : 'bg-[#ffffff29] hover:bg-[#ffffff3d] text-[#f9f8ff]'
                                }`}
                        >
                            <ListPlus className="size-4" />
                            <span>{userListCount > 0 ? `Listelerde (${userListCount})` : 'Listeye Ekle'}</span>
                        </button>
                    </div>
                </div>
            </div>

            {/* IMDb Cast Section (Single-Row Carousel + Internal Actor Profile Link) */}
            {castList.length > 0 && (
                <div className="flex flex-col gap-[12px] w-full">
                    <div className="flex items-center justify-between gap-2">
                        <h2 className="font-semibold text-[#f9f8ff] text-[16px]">
                            Oyuncu Kadrosu
                        </h2>
                        <div className="flex items-center gap-2">
                            <span className="text-[12px] text-[#959ca3] mr-1">{castList.length} oyuncu</span>
                            <button
                                type="button"
                                onClick={() => scrollCast(-1)}
                                className="bg-[#1f2830] hover:bg-[#263038] flex items-center justify-center rounded-[10px] size-[32px] cursor-pointer transition-colors"
                            >
                                <ChevronLeft className="size-4 text-[#f9f8ff]" />
                            </button>
                            <button
                                type="button"
                                onClick={() => scrollCast(1)}
                                className="bg-[#1f2830] hover:bg-[#263038] flex items-center justify-center rounded-[10px] size-[32px] cursor-pointer transition-colors"
                            >
                                <ChevronRight className="size-4 text-[#f9f8ff]" />
                            </button>
                        </div>
                    </div>
                    <div
                        ref={castScrollRef}
                        className="flex gap-[12px] overflow-x-auto scroll-smooth pb-1 no-scrollbar"
                    >
                        {castList.map((actor, idx) => {
                            const initials = (actor.name || '?')
                                .split(' ')
                                .map((w) => w[0])
                                .slice(0, 2)
                                .join('')
                                .toUpperCase();

                            return (
                                <Link
                                    key={idx}
                                    to={`/actor/${encodeURIComponent(actor.name)}`}
                                    state={{ actor }}
                                    className="group bg-[#161e24] hover:bg-[#1a242b] border border-[#2a343c]/50 hover:border-[#f5c518]/40 px-[12px] py-[10px] rounded-[14px] flex items-center gap-[10px] w-[220px] shrink-0 transition-colors"
                                >
                                    {actor.photo ? (
                                        <img
                                            src={actor.photo}
                                            alt={actor.name}
                                            className="size-[42px] rounded-full object-cover border border-[#2a343c] shrink-0"
                                        />
                                    ) : (
                                        <div className="size-[42px] rounded-full bg-[#263038] border border-[#2a343c] flex items-center justify-center text-[12px] font-bold text-[#f5c518] shrink-0">
                                            {initials}
                                        </div>
                                    )}
                                    <div className="min-w-0 flex flex-col gap-[2px]">
                                        <p className="font-semibold text-[#f9f8ff] text-[13px] truncate group-hover:text-[#f5c518] transition-colors">
                                            {actor.name}
                                        </p>
                                        <p className="text-[#959ca3] text-[11px] truncate">{actor.character}</p>
                                    </div>
                                </Link>
                            );
                        })}
                    </div>
                </div>
            )}

            {/* Season Selector Bar (Series Only) */}
            {isSeries && seasons.length > 0 && (
                <div className="flex flex-wrap gap-2.5 sm:gap-[10px] items-center justify-between w-full">
                    <div className="flex gap-2 sm:gap-[10px] items-center overflow-x-auto no-scrollbar max-w-full">
                        {seasons.map((season) => {
                            const s = season.season;
                            const active = selectedSeason === s;
                            return (
                                <button
                                    key={s}
                                    onClick={() => {
                                        setSelectedSeason(s);
                                        setSelectedSource('all');
                                    }}
                                    className={`px-3.5 py-1.5 sm:px-[20px] sm:py-[8px] rounded-[20px] text-[12px] sm:text-[13px] whitespace-nowrap shrink-0 cursor-pointer transition-colors ${active
                                        ? 'bg-[#f9f8ff] text-[#0e1518] font-semibold'
                                        : 'bg-[#1f2830] text-[#f9f8ff] font-medium hover:bg-[#263038]'
                                        }`}
                                >
                                    Sezon {s}
                                </button>
                            );
                        })}
                    </div>
                    {user && packageTrackIds.length > 0 && (() => {
                        const activeSourceParam = effectiveSource !== 'all' && activeSourceObj
                            ? (effectiveSource === '__other__' ? '__other__' : activeSourceObj.label)
                            : '';
                        const seasonInList = isSeasonInList(media.id, selectedSeason, activeSourceParam);
                        return (
                        <div className="flex items-center gap-2">
                            <button
                                type="button"
                                onClick={() => toggleSeason(media.id, selectedSeason, activeSourceParam)}
                                title={seasonInList ? 'İndirme listesinden çıkar' : 'Sezonu indirme listesine ekle'}
                                className={`px-3.5 py-1.5 sm:px-4 sm:py-2 rounded-[20px] text-[12px] sm:text-[13px] font-medium whitespace-nowrap inline-flex items-center gap-1.5 transition cursor-pointer ${seasonInList
                                        ? 'bg-[#22c55e]/20 hover:bg-[#22c55e]/30 text-[#22c55e] border border-[#22c55e]/40'
                                        : 'bg-[#f5c518]/15 text-[#f5c518] border border-[#f5c518]/30 hover:bg-[#f5c518]/25'
                                    }`}
                            >
                                {seasonInList ? (
                                    <>
                                        <Check className="size-3.5" />
                                        {activeSourceObj ? `${activeSourceObj.label} Sezon Listede` : 'Sezon Listede'}
                                    </>
                                ) : (
                                    <>
                                        <ListPlus className="size-3.5" />
                                        {activeSourceObj ? `${activeSourceObj.label} Sezonunu Listeye Ekle` : 'Sezonu İndirme Listesine Ekle'}
                                    </>
                                )}
                            </button>
                            <a
                                href={`/api/media/${media.id}/seasons/${selectedSeason}/zip${activeSourceParam ? `?audio_source=${encodeURIComponent(activeSourceParam)}` : ''}`}
                                onClick={(e) => {
                                    e.preventDefault();
                                    handleSeasonZipDownload();
                                }}
                                aria-disabled={downloadingSeasonZip}
                                className={`bg-[#1f2830] px-3.5 py-1.5 sm:px-4 sm:py-2 rounded-[20px] text-[12px] sm:text-[13px] font-medium text-[#f9f8ff] whitespace-nowrap inline-flex items-center ${downloadingSeasonZip ? 'opacity-60 pointer-events-none' : 'cursor-pointer hover:bg-[#2a343c]'}`}
                            >
                                {activeSourceObj ? `${activeSourceObj.label} Sezon ZIP İndir` : 'Sezon ZIP İndir'}
                            </a>
                        </div>
                        );
                    })()}
                </div>
            )}

            {/* Source Selector Bar (Series with multiple dubbing sources) */}
            {isSeries && availableSources.length > 1 && (
                <div className="flex items-center gap-2 overflow-x-auto no-scrollbar w-full">
                    <button
                        type="button"
                        onClick={() => setSelectedSource('all')}
                        className={`px-3 py-1.5 rounded-[16px] text-[12px] whitespace-nowrap shrink-0 cursor-pointer transition-colors inline-flex items-center gap-1.5 ${effectiveSource === 'all'
                            ? 'bg-[#f5c518] text-[#0e1518] font-bold'
                            : 'bg-[#161e24] border border-[#2a343c]/60 text-[#d5dbe0] hover:bg-[#1f2830]'
                            }`}
                    >
                        <span>Tümü</span>
                        <span className={`text-[10.5px] px-1.5 py-0.5 rounded-full ${effectiveSource === 'all' ? 'bg-[#0e1518]/15 text-[#0e1518]' : 'bg-[#263038] text-[#959ca3]'}`}>
                            {seasonTracks.length}
                        </span>
                    </button>
                    {availableSources.map((src) => {
                        const active = effectiveSource === src.key;
                        return (
                            <button
                                key={src.key}
                                type="button"
                                onClick={() => setSelectedSource(src.key)}
                                className={`px-3 py-1.5 rounded-[16px] text-[12px] whitespace-nowrap shrink-0 cursor-pointer transition-colors inline-flex items-center gap-1.5 ${active
                                    ? 'bg-[#f5c518] text-[#0e1518] font-bold'
                                    : 'bg-[#161e24] border border-[#2a343c]/60 text-[#d5dbe0] hover:bg-[#1f2830]'
                                    }`}
                            >
                                {src.ref?.image_url && (
                                    src.ref.bg_color ? (
                                        <span
                                            style={{ backgroundColor: src.ref.bg_color }}
                                            className="inline-flex items-center px-1 py-0.5 rounded-[4px] shrink-0"
                                        >
                                            <img
                                                src={src.ref.image_url}
                                                alt={src.label}
                                                className="h-3 w-auto max-w-[40px] object-contain"
                                            />
                                        </span>
                                    ) : (
                                        <img
                                            src={src.ref.image_url}
                                            alt={src.label}
                                            className="h-3.5 w-auto max-w-[40px] object-contain shrink-0"
                                        />
                                    )
                                )}
                                <span>{src.label}</span>
                                <span className={`text-[10.5px] px-1.5 py-0.5 rounded-full ${active ? 'bg-[#0e1518]/15 text-[#0e1518]' : 'bg-[#263038] text-[#959ca3]'}`}>
                                    {src.count}
                                </span>
                            </button>
                        );
                    })}
                </div>
            )}

            {/* Detail Columns */}
            <div className="flex flex-col lg:flex-row gap-[20px] items-start w-full">
                {/* Left Column: Audio Tracks or Episodes */}
                <div className="bg-[#161e24] border border-[#2a343c]/50 flex-1 w-full p-3 sm:p-[20px] rounded-[18px]">
                    <div className="flex flex-col gap-[12px] max-h-[760px] overflow-y-auto pr-1">

                        {episodeGroups.map((group) => {
                            const isGroupedEpisode = isSeries && group.tracks.length > 1;
                            const renderTrackRow = (track, { hideEpisodeBadge = false, nested = false } = {}) => {
                                const isAnalyzing = track.probe_status === 'pending' || track.probe_status === 'scanning';
                                const analyzeProgress = Math.max(0, Math.min(100, Number(track.probe_progress ?? 0)));

                                return (
                                    <div
                                        key={track.id}
                                        className={`${nested ? 'bg-[#161e24]/85 border border-[#2a343c]/50 hover:bg-[#1a242b]' : 'bg-[#1f2830] hover:bg-[#242e38]'} flex flex-col gap-2.5 px-3 sm:px-[14px] py-3 sm:py-[10px] rounded-[12px] w-full transition-colors`}
                                    >
                                        <div className="flex flex-col sm:flex-row gap-3 items-stretch sm:items-center w-full">
                                            <div className="flex items-start sm:items-center gap-3 flex-1 min-w-0">
                                                {!hideEpisodeBadge && isSeries && track.episode_code && (
                                                    <div className="bg-[#263038] px-[10px] py-[5px] rounded-[8px] shrink-0 mt-0.5 sm:mt-0">
                                                        <span className="font-bold text-[#f5c518] text-[11px]">
                                                            {track.episode_code}
                                                        </span>
                                                    </div>
                                                )}
                                            <div className="flex-1 min-w-0 flex flex-col gap-[4px]">
                                                <p className="font-semibold text-[#f9f8ff] text-[13px] truncate flex items-center gap-1.5">
                                                    {track.audio_source_ref?.image_url && (
                                                        track.audio_source_ref.bg_color ? (
                                                            <span
                                                                style={{ backgroundColor: track.audio_source_ref.bg_color }}
                                                                className="inline-flex items-center px-1.5 py-0.5 rounded-[6px] shrink-0"
                                                            >
                                                                <img
                                                                    src={track.audio_source_ref.image_url}
                                                                    alt={track.audio_source || ''}
                                                                    className="h-3.5 w-auto max-w-[48px] object-contain"
                                                                />
                                                            </span>
                                                        ) : (
                                                            <img
                                                                src={track.audio_source_ref.image_url}
                                                                alt={track.audio_source || ''}
                                                                className="h-4 w-auto max-w-[48px] object-contain shrink-0"
                                                            />
                                                        )
                                                    )}
                                                    <span className="truncate">
                                                        {isAnalyzing
                                                            ? (track.file_name || track.title || 'Ses Dosyası')
                                                            : `${!track.audio_source_ref?.image_url && track.audio_source ? `${track.audio_source} - ` : ''}${track.codec || track.title}`}
                                                    </span>
                                                    {track.audio_edition_ref?.image_url ? (
                                                        <img
                                                            src={track.audio_edition_ref.image_url}
                                                            alt={track.edition || ''}
                                                            className="h-4 w-auto max-w-[56px] object-contain shrink-0"
                                                        />
                                                    ) : track.edition ? (
                                                        <span className="px-1.5 py-0.5 rounded bg-[#a855f7]/15 text-[#c084fc] text-[10px] font-semibold shrink-0">
                                                            {track.edition}
                                                        </span>
                                                    ) : null}
                                                    {(() => {
                                                        const countdownText = track.is_download_delayed ? formatDelayCountdown(track.download_available_at) : null;
                                                        if (!countdownText) return null;
                                                        return (
                                                            <span
                                                                title={`İndirmeye açılma tarihi: ${new Date(track.download_available_at).toLocaleString('tr-TR')}`}
                                                                className="inline-flex items-center gap-1 px-2 py-0.5 rounded-full bg-[#f5c518]/15 border border-[#f5c518]/30 text-[#f5c518] text-[10px] font-semibold tabular-nums shrink-0"
                                                            >
                                                                <Clock className="size-3" />
                                                                {countdownText}
                                                            </span>
                                                        );
                                                    })()}
                                                </p>
                                                {isAnalyzing ? (
                                                    <div className="flex items-center gap-2.5 mt-0.5 max-w-md">
                                                        <div className="flex-1 bg-[#263038] h-[6px] rounded-[3px] overflow-hidden">
                                                            <div
                                                                className="bg-[#f5c518] h-full rounded-[3px] transition-all duration-300"
                                                                style={{ width: `${analyzeProgress}%` }}
                                                            />
                                                        </div>
                                                        <span className="text-[11px] font-semibold text-[#f5c518] tabular-nums shrink-0">
                                                            %{analyzeProgress}
                                                        </span>
                                                        {track.probe_stage && (
                                                            <span className="text-[11px] text-[#959ca3] truncate hidden sm:inline">
                                                                {track.probe_stage}
                                                            </span>
                                                        )}
                                                    </div>
                                                ) : (
                                                    <p className="text-[#959ca3] text-[11px] flex flex-wrap items-center gap-x-1.5 gap-y-0.5 leading-relaxed">
                                                        {track.source_release && (
                                                            <span className="text-[#f5c518] font-medium">
                                                                {track.source_release}
                                                            </span>
                                                        )}
                                                        {[
                                                            track.codec ? (
                                                                <span>
                                                                    Codec: <strong style={{ fontWeight: 900 }} className="text-[#f9f8ff]">{track.codec}</strong>
                                                                </span>
                                                            ) : null,
                                                            track.bitrate ? (
                                                                <span>
                                                                    Bitrate: <strong style={{ fontWeight: 900 }} className="text-[#f9f8ff]">{track.bitrate}</strong>
                                                                </span>
                                                            ) : null,
                                                            track.fps ? (
                                                                <span className="inline-flex items-center gap-1">
                                                                    {track.fps_profile_ref?.image_url && (
                                                                        <img
                                                                            src={track.fps_profile_ref.image_url}
                                                                            alt={track.fps}
                                                                            className="h-3.5 w-auto max-w-[36px] object-contain shrink-0"
                                                                        />
                                                                    )}
                                                                    <span>
                                                                        Fps: <strong style={{ fontWeight: 900 }} className="text-[#f9f8ff]">{track.fps}</strong>
                                                                    </span>
                                                                </span>
                                                            ) : null,
                                                            track.channels ? (
                                                                <span>
                                                                    Kanal: <strong style={{ fontWeight: 900 }} className="text-[#f9f8ff]">{track.channels}</strong>
                                                                </span>
                                                            ) : null,
                                                            (track.duration_text || track.duration_minutes) ? (
                                                                <span>
                                                                    Süre: <strong style={{ fontWeight: 900 }} className="text-[#f9f8ff]">{track.duration_text || `${track.duration_minutes} dk`}</strong>
                                                                </span>
                                                            ) : null,
                                                            track.file_size_text ? (
                                                                <span>
                                                                    Boyut: <strong style={{ fontWeight: 900 }} className="text-[#f9f8ff]">{track.file_size_text}</strong>
                                                                </span>
                                                            ) : null,
                                                            track.rip_group ? (
                                                                <span>
                                                                    Uyumlu Sürüm: <strong style={{ fontWeight: 900 }} className="text-[#f9f8ff]">{track.rip_group}</strong>
                                                                </span>
                                                            ) : null,
                                                        ]
                                                            .filter(Boolean)
                                                            .map((item, idx) => (
                                                                <React.Fragment key={idx}>
                                                                    {(idx > 0 || track.source_release) && (
                                                                        <span className="text-[#4b5563]">•</span>
                                                                    )}
                                                                    <span>{item}</span>
                                                                </React.Fragment>
                                                            ))}
                                                        {isSeries && track.imdb_rating && (
                                                            <>
                                                                <span className="text-[#4b5563]">•</span>
                                                                <span className="text-[#f5c518] font-semibold">
                                                                    IMDb ★ {Number(track.imdb_rating).toFixed(1)}
                                                                </span>
                                                            </>
                                                        )}
                                                    </p>
                                                )}
                                            </div>
                                        </div>
                                        {isAnalyzing ? null : track.is_renaming ? (
                                            <div className="flex items-center justify-end gap-2 shrink-0 pt-2 sm:pt-0 border-t sm:border-t-0 border-[#2a343c]/50">
                                                <span className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-[10px] bg-[#38bdf8]/15 border border-[#38bdf8]/30 text-[#38bdf8] text-[11px] font-semibold whitespace-nowrap">
                                                    <Loader2 className="size-3 animate-spin" />
                                                    Dosya güncelleniyor...
                                                </span>
                                            </div>
                                        ) : track.can_download === false ? (
                                            <div className="flex flex-col items-stretch sm:items-end gap-1.5 shrink-0 pt-2 sm:pt-0 border-t sm:border-t-0 border-[#2a343c]/50">
                                                <div className="flex items-center justify-end gap-2">
                                                    <button
                                                        type="button"
                                                        disabled
                                                        className="bg-[#2a343c]/60 px-[12px] py-[6px] rounded-[10px] font-medium text-[#6c757d] text-[11px] cursor-not-allowed opacity-70"
                                                    >
                                                        Format Dönüştür
                                                    </button>
                                                    <button
                                                        type="button"
                                                        disabled
                                                        className="bg-[#2a343c]/60 px-[14px] py-[6px] rounded-[10px] font-bold text-[#6c757d] text-[11px] cursor-not-allowed opacity-70"
                                                    >
                                                        İndir
                                                    </button>
                                                </div>
                                                <Link
                                                    to="/vip"
                                                    className="text-[10px] text-[#f5c518]/90 hover:text-[#f5c518] whitespace-nowrap text-right"
                                                >
                                                    {track.download_block_reason === 'download_delay'
                                                        ? 'Geciktirme aktif • Beklemeden indirmek için VIP alın'
                                                        : 'Lütfen VIP üyelik alınız'}
                                                </Link>
                                            </div>
                                        ) : (
                                            <div className="flex flex-wrap items-center justify-between sm:justify-end gap-2 shrink-0 pt-2 sm:pt-0 border-t sm:border-t-0 border-[#2a343c]/50">
                                                <div className="flex items-center gap-2 ml-auto sm:ml-0">
                                                    {user && (
                                                        <button
                                                            type="button"
                                                            onClick={() => toggleTrack(track.id)}
                                                            title={isTrackInList(track.id) ? 'İndirme listesinden çıkar' : 'İndirme listesine ekle'}
                                                            className={`px-[10px] py-[6px] rounded-[10px] font-medium text-[11px] shrink-0 transition-colors inline-flex items-center gap-1 cursor-pointer ${isTrackInList(track.id)
                                                                    ? 'bg-[#22c55e]/20 hover:bg-[#22c55e]/30 text-[#22c55e] border border-[#22c55e]/30'
                                                                    : 'bg-[#2a343c] hover:bg-[#35424c] text-[#f9f8ff]'
                                                                }`}
                                                        >
                                                            {isTrackInList(track.id) ? (
                                                                <>
                                                                    <Check className="size-3" />
                                                                    Listede
                                                                </>
                                                            ) : (
                                                                <>
                                                                    <ListPlus className="size-3" />
                                                                    Listeye Ekle
                                                                </>
                                                            )}
                                                        </button>
                                                    )}
                                                    {user && torrentEnabled && media.imdb_id && (
                                                        <button
                                                            type="button"
                                                            onClick={() => setTorrentSearchTrack(track)}
                                                            className="bg-[#2a343c] hover:bg-[#35424c] px-[12px] py-[6px] rounded-[10px] font-medium text-[#f5c518] text-[11px] cursor-pointer shrink-0 transition-colors"
                                                        >
                                                            Torrent Bul
                                                        </button>
                                                    )}
                                                    <button
                                                        onClick={() => handleConvertTrack(track)}
                                                        className="bg-[#2a343c] hover:bg-[#35424c] px-[12px] py-[6px] rounded-[10px] font-medium text-[#f9f8ff] text-[11px] cursor-pointer shrink-0 transition-colors"
                                                    >
                                                        Format Dönüştür
                                                    </button>
                                                    <a
                                                        href={user ? `/api/tracks/${track.id}/stream` : '/login'}
                                                        download={user ? track.file_name || undefined : undefined}
                                                        onClick={(e) => {
                                                            if (!user) {
                                                                return;
                                                            }
                                                            e.preventDefault();
                                                            handleTrackDownload(track);
                                                        }}
                                                        className="bg-[#f5c518] hover:brightness-105 px-[14px] py-[6px] rounded-[10px] font-bold text-[#0e1518] text-[11px] shrink-0 transition-all inline-flex items-center justify-center"
                                                    >
                                                        İndir
                                                    </a>
                                                </div>
                                            </div>
                                        )}
                                    </div>
                                    {Array.isArray(track.subtitles) && track.subtitles.length > 0 && (
                                        <div className="border-t border-[#2a343c]/60 pt-2 flex flex-col gap-1.5">
                                            {track.subtitles.map((sub) => (
                                                <div
                                                    key={sub.id}
                                                    className="flex items-center justify-between gap-2 bg-[#161e24]/70 border border-[#2a343c]/50 px-2.5 py-1.5 rounded-[8px]"
                                                >
                                                    <div className="min-w-0 flex items-center gap-2 flex-1">
                                                        <Subtitles className="size-3.5 text-[#38bdf8] shrink-0" />
                                                        <span className="text-[11.5px] font-mono text-[#d5dbe0] truncate" title={sub.file_name}>
                                                            {sub.file_name}
                                                        </span>
                                                        {sub.is_forced && (
                                                            <span className="px-1.5 py-0.5 rounded bg-[#f5c518]/15 text-[#f5c518] text-[9.5px] font-bold shrink-0">
                                                                Forced
                                                            </span>
                                                        )}
                                                        {sub.file_size_text && (
                                                            <span className="text-[10.5px] text-[#959ca3] shrink-0 hidden sm:inline">
                                                                {sub.file_size_text}
                                                            </span>
                                                        )}
                                                    </div>
                                                    {track.can_download === false || track.is_renaming ? (
                                                        <button
                                                            type="button"
                                                            disabled
                                                            className="bg-[#2a343c]/60 px-2.5 py-1 rounded-[8px] font-semibold text-[#6c757d] text-[10.5px] cursor-not-allowed opacity-70 shrink-0"
                                                        >
                                                            {track.is_renaming ? 'Güncelleniyor...' : 'Altyazı İndir'}
                                                        </button>
                                                    ) : (
                                                        <div className="flex items-center gap-1.5 shrink-0">
                                                            <button
                                                                type="button"
                                                                onClick={() => handleConvertSubtitle(sub, track)}
                                                                className="bg-[#2a343c] hover:bg-[#f5c518] text-[#f9f8ff] hover:text-[#0e1518] px-2.5 py-1 rounded-[8px] font-semibold text-[10.5px] transition-colors shrink-0"
                                                            >
                                                                Dönüştür
                                                            </button>
                                                            <a
                                                                href={user ? `/api/subtitles/${sub.id}/stream` : '/login'}
                                                                download={user ? sub.file_name || undefined : undefined}
                                                                className="bg-[#2a343c] hover:bg-[#38bdf8] text-[#f9f8ff] hover:text-[#0e1518] px-2.5 py-1 rounded-[8px] font-semibold text-[10.5px] transition-colors shrink-0"
                                                            >
                                                                Altyazı İndir
                                                            </a>
                                                        </div>
                                                    )}
                                                </div>
                                            ))}
                                        </div>
                                    )}
                                    {track.note && String(track.note).trim() !== '' && (
                                        <div className="bg-[#f5c518]/10 border border-[#f5c518]/25 rounded-[8px] px-2.5 py-1.5 flex items-start gap-2">
                                            <StickyNote className="size-3.5 text-[#f5c518] shrink-0 mt-0.5" />
                                            <p className="text-[11.5px] text-[#e5e7eb] leading-relaxed whitespace-pre-line">
                                                {track.note}
                                            </p>
                                        </div>
                                    )}
                                </div>
                                );
                            };

                            if (!isGroupedEpisode) {
                                return renderTrackRow(group.tracks[0]);
                            }

                            return (
                                <div
                                    key={group.key}
                                    className="bg-[#1f2830] border border-[#2a343c]/60 rounded-[14px] p-2.5 sm:p-3 flex flex-col gap-2"
                                >
                                    <div className="flex items-center justify-between gap-2 px-1">
                                        <div className="flex items-center gap-2">
                                            {group.episodeCode && (
                                                <span className="bg-[#263038] px-[10px] py-[4px] rounded-[8px] font-bold text-[#f5c518] text-[11px]">
                                                    {group.episodeCode}
                                                </span>
                                            )}
                                            <span className="text-[11.5px] font-medium text-[#959ca3]">
                                                {group.tracks.length} farklı ses kaynağı
                                            </span>
                                        </div>
                                    </div>
                                    <div className="flex flex-col gap-2">
                                        {group.tracks.map((track) => renderTrackRow(track, { hideEpisodeBadge: true, nested: true }))}
                                    </div>
                                </div>
                            );
                        })}
                    </div>
                </div>

                {/* Right Column: IMDb & Technical Specs (Figma 26:222 & 26:541) */}
                <div className="w-full lg:w-[410px] shrink-0 flex flex-col gap-[16px]">
                    <div className="bg-[#161e24] border border-[#2a343c]/50 w-full flex flex-col gap-[10px] p-[20px] rounded-[18px]">
                    <h3 className="font-semibold text-[#f9f8ff] text-[16px]">
                        {isSeries ? 'IMDb Künyesi & Sezon Paketi' : 'IMDb Künyesi & Teknik Bilgi'}
                    </h3>
                    {(isSeries
                        ? [
                            ['Yaratıcılar (IMDb)', media.director_or_creators],
                            ['Başrol Seslendirme', leadVoiceCast],
                            [
                                'IMDb Dizi Puanı',
                                Number(media.imdb_rating) > 0
                                    ? `★ ${Number(media.imdb_rating).toFixed(1)} / 10${media.release_year ? ` (${media.release_year})` : ''}`
                                    : '',
                            ],
                            [
                                'Toplam Boyut',
                                totalSeriesSizeText
                                    ? `${totalSeriesSizeText}${tracks.length ? ` (${tracks.length} Bölüm)` : ''}`
                                    : '',
                            ],
                            ['Uyumlu Sürümler', media.compatible_releases],
                        ]
                        : [
                            ['Yönetmen (IMDb)', media.director_or_creators],
                            ['Senaryo', media.writers || media.dubbing_studio],
                            [
                                'IMDb Puanı / Süre',
                                [
                                    Number(media.imdb_rating) > 0 ? `★ ${Number(media.imdb_rating).toFixed(1)} / 10` : '',
                                    media.runtime_minutes ? `${media.runtime_minutes} dk` : '',
                                ].filter(Boolean).join(' • '),
                            ],
                            ['Uyumlu Sürümler', media.compatible_releases],
                        ]
                    )
                        .filter(([, val]) => val !== null && val !== undefined && String(val).trim() !== '')
                        .map(([label, val]) => (
                            <div
                                key={label}
                                className="bg-[#1f2830] flex items-center justify-between gap-3 px-[12px] py-[9px] rounded-[10px] text-[12px]"
                            >
                                <span className="text-[#959ca3] shrink-0">{label}</span>
                                <span className="font-semibold text-[#f9f8ff] text-right truncate">{val}</span>
                            </div>
                        ))}
                    </div>
                    {media.note && String(media.note).trim() !== '' && (
                        <div className="bg-[#161e24] border border-[#f5c518]/30 w-full flex items-start gap-3 p-[18px] rounded-[18px]">
                            <StickyNote className="size-4 text-[#f5c518] shrink-0 mt-0.5" />
                            <div className="min-w-0 flex-1 flex flex-col gap-1">
                                <span className="text-[11px] font-bold uppercase tracking-wider text-[#f5c518]">
                                    Yönetici Notu
                                </span>
                                <p className="text-[13px] text-[#e5e7eb] leading-relaxed whitespace-pre-line">
                                    {media.note}
                                </p>
                            </div>
                        </div>
                    )}
                </div>
            </div>

            {/* Comments */}
            <CommentsSection mediaId={media.id} />

            {/* Similar Audio Packs */}
            {similar.length > 0 && (
                <div className="flex flex-col gap-[16px] pt-2">
                    <h3 className="font-semibold text-[#f9f8ff] text-[16px]">Benzer Türkçe Ses Dosyaları</h3>
                    <div className="grid grid-cols-2 sm:grid-cols-3 md:grid-cols-4 lg:grid-cols-5 xl:grid-cols-6 2xl:grid-cols-8 gap-[20px] w-full">
                        {similar.map((item) => (
                            <AudioPackCard key={item.id} item={item} />
                        ))}
                    </div>
                </div>
            )}
            {trailerOpen && (
                <TrailerModal media={media} onClose={() => setTrailerOpen(false)} />
            )}
            {posterState && (
                <div
                    role="dialog"
                    aria-modal="true"
                    aria-label={`${media.title} posteri`}
                    onClick={closePoster}
                    className={`fixed inset-0 z-50 flex items-center justify-center p-6 sm:p-10 bg-black/85 backdrop-blur-sm cursor-zoom-out transition-opacity duration-250 ${posterState.open ? 'opacity-100' : 'opacity-0'
                        }`}
                >
                    <button
                        type="button"
                        onClick={(e) => {
                            e.stopPropagation();
                            closePoster();
                        }}
                        aria-label="Kapat"
                        className="fixed top-5 right-5 z-10 size-10 rounded-full bg-[#161e24]/90 hover:bg-[#263038] border border-[#2a343c] text-[#f9f8ff] flex items-center justify-center cursor-pointer transition-colors"
                    >
                        <X className="size-5" />
                    </button>
                    <img
                        ref={modalPosterRef}
                        src={media.poster_url || media.backdrop_url}
                        alt={media.title}
                        onClick={(e) => e.stopPropagation()}
                        style={{
                            transform: posterState.transform || 'scale(1)',
                            opacity: posterState.transform ? 1 : 0,
                            transition: posterState.animate
                                ? 'transform 280ms cubic-bezier(0.22, 1, 0.36, 1)'
                                : 'none',
                        }}
                        className="h-[min(88vh,135vw)] aspect-[2/3] bg-[#161e24] object-cover rounded-[18px] border border-[#ffffff30] shadow-2xl cursor-default will-change-transform"
                    />
                </div>
            )}
            <MediaListPickerModal
                open={listModalOpen}
                onClose={() => setListModalOpen(false)}
                media={media}
                onSaved={(count) => setUserListCount(count)}
            />
            <TorrentSearchModal
                track={torrentSearchTrack}
                media={media}
                onClose={() => setTorrentSearchTrack(null)}
            />

            {/* Content / Track Report Modal */}
            {reportOpen && (
                <div
                    className="fixed inset-0 z-50 flex items-center justify-center bg-black/75 backdrop-blur-sm p-4"
                    onClick={() => !reportSubmitting && setReportOpen(false)}
                >
                    <form
                        onSubmit={handleSubmitReport}
                        onClick={(e) => e.stopPropagation()}
                        className="w-full max-w-[480px] bg-[#161e24] border border-[#2a343c] rounded-[20px] p-6 shadow-2xl flex flex-col gap-4"
                    >
                        <div className="flex items-start justify-between gap-3">
                            <div>
                                <h3 className="text-[17px] font-bold text-[#f9f8ff] flex items-center gap-2">
                                    <Flag className="size-4 text-[#f5c518]" />
                                    Sorun Bildir
                                </h3>
                                <p className="text-[12.5px] text-[#959ca3] mt-1">
                                    <span className="text-[#f9f8ff] font-medium">{media.title}</span> için içerik genelinde veya belirli bir ses dosyası özelinde destek kaydı açın.
                                </p>
                            </div>
                            <button
                                type="button"
                                disabled={reportSubmitting}
                                onClick={() => setReportOpen(false)}
                                className="w-8 h-8 rounded-[10px] bg-[#0e1518] border border-[#2a343c] text-[#959ca3] hover:text-[#f9f8ff] flex items-center justify-center cursor-pointer disabled:opacity-50"
                                aria-label="Kapat"
                            >
                                <X className="size-4" />
                            </button>
                        </div>

                        <div className="flex flex-col gap-1.5">
                            <label className="text-[12px] font-semibold text-[#d1d5db]">
                                Sorun Kapsamı / Ses Dosyası
                            </label>
                            <select
                                value={reportTrackId}
                                onChange={(e) => setReportTrackId(e.target.value)}
                                className="w-full max-w-full truncate bg-[#0e1518] border border-[#2a343c] focus:border-[#f5c518] rounded-[11px] px-3 py-2.5 text-[13px] text-[#f9f8ff] outline-none"
                            >
                                <option value="">İçerik Geneli ({media.title})</option>
                                {reportableTracks.map((t) => {
                                    const fpsLabel = t.fps
                                        ? (/fps/i.test(String(t.fps)) ? String(t.fps) : `${t.fps} FPS`)
                                        : null;
                                    const rawLabel = [
                                        t.episode_code,
                                        t.codec,
                                        fpsLabel,
                                        t.file_name,
                                    ]
                                        .filter(Boolean)
                                        .join(' · ');
                                    const shortLabel =
                                        rawLabel.length > 52 ? `${rawLabel.slice(0, 49)}...` : rawLabel;
                                    return (
                                        <option key={t.id} value={String(t.id)} title={rawLabel}>
                                            {shortLabel}
                                        </option>
                                    );
                                })}
                            </select>
                            {reportTrackId && (() => {
                                const selected = reportableTracks.find((t) => String(t.id) === String(reportTrackId));
                                return selected?.file_name ? (
                                    <p className="text-[11px] text-[#959ca3] break-all leading-snug">
                                        {selected.file_name}
                                    </p>
                                ) : null;
                            })()}
                        </div>

                        {reportTrackId && (
                            <div className="flex flex-col gap-1.5">
                                <label className="text-[12px] font-semibold text-[#d1d5db]">
                                    Ses Sorunu Türü
                                </label>
                                <select
                                    value={reportIssue}
                                    onChange={(e) => setReportIssue(e.target.value)}
                                    className="w-full bg-[#0e1518] border border-[#2a343c] focus:border-[#f5c518] rounded-[11px] px-3 py-2.5 text-[13px] text-[#f9f8ff] outline-none"
                                >
                                    {Object.entries(TRACK_ISSUES)
                                        .filter(([key]) => key !== 'general')
                                        .map(([key, label]) => (
                                            <option key={key} value={key}>
                                                {label}
                                            </option>
                                        ))}
                                </select>
                            </div>
                        )}

                        <div className="flex flex-col gap-1.5">
                            <label className="text-[12px] font-semibold text-[#d1d5db]">
                                Başlık
                            </label>
                            <input
                                type="text"
                                value={reportTitle}
                                onChange={(e) => setReportTitle(e.target.value)}
                                placeholder={
                                    reportTrackId
                                        ? `${media.title} — Ses Sorunu`
                                        : `${media.title} — İçerik Sorunu`
                                }
                                maxLength={255}
                                className="w-full bg-[#0e1518] border border-[#2a343c] focus:border-[#f5c518] rounded-[11px] px-3 py-2.5 text-[13px] text-[#f9f8ff] placeholder-[#6b747d] outline-none"
                            />
                        </div>

                        <div className="flex flex-col gap-1.5">
                            <label className="text-[12px] font-semibold text-[#d1d5db]">
                                Açıklama <span className="text-[#f5c518]">*</span>
                            </label>
                            <textarea
                                required
                                minLength={5}
                                maxLength={3000}
                                rows={4}
                                value={reportDescription}
                                onChange={(e) => setReportDescription(e.target.value)}
                                placeholder="Yaşadığınız sorunu kısaca açıklayın..."
                                className="w-full bg-[#0e1518] border border-[#2a343c] focus:border-[#f5c518] rounded-[11px] px-3 py-2.5 text-[13px] text-[#f9f8ff] placeholder-[#6b747d] outline-none resize-y"
                            />
                        </div>

                        <div className="flex items-center justify-end gap-2.5 pt-1">
                            <button
                                type="button"
                                disabled={reportSubmitting}
                                onClick={() => setReportOpen(false)}
                                className="px-4 py-2.5 rounded-[11px] bg-[#1f2830] text-[#d0d6dc] hover:text-[#f9f8ff] text-[13px] font-semibold transition-colors cursor-pointer disabled:opacity-50"
                            >
                                Vazgeç
                            </button>
                            <button
                                type="submit"
                                disabled={reportSubmitting || reportDescription.trim().length < 5}
                                className="px-5 py-2.5 rounded-[11px] bg-[#f5c518] text-[#0e1518] hover:brightness-105 text-[13px] font-bold transition-all cursor-pointer disabled:opacity-50 disabled:cursor-not-allowed"
                            >
                                {reportSubmitting ? 'Gönderiliyor...' : 'Gönder'}
                            </button>
                        </div>
                    </form>
                </div>
            )}
        </div>
    );
}
