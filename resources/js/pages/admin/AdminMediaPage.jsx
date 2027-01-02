import React, { useEffect, useMemo, useRef, useState } from 'react';
import { useSearchParams } from 'react-router-dom';
import { usePageParam } from '../../hooks/usePageParam';
import { Plus, Pencil, Trash2, Layers, X, Minus, DownloadCloud, Loader2, Upload, RefreshCw, Search, ExternalLink, Subtitles, HardDrive, ArrowUpToLine, StickyNote, Film, AlertTriangle, Clock, ArrowRightLeft, SlidersHorizontal, RotateCcw } from 'lucide-react';
import AdminTrackConvertModal from '../../components/AdminTrackConvertModal';
import AdminTrackBulkConvertModal from '../../components/AdminTrackBulkConvertModal';
import VideoExtractorPanel from '../../components/VideoExtractorPanel';
import { collectFilesFromDataTransfer, isExtractableVideoFile } from '../../lib/video/fileCollector';
import AdminLayout from './AdminLayout';
import Pagination from '../../components/Pagination';
import { api } from '../../lib/api';
import { getAdminThumbnailUrl } from '../../lib/mediaThumb';
import { useApp } from '../../context/AppContext';
import { usePermission } from '../../hooks/usePermission';
import { useMediaCache } from '../../context/MediaCacheContext';
import { useTrackUpload } from '../../context/TrackUploadContext';
import { useEscapeKey } from '../../hooks/useEscapeKey';

const DEFAULT_ALLOWED_AUDIO_EXTENSIONS = [
    'ac3', 'eac3', 'ec3', 'dts', 'dtshd', 'thd', 'truehd',
    'mka', 'mkv', 'mp4', 'm4a', 'aac', 'flac', 'mp3',
    'wav', 'ogg', 'opus', 'mlp',
];

function formatDateTime(value) {
    if (!value) return null;
    const d = new Date(value);
    if (Number.isNaN(d.getTime())) return null;
    return d.toLocaleString('tr-TR', {
        day: '2-digit',
        month: '2-digit',
        year: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
    });
}

const DEFAULT_ALLOWED_SUBTITLE_EXTENSIONS = ['srt', 'ass', 'ssa', 'vtt'];

const SOURCE_RELEASE_OPTIONS = [
    'BluRay',
    'BluRay Remux',
    'WEB-DL',
    'WEBRip',
    'HDTV',
    'BDRip',
    'BRRip',
    'DVDRip',
    'DVD',
    'TVRip',
    'CAM',
    'TS',
    'HDCAM',
    'Line',
    'Diğer',
];

const EMPTY_TRACK_OPTIONS = {
    fps: '23.976 FPS',
    source_release: '',
    season_number: '',
    episode_number: '',
    delay_enabled: false,
    download_delay_days: 7,
};

const EMPTY_MEDIA_FILTERS = {
    type: 'all',
    status: 'all',
    has_tracks: 'all',
    probe_status: 'all',
    audio_codec: 'all',
    channels: 'all',
    audio_source: 'all',
    source_release: 'all',
    fps: 'all',
    audio_edition: 'all',
    sample_rate: 'all',
    has_subtitles: 'all',
    delay_status: 'all',
    gateway_server_id: 'all',
    bitrate: '',
    rip_group: '',
    audio_sub_source: '',
};

const DEFAULT_CHANNEL_OPTIONS = ['1.0', '2.0', '2.1', '3.0', '4.0', '5.0', '5.1', '6.1', '7.1'];
const DEFAULT_SAMPLE_RATE_OPTIONS = ['44.1 kHz', '48 kHz', '96 kHz', '192 kHz'];

const EMPTY_FORM = {
    title: '',
    original_title: '',
    type: 'movie',
    release_year: '',
    duration_text: '',
    runtime_minutes: '',
    imdb_rating: '',
    imdb_id: '',
    director_or_creators: '',
    writers: '',
    genres: [],
    cast_list: [],
    poster_url: '',
    backdrop_url: '',
    backdrop_position_y: 20,
    description: '',
    note: '',
    status: 'published',
    is_featured: false,
    release_badge: '',
};

function parseTrackEpisodeOrder(track) {
    let season = Number(track?.season_number) || 0;
    let episode = Number(track?.episode_number) || 0;
    if ((!season || !episode) && track?.episode_code) {
        const m = String(track.episode_code).match(/S(\d+)\s*E(\d+)|(\d+)x(\d+)/i);
        if (m) {
            season = season || Number(m[1] || m[3]) || 0;
            episode = episode || Number(m[2] || m[4]) || 0;
        }
    }
    return { season, episode };
}

// Matches App\Http\Controllers\Api\MediaController::trackQualityScore
function trackQualityScore(track) {
    const codec = String(track?.codec || '').trim().toUpperCase();
    let codecScore = 10;
    if (codec.includes('TRUEHD') && codec.includes('ATMOS')) codecScore = 100;
    else if (codec.includes('TRUEHD')) codecScore = 95;
    else if (codec.includes('DTS-HD') && codec.includes('MA')) codecScore = 90;
    else if (codec.includes('DTS-HD') || codec.includes('DTSHD')) codecScore = 85;
    else if (codec.includes('FLAC')) codecScore = 80;
    else if (codec.includes('PCM')) codecScore = 75;
    else if (codec.includes('DTS')) codecScore = 70;
    else if ((codec.includes('E-AC3') || codec.includes('EAC3')) && codec.includes('ATMOS')) codecScore = 65;
    else if (codec.includes('E-AC3') || codec.includes('EAC3') || codec.includes('DDP')) codecScore = 60;
    else if (codec.includes('AC3') || codec.includes('AC-3')) codecScore = 50;
    else if (codec.includes('AAC')) codecScore = 40;
    else if (codec.includes('OPUS')) codecScore = 35;
    else if (codec.includes('MP3')) codecScore = 20;

    const ch = String(track?.channels || '');
    const chScore = ch.includes('7.1') || ch.includes('8') ? 8
        : ch.includes('5.1') || ch.includes('6') ? 6
            : ch.includes('2.0') || ch.includes('2') ? 2 : 1;

    const brRaw = String(track?.bitrate || '').toLowerCase();
    const brMatch = brRaw.match(/(\d+(?:[.,]\d+)?)/);
    let brScore = brMatch ? parseFloat(brMatch[1].replace(',', '.')) : 0;
    if (brRaw.includes('mbps') || brRaw.includes('mb/s')) brScore *= 1000;
    brScore = Math.min(9999, Math.round(brScore));

    return (codecScore * 1_000_000) + (chScore * 10_000) + brScore;
}

const ADMIN_TAXONOMY_CACHE_TTL_MS = 60000;
let adminTaxonomyCache = {
    fetchedAt: 0,
    audioSources: null,
    fpsProfiles: null,
    audioEditions: null,
    audioCodecs: null,
    sourceReleases: null,
    filterOptions: null,
    allowedExtensions: null,
    subtitleExtensions: null,
};

export function invalidateAdminTaxonomyCache() {
    adminTaxonomyCache.fetchedAt = 0;
}

const MediaTableRow = React.memo(
    function MediaTableRow({
        item,
        isSelected,
        canEditMedia,
        canDeleteMedia,
        bulkDeletingMedia,
        onToggleSelect,
        onOpenTracks,
        onOpenEdit,
        onOpenDelete,
    }) {
        return (
            <tr
                className={`hover:bg-[#1f2830]/50 transition-colors ${isSelected ? 'bg-[#f5c518]/5' : ''}`}
            >
                {canDeleteMedia && (
                    <td className="py-3 pl-4 pr-2 w-10">
                        <input
                            type="checkbox"
                            checked={isSelected}
                            onChange={() => onToggleSelect(item.id)}
                            disabled={bulkDeletingMedia}
                            aria-label={`${item.title} seç`}
                            className="accent-[#f5c518] size-3.5 cursor-pointer"
                        />
                    </td>
                )}
                <td className="py-3 px-4">
                    <div className="flex items-center gap-3">
                        <img src={getAdminThumbnailUrl(item.poster_url)} alt="" loading="lazy" decoding="async" className="size-10 rounded-[8px] object-cover shrink-0" />
                        <div>
                            <p className="font-semibold text-[#f9f8ff]">{item.title}</p>
                            <p className="text-[11px] text-[#959ca3]">{item.release_year} • IMDB {item.imdb_rating}</p>
                            {(item.created_at || item.creator?.name) && (
                                <p className="text-[10.5px] text-[#959ca3]/90">
                                    Eklendi: {[formatDateTime(item.created_at), item.creator?.name || 'finished'].filter(Boolean).join(' • ')}
                                </p>
                            )}
                            {(Number(item.failed_tracks_count) > 0 || Number(item.unanalyzed_tracks_count) > 0) && (
                                <div className="mt-1 flex flex-wrap items-center gap-1.5">
                                    {Number(item.failed_tracks_count) > 0 && (
                                        <button
                                            type="button"
                                            onClick={() => onOpenTracks(item, { statusFilter: 'failed' })}
                                            title="Tarama hatası veren dosyaları gör"
                                            className="inline-flex items-center gap-1 px-2 py-0.5 rounded-[6px] bg-[#ef4444]/15 hover:bg-[#ef4444]/25 border border-[#ef4444]/30 text-[#f87171] text-[10.5px] font-semibold cursor-pointer transition-colors"
                                        >
                                            <AlertTriangle className="size-3 shrink-0" />
                                            {item.failed_tracks_count} Tarama Hatası
                                        </button>
                                    )}
                                    {Number(item.unanalyzed_tracks_count) > 0 && (
                                        <button
                                            type="button"
                                            onClick={() => onOpenTracks(item, { statusFilter: 'unanalyzed' })}
                                            title="Analiz yapılmamış dosyaları gör"
                                            className="inline-flex items-center gap-1 px-2 py-0.5 rounded-[6px] bg-amber-500/15 hover:bg-amber-500/25 border border-amber-500/30 text-amber-300 text-[10.5px] font-semibold cursor-pointer transition-colors"
                                        >
                                            <Clock className="size-3 shrink-0" />
                                            {item.unanalyzed_tracks_count} Analiz Yapılmamış
                                        </button>
                                    )}
                                </div>
                            )}
                        </div>
                    </div>
                </td>
                <td className="py-3 px-4 text-[#d1d5db]">
                    {item.type === 'series' ? 'Dizi' : item.type === 'documentary' ? 'Belgesel' : 'Film'}
                </td>
                <td className="py-3 px-4">
                    {item.primary_format ? (
                        <>
                            <span className="text-[#f5c518] font-semibold">{item.primary_format}</span>
                            <span className="block text-[11px] text-[#959ca3]">{item.fps} • {item.file_size_text}</span>
                        </>
                    ) : (
                        <span className="text-[12px] text-[#959ca3]">Sürüm eklenmedi</span>
                    )}
                </td>
                <td className="py-3 px-4">
                    <span className="px-2.5 py-1 rounded-[8px] text-[11px] font-semibold bg-[#263038] text-[#f9f8ff]">
                        {item.status === 'published' ? 'Yayında' : item.status === 'coming_soon' ? 'Yakında' : 'Taslak'}
                    </span>
                </td>
                <td className="py-3 px-4 font-semibold text-[#f9f8ff]">
                    {item.download_count.toLocaleString('tr-TR')}
                </td>
                <td className="py-3 px-4">
                    <div className="flex items-center justify-end gap-2">
                        <a
                            href={`/${item.type === 'series' ? 'series' : 'movie'}/${item.slug}`}
                            target="_blank"
                            rel="noreferrer"
                            title="İçeriği Yeni Sekmede Aç"
                            className="bg-[#1f2830] hover:bg-[#263038] p-2 rounded-[10px] text-[#38bdf8]"
                        >
                            <ExternalLink className="size-4" />
                        </a>
                        <button
                            onClick={() => onOpenTracks(item)}
                            title="Sürümler / Bölümler"
                            className="bg-[#1f2830] hover:bg-[#263038] p-2 rounded-[10px] text-[#f5c518] cursor-pointer"
                        >
                            <Layers className="size-4" />
                        </button>
                        {canEditMedia && (
                            <button
                                onClick={() => onOpenEdit(item)}
                                title="Düzenle"
                                className="bg-[#1f2830] hover:bg-[#263038] p-2 rounded-[10px] text-[#f9f8ff] cursor-pointer"
                            >
                                <Pencil className="size-4" />
                            </button>
                        )}
                        {canDeleteMedia && (
                            <button
                                onClick={() => onOpenDelete(item)}
                                title="Sil"
                                className="bg-[#1f2830] hover:bg-[#ef4444]/20 p-2 rounded-[10px] text-[#ef4444] cursor-pointer"
                            >
                                <Trash2 className="size-4" />
                            </button>
                        )}
                    </div>
                </td>
            </tr>
        );
    },
    (prev, next) =>
        prev.item === next.item
        && prev.isSelected === next.isSelected
        && prev.bulkDeletingMedia === next.bulkDeletingMedia
        && prev.canEditMedia === next.canEditMedia
        && prev.canDeleteMedia === next.canDeleteMedia
);

export default function AdminMediaPage() {
    const { notify } = useApp();
    const { hasPermission } = usePermission();
    const canCreateMedia = hasPermission('media.create');
    const canEditMedia = hasPermission('media.edit');
    const canDeleteMedia = hasPermission('media.delete');
    const canBumpMedia = hasPermission('media.bump');
    const canScanDisk = hasPermission('media.scan_disk');
    const canManageTracks = hasPermission('media.tracks.manage');
    const canManageSubtitles = hasPermission('media.subtitles.manage');
    const canViewArchives = hasPermission('media.archives.view');
    const canManageArchives = hasPermission('media.archives.manage');
    const canSyncImdb = hasPermission('media.imdb.sync');
    const {
        uploading: uploadingTracks,
        minimized: uploadMinimized,
        setMinimized: setUploadMinimized,
        progress: uploadProgress,
        stats: uploadStats,
        statusText: uploadStatusText,
        lastCompleted,
        targetMedia: uploadTargetMedia,
        startUpload,
        cancelUpload: handleCancelUpload,
    } = useTrackUpload();
    const [items, setItems] = useState([]);
    const [audioSources, setAudioSources] = useState(adminTaxonomyCache.audioSources || []);
    const [fpsProfiles, setFpsProfiles] = useState(adminTaxonomyCache.fpsProfiles || []);
    const [audioEditions, setAudioEditions] = useState(adminTaxonomyCache.audioEditions || []);
    const [audioCodecs, setAudioCodecs] = useState(adminTaxonomyCache.audioCodecs || []);
    const [sourceReleases, setSourceReleases] = useState(adminTaxonomyCache.sourceReleases || []);
    const sourceReleaseOptions = useMemo(() => {
        const active = sourceReleases
            .filter((r) => r.is_active !== false)
            .slice()
            .sort((a, b) => (Number(a.sort_order ?? 0) - Number(b.sort_order ?? 0)) || (Number(a.id ?? 0) - Number(b.id ?? 0)))
            .map((r) => r.name);
        return active.length > 0 ? active : SOURCE_RELEASE_OPTIONS;
    }, [sourceReleases]);
    const [search, setSearch] = useState('');
    const [debouncedSearch, setDebouncedSearch] = useState('');
    const [mediaFilters, setMediaFilters] = useState(EMPTY_MEDIA_FILTERS);
    const [debouncedTextFilters, setDebouncedTextFilters] = useState({
        bitrate: '',
        rip_group: '',
        audio_sub_source: '',
    });
    const [filtersOpen, setFiltersOpen] = useState(false);
    const [filterOptions, setFilterOptions] = useState(
        adminTaxonomyCache.filterOptions || { channels: [], sample_rates: [], rip_groups: [], gateways: [] }
    );
    const [failedMediaCount, setFailedMediaCount] = useState(0);
    const [unanalyzedMediaCount, setUnanalyzedMediaCount] = useState(0);
    const [searchParams, setSearchParams] = useSearchParams();
    const [page, setPage] = usePageParam();
    const prevSearchRef = useRef(search);
    const [totalPages, setTotalPages] = useState(1);
    const MEDIA_PER_PAGE = 15;

    useEffect(() => {
        const tracksId = searchParams.get('tracks');
        if (!tracksId) return;
        const trackId = searchParams.get('track');
        let active = true;
        api.get(`/admin/media/${tracksId}`).then((res) => {
            if (!active || !res.data) return;
            const found = res.data;
            setTracksModalItem(found);
            const track = trackId && found.tracks?.find((item) => String(item.id) === trackId);
            setTrackSearch(track?.file_name || '');
            setTrackSeasonFilter('all');
            setTrackStatusFilter('all');
            const next = new URLSearchParams(searchParams);
            next.delete('tracks');
            next.delete('track');
            setSearchParams(next, { replace: true });
        }).catch(() => { });
        return () => { active = false; };
    }, [searchParams, setSearchParams]);

    useEffect(() => {
        const timer = setTimeout(() => {
            setDebouncedSearch(search);
            if (prevSearchRef.current !== search) {
                prevSearchRef.current = search;
                setPage(1, { replace: true });
            }
        }, 250);
        return () => clearTimeout(timer);
    }, [search, setPage]);
    const [modalOpen, setModalOpen] = useState(false);
    const [editingId, setEditingId] = useState(null);
    const [form, setForm] = useState(EMPTY_FORM);
    const [publishCheck, setPublishCheck] = useState(null);
    const [publishCheckError, setPublishCheckError] = useState('');
    const [imdbInput, setImdbInput] = useState('');
    const [fetchingImdb, setFetchingImdb] = useState(false);
    const [refreshingRatings, setRefreshingRatings] = useState(false);

    const [tracksModalItem, setTracksModalItem] = useState(null);
    const [loadingTracksModal, setLoadingTracksModal] = useState(false);
    const [scanningDisk, setScanningDisk] = useState(false);
    const [bumpingMedia, setBumpingMedia] = useState(false);
    const { refreshAll: refreshMediaCache } = useMediaCache() || {};
    const [selectedFiles, setSelectedFiles] = useState([]);
    const [isDraggingFiles, setIsDraggingFiles] = useState(false);
    const [uploadingPoster, setUploadingPoster] = useState(false);
    const [deletingTrackId, setDeletingTrackId] = useState(null);
    const [selectedMediaIds, setSelectedMediaIds] = useState([]);
    const [bulkDeletingMedia, setBulkDeletingMedia] = useState(false);
    const [deleteConfirm, setDeleteConfirm] = useState(null);
    const [deleteFilesWithMedia, setDeleteFilesWithMedia] = useState(true);
    const [deletingSingleMedia, setDeletingSingleMedia] = useState(false);
    const [selectedTrackIds, setSelectedTrackIds] = useState([]);
    const [bulkDeletingTracks, setBulkDeletingTracks] = useState(false);
    const [bulkRetryingTracks, setBulkRetryingTracks] = useState(false);
    const [cancellingTrackId, setCancellingTrackId] = useState(null);
    const [reanalyzingTrackId, setReanalyzingTrackId] = useState(null);
    const [editingTrackId, setEditingTrackId] = useState(null);
    const [trackEditForm, setTrackEditForm] = useState({});
    const [savingTrack, setSavingTrack] = useState(false);
    const [noteTrackId, setNoteTrackId] = useState(null);
    const [convertTrack, setConvertTrack] = useState(null);
    const [bulkConvertOpen, setBulkConvertOpen] = useState(false);
    const [trackNoteDraft, setTrackNoteDraft] = useState('');
    const [savingTrackNote, setSavingTrackNote] = useState(false);
    const [trackOptions, setTrackOptions] = useState(EMPTY_TRACK_OPTIONS);
    const [trackSearch, setTrackSearch] = useState('');
    const [trackSeasonFilter, setTrackSeasonFilter] = useState('all');
    const [trackStatusFilter, setTrackStatusFilter] = useState('all');
    const [trackRenderLimit, setTrackRenderLimit] = useState(40);
    const [allowedExtensions, setAllowedExtensions] = useState(adminTaxonomyCache.allowedExtensions || DEFAULT_ALLOWED_AUDIO_EXTENSIONS);
    const [subtitleExtensions, setSubtitleExtensions] = useState(adminTaxonomyCache.subtitleExtensions || DEFAULT_ALLOWED_SUBTITLE_EXTENSIONS);
    const [uploadingSubtitleTrackId, setUploadingSubtitleTrackId] = useState(null);
    const [deletingSubtitleId, setDeletingSubtitleId] = useState(null);
    const [uploadMode, setUploadMode] = useState('direct'); // 'direct' | 'video'
    const [pendingVideoEntries, setPendingVideoEntries] = useState(null);
    const [videoExtractorBusy, setVideoExtractorBusy] = useState(false);
    const uploadTabLocked = uploadingTracks || videoExtractorBusy;

    useEffect(() => {
        if (adminTaxonomyCache.allowedExtensions && Date.now() - adminTaxonomyCache.fetchedAt < ADMIN_TAXONOMY_CACHE_TTL_MS) {
            return;
        }
        api.get('/settings/site')
            .then((res) => {
                const groups = Array.isArray(res.data?.audio_extension_groups) ? res.data.audio_extension_groups : [];
                const audioGroup = groups.find((g) => g.id === 'ses-uzantilari');
                const subtitleGroup = groups.find((g) => g.id === 'altyazi-uzantilari');

                if (audioGroup && Array.isArray(audioGroup.extensions) && audioGroup.extensions.length > 0) {
                    adminTaxonomyCache.allowedExtensions = audioGroup.extensions;
                    setAllowedExtensions(audioGroup.extensions);
                } else if (Array.isArray(res.data?.allowed_audio_extensions) && res.data.allowed_audio_extensions.length > 0) {
                    adminTaxonomyCache.allowedExtensions = res.data.allowed_audio_extensions;
                    setAllowedExtensions(res.data.allowed_audio_extensions);
                }

                if (subtitleGroup && Array.isArray(subtitleGroup.extensions)) {
                    adminTaxonomyCache.subtitleExtensions = subtitleGroup.extensions;
                    setSubtitleExtensions(subtitleGroup.extensions);
                }
            })
            .catch(() => { });
    }, []);

    const handleUploadTrackSubtitle = async (trackId, fileList) => {
        const files = Array.from(fileList || []);
        if (files.length === 0) return;

        setUploadingSubtitleTrackId(trackId);
        try {
            const fd = new FormData();
            files.forEach((f) => fd.append('files[]', f));
            const res = await api.upload(`/admin/tracks/${trackId}/subtitles`, fd);
            const added = Array.isArray(res.data) ? res.data : [];

            const sortSubtitles = (list) =>
                [...list].sort((a, b) => Number(Boolean(a.is_forced)) - Number(Boolean(b.is_forced)) || (Number(a.id) || 0) - (Number(b.id) || 0));

            const appendToTracks = (tracks) =>
                (tracks || []).map((t) =>
                    t.id === trackId ? { ...t, subtitles: sortSubtitles([...(t.subtitles || []), ...added]) } : t
                );

            setTracksModalItem((prev) => (prev ? { ...prev, tracks: appendToTracks(prev.tracks) } : prev));
            setItems((prev) => prev.map((item) => ({ ...item, tracks: appendToTracks(item.tracks) })));
            notify(res.message || 'Altyazı yüklendi.');
        } catch (err) {
            notify(err.message || 'Altyazı yüklenemedi.', 'error');
        } finally {
            setUploadingSubtitleTrackId(null);
        }
    };

    const handleDeleteSubtitle = async (trackId, subtitleId) => {
        setDeletingSubtitleId(subtitleId);
        try {
            await api.delete(`/admin/subtitles/${subtitleId}`);
            const removeFromTracks = (tracks) =>
                (tracks || []).map((t) =>
                    t.id === trackId
                        ? { ...t, subtitles: (t.subtitles || []).filter((s) => s.id !== subtitleId) }
                        : t
                );

            const removeSubtitle = (item) => ({
                ...item,
                tracks: removeFromTracks(item.tracks),
                pending_subtitles: (item.pending_subtitles || []).filter((subtitle) => subtitle.id !== subtitleId),
            });
            setTracksModalItem((prev) => (prev ? removeSubtitle(prev) : prev));
            setItems((prev) => prev.map(removeSubtitle));
            notify('Altyazı dosyası silindi.');
        } catch (err) {
            notify(err.message || 'Altyazı silinemedi.', 'error');
        } finally {
            setDeletingSubtitleId(null);
        }
    };

    const sanitizeDotToken = (val) =>
        String(val || '')
            .normalize('NFD')
            .replace(/[\u0300-\u036f]/g, '')
            .replace(/ı/g, 'i')
            .replace(/İ/g, 'I')
            .replace(/[^A-Za-z0-9+-]+/g, '.')
            .replace(/\.{2,}/g, '.')
            .replace(/^[.-]+|[.-]+$/g, '');

    const previewCanonicalFileName = (media, editForm, fallbackFileName) => {
        if (!media) return fallbackFileName || '';
        const validEdPos = [
            'after_title',
            'after_year',
            'after_bitrate',
            'after_fps',
            'after_channels',
            'after_codec',
            'after_source',
            'after_tsi',
            'none',
        ];
        const selectedIds = Array.isArray(editForm.audio_edition_ids) && editForm.audio_edition_ids.length > 0
            ? editForm.audio_edition_ids.map(String)
            : (editForm.audio_edition_id ? [String(editForm.audio_edition_id)] : []);
        const selectedEditionObjs = selectedIds.length > 0
            ? audioEditions.filter((ed) => selectedIds.includes(String(ed.id)))
            : [];
        const editionsByPos = {};
        if (selectedEditionObjs.length > 0) {
            for (const ed of selectedEditionObjs) {
                const tok = sanitizeDotToken(ed.name || '');
                const pos = validEdPos.includes(ed.filename_position) ? ed.filename_position : 'after_year';
                if (tok && pos !== 'none') {
                    (editionsByPos[pos] ||= []).push(tok);
                }
            }
        } else if (editForm.edition) {
            const tok = sanitizeDotToken(editForm.edition);
            if (tok) editionsByPos.after_year = [tok];
        }
        const pushEditions = (pos) => {
            for (const tok of editionsByPos[pos] || []) parts.push(tok);
        };

        const parts = [];
        parts.push(sanitizeDotToken(media.title || 'Audio') || 'Audio');
        pushEditions('after_title');

        const epRaw = editForm.episode_code || (editForm.season_number && editForm.episode_number
            ? `S${String(editForm.season_number).padStart(2, '0')}E${String(editForm.episode_number).padStart(2, '0')}`
            : '');
        const epMatch = String(epRaw).match(/S(\d{1,2})\s*E(\d{1,2})/i);
        if (media.type === 'series' || (media.type === 'documentary' && epMatch)) {
            if (epMatch) {
                parts.push(`S${String(epMatch[1]).padStart(2, '0')}E${String(epMatch[2]).padStart(2, '0')}`);
            }
        } else {
            const yMatch = String(media.release_year || '').match(/(19\d{2}|20\d{2})/);
            if (yMatch) parts.push(yMatch[1]);
        }

        pushEditions('after_year');

        const brMatch = String(editForm.bitrate || '').match(/(\d+(?:\.\d+)?)/);
        if (brMatch && Number(brMatch[1]) > 0) parts.push(`${Math.round(Number(brMatch[1]))}Kbps`);
        pushEditions('after_bitrate');

        const selectedFps = fpsProfiles.find((f) => String(f.id) === String(editForm.fps_profile_id))?.name || editForm.fps || '';
        const fpsMatch = String(selectedFps).match(/(\d+(?:\.\d+)?)/);
        if (fpsMatch && Number(fpsMatch[1]) >= 20 && Number(fpsMatch[1]) <= 120) {
            parts.push(`${Math.floor(Number(fpsMatch[1]))}Fps`);
        }
        pushEditions('after_fps');

        const ch = String(editForm.channels || '');
        if (ch.includes('7.1') || ch.includes('8')) parts.push('8Ch');
        else if (ch.includes('5.1') || ch.includes('6')) parts.push('6Ch');
        else if (ch.includes('2.0') || /stereo/i.test(ch) || ch.includes('2')) parts.push('2Ch');
        else if (ch.includes('1.0') || /mono/i.test(ch) || ch.includes('1')) parts.push('1Ch');
        pushEditions('after_channels');

        const codecUp = String(editForm.codec || '').trim().toUpperCase();
        if (codecUp && codecUp !== '-') {
            if (codecUp.includes('TRUEHD')) parts.push(codecUp.includes('ATMOS') ? 'TrueHD.Atmos' : 'TrueHD');
            else if (codecUp.includes('DTS-HD') || codecUp.includes('DTSHD')) parts.push('DTS-HD');
            else if (codecUp.includes('DTS') || codecUp.includes('DCA')) parts.push('DTS');
            else if (codecUp.includes('E-AC3') || codecUp.includes('EAC3') || codecUp.includes('DDP')) parts.push(codecUp.includes('ATMOS') ? 'E-AC3.Atmos' : 'E-AC3');
            else if (codecUp.includes('AC3') || codecUp.includes('AC-3')) parts.push('AC3');
            else if (codecUp.includes('AAC')) parts.push('AAC');
            else if (codecUp.includes('FLAC')) parts.push('FLAC');
            else if (codecUp.includes('OPUS')) parts.push('OPUS');
            else if (codecUp.includes('MP3')) parts.push('MP3');
            else parts.push(sanitizeDotToken(editForm.codec));
        }

        pushEditions('after_codec');

        const subSrcToken = sanitizeDotToken(editForm.audio_sub_source || '');
        if (subSrcToken) parts.push(subSrcToken);

        const selectedSrcObj = audioSources.find((s) => String(s.id) === String(editForm.audio_source_id));
        const selectedSrc = selectedSrcObj?.file_label
            || selectedSrcObj?.name
            || editForm.audio_source
            || editForm.source_release
            || '';
        const srcToken = sanitizeDotToken(selectedSrc);
        if (srcToken) parts.push(srcToken);

        pushEditions('after_source');

        parts.push('TR', 'Audio', 'TSI');
        pushEditions('after_tsi');
        const ext = (String(fallbackFileName || '').split('.').pop() || 'ac3').toLowerCase().replace(/[^a-z0-9]/g, '') || 'ac3';
        return `${parts.filter(Boolean).join('.')}.${ext}`;
    };

    const refreshTracksModal = async (mediaId) => {
        const res = await api.get(`/admin/media/${mediaId}`);
        const updated = res.data;
        if (updated) {
            setItems((prev) => prev.map((item) => (item.id === updated.id ? updated : item)));
            setTracksModalItem((prev) => (prev?.id === updated.id ? updated : prev));
        }
        return updated;
    };

    const openTracksModal = (media, options = {}) => {
        setLoadingTracksModal(true);
        setSelectedTrackIds([]);
        setTrackSearch('');
        setTrackSeasonFilter('all');
        setTrackStatusFilter(options.statusFilter || 'all');
        setTracksModalItem({
            ...media,
            tracks: media.tracks || [],
            pending_subtitles: media.pending_subtitles || [],
        });
        refreshTracksModal(media.id)
            .catch((error) => {
                notify(error.message || 'Sürümler yüklenemedi.', 'error');
            })
            .finally(() => {
                setLoadingTracksModal(false);
            });
    };

    useEffect(() => {
        const timer = setTimeout(() => {
            setDebouncedTextFilters({
                bitrate: mediaFilters.bitrate,
                rip_group: mediaFilters.rip_group,
                audio_sub_source: mediaFilters.audio_sub_source,
            });
        }, 250);
        return () => clearTimeout(timer);
    }, [mediaFilters.bitrate, mediaFilters.rip_group, mediaFilters.audio_sub_source]);

    const activeFilterCount = useMemo(() => {
        return Object.entries(mediaFilters).filter(([key, value]) => {
            if (key === 'bitrate' || key === 'rip_group' || key === 'audio_sub_source') {
                return String(value || '').trim() !== '';
            }
            return value && value !== 'all';
        }).length;
    }, [mediaFilters]);

    const channelFilterOptions = useMemo(() => {
        const merged = new Set([...DEFAULT_CHANNEL_OPTIONS, ...(filterOptions.channels || [])]);
        return Array.from(merged).filter(Boolean);
    }, [filterOptions.channels]);

    const sampleRateFilterOptions = useMemo(() => {
        const merged = new Set([...DEFAULT_SAMPLE_RATE_OPTIONS, ...(filterOptions.sample_rates || [])]);
        return Array.from(merged).filter(Boolean);
    }, [filterOptions.sample_rates]);

    const updateMediaFilter = (key, value) => {
        setMediaFilters((prev) => ({ ...prev, [key]: value }));
        setPage(1, { replace: true });
    };

    const resetMediaFilters = () => {
        setMediaFilters(EMPTY_MEDIA_FILTERS);
        setDebouncedTextFilters({ bitrate: '', rip_group: '', audio_sub_source: '' });
        setPage(1, { replace: true });
    };

    const loadMedia = (targetPage = page, targetSearch = debouncedSearch) => {
        const params = new URLSearchParams({
            include_tracks: '0',
            page: String(targetPage),
            per_page: String(MEDIA_PER_PAGE),
        });
        if (targetSearch) params.set('search', targetSearch);

        const effectiveFilters = {
            ...mediaFilters,
            bitrate: debouncedTextFilters.bitrate,
            rip_group: debouncedTextFilters.rip_group,
            audio_sub_source: debouncedTextFilters.audio_sub_source,
        };
        Object.entries(effectiveFilters).forEach(([key, value]) => {
            const trimmed = String(value ?? '').trim();
            if (trimmed && trimmed !== 'all') {
                params.set(key, trimmed);
            }
        });

        api.get(`/admin/media?${params.toString()}`).then((res) => {
            setItems(res.data || []);
            setTotalPages(Math.max(1, Number(res.last_page || 1)));
            setFailedMediaCount(Number(res.failed_media_count || 0));
            setUnanalyzedMediaCount(Number(res.unanalyzed_media_count || 0));
        });
    };

    const handleBumpMedia = async () => {
        const media = tracksModalItem;
        if (!media || bumpingMedia) return;
        setBumpingMedia(true);
        try {
            const result = await api.post(`/admin/media/${media.id}/bump`);
            loadMedia();
            refreshMediaCache?.({ silent: true });
            notify(result.message || 'İçerik listenin en üstüne taşındı.');
        } catch (error) {
            notify(error.message || 'İçerik taşınamadı.', 'error');
        } finally {
            setBumpingMedia(false);
        }
    };

    const handleScanDisk = async () => {
        const media = tracksModalItem;
        if (!media || scanningDisk) return;
        setScanningDisk(true);
        try {
            const result = await api.post(`/admin/media/${media.id}/scan-disk`);
            await refreshTracksModal(media.id);
            notify(result.message);
        } catch (error) {
            notify(error.message || 'Disk taranamadı.', 'error');
        } finally {
            setScanningDisk(false);
        }
    };

    useEffect(() => {
        loadMedia(page, debouncedSearch);
    }, [
        page,
        debouncedSearch,
        mediaFilters.type,
        mediaFilters.status,
        mediaFilters.has_tracks,
        mediaFilters.probe_status,
        mediaFilters.audio_codec,
        mediaFilters.channels,
        mediaFilters.audio_source,
        mediaFilters.source_release,
        mediaFilters.fps,
        mediaFilters.audio_edition,
        mediaFilters.sample_rate,
        mediaFilters.has_subtitles,
        mediaFilters.delay_status,
        mediaFilters.gateway_server_id,
        debouncedTextFilters.bitrate,
        debouncedTextFilters.rip_group,
        debouncedTextFilters.audio_sub_source,
    ]);

    const hasRenamingTrack = Boolean(tracksModalItem?.tracks?.some((t) => t.is_renaming));
    useEffect(() => {
        if (!tracksModalItem?.id || !hasRenamingTrack) return;
        const timer = setInterval(async () => {
            try {
                await refreshTracksModal(tracksModalItem.id);
            } catch {
                // ignore background polling error
            }
        }, 3000);
        return () => clearInterval(timer);
    }, [tracksModalItem?.id, hasRenamingTrack]);

    useEffect(() => {
        if (adminTaxonomyCache.audioSources && Date.now() - adminTaxonomyCache.fetchedAt < ADMIN_TAXONOMY_CACHE_TTL_MS) {
            return;
        }
        Promise.all([
            api.get('/admin/audio-sources').then((res) => {
                const list = res.data || [];
                adminTaxonomyCache.audioSources = list;
                setAudioSources(list);
            }).catch(() => { }),
            api.get('/admin/fps-profiles').then((res) => {
                const list = res.data || [];
                adminTaxonomyCache.fpsProfiles = list;
                setFpsProfiles(list);
            }).catch(() => { }),
            api.get('/admin/audio-editions').then((res) => {
                const list = res.data || [];
                adminTaxonomyCache.audioEditions = list;
                setAudioEditions(list);
            }).catch(() => { }),
            api.get('/admin/audio-codecs').then((res) => {
                const list = res.data || [];
                adminTaxonomyCache.audioCodecs = list;
                setAudioCodecs(list);
            }).catch(() => { }),
            api.get('/admin/source-releases').then((res) => {
                const list = res.data || [];
                adminTaxonomyCache.sourceReleases = list;
                setSourceReleases(list);
            }).catch(() => { }),
            api.get('/admin/media/filter-options').then((res) => {
                const opts = {
                    channels: res?.channels || [],
                    sample_rates: res?.sample_rates || [],
                    rip_groups: res?.rip_groups || [],
                    gateways: res?.gateways || [],
                };
                adminTaxonomyCache.filterOptions = opts;
                setFilterOptions(opts);
            }).catch(() => { }),
        ]).then(() => {
            adminTaxonomyCache.fetchedAt = Date.now();
        });
    }, []);

    // Auto-refresh tracks modal while a background full-file scan is running
    useEffect(() => {
        if (!tracksModalItem) return;
        const hasScanning = (tracksModalItem.tracks || []).some(
            (t) => t.probe_status === 'pending' || t.probe_status === 'scanning'
        );
        if (!hasScanning) return;

        const timer = setInterval(() => {
            refreshTracksModal(tracksModalItem.id).catch(() => { });
        }, 2500);

        return () => clearInterval(timer);
    }, [tracksModalItem]);

    useEffect(() => {
        if (!modalOpen || form.status !== 'published') return;
        let active = true;
        setPublishCheck(null);
        setPublishCheckError('');
        const timer = setTimeout(async () => {
            try {
                const result = await api.post('/admin/media/readiness', {
                    media_id: editingId,
                    type: form.type,
                    imdb_id: form.imdb_id || null,
                });
                if (active) setPublishCheck(result);
            } catch (error) {
                if (active) setPublishCheckError(error.message);
            }
        }, 300);
        return () => { active = false; clearTimeout(timer); };
    }, [modalOpen, form.status, form.type, form.imdb_id, editingId]);

    const openCreate = () => {
        setEditingId(null);
        setForm(EMPTY_FORM);
        setImdbInput('');
        setModalOpen(true);
    };

    const openEdit = (item) => {
        setEditingId(item.id);
        setImdbInput(item.imdb_id || '');
        setForm({
            ...EMPTY_FORM,
            ...item,
            imdb_id: item.imdb_id || '',
            original_title: item.original_title || '',
            director_or_creators: item.director_or_creators || '',
            writers: item.writers || '',
            runtime_minutes: item.runtime_minutes || '',
            genres: Array.isArray(item.genres) ? item.genres : ['Aksiyon'],
            cast_list: Array.isArray(item.cast_list) ? item.cast_list : [],
            note: item.note || '',
            release_badge: item.release_badge || '',
        });
        setModalOpen(true);
    };

    const handleFetchImdb = async () => {
        if (!imdbInput.trim()) {
            notify('Lütfen bir IMDb ID girin (Örn: tt15239678).', 'error');
            return;
        }
        setFetchingImdb(true);
        try {
            const res = await api.post('/admin/imdb/fetch', { imdb_id: imdbInput.trim() });
            const d = res.data;
            setForm((prev) => ({
                ...prev,
                imdb_id: d.imdb_id || prev.imdb_id,
                title: d.title || prev.title,
                original_title: d.original_title || prev.original_title,
                type: d.type || prev.type,
                release_year: d.release_year || prev.release_year,
                duration_text: d.duration_text || prev.duration_text,
                runtime_minutes: d.runtime_minutes || prev.runtime_minutes,
                imdb_rating: d.imdb_rating ?? prev.imdb_rating,
                director_or_creators: d.director_or_creators || prev.director_or_creators,
                writers: d.writers || prev.writers,
                genres: d.genres || prev.genres,
                cast_list: d.cast_list || prev.cast_list,
                description: d.description || prev.description,
                poster_url: d.poster_url || prev.poster_url,
                backdrop_url: d.backdrop_url || prev.backdrop_url,
            }));
            notify(res.message);
        } catch (err) {
            notify(err.message, 'error');
        } finally {
            setFetchingImdb(false);
        }
    };

    const handleSave = async (e) => {
        e.preventDefault();
        try {
            const payload = {
                ...form,
                imdb_rating: form.imdb_rating !== '' && form.imdb_rating !== null ? Number(form.imdb_rating) : 0,
                runtime_minutes: form.runtime_minutes ? Number(form.runtime_minutes) : null,
            };
            if (editingId) {
                await api.put(`/admin/media/${editingId}`, payload);
                notify('İçerik güncellendi.');
            } else {
                await api.post('/admin/media', payload);
                notify('Yeni içerik eklendi.');
            }
            setModalOpen(false);
            loadMedia();
        } catch (err) {
            if (!editingId && err.data?.existing_media) {
                setModalOpen(false);
                setTracksModalItem(err.data.existing_media);
                notify(`${err.data.existing_media.title} zaten kayıtlı, dosya yönetimi açıldı.`);
                return;
            }
            notify(err.message, 'error');
        }
    };

    const openSingleDeleteConfirm = (item) => {
        if (!item || deletingSingleMedia || bulkDeletingMedia) return;
        setDeleteFilesWithMedia(true);
        setDeleteConfirm({ mode: 'single', id: item.id, title: item.title });
    };

    const toggleMediaSelection = (id) => {
        setSelectedMediaIds((prev) =>
            prev.includes(id) ? prev.filter((itemId) => itemId !== id) : [...prev, id],
        );
    };

    const togglePageMediaSelection = (pageIds) => {
        if (pageIds.length === 0) return;
        const allSelected = pageIds.every((id) => selectedMediaIds.includes(id));
        setSelectedMediaIds((prev) =>
            allSelected
                ? prev.filter((id) => !pageIds.includes(id))
                : Array.from(new Set([...prev, ...pageIds])),
        );
    };

    const openBulkDeleteConfirm = () => {
        if (selectedMediaIds.length === 0 || bulkDeletingMedia || deletingSingleMedia) return;
        setDeleteFilesWithMedia(true);
        setDeleteConfirm({ mode: 'bulk', ids: [...selectedMediaIds] });
    };

    const confirmMediaDelete = async () => {
        if (!deleteConfirm || deletingSingleMedia || bulkDeletingMedia) return;
        const includeFiles = deleteFilesWithMedia;

        if (deleteConfirm.mode === 'single') {
            const targetId = deleteConfirm.id;
            const previousItems = items;
            setDeletingSingleMedia(true);
            setItems((prev) => prev.filter((item) => item.id !== targetId));
            setSelectedMediaIds((prev) => prev.filter((itemId) => itemId !== targetId));
            try {
                const res = await api.delete(`/admin/media/${targetId}?delete_files=${includeFiles ? '1' : '0'}`);
                notify(res?.message || 'İçerik silindi.');
                refreshMediaCache?.({ silent: true });
                setDeleteConfirm(null);
            } catch (err) {
                setItems(previousItems);
                notify(err.message, 'error');
            } finally {
                setDeletingSingleMedia(false);
            }
            return;
        }

        setBulkDeletingMedia(true);
        try {
            const res = await api.post('/admin/media/bulk-delete', {
                ids: deleteConfirm.ids,
                delete_files: includeFiles,
            });
            const deletedIds = res.deleted_ids || [];
            setItems((prev) => prev.filter((item) => !deletedIds.includes(item.id)));
            setSelectedMediaIds((prev) => prev.filter((id) => !deletedIds.includes(id)));
            notify(res.message || `${deletedIds.length} içerik silindi.`);
            refreshMediaCache?.({ silent: true });
            setDeleteConfirm(null);
        } catch (err) {
            notify(err.message, 'error');
        } finally {
            setBulkDeletingMedia(false);
        }
    };

    const handleRefreshRatings = async () => {
        setRefreshingRatings(true);
        try {
            const res = await api.post('/admin/imdb/refresh-ratings');
            notify(res.message || 'IMDb puan güncellemesi kuyruğa alındı.');
            window.dispatchEvent(new Event('tsi:rating-refresh-updated'));
        } catch (err) {
            notify(err.message, 'error');
        } finally {
            setRefreshingRatings(false);
        }
    };

    useEffect(() => {
        if (!lastCompleted) return;
        let active = true;
        const { mediaId } = lastCompleted;
        api.get(`/admin/media/${mediaId}`).then((res) => {
            if (!active || !res.data) return;
            const updated = res.data;
            setItems((prev) => prev.map((item) => item.id === mediaId ? updated : item));
            setTracksModalItem((prev) => prev?.id === mediaId ? updated : prev);
        }).catch((error) => {
            if (active) notify(error.message, 'error');
        });
        return () => { active = false; };
    }, [lastCompleted]);

    // If user navigated back to /admin/media from the minimized floating upload card, reopen its modal
    useEffect(() => {
        if (!uploadingTracks || uploadMinimized || !uploadTargetMedia || tracksModalItem) return;
        openTracksModal(uploadTargetMedia);
    }, [uploadingTracks, uploadMinimized, uploadTargetMedia, tracksModalItem]);

    const closeTracksModal = () => {
        if (uploadingTracks && uploadTargetMedia?.id === tracksModalItem?.id) {
            setUploadMinimized(true);
            setTracksModalItem(null);
            return;
        }
        setSelectedFiles([]);
        setIsDraggingFiles(false);
        setEditingTrackId(null);
        setNoteTrackId(null);
        setTrackNoteDraft('');
        setSelectedTrackIds([]);
        setTrackEditForm({});
        setTrackOptions(EMPTY_TRACK_OPTIONS);
        setTrackSearch('');
        setTrackSeasonFilter('all');
        setLoadingTracksModal(false);
        setUploadMode('direct');
        setPendingVideoEntries(null);
        setVideoExtractorBusy(false);
        setTracksModalItem(null);
    };

    useEscapeKey(modalOpen, () => setModalOpen(false));
    useEscapeKey(Boolean(tracksModalItem), closeTracksModal);
    useEscapeKey(Boolean(deleteConfirm), () => !deletingSingleMedia && !bulkDeletingMedia && setDeleteConfirm(null));
    useEscapeKey(filtersOpen, () => setFiltersOpen(false));

    const handleDirectEntriesAdded = (entries) => {
        if (!entries || entries.length === 0) return;

        const videoEntries = entries.filter((item) => isExtractableVideoFile(item.file));
        const otherFiles = entries.filter((item) => !isExtractableVideoFile(item.file)).map((item) => item.file);

        if (videoEntries.length > 0) {
            if (uploadTabLocked) return;
            if (otherFiles.length > 0) {
                setSelectedFiles((prev) => [...prev, ...otherFiles]);
            }
            setPendingVideoEntries(videoEntries);
            setUploadMode('video');
            return;
        }

        if (otherFiles.length > 0) {
            setSelectedFiles((prev) => [...prev, ...otherFiles]);
        }
    };

    const handleAddTrack = async (e) => {
        e.preventDefault();
        if (!tracksModalItem) return;
        if (!selectedFiles.length) {
            notify('Lütfen en az bir dosya seçin.', 'error');
            return;
        }
        const ok = await startUpload({
            media: tracksModalItem,
            files: selectedFiles,
            options: trackOptions,
            subtitleExtensions,
            onFileCompleted: (uploadedFile) => {
                setSelectedFiles((prev) => prev.filter((f) => f !== uploadedFile));
            },
        });
        if (ok) {
            setSelectedFiles([]);
            setTrackOptions(EMPTY_TRACK_OPTIONS);
        }
    };

    const openTrackEdit = (t) => {
        if (t.probe_status === 'pending' || t.probe_status === 'scanning') {
            notify('Analiz tamamlanmadan düzenleme yapılamaz.', 'error');
            return;
        }
        setEditingTrackId(t.id);
        api.get('/admin/audio-codecs').then((res) => setAudioCodecs(res.data || [])).catch(() => { });
        const matchedCodec = audioCodecs.find((c) => String(c.id) === String(t.audio_codec_id))
            || audioCodecs.find((c) => c.name.toLowerCase() === String(t.codec || '').trim().toLowerCase());
        setTrackEditForm({
            title: t.title || '',
            codec: matchedCodec ? matchedCodec.name : (t.codec || ''),
            audio_codec_id: matchedCodec ? matchedCodec.id : (t.audio_codec_id ?? ''),
            channels: t.channels || '',
            bitrate: t.bitrate || '',
            sample_rate: t.sample_rate || '',
            fps: t.fps || '',
            fps_profile_id: t.fps_profile_id ?? '',
            source_release: t.source_release || '',
            rip_group: t.rip_group || '',
            edition: t.edition || '',
            audio_edition_id: t.audio_edition_id ?? '',
            audio_edition_ids: Array.isArray(t.audio_edition_ids) && t.audio_edition_ids.length > 0
                ? t.audio_edition_ids.map(Number)
                : (t.audio_edition_id ? [Number(t.audio_edition_id)] : []),
            audio_source: t.audio_source || '',
            audio_sub_source: t.audio_sub_source || '',
            audio_source_id: t.audio_source_id ?? '',
            duration_text: t.duration_text || '',
            duration_minutes: t.duration_minutes ?? '',
            file_size_text: t.file_size_text || '',
            file_name: t.file_name || '',
            public_url: t.public_url || '',
            season_number: t.season_number ?? '',
            episode_number: t.episode_number ?? '',
            episode_code: t.episode_code || '',
            delay_enabled: Number(t.download_delay_days) > 0,
            download_delay_days: Number(t.download_delay_days) > 0 ? Number(t.download_delay_days) : 7,
        });
    };

    const openTrackNote = (t) => {
        if (noteTrackId === t.id) {
            setNoteTrackId(null);
            setTrackNoteDraft('');
            return;
        }
        setNoteTrackId(t.id);
        setTrackNoteDraft(t.note || '');
    };

    const handleSaveTrackNote = async (e, track) => {
        e.preventDefault();
        if (savingTrackNote) return;
        setSavingTrackNote(true);
        try {
            const res = await api.put(`/admin/tracks/${track.id}`, {
                title: track.title,
                note: trackNoteDraft.trim() || null,
            });
            const updated = res.data;
            setTracksModalItem((prev) => ({
                ...prev,
                tracks: (prev.tracks || []).map((item) => (item.id === updated.id ? updated : item)),
            }));
            setNoteTrackId(null);
            setTrackNoteDraft('');
            notify('Ses notu kaydedildi.');
            loadMedia();
        } catch (err) {
            notify(err.message, 'error');
        } finally {
            setSavingTrackNote(false);
        }
    };

    const handleReanalyzeTrack = async (trackId) => {
        setReanalyzingTrackId(trackId);
        try {
            const res = await api.post(`/admin/tracks/${trackId}/retry-analysis`);
            const updated = res.data;
            if (updated) {
                setTracksModalItem((prev) =>
                    prev
                        ? {
                            ...prev,
                            tracks: (prev.tracks || []).map((t) => (t.id === updated.id ? updated : t)),
                        }
                        : prev
                );
                setItems((prev) =>
                    prev.map((m) => ({
                        ...m,
                        tracks: (m.tracks || []).map((t) => (t.id === updated.id ? updated : t)),
                    }))
                );
            }
            notify(res.message || 'Analiz tekrar kuyruğa alındı.');
        } catch (err) {
            notify(err.message || 'Analiz başlatılamadı.', 'error');
        } finally {
            setReanalyzingTrackId(null);
        }
    };

    const handleCancelAnalysis = async (trackId) => {
        setCancellingTrackId(trackId);
        try {
            const res = await api.post(`/admin/tracks/${trackId}/cancel-analysis`);
            const updated = res.data;
            if (updated) {
                setTracksModalItem((prev) =>
                    prev
                        ? {
                            ...prev,
                            tracks: (prev.tracks || []).map((t) => (t.id === updated.id ? updated : t)),
                        }
                        : prev,
                );
            }
            notify(res.message || 'Analiz iptal edildi.');
        } catch (err) {
            notify(err.message, 'error');
        } finally {
            setCancellingTrackId(null);
        }
    };

    const handleSaveTrackEdit = async (e) => {
        e.preventDefault();
        if (!editingTrackId || savingTrack) return;
        setSavingTrack(true);
        try {
            const payload = {
                ...trackEditForm,
                audio_source_id: trackEditForm.audio_source_id === '' ? null : Number(trackEditForm.audio_source_id),
                audio_sub_source: trackEditForm.audio_sub_source || null,
                fps_profile_id: trackEditForm.fps_profile_id === '' ? null : Number(trackEditForm.fps_profile_id),
                duration_minutes: trackEditForm.duration_minutes === '' ? null : Number(trackEditForm.duration_minutes),
                edition: trackEditForm.edition || null,
                audio_edition_id: (trackEditForm.audio_edition_ids || [])[0] ?? null,
                audio_edition_ids: trackEditForm.audio_edition_ids || [],
                season_number: trackEditForm.season_number === '' ? null : Number(trackEditForm.season_number),
                episode_number: trackEditForm.episode_number === '' ? null : Number(trackEditForm.episode_number),
                download_delay_days: trackEditForm.delay_enabled && Number(trackEditForm.download_delay_days) > 0
                    ? Number(trackEditForm.download_delay_days)
                    : null,
            };
            const res = await api.put(`/admin/tracks/${editingTrackId}`, payload);
            const updated = res.data;
            setTracksModalItem((prev) => ({
                ...prev,
                tracks: (prev.tracks || []).map((t) => (t.id === updated.id ? updated : t)),
            }));
            setEditingTrackId(null);
            setTrackEditForm({});
            notify(res.message || 'Ses sürümü güncellendi.');
            loadMedia();
        } catch (err) {
            notify(err.message, 'error');
        } finally {
            setSavingTrack(false);
        }
    };

    const handleDeleteTrack = async (trackId) => {
        if (deletingTrackId === trackId) return;
        setDeletingTrackId(trackId);
        try {
            await api.delete(`/admin/tracks/${trackId}`);
            setTracksModalItem((prev) => ({
                ...prev,
                tracks: (prev.tracks || []).filter((t) => t.id !== trackId),
            }));
            setSelectedTrackIds((prev) => prev.filter((id) => id !== trackId));
            notify('Dosya silindi.');
            loadMedia();
        } catch (err) {
            notify(err.message, 'error');
        } finally {
            setDeletingTrackId(null);
        }
    };

    const toggleTrackSelection = (trackId) => {
        setSelectedTrackIds((prev) =>
            prev.includes(trackId) ? prev.filter((id) => id !== trackId) : [...prev, trackId],
        );
    };

    const toggleAllTracksSelection = () => {
        const allIds = tracksModalMeta.filteredTracks
            .filter((t) => !t.is_renaming)
            .map((t) => t.id);
        setSelectedTrackIds((prev) => (prev.length === allIds.length && allIds.length > 0 ? [] : allIds));
    };

    const handleBulkDeleteTracks = async () => {
        if (selectedTrackIds.length === 0 || bulkDeletingTracks) return;
        if (!confirm(`Seçili ${selectedTrackIds.length} ses sürümünü ve sunucudaki dosyalarını silmek istediğinize emin misiniz?`)) return;
        setBulkDeletingTracks(true);
        try {
            const res = await api.post('/admin/tracks/bulk-delete', { ids: selectedTrackIds });
            const deletedIds = res.deleted_ids || [];
            setTracksModalItem((prev) =>
                prev
                    ? {
                        ...prev,
                        tracks: (prev.tracks || []).filter((t) => !deletedIds.includes(t.id)),
                    }
                    : prev,
            );
            setSelectedTrackIds((prev) => prev.filter((id) => !deletedIds.includes(id)));
            notify(res.message || `${deletedIds.length} Dosya silindi.`);
            loadMedia();
        } catch (err) {
            notify(err.message, 'error');
        } finally {
            setBulkDeletingTracks(false);
        }
    };

    const handleBulkRetryTracks = async (mode = 'failed') => {
        if (!tracksModalItem || bulkRetryingTracks) return;
        const useSelected = mode === 'selected';
        if (useSelected && selectedTrackIds.length === 0) return;
        setBulkRetryingTracks(true);
        try {
            const payload = useSelected
                ? { ids: selectedTrackIds }
                : { retry_all: true, media_item_id: tracksModalItem.id };
            const res = await api.post('/admin/tracks/bulk-retry-analysis', payload);
            const targetIdSet = useSelected ? new Set(selectedTrackIds) : null;
            setTracksModalItem((prev) =>
                prev
                    ? {
                        ...prev,
                        tracks: (prev.tracks || []).map((t) => {
                            const shouldUpdate = useSelected
                                ? targetIdSet.has(t.id)
                                : ['failed', 'cancelled'].includes(t.probe_status);
                            return shouldUpdate
                                ? {
                                    ...t,
                                    probe_status: 'pending',
                                    probe_progress: 0,
                                    probe_stage: 'Analiz tekrar kuyruğa alındı',
                                }
                                : t;
                        }),
                    }
                    : prev,
            );
            if (useSelected) {
                setSelectedTrackIds([]);
            }
            notify(res.message || 'Analiz tekrar kuyruğa alındı.');
            loadMedia();
        } catch (err) {
            notify(err.message || 'Toplu analiz tekrar başlatılamadı.', 'error');
        } finally {
            setBulkRetryingTracks(false);
        }
    };

    useEffect(() => {
        setTrackRenderLimit(40);
    }, [tracksModalItem?.id, trackSearch, trackSeasonFilter, trackStatusFilter]);

    const tracksModalMeta = useMemo(() => {
        const allTracks = tracksModalItem?.tracks || [];
        const seasonNumbers = [...new Set(allTracks.map((t) => t.season_number).filter(Boolean))].sort((a, b) => a - b);
        const activeProbeCount = allTracks.filter((t) => t.probe_status === 'pending' || t.probe_status === 'scanning').length;
        const failedTrackCount = allTracks.filter((t) => t.probe_status === 'failed').length;
        const isUnanalyzedTrack = (t) =>
            ['pending', 'scanning', 'cancelled'].includes(t.probe_status)
            || t.bitrate === 'Analiz bekleniyor'
            || t.channels === '-';
        const unanalyzedTrackCount = allTracks.filter(isUnanalyzedTrack).length;
        const q = trackSearch.trim().toLowerCase();
        const filteredTracks = allTracks
            .filter((t) => {
                if (trackStatusFilter === 'failed' && t.probe_status !== 'failed') {
                    return false;
                }
                if (trackStatusFilter === 'unanalyzed' && !isUnanalyzedTrack(t)) {
                    return false;
                }
                if (trackSeasonFilter !== 'all' && Number(t.season_number) !== Number(trackSeasonFilter)) {
                    return false;
                }
                if (!q) return true;
                return `${t.title || ''} ${t.episode_code || ''} ${t.file_name || ''} ${t.codec || ''} ${t.channels || ''} ${t.bitrate || ''} ${t.audio_source || ''} ${t.edition || ''} ${t.probe_stage || ''}`
                    .toLowerCase()
                    .includes(q);
            })
            .sort((a, b) => {
                const epA = parseTrackEpisodeOrder(a);
                const epB = parseTrackEpisodeOrder(b);
                const sDiff = epA.season - epB.season;
                if (sDiff !== 0) return sDiff;
                const eDiff = epA.episode - epB.episode;
                if (eDiff !== 0) return eDiff;
                const diff = trackQualityScore(b) - trackQualityScore(a);
                if (diff !== 0) return diff;
                return (Number(a.id) || 0) - (Number(b.id) || 0);
            });
        return { allTracks, seasonNumbers, activeProbeCount, failedTrackCount, unanalyzedTrackCount, filteredTracks };
    }, [tracksModalItem?.tracks, trackSearch, trackSeasonFilter, trackStatusFilter]);

    return (
        <AdminLayout
            title="İçerikler"
            subtitle="Film ve dizi içeriklerini ekleyin, düzenleyin, IMDb künyelerini ve ses sürümlerini yönetin"
        >
            <div className="flex flex-wrap items-center justify-between gap-4">
                <div className="flex flex-wrap items-center gap-2.5 w-full sm:w-auto flex-1">
                    <input
                        type="text"
                        value={search}
                        onChange={(e) => setSearch(e.target.value)}
                        placeholder="İçerik, IMDb ID veya ses dosyası ara..."
                        className="bg-[#1f2830] border border-[#2a343c] rounded-[14px] px-4 py-2.5 text-[14px] text-[#f9f8ff] placeholder-[#959ca3] outline-none focus:border-[#f5c518] w-full sm:w-96"
                    />
                    <button
                        type="button"
                        onClick={() => setFiltersOpen((prev) => !prev)}
                        className={`px-3.5 py-2.5 rounded-[14px] text-[13px] font-semibold border flex items-center gap-2 cursor-pointer transition-colors ${filtersOpen || activeFilterCount > 0
                                ? 'bg-[#f5c518]/15 border-[#f5c518]/45 text-[#f5c518]'
                                : 'bg-[#1f2830] hover:bg-[#263038] border-[#2a343c] text-[#d1d5db]'
                            }`}
                    >
                        <SlidersHorizontal className="size-4" />
                        <span>Filtrele</span>
                        {activeFilterCount > 0 && (
                            <span className="px-1.5 py-0.5 rounded-[6px] text-[11px] font-bold bg-[#f5c518] text-[#0e1518]">
                                {activeFilterCount}
                            </span>
                        )}
                    </button>
                    {activeFilterCount > 0 && (
                        <button
                            type="button"
                            onClick={resetMediaFilters}
                            className="px-3 py-2.5 rounded-[14px] text-[12px] font-semibold bg-[#1f2830] hover:bg-[#263038] border border-[#2a343c] text-[#959ca3] hover:text-[#f9f8ff] flex items-center gap-1.5 cursor-pointer transition-colors"
                        >
                            <RotateCcw className="size-3.5" />
                            <span>Temizle</span>
                        </button>
                    )}
                </div>
                <div className="flex flex-wrap items-center gap-2.5">
                    {canDeleteMedia && selectedMediaIds.length > 0 && (
                        <button
                            type="button"
                            onClick={openBulkDeleteConfirm}
                            disabled={bulkDeletingMedia}
                            className="bg-[#ef4444]/15 hover:bg-[#ef4444]/25 border border-[#ef4444]/35 text-[#f87171] font-semibold text-[13px] px-4 py-2.5 rounded-[14px] flex items-center gap-2 cursor-pointer disabled:opacity-60"
                        >
                            {bulkDeletingMedia ? (
                                <Loader2 className="size-4 animate-spin" />
                            ) : (
                                <Trash2 className="size-4" />
                            )}
                            {bulkDeletingMedia
                                ? 'Siliniyor...'
                                : `Seçilenleri Sil (${selectedMediaIds.length})`}
                        </button>
                    )}
                    {canSyncImdb && (
                        <button
                            type="button"
                            onClick={handleRefreshRatings}
                            disabled={refreshingRatings}
                            className="bg-[#1f2830] hover:bg-[#263038] border border-[#2a343c] disabled:opacity-60 text-[#f9f8ff] font-semibold text-[13px] px-4 py-2.5 rounded-[14px] flex items-center gap-2 cursor-pointer"
                        >
                            <RefreshCw className={`size-4 text-[#f5c518] ${refreshingRatings ? 'animate-spin' : ''}`} />
                            {refreshingRatings ? 'Puanlar Güncelleniyor...' : 'IMDb Puanlarını Güncelle'}
                        </button>
                    )}
                    {canCreateMedia && (
                        <button
                            onClick={openCreate}
                            className="bg-[#f5c518] hover:brightness-105 text-[#0e1518] font-bold text-[13px] px-5 py-2.5 rounded-[14px] flex items-center gap-2 cursor-pointer"
                        >
                            <Plus className="size-4" />
                            Yeni İçerik Ekle
                        </button>
                    )}
                </div>
            </div>

            {filtersOpen && (
                <div
                    className="fixed inset-0 z-50 flex items-center justify-center bg-black/80 p-3 sm:p-5"
                    onClick={() => setFiltersOpen(false)}
                >
                    <div
                        className="bg-[#161d23] border border-[#2a343c] rounded-[20px] w-full max-w-4xl max-h-[90vh] flex flex-col shadow-2xl"
                        onClick={(e) => e.stopPropagation()}
                    >
                        <div className="flex flex-wrap items-center justify-between gap-3 border-b border-[#2a343c] px-5 py-4 shrink-0">
                            <div className="flex items-center gap-2.5">
                                <SlidersHorizontal className="size-4 text-[#f5c518]" />
                                <h3 className="text-[15px] font-bold text-[#f9f8ff]">Filtreleme Seçenekleri</h3>
                                {activeFilterCount > 0 && (
                                    <span className="px-2 py-0.5 rounded-[6px] text-[11px] font-bold bg-[#f5c518]/15 text-[#f5c518]">
                                        {activeFilterCount} aktif filtre
                                    </span>
                                )}
                            </div>
                            <button
                                type="button"
                                onClick={() => setFiltersOpen(false)}
                                className="p-1.5 rounded-[10px] bg-[#1f2830] hover:bg-[#263038] text-[#959ca3] hover:text-[#f9f8ff] cursor-pointer"
                                title="Kapat"
                            >
                                <X className="size-4" />
                            </button>
                        </div>

                        <div className="overflow-y-auto p-5 space-y-5">
                            {/* Hızlı Tarama / Analiz Filtreleri */}
                            <div className="flex flex-wrap items-center gap-2.5">
                                <button
                                    type="button"
                                    onClick={() =>
                                        updateMediaFilter(
                                            'probe_status',
                                            mediaFilters.probe_status === 'failed' ? 'all' : 'failed'
                                        )
                                    }
                                    className={`px-3.5 py-2 rounded-[12px] text-[13px] font-semibold border flex items-center gap-2 cursor-pointer transition-colors ${mediaFilters.probe_status === 'failed'
                                            ? 'bg-[#ef4444]/20 border-[#ef4444]/50 text-[#f87171]'
                                            : 'bg-[#1f2830] hover:bg-[#263038] border-[#2a343c] text-[#d1d5db]'
                                        }`}
                                >
                                    <AlertTriangle
                                        className={`size-4 ${mediaFilters.probe_status === 'failed' || failedMediaCount > 0
                                                ? 'text-[#f87171]'
                                                : 'text-[#959ca3]'
                                            }`}
                                    />
                                    <span>Tarama Hatası Olanlar</span>
                                    {failedMediaCount > 0 && (
                                        <span
                                            className={`px-1.5 py-0.5 rounded-[6px] text-[11px] font-bold ${mediaFilters.probe_status === 'failed'
                                                    ? 'bg-[#ef4444]/30 text-[#fecaca]'
                                                    : 'bg-[#ef4444]/15 text-[#f87171]'
                                                }`}
                                        >
                                            {failedMediaCount}
                                        </span>
                                    )}
                                </button>
                                <button
                                    type="button"
                                    onClick={() =>
                                        updateMediaFilter(
                                            'probe_status',
                                            mediaFilters.probe_status === 'unanalyzed' ? 'all' : 'unanalyzed'
                                        )
                                    }
                                    className={`px-3.5 py-2 rounded-[12px] text-[13px] font-semibold border flex items-center gap-2 cursor-pointer transition-colors ${mediaFilters.probe_status === 'unanalyzed'
                                            ? 'bg-amber-500/20 border-amber-500/50 text-amber-300'
                                            : 'bg-[#1f2830] hover:bg-[#263038] border-[#2a343c] text-[#d1d5db]'
                                        }`}
                                >
                                    <Clock
                                        className={`size-4 ${mediaFilters.probe_status === 'unanalyzed' || unanalyzedMediaCount > 0
                                                ? 'text-amber-300'
                                                : 'text-[#959ca3]'
                                            }`}
                                    />
                                    <span>Analiz Yapılmamışlar</span>
                                    {unanalyzedMediaCount > 0 && (
                                        <span
                                            className={`px-1.5 py-0.5 rounded-[6px] text-[11px] font-bold ${mediaFilters.probe_status === 'unanalyzed'
                                                    ? 'bg-amber-500/30 text-amber-100'
                                                    : 'bg-amber-500/15 text-amber-300'
                                                }`}
                                        >
                                            {unanalyzedMediaCount}
                                        </span>
                                    )}
                                </button>
                            </div>

                            {/* Genel İçerik Filtreleri */}
                            <div className="space-y-2.5 pt-2 border-t border-[#2a343c]/70">
                                <p className="text-[11px] font-bold uppercase tracking-wider text-[#959ca3]">Genel Filtreler</p>
                                <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
                            <div>
                                <label className="block text-[11px] font-semibold text-[#959ca3] mb-1">İçerik Türü</label>
                                <select
                                    value={mediaFilters.type}
                                    onChange={(e) => updateMediaFilter('type', e.target.value)}
                                    className="w-full bg-[#1f2830] border border-[#2a343c] rounded-[12px] px-3 py-2 text-[13px] text-[#f9f8ff] outline-none focus:border-[#f5c518]"
                                >
                                    <option value="all">Tümü</option>
                                    <option value="movie">Film</option>
                                    <option value="series">Dizi</option>
                                    <option value="documentary">Belgesel</option>
                                </select>
                            </div>
                            <div>
                                <label className="block text-[11px] font-semibold text-[#959ca3] mb-1">Yayın Durumu</label>
                                <select
                                    value={mediaFilters.status}
                                    onChange={(e) => updateMediaFilter('status', e.target.value)}
                                    className="w-full bg-[#1f2830] border border-[#2a343c] rounded-[12px] px-3 py-2 text-[13px] text-[#f9f8ff] outline-none focus:border-[#f5c518]"
                                >
                                    <option value="all">Tümü</option>
                                    <option value="published">Yayında</option>
                                    <option value="draft">Taslak</option>
                                </select>
                            </div>
                            <div>
                                <label className="block text-[11px] font-semibold text-[#959ca3] mb-1">Ses Sürümü Varlığı</label>
                                <select
                                    value={mediaFilters.has_tracks}
                                    onChange={(e) => updateMediaFilter('has_tracks', e.target.value)}
                                    className="w-full bg-[#1f2830] border border-[#2a343c] rounded-[12px] px-3 py-2 text-[13px] text-[#f9f8ff] outline-none focus:border-[#f5c518]"
                                >
                                    <option value="all">Tümü</option>
                                    <option value="with">Sürümü Olanlar</option>
                                    <option value="without">Sürümü Olmayanlar</option>
                                </select>
                            </div>
                        </div>
                    </div>

                    {/* Sese Özel Filtreler */}
                    <div className="space-y-2.5 pt-1 border-t border-[#2a343c]/70">
                        <p className="text-[11px] font-bold uppercase tracking-wider text-[#f5c518]">Sese Özel Filtreler</p>
                        <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 xl:grid-cols-5 gap-3">
                            <div>
                                <label className="block text-[11px] font-semibold text-[#959ca3] mb-1">Analiz / Tarama Durumu</label>
                                <select
                                    value={mediaFilters.probe_status}
                                    onChange={(e) => updateMediaFilter('probe_status', e.target.value)}
                                    className="w-full bg-[#1f2830] border border-[#2a343c] rounded-[12px] px-3 py-2 text-[13px] text-[#f9f8ff] outline-none focus:border-[#f5c518]"
                                >
                                    <option value="all">Tümü</option>
                                    <option value="done">Tamamlandı</option>
                                    <option value="failed">Tarama Hatası {failedMediaCount > 0 ? `(${failedMediaCount})` : ''}</option>
                                    <option value="unanalyzed">Analiz Yapılmamış {unanalyzedMediaCount > 0 ? `(${unanalyzedMediaCount})` : ''}</option>
                                    <option value="pending">Beklemede</option>
                                    <option value="scanning">Taranıyor</option>
                                    <option value="cancelled">İptal Edildi</option>
                                </select>
                            </div>
                            <div>
                                <label className="block text-[11px] font-semibold text-[#959ca3] mb-1">Ses Kodeği</label>
                                <select
                                    value={mediaFilters.audio_codec}
                                    onChange={(e) => updateMediaFilter('audio_codec', e.target.value)}
                                    className="w-full bg-[#1f2830] border border-[#2a343c] rounded-[12px] px-3 py-2 text-[13px] text-[#f9f8ff] outline-none focus:border-[#f5c518]"
                                >
                                    <option value="all">Tümü</option>
                                    {audioCodecs.map((c) => (
                                        <option key={c.id} value={c.name}>{c.name}</option>
                                    ))}
                                </select>
                            </div>
                            <div>
                                <label className="block text-[11px] font-semibold text-[#959ca3] mb-1">Kanal Düzeni</label>
                                <select
                                    value={mediaFilters.channels}
                                    onChange={(e) => updateMediaFilter('channels', e.target.value)}
                                    className="w-full bg-[#1f2830] border border-[#2a343c] rounded-[12px] px-3 py-2 text-[13px] text-[#f9f8ff] outline-none focus:border-[#f5c518]"
                                >
                                    <option value="all">Tümü</option>
                                    {channelFilterOptions.map((ch) => (
                                        <option key={ch} value={ch}>{ch}</option>
                                    ))}
                                </select>
                            </div>
                            <div>
                                <label className="block text-[11px] font-semibold text-[#959ca3] mb-1">Ses Kaynağı</label>
                                <select
                                    value={mediaFilters.audio_source}
                                    onChange={(e) => updateMediaFilter('audio_source', e.target.value)}
                                    className="w-full bg-[#1f2830] border border-[#2a343c] rounded-[12px] px-3 py-2 text-[13px] text-[#f9f8ff] outline-none focus:border-[#f5c518]"
                                >
                                    <option value="all">Tümü</option>
                                    {audioSources.map((s) => (
                                        <option key={s.id} value={s.name}>{s.name}</option>
                                    ))}
                                </select>
                            </div>
                            <div>
                                <label className="block text-[11px] font-semibold text-[#959ca3] mb-1">Kaynak / Video Sürümü</label>
                                <select
                                    value={mediaFilters.source_release}
                                    onChange={(e) => updateMediaFilter('source_release', e.target.value)}
                                    className="w-full bg-[#1f2830] border border-[#2a343c] rounded-[12px] px-3 py-2 text-[13px] text-[#f9f8ff] outline-none focus:border-[#f5c518]"
                                >
                                    <option value="all">Tümü</option>
                                    {sourceReleaseOptions.map((sr) => (
                                        <option key={sr} value={sr}>{sr}</option>
                                    ))}
                                </select>
                            </div>
                            <div>
                                <label className="block text-[11px] font-semibold text-[#959ca3] mb-1">FPS Profili</label>
                                <select
                                    value={mediaFilters.fps}
                                    onChange={(e) => updateMediaFilter('fps', e.target.value)}
                                    className="w-full bg-[#1f2830] border border-[#2a343c] rounded-[12px] px-3 py-2 text-[13px] text-[#f9f8ff] outline-none focus:border-[#f5c518]"
                                >
                                    <option value="all">Tümü</option>
                                    {fpsProfiles.map((f) => (
                                        <option key={f.id} value={f.name}>{f.name}</option>
                                    ))}
                                </select>
                            </div>
                            <div>
                                <label className="block text-[11px] font-semibold text-[#959ca3] mb-1">Ses Edisyonu</label>
                                <select
                                    value={mediaFilters.audio_edition}
                                    onChange={(e) => updateMediaFilter('audio_edition', e.target.value)}
                                    className="w-full bg-[#1f2830] border border-[#2a343c] rounded-[12px] px-3 py-2 text-[13px] text-[#f9f8ff] outline-none focus:border-[#f5c518]"
                                >
                                    <option value="all">Tümü</option>
                                    {audioEditions.map((ed) => (
                                        <option key={ed.id} value={ed.name}>{ed.name}</option>
                                    ))}
                                </select>
                            </div>
                            <div>
                                <label className="block text-[11px] font-semibold text-[#959ca3] mb-1">Örnekleme Hızı</label>
                                <select
                                    value={mediaFilters.sample_rate}
                                    onChange={(e) => updateMediaFilter('sample_rate', e.target.value)}
                                    className="w-full bg-[#1f2830] border border-[#2a343c] rounded-[12px] px-3 py-2 text-[13px] text-[#f9f8ff] outline-none focus:border-[#f5c518]"
                                >
                                    <option value="all">Tümü</option>
                                    {sampleRateFilterOptions.map((sr) => (
                                        <option key={sr} value={sr}>{sr}</option>
                                    ))}
                                </select>
                            </div>
                            <div>
                                <label className="block text-[11px] font-semibold text-[#959ca3] mb-1">Altyazı Durumu</label>
                                <select
                                    value={mediaFilters.has_subtitles}
                                    onChange={(e) => updateMediaFilter('has_subtitles', e.target.value)}
                                    className="w-full bg-[#1f2830] border border-[#2a343c] rounded-[12px] px-3 py-2 text-[13px] text-[#f9f8ff] outline-none focus:border-[#f5c518]"
                                >
                                    <option value="all">Tümü</option>
                                    <option value="with">Altyazılı Sürüm İçeren</option>
                                    <option value="without">Altyazısız Sürüm İçeren</option>
                                </select>
                            </div>
                            <div>
                                <label className="block text-[11px] font-semibold text-[#959ca3] mb-1">İndirme Gecikmesi</label>
                                <select
                                    value={mediaFilters.delay_status}
                                    onChange={(e) => updateMediaFilter('delay_status', e.target.value)}
                                    className="w-full bg-[#1f2830] border border-[#2a343c] rounded-[12px] px-3 py-2 text-[13px] text-[#f9f8ff] outline-none focus:border-[#f5c518]"
                                >
                                    <option value="all">Tümü</option>
                                    <option value="delayed">Gecikmeli Sürüm İçeren</option>
                                    <option value="no_delay">Gecikmesiz Sürüm İçeren</option>
                                </select>
                            </div>
                            <div>
                                <label className="block text-[11px] font-semibold text-[#959ca3] mb-1">Depolama Sunucusu</label>
                                <select
                                    value={mediaFilters.gateway_server_id}
                                    onChange={(e) => updateMediaFilter('gateway_server_id', e.target.value)}
                                    className="w-full bg-[#1f2830] border border-[#2a343c] rounded-[12px] px-3 py-2 text-[13px] text-[#f9f8ff] outline-none focus:border-[#f5c518]"
                                >
                                    <option value="all">Tümü</option>
                                    <option value="local">Yerel Depolama</option>
                                    {(filterOptions.gateways || []).map((gw) => (
                                        <option key={gw.id} value={String(gw.id)}>{gw.name}</option>
                                    ))}
                                </select>
                            </div>
                            <div>
                                <label className="block text-[11px] font-semibold text-[#959ca3] mb-1">Bitrate</label>
                                <input
                                    type="text"
                                    value={mediaFilters.bitrate}
                                    onChange={(e) => updateMediaFilter('bitrate', e.target.value)}
                                    placeholder="Örn: 640 kbps, 1509..."
                                    className="w-full bg-[#1f2830] border border-[#2a343c] rounded-[12px] px-3 py-2 text-[13px] text-[#f9f8ff] placeholder-[#959ca3]/60 outline-none focus:border-[#f5c518]"
                                />
                            </div>
                            <div>
                                <label className="block text-[11px] font-semibold text-[#959ca3] mb-1">Rip Grubu</label>
                                <input
                                    type="text"
                                    list="admin-media-rip-groups"
                                    value={mediaFilters.rip_group}
                                    onChange={(e) => updateMediaFilter('rip_group', e.target.value)}
                                    placeholder="Örn: BigDVD..."
                                    className="w-full bg-[#1f2830] border border-[#2a343c] rounded-[12px] px-3 py-2 text-[13px] text-[#f9f8ff] placeholder-[#959ca3]/60 outline-none focus:border-[#f5c518]"
                                />
                                <datalist id="admin-media-rip-groups">
                                    {(filterOptions.rip_groups || []).map((rg) => (
                                        <option key={rg} value={rg} />
                                    ))}
                                </datalist>
                            </div>
                            <div>
                                <label className="block text-[11px] font-semibold text-[#959ca3] mb-1">Alt Kaynak</label>
                                <input
                                    type="text"
                                    value={mediaFilters.audio_sub_source}
                                    onChange={(e) => updateMediaFilter('audio_sub_source', e.target.value)}
                                    placeholder="Alt kaynak ara..."
                                    className="w-full bg-[#1f2830] border border-[#2a343c] rounded-[12px] px-3 py-2 text-[13px] text-[#f9f8ff] placeholder-[#959ca3]/60 outline-none focus:border-[#f5c518]"
                                />
                            </div>
                        </div>
                    </div>
                        </div>

                        <div className="flex items-center justify-between gap-3 border-t border-[#2a343c] px-5 py-3.5 shrink-0">
                            {activeFilterCount > 0 ? (
                                <button
                                    type="button"
                                    onClick={resetMediaFilters}
                                    className="px-3.5 py-2 rounded-[12px] text-[13px] font-semibold bg-[#1f2830] hover:bg-[#263038] border border-[#2a343c] text-[#d1d5db] flex items-center gap-1.5 cursor-pointer"
                                >
                                    <RotateCcw className="size-3.5" />
                                    Tümünü Sıfırla
                                </button>
                            ) : (
                                <span className="text-[12px] text-[#959ca3]">Seçilen filtreler anlık uygulanır</span>
                            )}
                            <button
                                type="button"
                                onClick={() => setFiltersOpen(false)}
                                className="px-5 py-2 rounded-[12px] text-[13px] font-bold bg-[#f5c518] hover:brightness-105 text-[#0e1518] cursor-pointer"
                            >
                                Kapat
                            </button>
                        </div>
                    </div>
                </div>
            )}

            {(() => {
                const currentPage = Math.min(page, totalPages);
                const pagedItems = items;
                const pagedIds = pagedItems.map((item) => item.id);
                const allPageSelected = pagedIds.length > 0 && pagedIds.every((id) => selectedMediaIds.includes(id));

                return (
                    <>
                        <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] overflow-x-auto">
                            <table className="w-full text-left border-collapse">
                                <thead>
                                    <tr className="border-b border-[#2a343c] text-[12px] text-[#959ca3]">
                                        {canDeleteMedia && (
                                            <th className="py-3.5 pl-4 pr-2 w-10">
                                                <input
                                                    type="checkbox"
                                                    checked={allPageSelected}
                                                    onChange={() => togglePageMediaSelection(pagedIds)}
                                                    disabled={bulkDeletingMedia || pagedIds.length === 0}
                                                    aria-label="Sayfadaki tüm içerikleri seç"
                                                    className="accent-[#f5c518] size-3.5 cursor-pointer"
                                                />
                                            </th>
                                        )}
                                        <th className="py-3.5 px-4 font-semibold">İçerik</th>
                                        <th className="py-3.5 px-4 font-semibold">Tür</th>
                                        <th className="py-3.5 px-4 font-semibold">Format / FPS</th>
                                        <th className="py-3.5 px-4 font-semibold">Durum</th>
                                        <th className="py-3.5 px-4 font-semibold">İndirme</th>
                                        <th className="py-3.5 px-4 font-semibold text-right">İşlemler</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-[#2a343c]/60 text-[13px]">
                                    {pagedItems.map((item) => (
                                        <MediaTableRow
                                            key={item.id}
                                            item={item}
                                            isSelected={selectedMediaIds.includes(item.id)}
                                            canEditMedia={canEditMedia}
                                            canDeleteMedia={canDeleteMedia}
                                            bulkDeletingMedia={bulkDeletingMedia}
                                            onToggleSelect={toggleMediaSelection}
                                            onOpenTracks={openTracksModal}
                                            onOpenEdit={openEdit}
                                            onOpenDelete={openSingleDeleteConfirm}
                                        />
                                    ))}
                                </tbody>
                            </table>
                        </div>

                        <Pagination
                            page={currentPage}
                            totalPages={totalPages}
                            onPageChange={setPage}
                        />
                    </>
                );
            })()}

            {/* Create / Edit Media Modal */}
            {modalOpen && (
                <div
                    onClick={(e) => {
                        if (e.target === e.currentTarget) setModalOpen(false);
                    }}
                    className="fixed inset-0 z-50 flex items-center justify-center bg-black/80 p-3 sm:p-5"
                >
                    <form
                        onSubmit={handleSave}
                        className="bg-[#161e24] border border-[#2a343c] rounded-[22px] w-full max-w-5xl max-h-[90vh] flex flex-col overflow-hidden shadow-2xl"
                    >
                        {/* Sticky Header + Quick IMDb Sync */}
                        <div className="px-5 sm:px-6 py-4 border-b border-[#2a343c] bg-[#131a20] flex flex-col sm:flex-row sm:items-center justify-between gap-3 shrink-0">
                            <div className="flex items-center justify-between gap-3">
                                <div className="flex items-center gap-2.5 min-w-0">
                                    <h3 className="font-bold text-[18px] text-[#f9f8ff] truncate">
                                        {editingId ? 'İçeriği Düzenle' : 'Yeni İçerik Ekle'}
                                    </h3>
                                    {form.title && (
                                        <span className="hidden md:inline-block text-[12px] text-[#959ca3] truncate max-w-[220px]">
                                            — {form.title}
                                        </span>
                                    )}
                                </div>
                                <button
                                    type="button"
                                    onClick={() => setModalOpen(false)}
                                    aria-label="Kapat"
                                    className="sm:hidden text-[#959ca3] hover:text-[#f9f8ff] p-1 rounded-[8px] hover:bg-[#1f2830] cursor-pointer"
                                >
                                    <X className="size-5" />
                                </button>
                            </div>

                            <div className="flex items-center gap-2">
                                <div className="flex items-center flex-1 sm:flex-initial bg-[#161e24] border border-[#2a343c] focus-within:border-[#f5c518] rounded-[11px] overflow-hidden">
                                    <span className="pl-3 pr-1.5 text-[11px] font-semibold text-[#f5c518] shrink-0">
                                        IMDb
                                    </span>
                                    <input
                                        type="text"
                                        value={imdbInput}
                                        onChange={(e) => setImdbInput(e.target.value)}
                                        onKeyDown={(e) => {
                                            if (e.key === 'Enter') {
                                                e.preventDefault();
                                                handleFetchImdb();
                                            }
                                        }}
                                        placeholder="tt15239678"
                                        className="w-full sm:w-36 bg-transparent py-1.5 pr-2 text-[12px] text-[#f9f8ff] placeholder-[#6b747d] outline-none"
                                    />
                                    <button
                                        type="button"
                                        disabled={fetchingImdb}
                                        onClick={handleFetchImdb}
                                        className="bg-[#f5c518] hover:brightness-105 disabled:opacity-60 text-[#0e1518] font-bold text-[12px] px-3 py-1.5 flex items-center gap-1.5 cursor-pointer shrink-0 transition-all"
                                    >
                                        {fetchingImdb ? (
                                            <>
                                                <Loader2 className="size-3.5 animate-spin" />
                                                Çekiliyor
                                            </>
                                        ) : (
                                            <>
                                                <DownloadCloud className="size-3.5" />
                                                Veri Çek
                                            </>
                                        )}
                                    </button>
                                </div>
                                <button
                                    type="button"
                                    onClick={() => setModalOpen(false)}
                                    aria-label="Kapat"
                                    className="hidden sm:flex text-[#959ca3] hover:text-[#f9f8ff] p-1.5 rounded-[10px] hover:bg-[#1f2830] cursor-pointer transition-colors"
                                >
                                    <X className="size-5" />
                                </button>
                            </div>
                        </div>

                        {/* Scrollable Two-Column Body */}
                        <div className="flex-1 overflow-y-auto p-5 sm:p-6">
                            <div className="grid grid-cols-1 lg:grid-cols-12 gap-6 items-start">
                                {/* Left Column: Poster, Preview, Carousel Focal Point, Cast, Publish Check */}
                                <div className="lg:col-span-5 flex flex-col gap-4">
                                    {/* Live Summary Card */}
                                    <div className="bg-[#1b242c] border border-[#2a343c] rounded-[16px] p-3.5 flex gap-3.5 items-start">
                                        {form.poster_url ? (
                                            <img
                                                src={form.poster_url}
                                                alt={form.title || 'Poster'}
                                                className="w-20 h-28 rounded-[10px] object-cover border border-[#2a343c] bg-[#0e1518] shrink-0"
                                            />
                                        ) : (
                                            <div className="w-20 h-28 rounded-[10px] bg-[#131a20] border border-dashed border-[#2a343c] flex items-center justify-center text-[11px] text-[#6b747d] text-center px-2 shrink-0">
                                                Afiş Yok
                                            </div>
                                        )}
                                        <div className="min-w-0 flex-1 flex flex-col gap-1.5">
                                            <div className="flex items-start justify-between gap-2">
                                                <span className="font-bold text-[15px] text-[#f9f8ff] leading-snug line-clamp-2">
                                                    {form.title || 'İçerik Başlığı'}
                                                </span>
                                                {form.imdb_rating !== '' && form.imdb_rating !== null && (
                                                    <span className="text-[11px] font-bold text-[#0e1518] bg-[#f5c518] px-2 py-0.5 rounded-[6px] shrink-0">
                                                        IMDb {form.imdb_rating}
                                                    </span>
                                                )}
                                            </div>
                                            <div className="text-[12px] text-[#959ca3] flex flex-wrap gap-x-2 gap-y-0.5">
                                                <span>{form.type === 'series' ? 'Dizi' : form.type === 'documentary' ? 'Belgesel' : 'Film'}</span>
                                                {form.release_year && <span>• {form.release_year}</span>}
                                                {form.runtime_minutes && <span>• {form.runtime_minutes} dk</span>}
                                            </div>
                                            {form.genres?.length > 0 && (
                                                <div className="flex flex-wrap gap-1 pt-0.5">
                                                    {form.genres.slice(0, 4).map((g, idx) => (
                                                        <span key={idx} className="bg-[#263038] text-[#d1d5db] text-[10px] px-2 py-0.5 rounded-[6px]">
                                                            {g}
                                                        </span>
                                                    ))}
                                                    {form.genres.length > 4 && (
                                                        <span className="text-[10px] text-[#959ca3] px-1 py-0.5">
                                                            +{form.genres.length - 4}
                                                        </span>
                                                    )}
                                                </div>
                                            )}
                                        </div>
                                    </div>

                                    {/* Poster URL / Upload */}
                                    <div className="flex flex-col gap-1.5 text-[13px]">
                                        <span className="text-[11px] font-medium text-[#959ca3]">Poster URL / Manuel Afiş</span>
                                        <div className="flex items-center gap-2">
                                            <input
                                                type="text"
                                                value={form.poster_url}
                                                onChange={(e) => setForm({ ...form, poster_url: e.target.value, backdrop_url: e.target.value })}
                                                placeholder="https://... veya yükleyin"
                                                className="flex-1 min-w-0 bg-[#1f2830] border border-[#2a343c] rounded-[12px] px-3 py-2 text-[12px] text-[#f9f8ff] outline-none focus:border-[#f5c518]"
                                            />
                                            <label
                                                className={`bg-[#1f2830] hover:bg-[#263038] border border-[#2a343c] text-[#f5c518] font-semibold text-[12px] px-3 py-2 rounded-[12px] flex items-center gap-1.5 cursor-pointer shrink-0 transition-colors ${uploadingPoster ? 'opacity-60 pointer-events-none' : ''}`}
                                            >
                                                {uploadingPoster ? (
                                                    <Loader2 className="size-3.5 animate-spin" />
                                                ) : (
                                                    <Upload className="size-3.5" />
                                                )}
                                                {uploadingPoster ? '...' : 'Yükle'}
                                                <input
                                                    type="file"
                                                    accept="image/png,image/jpeg,image/webp,image/gif"
                                                    className="hidden"
                                                    onChange={async (e) => {
                                                        const file = e.target.files?.[0];
                                                        e.target.value = '';
                                                        if (!file) return;
                                                        setUploadingPoster(true);
                                                        try {
                                                            const fd = new FormData();
                                                            fd.append('image', file);
                                                            const res = await api.upload('/admin/media/upload-poster', fd);
                                                            setForm((prev) => ({
                                                                ...prev,
                                                                poster_url: res.url,
                                                                backdrop_url: res.url,
                                                            }));
                                                            notify('Afiş yüklendi. Kaydetmeyi unutmayın.');
                                                        } catch (err) {
                                                            notify(err.message, 'error');
                                                        } finally {
                                                            setUploadingPoster(false);
                                                        }
                                                    }}
                                                />
                                            </label>
                                        </div>
                                    </div>

                                    {/* Carousel Vertical Focal Point */}
                                    {(form.backdrop_url || form.poster_url) && (
                                        <div className="bg-[#1b242c] border border-[#2a343c] rounded-[14px] p-3 flex flex-col gap-2">
                                            <div className="flex items-center justify-between gap-2 text-[12px]">
                                                <span className="text-[#959ca3] font-medium">Carousel Dikey Odak Noktası</span>
                                                <span className="text-[#f5c518] font-semibold tabular-nums">%{form.backdrop_position_y ?? 20}</span>
                                            </div>
                                            <div className="relative w-full h-[104px] rounded-[10px] overflow-hidden border border-[#2a343c] bg-[#0e1518]">
                                                <img
                                                    src={form.backdrop_url || form.poster_url}
                                                    alt="Önizleme"
                                                    style={{ objectPosition: `50% ${form.backdrop_position_y ?? 20}%` }}
                                                    className="size-full object-cover"
                                                />
                                                <div className="absolute inset-0 bg-gradient-to-b from-transparent to-[#0a0f1499]" />
                                                <span className="absolute left-3 bottom-2 text-[12px] font-semibold text-[#f9f8ff] truncate right-3">
                                                    {form.title || 'Carousel Önizleme'}
                                                </span>
                                            </div>
                                            <div className="flex items-center gap-2.5">
                                                <span className="text-[10px] text-[#6b747d] shrink-0">Üst</span>
                                                <input
                                                    type="range"
                                                    min="0"
                                                    max="100"
                                                    step="1"
                                                    value={form.backdrop_position_y ?? 20}
                                                    onChange={(e) => setForm({ ...form, backdrop_position_y: Number(e.target.value) })}
                                                    className="flex-1 accent-[#f5c518] cursor-pointer"
                                                />
                                                <span className="text-[10px] text-[#6b747d] shrink-0">Alt</span>
                                            </div>
                                        </div>
                                    )}

                                    {/* Cast List */}
                                    {form.cast_list?.length > 0 && (
                                        <div className="bg-[#1b242c] border border-[#2a343c] rounded-[14px] p-3 flex flex-col gap-2">
                                            <div className="flex items-center justify-between text-[11px]">
                                                <span className="font-medium text-[#959ca3]">Oyuncu Kadrosu</span>
                                                <span className="text-[#6b747d]">{form.cast_list.length} kişi</span>
                                            </div>
                                            <div className="flex flex-wrap gap-1.5 max-h-28 overflow-y-auto pr-1">
                                                {form.cast_list.map((c, idx) => (
                                                    <span
                                                        key={idx}
                                                        className="bg-[#263038] text-[#f9f8ff] text-[11px] pl-1 pr-2 py-0.5 rounded-[8px] flex items-center gap-1.5"
                                                    >
                                                        {c.photo && (
                                                            <img
                                                                src={c.photo}
                                                                alt={c.name}
                                                                className="size-4 rounded-full object-cover shrink-0"
                                                            />
                                                        )}
                                                        <span>{c.name}</span>
                                                    </span>
                                                ))}
                                            </div>
                                        </div>
                                    )}

                                    {/* Pre-publish Check */}
                                    {form.status === 'published' && (
                                        <section className="bg-[#1b242c] border border-[#2a343c] rounded-[14px] p-3 text-[12px]">
                                            <h4 className="font-semibold text-[#f9f8ff] mb-1">Yayın öncesi kontrol</h4>
                                            {publishCheckError ? (
                                                <p role="alert" className="text-red-300">{publishCheckError}</p>
                                            ) : !publishCheck ? (
                                                <p className="text-[#959ca3]">Kontrol ediliyor…</p>
                                            ) : publishCheck.warnings.length === 0 ? (
                                                <p className="text-emerald-300">Kontroller tamamlandı.</p>
                                            ) : (
                                                <ul className="text-amber-300 space-y-1">
                                                    {publishCheck.warnings.map((warning, index) => (
                                                        <li key={warning.code + index}>
                                                            {warning.message}
                                                            {warning.files?.length > 0 && (
                                                                <p className="text-[#959ca3] break-words">{warning.files.join(' · ')}</p>
                                                            )}
                                                        </li>
                                                    ))}
                                                </ul>
                                            )}
                                        </section>
                                    )}
                                </div>

                                {/* Right Column: Metadata Form Fields */}
                                <div className="lg:col-span-7 flex flex-col gap-4 text-[13px]">
                                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                        <label className="flex flex-col gap-1">
                                            <span className="text-[11px] font-medium text-[#959ca3]">Başlık *</span>
                                            <input
                                                required
                                                value={form.title}
                                                onChange={(e) => setForm({ ...form, title: e.target.value })}
                                                placeholder="IMDb'den otomatik gelir"
                                                className="bg-[#1f2830] border border-[#2a343c] rounded-[12px] px-3.5 py-2.5 text-[#f9f8ff] outline-none focus:border-[#f5c518]"
                                            />
                                        </label>
                                        <label className="flex flex-col gap-1">
                                            <span className="text-[11px] font-medium text-[#959ca3]">Orijinal Ad</span>
                                            <input
                                                value={form.original_title}
                                                maxLength={255}
                                                onChange={(event) => setForm({ ...form, original_title: event.target.value })}
                                                placeholder="Orijinal başlık"
                                                className="bg-[#1f2830] border border-[#2a343c] rounded-[12px] px-3.5 py-2.5 text-[#f9f8ff] outline-none focus:border-[#f5c518]"
                                            />
                                        </label>
                                    </div>

                                    <div className="grid grid-cols-2 sm:grid-cols-4 gap-3">
                                        <label className="flex flex-col gap-1">
                                            <span className="text-[11px] font-medium text-[#959ca3]">Tür</span>
                                            <select
                                                value={form.type}
                                                onChange={(e) => setForm({ ...form, type: e.target.value })}
                                                className="bg-[#1f2830] border border-[#2a343c] rounded-[12px] px-3 py-2.5 text-[#f9f8ff] outline-none focus:border-[#f5c518]"
                                            >
                                                <option value="movie">Film</option>
                                                <option value="series">Dizi</option>
                                                <option value="documentary">Belgesel</option>
                                            </select>
                                        </label>
                                        <label className="flex flex-col gap-1">
                                            <span className="text-[11px] font-medium text-[#959ca3]">Yıl *</span>
                                            <input
                                                required
                                                value={form.release_year}
                                                onChange={(e) => setForm({ ...form, release_year: e.target.value })}
                                                placeholder="2025"
                                                className="bg-[#1f2830] border border-[#2a343c] rounded-[12px] px-3.5 py-2.5 text-[#f9f8ff] outline-none focus:border-[#f5c518]"
                                            />
                                        </label>
                                        <label className="flex flex-col gap-1">
                                            <span className="text-[11px] font-medium text-[#959ca3]">IMDb Puanı</span>
                                            <input
                                                type="number"
                                                step="0.1"
                                                min="0"
                                                max="10"
                                                value={form.imdb_rating}
                                                onChange={(e) => setForm({ ...form, imdb_rating: e.target.value })}
                                                placeholder="8.4"
                                                className="bg-[#1f2830] border border-[#2a343c] rounded-[12px] px-3.5 py-2.5 text-[#f9f8ff] outline-none focus:border-[#f5c518]"
                                            />
                                        </label>
                                        <label className="flex flex-col gap-1">
                                            <span className="text-[11px] font-medium text-[#959ca3]">Süre (dk)</span>
                                            <input
                                                type="number"
                                                min="1"
                                                value={form.runtime_minutes}
                                                onChange={(e) => setForm({ ...form, runtime_minutes: e.target.value })}
                                                placeholder="120"
                                                className="bg-[#1f2830] border border-[#2a343c] rounded-[12px] px-3.5 py-2.5 text-[#f9f8ff] outline-none focus:border-[#f5c518]"
                                            />
                                        </label>
                                    </div>

                                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                        <label className="flex flex-col gap-1">
                                            <span className="text-[11px] font-medium text-[#959ca3]">IMDb ID</span>
                                            <input
                                                value={form.imdb_id}
                                                onChange={(e) => setForm({ ...form, imdb_id: e.target.value })}
                                                placeholder="tt15239678"
                                                className="bg-[#1f2830] border border-[#2a343c] rounded-[12px] px-3.5 py-2.5 text-[#f9f8ff] outline-none focus:border-[#f5c518]"
                                            />
                                        </label>
                                        <label className="flex flex-col gap-1">
                                            <span className="text-[11px] font-medium text-[#959ca3]">Kategoriler (virgülle)</span>
                                            <input
                                                value={Array.isArray(form.genres) ? form.genres.join(', ') : ''}
                                                onChange={(e) =>
                                                    setForm({
                                                        ...form,
                                                        genres: e.target.value
                                                            .split(',')
                                                            .map((g) => g.trim())
                                                            .filter(Boolean),
                                                    })
                                                }
                                                placeholder="Aksiyon, Gerilim, Drama"
                                                className="bg-[#1f2830] border border-[#2a343c] rounded-[12px] px-3.5 py-2.5 text-[#f9f8ff] outline-none focus:border-[#f5c518]"
                                            />
                                        </label>
                                    </div>

                                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                        <label className="flex flex-col gap-1">
                                            <span className="text-[11px] font-medium text-[#959ca3]">Yönetmen / Yaratıcılar</span>
                                            <input
                                                value={form.director_or_creators}
                                                onChange={(e) => setForm({ ...form, director_or_creators: e.target.value })}
                                                placeholder="IMDb'den otomatik gelir"
                                                className="bg-[#1f2830] border border-[#2a343c] rounded-[12px] px-3.5 py-2.5 text-[#f9f8ff] outline-none focus:border-[#f5c518]"
                                            />
                                        </label>
                                        <label className="flex flex-col gap-1">
                                            <span className="text-[11px] font-medium text-[#959ca3]">Senaryo</span>
                                            <input
                                                value={form.writers}
                                                onChange={(e) => setForm({ ...form, writers: e.target.value })}
                                                placeholder="IMDb'den otomatik gelir"
                                                className="bg-[#1f2830] border border-[#2a343c] rounded-[12px] px-3.5 py-2.5 text-[#f9f8ff] outline-none focus:border-[#f5c518]"
                                            />
                                        </label>
                                    </div>

                                    <label className="flex flex-col gap-1 flex-1">
                                        <span className="text-[11px] font-medium text-[#959ca3]">Özet / Açıklama</span>
                                        <textarea
                                            rows={5}
                                            value={form.description}
                                            onChange={(e) => setForm({ ...form, description: e.target.value })}
                                            placeholder="IMDb'den çekilen film/dizi özeti..."
                                            className="bg-[#1f2830] border border-[#2a343c] rounded-[12px] px-3.5 py-2.5 text-[13px] leading-relaxed text-[#f9f8ff] outline-none focus:border-[#f5c518] resize-y"
                                        />
                                    </label>

                                    <label className="flex flex-col gap-1">
                                        <span className="text-[11px] font-medium text-[#959ca3]">Konu Notu (Opsiyonel)</span>
                                        <textarea
                                            rows={2}
                                            value={form.note}
                                            onChange={(e) => setForm({ ...form, note: e.target.value })}
                                            placeholder="İçerik sayfasında görünecek genel yönetici notu..."
                                            className="bg-[#1f2830] border border-[#2a343c] rounded-[12px] px-3.5 py-2.5 text-[13px] leading-relaxed text-[#f9f8ff] outline-none focus:border-[#f5c518] resize-y"
                                        />
                                    </label>
                                </div>
                            </div>
                        </div>

                        {/* Sticky Footer */}
                        <div className="px-5 sm:px-6 py-3.5 border-t border-[#2a343c] bg-[#131a20] flex flex-wrap items-center justify-between gap-3 shrink-0">
                            <div className="flex flex-wrap items-center gap-4 text-[13px]">
                                <label className="flex items-center gap-2">
                                    <span className="text-[12px] text-[#959ca3]">Durum:</span>
                                    <select
                                        value={form.status}
                                        onChange={(e) => setForm({ ...form, status: e.target.value })}
                                        className="bg-[#1f2830] border border-[#2a343c] rounded-[10px] px-3 py-1.5 text-[12px] text-[#f9f8ff] outline-none focus:border-[#f5c518]"
                                    >
                                        <option value="published">Yayında</option>
                                        <option value="draft">Taslak</option>
                                    </select>
                                </label>
                                <label className="flex items-center gap-2 cursor-pointer text-[12px] text-[#d1d5db] select-none">
                                    <input
                                        type="checkbox"
                                        checked={form.is_featured}
                                        onChange={(e) => setForm({ ...form, is_featured: e.target.checked })}
                                        className="accent-[#f5c518] size-4 rounded cursor-pointer"
                                    />
                                    Öne Çıkan (Hero)
                                </label>
                            </div>

                            <div className="flex items-center gap-2.5 ml-auto">
                                <button
                                    type="button"
                                    onClick={() => setModalOpen(false)}
                                    className="px-4 py-2 rounded-[12px] bg-[#1f2830] hover:bg-[#263038] border border-[#2a343c] text-[#d1d5db] text-[13px] font-semibold cursor-pointer transition-colors"
                                >
                                    İptal
                                </button>
                                <button
                                    type="submit"
                                    className="bg-[#f5c518] hover:brightness-105 text-[#0e1518] font-bold text-[13px] px-5 py-2 rounded-[12px] cursor-pointer transition-all"
                                >
                                    {editingId ? 'Değişiklikleri Kaydet' : 'İçeriği Oluştur'}
                                </button>
                            </div>
                        </div>
                    </form>
                </div>
            )}

            {/* Tracks / Episodes Modal */}
            {tracksModalItem && !(uploadingTracks && uploadMinimized && uploadTargetMedia?.id === tracksModalItem?.id) && (() => {
                const { allTracks, seasonNumbers, activeProbeCount, failedTrackCount, unanalyzedTrackCount, filteredTracks } = tracksModalMeta;
                const isSeries = tracksModalItem.type === 'series' || tracksModalItem.type === 'documentary';
                const uploadExtensions = [...new Set([...allowedExtensions, ...subtitleExtensions])];
                const queuedBytes = selectedFiles.reduce((sum, f) => sum + (f.size || 0), 0);

                return (
                    <div
                        onClick={(e) => {
                            if (e.target === e.currentTarget) closeTracksModal();
                        }}
                        className="fixed inset-0 z-50 flex items-center justify-center bg-black/80 p-3 sm:p-5"
                    >
                        <div className="bg-[#161e24] border border-[#2a343c] rounded-[22px] p-5 sm:p-6 w-full max-w-6xl h-[88vh] max-h-[820px] flex flex-col gap-4 overflow-hidden shadow-2xl">
                            {/* Header */}
                            <div className="flex items-center justify-between gap-3 pb-3 border-b border-[#2a343c] shrink-0">
                                <div className="flex items-center gap-3 min-w-0">
                                    {tracksModalItem.poster_url ? (
                                        <img
                                            src={tracksModalItem.poster_url}
                                            alt=""
                                            className="w-9 h-12 rounded-[8px] object-cover bg-[#0e1518] shrink-0 border border-[#2a343c]"
                                        />
                                    ) : (
                                        <div className="w-9 h-12 rounded-[8px] bg-[#1f2830] flex items-center justify-center shrink-0 border border-[#2a343c]">
                                            <Layers className="size-4 text-[#f5c518]" />
                                        </div>
                                    )}
                                    <div className="min-w-0">
                                        <div className="flex items-center gap-2 flex-wrap">
                                            <h3 className="font-bold text-[17px] sm:text-[18px] text-[#f9f8ff] truncate">
                                                {tracksModalItem.title}
                                            </h3>
                                            <span className="px-2 py-0.5 rounded-[6px] bg-[#1f2830] border border-[#2a343c] text-[10px] font-semibold text-[#d1d5db] shrink-0">
                                                {tracksModalItem.type === 'series' ? 'Dizi' : tracksModalItem.type === 'documentary' ? 'Belgesel' : 'Film'}
                                            </span>
                                            <span className="px-2 py-0.5 rounded-[6px] bg-[#f5c518]/15 text-[#f5c518] text-[11px] font-bold shrink-0 inline-flex items-center gap-1">
                                                {loadingTracksModal && allTracks.length === 0 ? (
                                                    <>
                                                        <Loader2 className="size-3 animate-spin" />
                                                        Yükleniyor
                                                    </>
                                                ) : (
                                                    `${allTracks.length} Sürüm`
                                                )}
                                            </span>
                                            {activeProbeCount > 0 && (
                                                <span className="px-2 py-0.5 rounded-[6px] bg-[#38bdf8]/15 text-[#38bdf8] text-[10px] font-semibold shrink-0 inline-flex items-center gap-1">
                                                    <Loader2 className="size-2.5 animate-spin" />
                                                    {activeProbeCount} analizde
                                                </span>
                                            )}
                                        </div>
                                        <div className="flex items-center gap-2 flex-wrap mt-0.5">
                                            <p className="text-[11px] text-[#959ca3] truncate">
                                                {[tracksModalItem.release_year, tracksModalItem.imdb_id].filter(Boolean).join(' • ') || 'Ses sürümlerini görüntüleyin, düzenleyin ve yeni dosyalar yükleyin'}
                                            </p>
                                            {(tracksModalItem.created_at || tracksModalItem.creator?.name) && (
                                                <span className="text-[10.5px] text-[#959ca3]">
                                                    • Eklendi: {[formatDateTime(tracksModalItem.created_at), tracksModalItem.creator?.name || 'finished'].filter(Boolean).join(' • ')}
                                                </span>
                                            )}
                                            {tracksModalItem.slug && (
                                                <a
                                                    href={`/${tracksModalItem.type === 'series' ? 'series' : 'movie'}/${tracksModalItem.slug}`}
                                                    target="_blank"
                                                    rel="noreferrer"
                                                    className="inline-flex items-center gap-1 px-2 py-0.5 rounded-[6px] bg-[#38bdf8]/15 hover:bg-[#38bdf8]/25 border border-[#38bdf8]/30 text-[#38bdf8] text-[10.5px] font-semibold transition-colors shrink-0"
                                                >
                                                    <ExternalLink className="size-3" />
                                                    <span>Sitede Gör</span>
                                                </a>
                                            )}
                                        </div>
                                    </div>
                                </div>
                                <div className="flex items-center gap-1.5 shrink-0">
                                    {canBumpMedia && (
                                        <button
                                            type="button"
                                            onClick={handleBumpMedia}
                                            disabled={bumpingMedia}
                                            className="flex items-center gap-1.5 px-2.5 py-1.5 rounded-[8px] bg-[#1f2830] hover:bg-[#2a343c] text-[#f9f8ff] hover:text-[#f5c518] text-[11px] font-semibold cursor-pointer disabled:opacity-50 disabled:cursor-wait transition-colors"
                                        >
                                            {bumpingMedia ? <Loader2 className="size-3.5 animate-spin" /> : <ArrowUpToLine className="size-3.5" />}
                                            {bumpingMedia ? 'Taşınıyor...' : 'Listenin üstüne taşı'}
                                        </button>
                                    )}
                                    {canScanDisk && (
                                        <button
                                            type="button"
                                            onClick={handleScanDisk}
                                            disabled={scanningDisk}
                                            className="flex items-center gap-1.5 px-2.5 py-1.5 rounded-[8px] bg-[#1f2830] hover:bg-[#2a343c] text-[#f5c518] text-[11px] font-semibold cursor-pointer disabled:opacity-50 disabled:cursor-wait"
                                        >
                                            {scanningDisk ? <Loader2 className="size-3.5 animate-spin" /> : <HardDrive className="size-3.5" />}
                                            {scanningDisk ? 'Taranıyor...' : 'Disk Tara'}
                                        </button>
                                    )}
                                    {uploadingTracks && uploadTargetMedia?.id === tracksModalItem?.id && (
                                        <button
                                            type="button"
                                            title="Alta Al ve Gezinmeye Devam Et"
                                            onClick={() => {
                                                setUploadMinimized(true);
                                                setTracksModalItem(null);
                                            }}
                                            className="flex items-center gap-1 px-2.5 py-1.5 rounded-[8px] bg-[#1f2830] hover:bg-[#2a343c] text-[#f5c518] text-[11px] font-semibold cursor-pointer"
                                        >
                                            <Minus className="size-3.5" />
                                            Alta Al
                                        </button>
                                    )}
                                    <button
                                        type="button"
                                        onClick={closeTracksModal}
                                        className="text-[#959ca3] hover:text-[#f9f8ff] p-1.5 rounded-[8px] hover:bg-[#1f2830] cursor-pointer"
                                    >
                                        <X className="size-5" />
                                    </button>
                                </div>
                            </div>

                            {/* Split Body */}
                            <div className="flex-1 min-h-0 flex flex-col lg:flex-row gap-5">
                                {/* Left: Searchable & Filterable Track List */}
                                <div className="flex-1 min-w-0 min-h-0 flex flex-col gap-3">
                                    {tracksModalItem.pending_subtitles?.length > 0 && (
                                        <div className="max-h-40 overflow-y-auto rounded-[10px] border border-[#2a343c] p-3 text-[12px]">
                                            <p className="mb-1 font-semibold text-[#f9f8ff]">Ses bekleyen altyazılar</p>
                                            {tracksModalItem.pending_subtitles.map((subtitle) => (
                                                <div key={subtitle.id} className="flex items-center gap-2 py-1 text-[#d1d5db]">
                                                    <span className="shrink-0">S{String(subtitle.season_number).padStart(2, '0')}E{String(subtitle.episode_number).padStart(2, '0')}</span>
                                                    <span className="min-w-0 flex-1 truncate" title={subtitle.original_file_name}>{subtitle.original_file_name}</span>
                                                    {canManageSubtitles && (
                                                        <button
                                                            type="button"
                                                            aria-label={`${subtitle.original_file_name} altyazısını sil`}
                                                            disabled={deletingSubtitleId === subtitle.id}
                                                            onClick={() => handleDeleteSubtitle(null, subtitle.id)}
                                                            className="cursor-pointer text-[#f87171] disabled:opacity-60"
                                                        >
                                                            <Trash2 className="size-3.5" />
                                                        </button>
                                                    )}
                                                </div>
                                            ))}
                                        </div>
                                    )}
                                    {allTracks.length > 0 && (
                                        <div className="flex flex-col gap-2 shrink-0">
                                            <div className="flex flex-wrap items-center gap-2">
                                                <div className="relative flex-1 min-w-[180px]">
                                                    <Search className="size-3.5 text-[#6c757d] absolute left-3 top-1/2 -translate-y-1/2 pointer-events-none" />
                                                    <input
                                                        type="text"
                                                        value={trackSearch}
                                                        onChange={(e) => setTrackSearch(e.target.value)}
                                                        placeholder="Bölüm, codec, kaynak veya dosya adı ara..."
                                                        className="w-full bg-[#0e1518] border border-[#2a343c] focus:border-[#f5c518] rounded-[10px] pl-8 pr-8 py-2 text-[12px] text-[#f9f8ff] placeholder-[#6c757d] outline-none"
                                                    />
                                                    {trackSearch && (
                                                        <button
                                                            type="button"
                                                            onClick={() => setTrackSearch('')}
                                                            className="absolute right-2.5 top-1/2 -translate-y-1/2 text-[#6c757d] hover:text-[#f9f8ff] cursor-pointer"
                                                        >
                                                            <X className="size-3.5" />
                                                        </button>
                                                    )}
                                                </div>
                                                {canManageTracks && (
                                                    <label className="flex items-center gap-2 text-[12px] text-[#d1d5db] cursor-pointer select-none bg-[#1f2830]/70 border border-[#2a343c] px-3 py-2 rounded-[10px] shrink-0">
                                                        <input
                                                            type="checkbox"
                                                            checked={
                                                                selectedTrackIds.length > 0 &&
                                                                selectedTrackIds.length === filteredTracks.filter((t) => !t.is_renaming).length
                                                            }
                                                            onChange={toggleAllTracksSelection}
                                                            disabled={bulkDeletingTracks}
                                                            className="accent-[#f5c518] size-3.5 cursor-pointer"
                                                        />
                                                        <span>Tümünü Seç ({filteredTracks.length})</span>
                                                    </label>
                                                )}
                                                {canManageTracks && selectedTrackIds.length > 0 && (
                                                    <>
                                                        <button
                                                            type="button"
                                                            onClick={() => handleBulkRetryTracks('selected')}
                                                            disabled={bulkRetryingTracks || bulkDeletingTracks}
                                                            className="bg-[#38bdf8]/15 hover:bg-[#38bdf8]/25 border border-[#38bdf8]/35 text-[#38bdf8] font-semibold text-[12px] px-3 py-2 rounded-[10px] flex items-center gap-1.5 cursor-pointer disabled:opacity-60 shrink-0"
                                                        >
                                                            {bulkRetryingTracks ? (
                                                                <Loader2 className="size-3.5 animate-spin" />
                                                            ) : (
                                                                <RefreshCw className="size-3.5" />
                                                            )}
                                                            <span>Seçilenleri Analiz Et ({selectedTrackIds.length})</span>
                                                        </button>
                                                        <button
                                                            type="button"
                                                            onClick={() => setBulkConvertOpen(true)}
                                                            disabled={bulkDeletingTracks || bulkRetryingTracks}
                                                            className="bg-[#a855f7]/15 hover:bg-[#a855f7]/25 border border-[#a855f7]/35 text-[#c084fc] font-semibold text-[12px] px-3 py-2 rounded-[10px] flex items-center gap-1.5 cursor-pointer disabled:opacity-60 shrink-0"
                                                        >
                                                            <ArrowRightLeft className="size-3.5" />
                                                            <span>Dönüştür ({selectedTrackIds.length})</span>
                                                        </button>
                                                        <button
                                                            type="button"
                                                            onClick={handleBulkDeleteTracks}
                                                            disabled={bulkDeletingTracks || bulkRetryingTracks}
                                                            className="bg-[#ef4444]/15 hover:bg-[#ef4444]/25 border border-[#ef4444]/35 text-[#f87171] font-semibold text-[12px] px-3 py-2 rounded-[10px] flex items-center gap-1.5 cursor-pointer disabled:opacity-60 shrink-0"
                                                        >
                                                            {bulkDeletingTracks ? (
                                                                <Loader2 className="size-3.5 animate-spin" />
                                                            ) : (
                                                                <Trash2 className="size-3.5" />
                                                            )}
                                                            {bulkDeletingTracks
                                                                ? 'Siliniyor...'
                                                                : `Seçilenleri Sil (${selectedTrackIds.length})`}
                                                        </button>
                                                    </>
                                                )}
                                            </div>

                                            {(failedTrackCount > 0 || unanalyzedTrackCount > 0 || trackStatusFilter !== 'all') && (
                                                <div className="flex items-center gap-1.5 overflow-x-auto pb-0.5">
                                                    <button
                                                        type="button"
                                                        onClick={() => setTrackStatusFilter('all')}
                                                        className={`px-2.5 py-1 rounded-[8px] text-[11px] font-semibold whitespace-nowrap cursor-pointer transition-colors ${trackStatusFilter === 'all'
                                                            ? 'bg-[#f5c518] text-[#0e1518]'
                                                            : 'bg-[#1f2830] text-[#959ca3] hover:text-[#f9f8ff]'
                                                            }`}
                                                    >
                                                        Tümü ({allTracks.length})
                                                    </button>
                                                    {(failedTrackCount > 0 || trackStatusFilter === 'failed') && (
                                                        <button
                                                            type="button"
                                                            onClick={() => setTrackStatusFilter((prev) => (prev === 'failed' ? 'all' : 'failed'))}
                                                            className={`px-2.5 py-1 rounded-[8px] text-[11px] font-semibold whitespace-nowrap cursor-pointer transition-colors inline-flex items-center gap-1 ${trackStatusFilter === 'failed'
                                                                ? 'bg-[#ef4444] text-[#ffffff]'
                                                                : 'bg-[#ef4444]/15 text-[#f87171] hover:bg-[#ef4444]/25 border border-[#ef4444]/25'
                                                                }`}
                                                        >
                                                            <AlertTriangle className="size-3 shrink-0" />
                                                            Tarama Hatası ({failedTrackCount})
                                                        </button>
                                                    )}
                                                    {(canManageTracks || hasPermission('jobs.retry')) && failedTrackCount > 0 && (
                                                        <button
                                                            type="button"
                                                            disabled={bulkRetryingTracks}
                                                            onClick={() => handleBulkRetryTracks('failed')}
                                                            className="px-2.5 py-1 rounded-[8px] text-[11px] font-semibold whitespace-nowrap cursor-pointer transition-colors inline-flex items-center gap-1 bg-[#f5c518]/15 hover:bg-[#f5c518]/25 text-[#f5c518] border border-[#f5c518]/30 disabled:opacity-50"
                                                        >
                                                            {bulkRetryingTracks ? (
                                                                <Loader2 className="size-3 animate-spin shrink-0" />
                                                            ) : (
                                                                <RefreshCw className="size-3 shrink-0" />
                                                            )}
                                                            Hatalıları Tekrar Analiz Et ({failedTrackCount})
                                                        </button>
                                                    )}
                                                    {(unanalyzedTrackCount > 0 || trackStatusFilter === 'unanalyzed') && (
                                                        <button
                                                            type="button"
                                                            onClick={() => setTrackStatusFilter((prev) => (prev === 'unanalyzed' ? 'all' : 'unanalyzed'))}
                                                            className={`px-2.5 py-1 rounded-[8px] text-[11px] font-semibold whitespace-nowrap cursor-pointer transition-colors inline-flex items-center gap-1 ${trackStatusFilter === 'unanalyzed'
                                                                ? 'bg-amber-400 text-[#0e1518]'
                                                                : 'bg-amber-500/15 text-amber-300 hover:bg-amber-500/25 border border-amber-500/25'
                                                                }`}
                                                        >
                                                            <Clock className="size-3 shrink-0" />
                                                            Analiz Yapılmamış ({unanalyzedTrackCount})
                                                        </button>
                                                    )}
                                                </div>
                                            )}

                                            {seasonNumbers.length > 1 && (
                                                <div className="flex items-center gap-1.5 overflow-x-auto pb-0.5">
                                                    <button
                                                        type="button"
                                                        onClick={() => setTrackSeasonFilter('all')}
                                                        className={`px-2.5 py-1 rounded-[8px] text-[11px] font-semibold whitespace-nowrap cursor-pointer transition-colors ${trackSeasonFilter === 'all'
                                                            ? 'bg-[#f5c518] text-[#0e1518]'
                                                            : 'bg-[#1f2830] text-[#959ca3] hover:text-[#f9f8ff]'
                                                            }`}
                                                    >
                                                        Tüm Sezonlar ({allTracks.length})
                                                    </button>
                                                    {seasonNumbers.map((sn) => {
                                                        const cnt = allTracks.filter((t) => Number(t.season_number) === sn).length;
                                                        return (
                                                            <button
                                                                key={sn}
                                                                type="button"
                                                                onClick={() => setTrackSeasonFilter(sn)}
                                                                className={`px-2.5 py-1 rounded-[8px] text-[11px] font-semibold whitespace-nowrap cursor-pointer transition-colors ${Number(trackSeasonFilter) === sn
                                                                    ? 'bg-[#f5c518] text-[#0e1518]'
                                                                    : 'bg-[#1f2830] text-[#959ca3] hover:text-[#f9f8ff]'
                                                                    }`}
                                                            >
                                                                Sezon {sn} ({cnt})
                                                            </button>
                                                        );
                                                    })}
                                                </div>
                                            )}
                                        </div>
                                    )}

                                    <div className="flex-1 min-h-0 flex flex-col gap-2 overflow-y-auto pr-1">
                                        {loadingTracksModal && allTracks.length === 0 ? (
                                            <div className="text-[12px] text-[#959ca3] text-center py-12 bg-[#1f2830]/40 border border-[#2a343c] rounded-[14px] flex flex-col items-center gap-2.5">
                                                <Loader2 className="size-5 animate-spin text-[#f5c518]" />
                                                <p className="font-semibold text-[#d1d5db]">Ses sürümleri yükleniyor...</p>
                                            </div>
                                        ) : allTracks.length === 0 ? (
                                            <div className="text-[12px] text-[#959ca3] text-center py-12 bg-[#1f2830]/40 border border-dashed border-[#2a343c] rounded-[14px] flex flex-col items-center gap-2">
                                                <p className="font-semibold text-[#d1d5db]">Henüz ses sürümü eklenmemiş.</p>
                                                <p className="text-[11px]">Sağdaki panelden bir veya birden fazla ses dosyası sürükleyip bırakın.</p>
                                            </div>
                                        ) : filteredTracks.length === 0 ? (
                                            <div className="text-[12px] text-[#959ca3] text-center py-10 bg-[#1f2830]/40 rounded-[14px] flex flex-col items-center gap-2">
                                                <p>Arama veya filtrelerle eşleşen sürüm bulunamadı.</p>
                                                <button
                                                    type="button"
                                                    onClick={() => { setTrackSearch(''); setTrackSeasonFilter('all'); setTrackStatusFilter('all'); }}
                                                    className="text-[#f5c518] hover:underline font-semibold text-[11px] cursor-pointer"
                                                >
                                                    Filtreleri Temizle
                                                </button>
                                            </div>
                                        ) : null}
                                        {filteredTracks.slice(0, trackRenderLimit).map((t) => (
                                            editingTrackId === t.id ? (
                                                <form
                                                    key={t.id}
                                                    onSubmit={handleSaveTrackEdit}
                                                    className="bg-[#1a232b] border border-[#f5c518]/40 px-4 py-3 rounded-[12px] flex flex-col gap-2.5 text-[11px]"
                                                >
                                                    <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-2">
                                                        <label className="flex flex-col gap-1">
                                                            <span className="text-[10px] text-[#959ca3]">Başlık *</span>
                                                            <input
                                                                required
                                                                value={trackEditForm.title}
                                                                onChange={(e) => setTrackEditForm({ ...trackEditForm, title: e.target.value })}
                                                                className="bg-[#0e1518] border border-[#2a343c] rounded-[8px] px-2.5 py-1.5 text-[#f9f8ff] outline-none focus:border-[#f5c518]"
                                                            />
                                                        </label>
                                                        <label className="flex flex-col gap-1">
                                                            <span className="text-[10px] text-[#959ca3]">Ses Kaynağı</span>
                                                            <select
                                                                value={trackEditForm.audio_source_id ?? ''}
                                                                onChange={(e) => {
                                                                    const val = e.target.value;
                                                                    const found = audioSources.find((s) => String(s.id) === val);
                                                                    setTrackEditForm({
                                                                        ...trackEditForm,
                                                                        audio_source_id: val,
                                                                        audio_source: found ? found.name : '',
                                                                        audio_sub_source: '',
                                                                    });
                                                                }}
                                                                className="bg-[#0e1518] border border-[#2a343c] rounded-[8px] px-2.5 py-1.5 text-[#f9f8ff] outline-none focus:border-[#f5c518]"
                                                            >
                                                                <option value="">Belirtilmedi</option>
                                                                {audioSources.map((s) => (
                                                                    <option key={s.id} value={s.id}>{s.name}</option>
                                                                ))}
                                                            </select>
                                                        </label>
                                                        {(() => {
                                                            const selSrc = audioSources.find((s) => String(s.id) === String(trackEditForm.audio_source_id));
                                                            const subs = Array.isArray(selSrc?.sub_filters) ? selSrc.sub_filters : [];
                                                            if (subs.length === 0) return null;
                                                            return (
                                                                <label className="flex flex-col gap-1">
                                                                    <span className="text-[10px] text-[#959ca3]">Alt Filtre / Kanal</span>
                                                                    <select
                                                                        value={trackEditForm.audio_sub_source ?? ''}
                                                                        onChange={(e) => setTrackEditForm({ ...trackEditForm, audio_sub_source: e.target.value })}
                                                                        className="bg-[#0e1518] border border-[#2a343c] rounded-[8px] px-2.5 py-1.5 text-[#f9f8ff] outline-none focus:border-[#f5c518]"
                                                                    >
                                                                        <option value="">Belirtilmedi</option>
                                                                        {subs.map((sf, idx) => (
                                                                            <option key={idx} value={sf.label}>{sf.label}</option>
                                                                        ))}
                                                                    </select>
                                                                </label>
                                                            );
                                                        })()}
                                                        <label className="flex flex-col gap-1">
                                                            <span className="text-[10px] text-[#959ca3]">Uyumlu Sürüm (Kaynak)</span>
                                                            <select
                                                                value={trackEditForm.source_release || ''}
                                                                onChange={(e) => setTrackEditForm({ ...trackEditForm, source_release: e.target.value })}
                                                                className="bg-[#0e1518] border border-[#2a343c] rounded-[8px] px-2.5 py-1.5 text-[#f9f8ff] outline-none focus:border-[#f5c518]"
                                                            >
                                                                <option value="">Belirtilmedi</option>
                                                                {trackEditForm.source_release && !sourceReleaseOptions.includes(trackEditForm.source_release) && (
                                                                    <option value={trackEditForm.source_release}>{trackEditForm.source_release}</option>
                                                                )}
                                                                {sourceReleaseOptions.map((opt) => (
                                                                    <option key={opt} value={opt}>{opt}</option>
                                                                ))}
                                                            </select>
                                                        </label>
                                                        <label className="flex flex-col gap-1">
                                                            <span className="text-[10px] text-[#959ca3]">Rip Grubu</span>
                                                            <input
                                                                type="text"
                                                                value={trackEditForm.rip_group || ''}
                                                                onChange={(e) => setTrackEditForm({ ...trackEditForm, rip_group: e.target.value })}
                                                                placeholder="Örn: FGT, FraMeSToR"
                                                                className="bg-[#0e1518] border border-[#2a343c] rounded-[8px] px-2.5 py-1.5 text-[#f9f8ff] placeholder-[#6c757d] outline-none focus:border-[#f5c518]"
                                                            />
                                                        </label>
                                                    </div>
                                                    <div className="grid grid-cols-2 sm:grid-cols-4 gap-2">
                                                        <label className="flex flex-col gap-1">
                                                            <span className="text-[10px] text-[#959ca3]">Codec</span>
                                                            <select
                                                                value={trackEditForm.audio_codec_id || ''}
                                                                onChange={(e) => {
                                                                    const found = audioCodecs.find((c) => String(c.id) === e.target.value);
                                                                    setTrackEditForm({
                                                                        ...trackEditForm,
                                                                        audio_codec_id: e.target.value ? Number(e.target.value) : '',
                                                                        codec: found ? found.name : '',
                                                                    });
                                                                }}
                                                                className="bg-[#0e1518] border border-[#2a343c] rounded-[8px] px-2.5 py-1.5 text-[#f9f8ff] outline-none focus:border-[#f5c518] cursor-pointer"
                                                            >
                                                                <option value="">Seçiniz</option>
                                                                {audioCodecs.map((c) => (
                                                                    <option key={c.id} value={c.id}>{c.name}</option>
                                                                ))}
                                                            </select>
                                                        </label>
                                                        <label className="flex flex-col gap-1">
                                                            <span className="text-[10px] text-[#959ca3]">Kanal</span>
                                                            <input
                                                                value={trackEditForm.channels}
                                                                onChange={(e) => setTrackEditForm({ ...trackEditForm, channels: e.target.value })}
                                                                className="bg-[#0e1518] border border-[#2a343c] rounded-[8px] px-2.5 py-1.5 text-[#f9f8ff] outline-none focus:border-[#f5c518]"
                                                            />
                                                        </label>
                                                        <label className="flex flex-col gap-1">
                                                            <span className="text-[10px] text-[#959ca3]">Bitrate</span>
                                                            <input
                                                                value={trackEditForm.bitrate}
                                                                onChange={(e) => setTrackEditForm({ ...trackEditForm, bitrate: e.target.value })}
                                                                className="bg-[#0e1518] border border-[#2a343c] rounded-[8px] px-2.5 py-1.5 text-[#f9f8ff] outline-none focus:border-[#f5c518]"
                                                            />
                                                        </label>
                                                        <label className="flex flex-col gap-1">
                                                            <span className="text-[10px] text-[#959ca3]">Örnekleme</span>
                                                            <input
                                                                value={trackEditForm.sample_rate}
                                                                onChange={(e) => setTrackEditForm({ ...trackEditForm, sample_rate: e.target.value })}
                                                                className="bg-[#0e1518] border border-[#2a343c] rounded-[8px] px-2.5 py-1.5 text-[#f9f8ff] outline-none focus:border-[#f5c518]"
                                                            />
                                                        </label>
                                                    </div>
                                                    <div className="grid grid-cols-2 sm:grid-cols-4 gap-2">
                                                        <label className="flex flex-col gap-1">
                                                            <span className="text-[10px] text-[#959ca3]">FPS</span>
                                                            <select
                                                                value={trackEditForm.fps_profile_id ?? ''}
                                                                onChange={(e) => {
                                                                    const val = e.target.value;
                                                                    const found = fpsProfiles.find((f) => String(f.id) === val);
                                                                    setTrackEditForm({
                                                                        ...trackEditForm,
                                                                        fps_profile_id: val,
                                                                        fps: found ? found.name : trackEditForm.fps,
                                                                    });
                                                                }}
                                                                className="bg-[#0e1518] border border-[#2a343c] rounded-[8px] px-2.5 py-1.5 text-[#f9f8ff] outline-none focus:border-[#f5c518]"
                                                            >
                                                                <option value="">
                                                                    {trackEditForm.fps ? `Otomatik (${trackEditForm.fps})` : 'Seçiniz'}
                                                                </option>
                                                                {fpsProfiles.map((f) => (
                                                                    <option key={f.id} value={f.id}>{f.name}</option>
                                                                ))}
                                                            </select>
                                                        </label>
                                                        <label className="flex flex-col gap-1">
                                                            <span className="text-[10px] text-[#959ca3]">Süre (Metin)</span>
                                                            <input
                                                                value={trackEditForm.duration_text}
                                                                onChange={(e) => setTrackEditForm({ ...trackEditForm, duration_text: e.target.value })}
                                                                placeholder="1s 56dk 3sn"
                                                                className="bg-[#0e1518] border border-[#2a343c] rounded-[8px] px-2.5 py-1.5 text-[#f9f8ff] outline-none focus:border-[#f5c518]"
                                                            />
                                                        </label>
                                                        <label className="flex flex-col gap-1">
                                                            <span className="text-[10px] text-[#959ca3]">Süre (dk)</span>
                                                            <input
                                                                type="number"
                                                                min="0"
                                                                value={trackEditForm.duration_minutes}
                                                                onChange={(e) => setTrackEditForm({ ...trackEditForm, duration_minutes: e.target.value })}
                                                                className="bg-[#0e1518] border border-[#2a343c] rounded-[8px] px-2.5 py-1.5 text-[#f9f8ff] outline-none focus:border-[#f5c518]"
                                                            />
                                                        </label>
                                                        <label className="flex flex-col gap-1">
                                                            <span className="text-[10px] text-[#959ca3]">Boyut</span>
                                                            <input
                                                                value={trackEditForm.file_size_text}
                                                                onChange={(e) => setTrackEditForm({ ...trackEditForm, file_size_text: e.target.value })}
                                                                className="bg-[#0e1518] border border-[#2a343c] rounded-[8px] px-2.5 py-1.5 text-[#f9f8ff] outline-none focus:border-[#f5c518]"
                                                            />
                                                        </label>
                                                    </div>
                                                    <div className="flex flex-col gap-1.5">
                                                        <span className="text-[10px] text-[#959ca3]">Sürüm / Kurgu (Birden fazla seçilebilir)</span>
                                                        <div className="flex flex-wrap gap-1.5">
                                                            {audioEditions.map((ed) => {
                                                                const selectedIds = trackEditForm.audio_edition_ids || [];
                                                                const active = selectedIds.includes(Number(ed.id));
                                                                return (
                                                                    <button
                                                                        key={ed.id}
                                                                        type="button"
                                                                        onClick={() => {
                                                                            const idNum = Number(ed.id);
                                                                            const nextIds = active
                                                                                ? selectedIds.filter((id) => id !== idNum)
                                                                                : [...selectedIds, idNum];
                                                                            const nextNames = audioEditions
                                                                                .filter((item) => nextIds.includes(Number(item.id)))
                                                                                .map((item) => item.name);
                                                                            setTrackEditForm({
                                                                                ...trackEditForm,
                                                                                audio_edition_ids: nextIds,
                                                                                audio_edition_id: nextIds[0] ?? '',
                                                                                edition: nextNames.join(' + '),
                                                                            });
                                                                        }}
                                                                        className={`px-2.5 py-1 rounded-[8px] text-[11px] font-medium border cursor-pointer transition-colors ${active
                                                                                ? 'bg-[#f5c518] text-[#0e1518] border-[#f5c518] font-semibold'
                                                                                : 'bg-[#0e1518] text-[#d1d5db] border-[#2a343c] hover:border-[#f5c518]/50'
                                                                            }`}
                                                                    >
                                                                        {ed.name}
                                                                    </button>
                                                                );
                                                            })}
                                                        </div>
                                                    </div>
                                                    <label className="flex flex-col gap-1">
                                                        <span className="text-[10px] text-[#959ca3]">Sunucuda Kayıtlı İsim</span>
                                                        <input
                                                            readOnly
                                                            value={t.file_name || t.file_path || ''}
                                                            title={t.file_name || t.file_path || ''}
                                                            className="bg-[#0e1518]/70 border border-[#2a343c]/70 rounded-[8px] px-2.5 py-1.5 text-[#f5c518] cursor-default outline-none select-all"
                                                        />
                                                        {previewCanonicalFileName(tracksModalItem, trackEditForm, t.file_path || t.file_name) !== (t.file_name || '') && (
                                                            <span className="text-[10px] text-[#959ca3] truncate" title={previewCanonicalFileName(tracksModalItem, trackEditForm, t.file_path || t.file_name)}>
                                                                Kaydedilince oluşacak isim: <span className="text-[#d1d5db] font-mono">{previewCanonicalFileName(tracksModalItem, trackEditForm, t.file_path || t.file_name)}</span>
                                                            </span>
                                                        )}
                                                    </label>
                                                    {(tracksModalItem.type === 'series' || tracksModalItem.type === 'documentary') && (
                                                        <div className="grid grid-cols-3 gap-2">
                                                            <label className="flex flex-col gap-1">
                                                                <span className="text-[10px] text-[#959ca3]">Sezon</span>
                                                                <input
                                                                    type="number"
                                                                    min="1"
                                                                    value={trackEditForm.season_number}
                                                                    onChange={(e) => setTrackEditForm({ ...trackEditForm, season_number: e.target.value })}
                                                                    className="bg-[#0e1518] border border-[#2a343c] rounded-[8px] px-2.5 py-1.5 text-[#f9f8ff] outline-none focus:border-[#f5c518]"
                                                                />
                                                            </label>
                                                            <label className="flex flex-col gap-1">
                                                                <span className="text-[10px] text-[#959ca3]">Bölüm</span>
                                                                <input
                                                                    type="number"
                                                                    min="1"
                                                                    value={trackEditForm.episode_number}
                                                                    onChange={(e) => setTrackEditForm({ ...trackEditForm, episode_number: e.target.value })}
                                                                    className="bg-[#0e1518] border border-[#2a343c] rounded-[8px] px-2.5 py-1.5 text-[#f9f8ff] outline-none focus:border-[#f5c518]"
                                                                />
                                                            </label>
                                                            <label className="flex flex-col gap-1">
                                                                <span className="text-[10px] text-[#959ca3]">Bölüm Kodu</span>
                                                                <input
                                                                    value={trackEditForm.episode_code}
                                                                    onChange={(e) => setTrackEditForm({ ...trackEditForm, episode_code: e.target.value })}
                                                                    placeholder="Oto (S01E01)"
                                                                    className="bg-[#0e1518] border border-[#2a343c] rounded-[8px] px-2.5 py-1.5 text-[#f9f8ff] outline-none focus:border-[#f5c518]"
                                                                />
                                                            </label>
                                                        </div>
                                                    )}
                                                    <div className="bg-[#0e1518]/70 border border-[#2a343c]/80 rounded-[10px] p-2.5 flex flex-wrap items-center justify-between gap-2">
                                                        <label className="flex items-center gap-2 cursor-pointer">
                                                            <input
                                                                type="checkbox"
                                                                checked={!!trackEditForm.delay_enabled}
                                                                onChange={(e) => setTrackEditForm({
                                                                    ...trackEditForm,
                                                                    delay_enabled: e.target.checked,
                                                                    download_delay_days: Number(trackEditForm.download_delay_days) > 0 ? trackEditForm.download_delay_days : 7,
                                                                })}
                                                                className="accent-[#f5c518] size-3.5"
                                                            />
                                                            <span className="text-[11px] font-medium text-[#f9f8ff]">İndirme Geciktirmesi</span>
                                                        </label>
                                                        {trackEditForm.delay_enabled && (
                                                            <div className="flex items-center gap-1.5">
                                                                <input
                                                                    type="number"
                                                                    min="1"
                                                                    max="3650"
                                                                    value={trackEditForm.download_delay_days}
                                                                    onChange={(e) => setTrackEditForm({ ...trackEditForm, download_delay_days: e.target.value })}
                                                                    className="w-20 bg-[#0e1518] border border-[#2a343c] rounded-[8px] px-2 py-1 text-[11px] text-[#f9f8ff] outline-none focus:border-[#f5c518]"
                                                                />
                                                                <span className="text-[11px] text-[#959ca3]">gün</span>
                                                            </div>
                                                        )}
                                                    </div>
                                                    <div className="flex items-center justify-end gap-2 pt-1">
                                                        <button
                                                            type="button"
                                                            onClick={() => {
                                                                setEditingTrackId(null);
                                                                setTrackEditForm({});
                                                                setSavingTrack(false);
                                                            }}
                                                            className="px-3 py-1.5 rounded-[8px] bg-[#263038] text-[#d1d5db] hover:text-[#f9f8ff] cursor-pointer"
                                                        >
                                                            Vazgeç
                                                        </button>
                                                        <button
                                                            type="submit"
                                                            disabled={savingTrack}
                                                            className="px-3.5 py-1.5 rounded-[8px] bg-[#f5c518] text-[#0e1518] font-bold hover:brightness-105 disabled:opacity-60 flex items-center gap-1 cursor-pointer"
                                                        >
                                                            {savingTrack && <Loader2 className="size-3 animate-spin" />}
                                                            {savingTrack ? 'Kaydediliyor...' : 'Kaydet'}
                                                        </button>
                                                    </div>
                                                </form>
                                            ) : (
                                                <div
                                                    key={t.id}
                                                    className={`bg-[#1f2830]/85 hover:bg-[#1f2830] border px-3.5 py-2.5 rounded-[12px] flex flex-col gap-2 text-[12px] transition-all ${selectedTrackIds.includes(t.id)
                                                        ? 'border-[#f5c518]/60 bg-[#f5c518]/[0.04]'
                                                        : 'border-[#2a343c]/70'
                                                        } ${deletingTrackId === t.id || (bulkDeletingTracks && selectedTrackIds.includes(t.id))
                                                            ? 'opacity-50 pointer-events-none'
                                                            : ''
                                                        }`}
                                                >
                                                    <div className="flex items-start justify-between gap-3">
                                                        <div className="flex items-start gap-2.5 min-w-0 flex-1">
                                                            <input
                                                                type="checkbox"
                                                                checked={selectedTrackIds.includes(t.id)}
                                                                onChange={() => toggleTrackSelection(t.id)}
                                                                disabled={bulkDeletingTracks || deletingTrackId === t.id || Boolean(t.is_renaming)}
                                                                className="accent-[#f5c518] size-3.5 shrink-0 mt-1 cursor-pointer disabled:opacity-40 disabled:cursor-not-allowed"
                                                            />
                                                            <div className="min-w-0 flex-1">
                                                                <div className="font-semibold text-[#f9f8ff] flex flex-wrap items-center gap-1.5">
                                                                    {t.episode_code && (
                                                                        <span className="px-1.5 py-0.5 rounded-[5px] bg-[#f5c518]/15 text-[#f5c518] text-[10px] font-bold shrink-0">
                                                                            {t.episode_code}
                                                                        </span>
                                                                    )}
                                                                    {t.audio_source_ref?.image_url && (
                                                                        t.audio_source_ref.bg_color ? (
                                                                            <span
                                                                                style={{ backgroundColor: t.audio_source_ref.bg_color }}
                                                                                className="inline-flex items-center px-1.5 py-0.5 rounded-[6px] shrink-0"
                                                                            >
                                                                                <img
                                                                                    src={t.audio_source_ref.image_url}
                                                                                    alt={t.audio_source || ''}
                                                                                    className="h-3.5 w-auto max-w-[44px] object-contain"
                                                                                />
                                                                            </span>
                                                                        ) : (
                                                                            <img
                                                                                src={t.audio_source_ref.image_url}
                                                                                alt={t.audio_source || ''}
                                                                                className="h-4 w-auto max-w-[44px] object-contain shrink-0"
                                                                            />
                                                                        )
                                                                    )}
                                                                    <span className="truncate">
                                                                        {!t.audio_source_ref?.image_url && t.audio_source ? `${t.audio_source} - ` : ''}
                                                                        {t.title}
                                                                    </span>
                                                                    {t.audio_edition_ref?.image_url ? (
                                                                        <img
                                                                            src={t.audio_edition_ref.image_url}
                                                                            alt={t.edition || ''}
                                                                            className="h-4 w-auto max-w-[56px] object-contain shrink-0"
                                                                        />
                                                                    ) : t.edition ? (
                                                                        <span className="px-1.5 py-0.5 rounded bg-[#a855f7]/15 text-[#c084fc] text-[10px] font-semibold shrink-0">
                                                                            {t.edition}
                                                                        </span>
                                                                    ) : null}
                                                                    {t.gateway_server && (
                                                                        <span className="px-1.5 py-0.5 rounded bg-[#f5c518]/15 text-[#f5c518] text-[10px] font-semibold shrink-0">
                                                                            {t.gateway_server.name}
                                                                        </span>
                                                                    )}
                                                                    {t.is_renaming && (
                                                                        <span className="px-1.5 py-0.5 rounded bg-[#38bdf8]/15 text-[#38bdf8] text-[10px] font-semibold shrink-0 inline-flex items-center gap-1">
                                                                            <Loader2 className="size-2.5 animate-spin" />
                                                                            Dosya güncelleniyor...
                                                                        </span>
                                                                    )}
                                                                    {(t.probe_status === 'pending' || t.probe_status === 'scanning') && (
                                                                        <span className="px-1.5 py-0.5 rounded bg-[#38bdf8]/15 text-[#38bdf8] text-[10px] font-semibold shrink-0 inline-flex items-center gap-1">
                                                                            <Loader2 className="size-2.5 animate-spin" />
                                                                            {t.probe_stage || 'Analiz'} • %{Math.max(0, Math.min(100, Number(t.probe_progress ?? 0)))}
                                                                        </span>
                                                                    )}
                                                                    {t.probe_status === 'failed' && (
                                                                        <span
                                                                            title={t.probe_stage || 'Tarama hatası'}
                                                                            className="px-1.5 py-0.5 rounded bg-[#ef4444]/15 text-[#f87171] text-[10px] font-semibold shrink-0"
                                                                        >
                                                                            Tarama hatası
                                                                        </span>
                                                                    )}
                                                                    {t.probe_status === 'cancelled' && (
                                                                        <span className="px-1.5 py-0.5 rounded bg-[#959ca3]/15 text-[#959ca3] text-[10px] font-semibold shrink-0">
                                                                            İptal edildi
                                                                        </span>
                                                                    )}
                                                                </div>
                                                                <p className="text-[#959ca3] text-[11px] mt-0.5 truncate">
                                                                    {t.channels} {t.codec} • {t.bitrate} • {t.sample_rate} • {t.fps} • {t.file_size_text}
                                                                    {t.duration_text ? ` • ${t.duration_text}` : t.duration_minutes ? ` • ${t.duration_minutes} dk` : ''}
                                                                </p>
                                                            </div>
                                                        </div>
                                                        <div className="flex items-center gap-1 shrink-0 border border-[#2a343c] rounded-[10px] p-1">
                                                            {canManageSubtitles && t.probe_status !== 'pending' && t.probe_status !== 'scanning' && (
                                                                <label
                                                                    title={t.is_renaming ? 'Dosya güncellenirken işlem yapılamaz' : 'Bu ses dosyasına altyazı yükle'}
                                                                    className={`p-1.5 rounded-[8px] bg-[#263038] hover:bg-[#38bdf8] text-[#38bdf8] hover:text-[#0e1518] transition-colors cursor-pointer ${uploadingSubtitleTrackId === t.id || t.is_renaming ? 'opacity-40 pointer-events-none' : ''}`}
                                                                >
                                                                    {uploadingSubtitleTrackId === t.id ? (
                                                                        <Loader2 className="size-3.5 animate-spin" />
                                                                    ) : (
                                                                        <Subtitles className="size-3.5" />
                                                                    )}
                                                                    <input
                                                                        type="file"
                                                                        multiple
                                                                        accept={subtitleExtensions.map((ext) => `.${ext}`).join(',')}
                                                                        onChange={(e) => {
                                                                            if (e.target.files?.length) {
                                                                                handleUploadTrackSubtitle(t.id, e.target.files);
                                                                            }
                                                                            e.target.value = '';
                                                                        }}
                                                                        className="hidden"
                                                                    />
                                                                </label>
                                                            )}
                                                            {canManageTracks && (t.probe_status === 'pending' || t.probe_status === 'scanning' ? (
                                                                <button
                                                                    type="button"
                                                                    onClick={() => handleCancelAnalysis(t.id)}
                                                                    disabled={cancellingTrackId === t.id || deletingTrackId === t.id}
                                                                    className="px-2.5 py-1.5 rounded-[8px] bg-[#f59e0b]/15 hover:bg-[#f59e0b]/25 text-[#f59e0b] text-[11px] font-semibold cursor-pointer flex items-center gap-1 disabled:opacity-60 disabled:cursor-wait"
                                                                >
                                                                    {cancellingTrackId === t.id ? (
                                                                        <>
                                                                            <Loader2 className="size-3 animate-spin" />
                                                                            İptal...
                                                                        </>
                                                                    ) : (
                                                                        'İptal Et'
                                                                    )}
                                                                </button>
                                                            ) : (
                                                                <>
                                                                    <button
                                                                        type="button"
                                                                        onClick={() => handleReanalyzeTrack(t.id)}
                                                                        disabled={reanalyzingTrackId === t.id || deletingTrackId === t.id || Boolean(t.is_renaming)}
                                                                        className="p-1.5 rounded-[8px] bg-[#263038] hover:bg-[#38bdf8] text-[#38bdf8] hover:text-[#0e1518] transition-colors cursor-pointer disabled:opacity-40 disabled:pointer-events-none"
                                                                        title={t.is_renaming ? 'Dosya güncellenirken işlem yapılamaz' : 'Tekrar Analiz Et'}
                                                                    >
                                                                        <RefreshCw className={`size-3.5 ${reanalyzingTrackId === t.id ? 'animate-spin' : ''}`} />
                                                                    </button>
                                                                    <button
                                                                        type="button"
                                                                        onClick={() => setConvertTrack(t)}
                                                                        disabled={deletingTrackId === t.id}
                                                                        className={`p-1.5 rounded-[8px] transition-colors cursor-pointer disabled:opacity-40 disabled:pointer-events-none ${t.is_renaming
                                                                                ? 'bg-[#a855f7]/25 text-[#c084fc] hover:bg-[#a855f7] hover:text-[#0e1518] animate-pulse'
                                                                                : 'bg-[#263038] hover:bg-[#a855f7] text-[#c084fc] hover:text-[#0e1518]'
                                                                            }`}
                                                                        title={t.is_renaming ? 'Dönüştürme / Güncelleme durumunu görüntüle' : 'Sesi Dönüştür ve Değiştir'}
                                                                    >
                                                                        <ArrowRightLeft className="size-3.5" />
                                                                    </button>
                                                                    <button
                                                                        type="button"
                                                                        onClick={() => openTrackNote(t)}
                                                                        disabled={deletingTrackId === t.id || Boolean(t.is_renaming)}
                                                                        className={`p-1.5 rounded-[8px] transition-colors cursor-pointer disabled:opacity-40 disabled:pointer-events-none ${noteTrackId === t.id || t.note
                                                                            ? 'bg-[#f5c518]/20 text-[#f5c518] hover:bg-[#f5c518] hover:text-[#0e1518]'
                                                                            : 'bg-[#263038] hover:bg-[#f5c518] text-[#959ca3] hover:text-[#0e1518]'
                                                                            }`}
                                                                        title={t.is_renaming ? 'Dosya güncellenirken işlem yapılamaz' : (t.note ? 'Notu Düzenle' : 'Not Ekle')}
                                                                    >
                                                                        <StickyNote className="size-3.5" />
                                                                    </button>
                                                                    <button
                                                                        type="button"
                                                                        onClick={() => openTrackEdit(t)}
                                                                        disabled={deletingTrackId === t.id || Boolean(t.is_renaming)}
                                                                        className="p-1.5 rounded-[8px] bg-[#263038] hover:bg-[#f5c518] text-[#f5c518] hover:text-[#0e1518] transition-colors cursor-pointer disabled:opacity-40 disabled:pointer-events-none"
                                                                        title={t.is_renaming ? 'Dosya güncellenirken işlem yapılamaz' : 'Düzenle'}
                                                                    >
                                                                        <Pencil className="size-3.5" />
                                                                    </button>
                                                                </>
                                                            ))}
                                                            {canManageTracks && (
                                                                <button
                                                                    onClick={() => handleDeleteTrack(t.id)}
                                                                    disabled={deletingTrackId === t.id || Boolean(t.is_renaming)}
                                                                    className="p-1.5 rounded-[8px] bg-[#ef4444]/15 hover:bg-[#ef4444] text-[#f87171] hover:text-white transition-colors cursor-pointer disabled:opacity-40 disabled:pointer-events-none"
                                                                    title={t.is_renaming ? 'Dosya güncellenirken işlem yapılamaz' : 'Sil'}
                                                                >
                                                                    {deletingTrackId === t.id ? (
                                                                        <Loader2 className="size-3.5 animate-spin" />
                                                                    ) : (
                                                                        <Trash2 className="size-3.5" />
                                                                    )}
                                                                </button>
                                                            )}
                                                        </div>
                                                    </div>
                                                    <div className="pl-6 space-y-1.5 min-w-0">
                                                        <p className="text-[#9ca3af] text-[10.5px] font-mono truncate" title={t.file_name}>
                                                            {t.file_name}
                                                        </p>
                                                        {(t.created_at || t.uploader?.name) && (
                                                            <p className="text-[10.5px] text-[#959ca3]">
                                                                Yüklendi: {[formatDateTime(t.created_at), t.uploader?.name || 'finished'].filter(Boolean).join(' • ')}
                                                            </p>
                                                        )}
                                                        {(t.probe_status === 'pending' || t.probe_status === 'scanning') && (
                                                            <div className="w-full h-1.5 rounded-full bg-[#0e1518] overflow-hidden">
                                                                <div
                                                                    className="h-full bg-[#38bdf8] transition-all duration-300"
                                                                    style={{ width: `${Math.max(2, Math.min(100, Number(t.probe_progress ?? 0)))}%` }}
                                                                />
                                                            </div>
                                                        )}
                                                        {t.probe_status === 'failed' && (
                                                            <p className="text-[11px] text-[#f87171] bg-[#ef4444]/10 border border-[#ef4444]/25 rounded-[8px] px-2.5 py-1 break-words">
                                                                Sebep: {t.probe_stage || 'Bilinmeyen tarama hatası (detay kaydedilmedi)'}
                                                            </p>
                                                        )}
                                                        {t.note && (
                                                            <p className="text-[11px] text-[#f5c518]/90 bg-[#f5c518]/10 border border-[#f5c518]/25 rounded-[8px] px-2.5 py-1 whitespace-pre-line">
                                                                Not: {t.note}
                                                            </p>
                                                        )}
                                                        {Array.isArray(t.subtitles) && t.subtitles.length > 0 && (
                                                            <div className="flex flex-wrap gap-1.5">
                                                                {t.subtitles.map((sub) => (
                                                                    <span
                                                                        key={sub.id}
                                                                        className="inline-flex items-center gap-1.5 px-2 py-0.5 rounded-[7px] bg-[#0e1518] border border-[#2a343c] text-[10.5px] font-mono text-[#d5dbe0] max-w-full"
                                                                        title={sub.file_name}
                                                                    >
                                                                        <Subtitles className="size-3 text-[#38bdf8] shrink-0" />
                                                                        <span className="truncate">{sub.file_name}</span>
                                                                        {sub.is_forced && (
                                                                            <span className="px-1 py-0.2 rounded bg-[#f5c518]/15 text-[#f5c518] text-[9px] font-sans font-bold shrink-0">
                                                                                Forced
                                                                            </span>
                                                                        )}
                                                                        {canManageSubtitles && (
                                                                            <button
                                                                                type="button"
                                                                                onClick={() => handleDeleteSubtitle(t.id, sub.id)}
                                                                                disabled={deletingSubtitleId === sub.id || Boolean(t.is_renaming)}
                                                                                title={t.is_renaming ? 'Dosya güncellenirken işlem yapılamaz' : 'Altyazıyı Sil'}
                                                                                className="text-[#959ca3] hover:text-[#ef4444] cursor-pointer shrink-0 disabled:opacity-40 disabled:pointer-events-none"
                                                                            >
                                                                                {deletingSubtitleId === sub.id ? (
                                                                                    <Loader2 className="size-3 animate-spin" />
                                                                                ) : (
                                                                                    <X className="size-3" />
                                                                                )}
                                                                            </button>
                                                                        )}
                                                                    </span>
                                                                ))}
                                                            </div>
                                                        )}
                                                    </div>
                                                    {noteTrackId === t.id && (
                                                        <form
                                                            onSubmit={(e) => handleSaveTrackNote(e, t)}
                                                            className="border-t border-[#2a343c]/70 pt-2 flex flex-col gap-2 text-[11px]"
                                                        >
                                                            <textarea
                                                                rows={2}
                                                                autoFocus
                                                                value={trackNoteDraft}
                                                                onChange={(e) => setTrackNoteDraft(e.target.value)}
                                                                placeholder="Bu ses dosyasına özel not yazın (silmek için boş bırakıp kaydedin)..."
                                                                className="w-full bg-[#0e1518] border border-[#2a343c] rounded-[8px] px-2.5 py-1.5 text-[#f9f8ff] outline-none focus:border-[#f5c518] resize-y"
                                                            />
                                                            <div className="flex items-center justify-end gap-2">
                                                                <button
                                                                    type="button"
                                                                    onClick={() => { setNoteTrackId(null); setTrackNoteDraft(''); }}
                                                                    className="px-2.5 py-1 rounded-[8px] bg-[#263038] text-[#d1d5db] hover:text-[#f9f8ff] cursor-pointer"
                                                                >
                                                                    Vazgeç
                                                                </button>
                                                                <button
                                                                    type="submit"
                                                                    disabled={savingTrackNote}
                                                                    className="px-3 py-1 rounded-[8px] bg-[#f5c518] text-[#0e1518] font-bold hover:brightness-105 disabled:opacity-60 inline-flex items-center gap-1 cursor-pointer"
                                                                >
                                                                    {savingTrackNote && <Loader2 className="size-3 animate-spin" />}
                                                                    {savingTrackNote ? 'Kaydediliyor...' : 'Notu Kaydet'}
                                                                </button>
                                                            </div>
                                                        </form>
                                                    )}
                                                </div>
                                            )
                                        ))}
                                        {filteredTracks.length > trackRenderLimit && (
                                            <div className="flex items-center justify-center gap-2 pt-2">
                                                <button
                                                    type="button"
                                                    onClick={() => setTrackRenderLimit((prev) => prev + 40)}
                                                    className="px-3.5 py-1.5 rounded-[10px] bg-[#1f2830] hover:bg-[#263038] border border-[#2a343c] text-[11px] font-semibold text-[#f5c518] cursor-pointer"
                                                >
                                                    +40 Sürüm Daha Göster ({filteredTracks.length - trackRenderLimit} kaldı)
                                                </button>
                                                <button
                                                    type="button"
                                                    onClick={() => setTrackRenderLimit(filteredTracks.length)}
                                                    className="px-3.5 py-1.5 rounded-[10px] bg-[#1f2830] hover:bg-[#263038] border border-[#2a343c] text-[11px] font-semibold text-[#d1d5db] cursor-pointer"
                                                >
                                                    Tümünü Göster ({filteredTracks.length})
                                                </button>
                                            </div>
                                        )}
                                    </div>
                                </div>

                                {/* Right: Always-Visible Upload Panel */}
                                <div className="lg:w-[330px] xl:w-[360px] shrink-0 border-t lg:border-t-0 lg:border-l border-[#2a343c] pt-4 lg:pt-0 lg:pl-5 flex flex-col gap-3 min-h-0">
                                    <div className="grid grid-cols-2 gap-1 bg-[#0e1518] border border-[#2a343c] rounded-[10px] p-1 shrink-0">
                                        <button
                                            type="button"
                                            disabled={uploadTabLocked}
                                            onClick={() => { if (!uploadTabLocked) setUploadMode('direct'); }}
                                            className={`px-2 py-1.5 rounded-[7px] text-[11px] font-semibold flex items-center justify-center gap-1.5 transition-colors cursor-pointer disabled:opacity-50 disabled:cursor-not-allowed ${uploadMode === 'direct'
                                                    ? 'bg-[#f5c518] text-[#0e1518]'
                                                    : 'text-[#959ca3] hover:text-[#f9f8ff]'
                                                }`}
                                        >
                                            <Upload className="size-3.5" />
                                            Doğrudan Yükle
                                        </button>
                                        <button
                                            type="button"
                                            disabled={uploadTabLocked}
                                            onClick={() => { if (!uploadTabLocked) setUploadMode('video'); }}
                                            className={`px-2 py-1.5 rounded-[7px] text-[11px] font-semibold flex items-center justify-center gap-1.5 transition-colors cursor-pointer disabled:opacity-50 disabled:cursor-not-allowed ${uploadMode === 'video'
                                                    ? 'bg-[#f5c518] text-[#0e1518]'
                                                    : 'text-[#959ca3] hover:text-[#f9f8ff]'
                                                }`}
                                        >
                                            <Film className="size-3.5" />
                                            Videodan Çıkar
                                        </button>
                                    </div>

                                    {uploadMode === 'video' ? (
                                        <VideoExtractorPanel
                                            media={tracksModalItem}
                                            isSeries={isSeries}
                                            audioSources={audioSources}
                                            subtitleExtensions={subtitleExtensions}
                                            initialVideoEntries={pendingVideoEntries}
                                            onConsumedInitialVideos={() => setPendingVideoEntries(null)}
                                            uploadingTracks={uploadingTracks}
                                            uploadProgress={uploadProgress}
                                            uploadStats={uploadStats}
                                            uploadStatusText={uploadStatusText}
                                            onCancelUpload={handleCancelUpload}
                                            startUpload={startUpload}
                                            notify={notify}
                                            onBusyChange={setVideoExtractorBusy}
                                        />
                                    ) : (
                                        <form onSubmit={handleAddTrack} className="flex-1 flex flex-col gap-3 min-h-0">
                                            <div className="shrink-0">
                                                <p className="font-semibold text-[13px] text-[#f5c518]">{isSeries ? 'Ses ve Altyazı Yükle' : 'Ses Dosyası Yükle'}</p>
                                                <p className="text-[11px] text-[#959ca3] mt-0.5 leading-relaxed">
                                                    {isSeries
                                                        ? 'Dosya adındaki S01E01 kodu kullanılır. Aşağıya numara girerseniz kuyruktaki tüm dosyalara uygulanır.'
                                                        : 'Codec, kanal, bitrate, örnekleme, süre ve boyut otomatik algılanır.'}
                                                </p>
                                            </div>

                                            {isSeries && (
                                                <div className="grid grid-cols-2 gap-2 text-[11px] text-[#d1d5db]">
                                                    {[['season_number', 'Sezon'], ['episode_number', 'Bölüm']].map(([field, label]) => (
                                                        <label key={field} className="flex flex-col gap-1">
                                                            {label}
                                                            <input
                                                                type="number"
                                                                min="1"
                                                                max="65535"
                                                                value={trackOptions[field]}
                                                                disabled={uploadingTracks}
                                                                onChange={(e) => setTrackOptions((prev) => ({ ...prev, [field]: e.target.value }))}
                                                                className="w-full rounded-[8px] border border-[#2a343c] bg-[#0e1518] px-2 py-1.5 text-[#f9f8ff]"
                                                            />
                                                        </label>
                                                    ))}
                                                </div>
                                            )}

                                            <div className="bg-[#0e1518] border border-[#2a343c] rounded-[10px] px-2.5 py-2 flex flex-wrap items-center justify-between gap-2 text-[11px]">
                                                <label className="flex items-center gap-2 cursor-pointer">
                                                    <input
                                                        type="checkbox"
                                                        checked={!!trackOptions.delay_enabled}
                                                        disabled={uploadingTracks}
                                                        onChange={(e) => setTrackOptions((prev) => ({
                                                            ...prev,
                                                            delay_enabled: e.target.checked,
                                                            download_delay_days: Number(prev.download_delay_days) > 0 ? prev.download_delay_days : 7,
                                                        }))}
                                                        className="accent-[#f5c518] size-3.5"
                                                    />
                                                    <span className="text-[#d1d5db] font-medium">İndirme Geciktirmesi</span>
                                                </label>
                                                {trackOptions.delay_enabled && (
                                                    <div className="flex items-center gap-1.5">
                                                        <input
                                                            type="number"
                                                            min="1"
                                                            max="3650"
                                                            value={trackOptions.download_delay_days}
                                                            disabled={uploadingTracks}
                                                            onChange={(e) => setTrackOptions((prev) => ({ ...prev, download_delay_days: e.target.value }))}
                                                            className="w-16 rounded-[8px] border border-[#2a343c] bg-[#141d22] px-2 py-1 text-[#f9f8ff]"
                                                        />
                                                        <span className="text-[#959ca3]">gün</span>
                                                    </div>
                                                )}
                                            </div>

                                            <label
                                                onDragEnter={(e) => {
                                                    e.preventDefault();
                                                    e.stopPropagation();
                                                    setIsDraggingFiles(true);
                                                }}
                                                onDragOver={(e) => {
                                                    e.preventDefault();
                                                    e.stopPropagation();
                                                    if (!isDraggingFiles) setIsDraggingFiles(true);
                                                }}
                                                onDragLeave={(e) => {
                                                    e.preventDefault();
                                                    e.stopPropagation();
                                                    if (!e.currentTarget.contains(e.relatedTarget)) {
                                                        setIsDraggingFiles(false);
                                                    }
                                                }}
                                                onDrop={async (e) => {
                                                    e.preventDefault();
                                                    e.stopPropagation();
                                                    setIsDraggingFiles(false);
                                                    const collected = await collectFilesFromDataTransfer(e.dataTransfer);
                                                    handleDirectEntriesAdded(collected);
                                                }}
                                                className={`border-2 border-dashed transition-colors rounded-[14px] p-5 flex flex-col items-center justify-center gap-2 cursor-pointer text-center shrink-0 ${isDraggingFiles
                                                    ? 'border-[#f5c518] bg-[#f5c518]/10'
                                                    : 'border-[#2a343c] hover:border-[#f5c518] bg-[#1f2830]/50'
                                                    }`}
                                            >
                                                <div className="size-10 rounded-full bg-[#f5c518]/15 flex items-center justify-center">
                                                    <Upload className="size-5 text-[#f5c518]" />
                                                </div>
                                                <span className="text-[12.5px] font-semibold text-[#f9f8ff]">
                                                    {isDraggingFiles
                                                        ? 'Dosyaları buraya bırakın'
                                                        : selectedFiles.length > 0
                                                            ? `${selectedFiles.length} dosya seçildi`
                                                            : 'Dosyaları sürükleyin veya tıklayın'}
                                                </span>
                                                <span className="text-[10.5px] text-[#959ca3] leading-snug">
                                                    {uploadExtensions.map((ext) => `.${ext}`).join(', ')}
                                                </span>
                                                <input
                                                    type="file"
                                                    multiple
                                                    accept={uploadExtensions.map((ext) => `.${ext}`).join(',')}
                                                    onChange={(e) => {
                                                        const picked = Array.from(e.target.files || []).map((file) => ({
                                                            file,
                                                            relativePath: file.webkitRelativePath || file.name,
                                                        }));
                                                        handleDirectEntriesAdded(picked);
                                                        e.target.value = '';
                                                    }}
                                                    className="hidden"
                                                />
                                            </label>

                                            {selectedFiles.length > 0 && (
                                                <div className="flex-1 min-h-0 flex flex-col gap-1.5">
                                                    <div className="flex items-center justify-between text-[11px] shrink-0">
                                                        <span className="text-[#d1d5db] font-semibold">
                                                            Kuyruk ({selectedFiles.length}) • {(queuedBytes / (1024 * 1024)).toFixed(1)} MB
                                                        </span>
                                                        {!uploadingTracks && (
                                                            <button
                                                                type="button"
                                                                onClick={() => setSelectedFiles([])}
                                                                className="text-[#ef4444] hover:underline cursor-pointer"
                                                            >
                                                                Temizle
                                                            </button>
                                                        )}
                                                    </div>
                                                    <div className="flex-1 min-h-0 overflow-y-auto flex flex-col gap-1 pr-0.5">
                                                        {selectedFiles.map((f, idx) => (
                                                            <div key={`${f.name}-${idx}`} className="flex items-center justify-between bg-[#1f2830] border border-[#2a343c]/60 px-2.5 py-1.5 rounded-[8px] text-[11px] gap-2">
                                                                <span className="text-[#f9f8ff] truncate flex-1" title={f.name}>{f.name}</span>
                                                                <span className="text-[#959ca3] shrink-0 text-[10px]">
                                                                    {(f.size / (1024 * 1024)).toFixed(1)} MB
                                                                </span>
                                                                {!uploadingTracks && (
                                                                    <button
                                                                        type="button"
                                                                        onClick={() => setSelectedFiles((prev) => prev.filter((_, i) => i !== idx))}
                                                                        className="text-[#959ca3] hover:text-[#ef4444] shrink-0 cursor-pointer"
                                                                        title="Kaldır"
                                                                    >
                                                                        <X className="size-3.5" />
                                                                    </button>
                                                                )}
                                                            </div>
                                                        ))}
                                                    </div>
                                                </div>
                                            )}

                                            {uploadingTracks && (
                                                <div className="flex flex-col gap-1.5 bg-[#0e1518]/60 border border-[#2a343c] rounded-[12px] p-3 shrink-0">
                                                    <div className="flex items-center justify-between text-[11.5px] gap-2">
                                                        <span className="text-[#d1d5db] truncate">
                                                            {uploadStatusText || (uploadProgress < 100
                                                                ? 'Dosyalar yükleniyor...'
                                                                : 'Yüklendi — analiz ediliyor...')}
                                                        </span>
                                                        <span className="font-bold text-[#f5c518] shrink-0">%{uploadStats.percentLabel}</span>
                                                    </div>
                                                    <div className="w-full h-2 bg-[#1f2830] rounded-full overflow-hidden border border-[#2a343c]">
                                                        <div
                                                            className="h-full bg-[#f5c518] transition-all duration-150"
                                                            style={{ width: `${Math.min(100, uploadProgress)}%` }}
                                                        />
                                                    </div>
                                                    <div className="flex items-center justify-between text-[10.5px] text-[#959ca3]">
                                                        <span>
                                                            {uploadStats.totalMB > 0
                                                                ? `${uploadStats.loadedMB.toFixed(1)} / ${uploadStats.totalMB.toFixed(1)} MB`
                                                                : ''}
                                                        </span>
                                                        <span className="flex items-center gap-2">
                                                            {uploadStats.speedText && (
                                                                <span className="text-[#f5c518] font-medium">{uploadStats.speedText}</span>
                                                            )}
                                                            {uploadStats.etaText && <span>~{uploadStats.etaText}</span>}
                                                        </span>
                                                    </div>
                                                </div>
                                            )}

                                            <div className="flex items-center gap-2 mt-auto pt-1 shrink-0">
                                                <button
                                                    type="submit"
                                                    disabled={uploadingTracks || selectedFiles.length === 0}
                                                    className="flex-1 bg-[#f5c518] hover:brightness-105 disabled:opacity-50 text-[#0e1518] font-bold text-[13px] py-2.5 rounded-[12px] flex items-center justify-center gap-2 cursor-pointer"
                                                >
                                                    {uploadingTracks ? (
                                                        <>
                                                            <Loader2 className="size-4 animate-spin" />
                                                            {uploadProgress < 100
                                                                ? `Yükleniyor (%${uploadStats.percentLabel})...`
                                                                : 'Analiz Ediliyor...'}
                                                        </>
                                                    ) : (
                                                        <>
                                                            <Upload className="size-4" />
                                                            {selectedFiles.length > 0 ? `Yükle (${selectedFiles.length} Dosya)` : 'Yükle ve Algıla'}
                                                        </>
                                                    )}
                                                </button>
                                                {uploadingTracks && (
                                                    <button
                                                        type="button"
                                                        onClick={handleCancelUpload}
                                                        className="bg-[#ef4444]/15 hover:bg-[#ef4444]/25 border border-[#ef4444]/40 text-[#f87171] font-bold text-[12px] px-3 py-2.5 rounded-[12px] flex items-center gap-1 cursor-pointer shrink-0"
                                                    >
                                                        <X className="size-4" />
                                                        İptal
                                                    </button>
                                                )}
                                            </div>
                                        </form>
                                    )}
                                </div>
                            </div>
                        </div>
                    </div>
                );
            })()}

            {deleteConfirm && (
                <div className="fixed inset-0 z-50 bg-black/75 flex items-center justify-center p-4">
                    <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] w-full max-w-md p-6 flex flex-col gap-4 shadow-2xl">
                        <div className="flex items-start justify-between gap-3">
                            <div>
                                <h3 className="text-[16px] font-bold text-[#f9f8ff]">
                                    {deleteConfirm.mode === 'single'
                                        ? 'İçeriği Sil'
                                        : `Seçili İçerikleri Sil (${deleteConfirm.ids.length})`}
                                </h3>
                                <p className="text-[13px] text-[#959ca3] mt-1">
                                    {deleteConfirm.mode === 'single'
                                        ? `"${deleteConfirm.title}" içeriğini silmek istediğinize emin misiniz?`
                                        : `Seçili ${deleteConfirm.ids.length} içeriği silmek istediğinize emin misiniz?`}
                                </p>
                            </div>
                            <button
                                type="button"
                                onClick={() => !deletingSingleMedia && !bulkDeletingMedia && setDeleteConfirm(null)}
                                className="text-[#959ca3] hover:text-[#f9f8ff] p-1 cursor-pointer"
                                aria-label="Kapat"
                            >
                                <X className="size-4" />
                            </button>
                        </div>

                        <label className="flex items-start gap-3 bg-[#1f2830] border border-[#2a343c] rounded-[12px] p-3.5 cursor-pointer select-none">
                            <input
                                type="checkbox"
                                checked={deleteFilesWithMedia}
                                onChange={(e) => setDeleteFilesWithMedia(e.target.checked)}
                                disabled={deletingSingleMedia || bulkDeletingMedia}
                                className="accent-[#ef4444] size-4 mt-0.5 shrink-0 cursor-pointer"
                            />
                            <div className="flex flex-col gap-0.5">
                                <span className="text-[13px] font-semibold text-[#f9f8ff]">
                                    Bağlı dosyalar da silinsin mi?
                                </span>
                                <span className="text-[11.5px] text-[#959ca3]">
                                    İşaretlenirse diskteki ve gateway sunucularındaki ses ve altyazı dosyaları da kalıcı olarak silinir.
                                </span>
                            </div>
                        </label>

                        <div className="flex items-center justify-end gap-2.5 pt-1">
                            <button
                                type="button"
                                onClick={() => setDeleteConfirm(null)}
                                disabled={deletingSingleMedia || bulkDeletingMedia}
                                className="bg-[#1f2830] hover:bg-[#263038] border border-[#2a343c] text-[#f9f8ff] font-semibold text-[13px] px-4 py-2 rounded-[12px] cursor-pointer disabled:opacity-60"
                            >
                                İptal
                            </button>
                            <button
                                type="button"
                                onClick={confirmMediaDelete}
                                disabled={deletingSingleMedia || bulkDeletingMedia}
                                className="bg-[#ef4444] hover:bg-[#dc2626] text-white font-bold text-[13px] px-4 py-2 rounded-[12px] flex items-center gap-2 cursor-pointer disabled:opacity-60"
                            >
                                {(deletingSingleMedia || bulkDeletingMedia) ? (
                                    <Loader2 className="size-4 animate-spin" />
                                ) : (
                                    <Trash2 className="size-4" />
                                )}
                                {deletingSingleMedia || bulkDeletingMedia
                                    ? 'Siliniyor...'
                                    : deleteFilesWithMedia
                                        ? 'Dosyalarla Birlikte Sil'
                                        : 'Sadece İçeriği Sil'}
                            </button>
                        </div>
                    </div>
                </div>
            )}
            {convertTrack && (
                <AdminTrackConvertModal
                    track={convertTrack}
                    onClose={() => setConvertTrack(null)}
                    onCompleted={() => {
                        if (tracksModalItem?.id) {
                            refreshTracksModal(tracksModalItem.id);
                        }
                    }}
                    notify={notify}
                />
            )}
            {bulkConvertOpen && selectedTrackIds.length > 0 && (
                <AdminTrackBulkConvertModal
                    trackIds={selectedTrackIds}
                    onClose={() => setBulkConvertOpen(false)}
                    onCompleted={() => {
                        setSelectedTrackIds([]);
                        if (tracksModalItem?.id) {
                            refreshTracksModal(tracksModalItem.id);
                        }
                    }}
                    notify={notify}
                />
            )}
        </AdminLayout>
    );
}
