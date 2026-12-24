/**
 * Language detection, Turkish track auto-selection, and 100% AudioFileNamer-compatible
 * canonical TSI filename generation.
 */

const TURKISH_LANG_CODES = new Set(['tr', 'tur', 'turkish', 'türkçe', 'turkce', 'tr-tr']);

export function isTurkishLanguage(lang, name = '') {
    const l = String(lang || '').trim().toLowerCase();
    if (TURKISH_LANG_CODES.has(l) || l.startsWith('tr-')) {
        return true;
    }
    const n = String(name || '').trim().toLowerCase();
    if (/\b(turkish|t[üu]rk[çc]e|tur|tr)\b/i.test(n)) {
        return true;
    }
    return false;
}

export function formatLanguageBadge(lang) {
    const l = String(lang || 'und').trim().toUpperCase();
    if (l === 'TUR' || l === 'TR' || l.startsWith('TR-')) return 'TR';
    if (l === 'ENG' || l === 'EN' || l.startsWith('EN-')) return 'EN';
    if (l === 'UND' || l === '') return 'BELİRSİZ';
    return l.slice(0, 6);
}

/**
 * Determine initial audio track selection according to TSI rules:
 * - If 1 audio track -> auto-select it.
 * - If multiple -> find Turkish tracks.
 *   - If 1 Turkish track -> auto-select it.
 *   - If >1 Turkish tracks -> leave unselected (or highlight) so user chooses.
 *   - If 0 Turkish tracks -> leave unselected so user chooses manually.
 */
export function suggestAudioTrackSelection(audioTracks) {
    if (!audioTracks || audioTracks.length === 0) {
        return { selectedTrackNumber: null, status: 'none', turkishTracks: [] };
    }
    if (audioTracks.length === 1) {
        return {
            selectedTrackNumber: audioTracks[0].trackNumber,
            status: 'single_auto',
            turkishTracks: isTurkishLanguage(audioTracks[0].language, audioTracks[0].name) ? [audioTracks[0]] : [],
        };
    }

    const turkishTracks = audioTracks.filter((t) => isTurkishLanguage(t.language, t.name));
    if (turkishTracks.length === 1) {
        return {
            selectedTrackNumber: turkishTracks[0].trackNumber,
            status: 'turkish_auto',
            turkishTracks,
        };
    }
    if (turkishTracks.length > 1) {
        return {
            selectedTrackNumber: null,
            status: 'multiple_turkish',
            turkishTracks,
        };
    }
    return {
        selectedTrackNumber: null,
        status: 'manual_required',
        turkishTracks: [],
    };
}

/**
 * Suggest initial subtitle selections:
 * Auto-select supported Turkish subtitles (Full and Forced).
 */
export function suggestSubtitleSelections(subtitleTracks) {
    const selected = new Map(); // trackNumber -> 'full' | 'forced'
    for (const t of subtitleTracks || []) {
        if (!t.supported) continue;
        if (isTurkishLanguage(t.language, t.name)) {
            selected.set(t.trackNumber, t.subtitleType === 'forced' ? 'forced' : 'full');
        }
    }
    return selected;
}

/**
 * Parse S01E01 hints from a video filename (used as initial default for series inputs).
 */
export function parseEpisodeFromFileName(fileName) {
    const m = String(fileName || '').match(/S(\d{1,2})\s*E(\d{1,2})/i);
    if (!m) return { seasonNumber: '', episodeNumber: '' };
    return {
        seasonNumber: String(parseInt(m[1], 10)),
        episodeNumber: String(parseInt(m[2], 10)),
    };
}

// --- Mirror of App\Services\AudioFileNamer ---

function asciiTransliterate(str) {
    const map = {
        ç: 'c', Ç: 'C', ğ: 'g', Ğ: 'G', ı: 'i', İ: 'I',
        ö: 'o', Ö: 'O', ş: 's', Ş: 'S', ü: 'u', Ü: 'U',
    };
    return String(str || '')
        .replace(/[çÇğĞıİöÖşŞüÜ]/g, (ch) => map[ch] || ch)
        .normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '');
}

export function sanitizeDotToken(value) {
    const ascii = asciiTransliterate(String(value || '').trim());
    return ascii
        .replace(/[^A-Za-z0-9+\-]+/g, '.')
        .replace(/\.{2,}/g, '.')
        .replace(/^[.\-]+|[.\-]+$/g, '');
}

function formatKbps(bitrate) {
    const m = String(bitrate || '').match(/(\d+(?:\.\d+)?)/);
    if (!m) return null;
    const val = Math.round(parseFloat(m[1]));
    return val > 0 ? `${val}Kbps` : null;
}

function formatFpsToken(fps) {
    const m = String(fps || '').match(/(\d+(?:\.\d+)?)/);
    if (!m) return null;
    const val = parseFloat(m[1]);
    if (val >= 20 && val <= 120) return `${Math.floor(val)}Fps`;
    return null;
}

function formatChannelsToken(channels) {
    const ch = String(channels || '');
    if (ch.includes('7.1') || ch.includes('8')) return '8Ch';
    if (ch.includes('5.1') || ch.includes('6')) return '6Ch';
    if (ch.includes('2.0') || /stereo/i.test(ch) || ch.includes('2')) return '2Ch';
    if (ch.includes('1.0') || /mono/i.test(ch) || ch.includes('1')) return '1Ch';
    return null;
}

function formatCodecToken(codec) {
    const upper = String(codec || '').trim().toUpperCase();
    if (!upper || upper === '-') return null;
    if (upper.includes('TRUEHD')) return upper.includes('ATMOS') ? 'TrueHD.Atmos' : 'TrueHD';
    if (upper.includes('DTS-HD') || upper.includes('DTSHD')) return 'DTS-HD';
    if (upper.includes('DTS') || upper.includes('DCA')) return 'DTS';
    if (upper.includes('E-AC3') || upper.includes('EAC3') || upper.includes('DDP')) {
        return upper.includes('ATMOS') ? 'E-AC3.Atmos' : 'E-AC3';
    }
    if (upper.includes('AC3') || upper.includes('AC-3')) return 'AC3';
    if (upper.includes('AAC')) return 'AAC';
    if (upper.includes('FLAC')) return 'FLAC';
    if (upper.includes('OPUS')) return 'OPUS';
    if (upper.includes('MP3')) return 'MP3';
    return sanitizeDotToken(codec);
}

/**
 * Build canonical TSI audio filename matching App\Services\AudioFileNamer::build().
 */
export function buildTsiAudioFileName({
    media,
    seasonNumber,
    episodeNumber,
    bitrate,
    fps,
    channels,
    codec,
    sourceRelease,
    edition,
    ext,
}) {
    const parts = [];
    const titleToken = sanitizeDotToken(media?.title || 'Audio') || 'Audio';
    parts.push(titleToken);

    const s = parseInt(seasonNumber, 10);
    const e = parseInt(episodeNumber, 10);
    const epCode = (s > 0 && e > 0) ? `S${String(s).padStart(2, '0')}E${String(e).padStart(2, '0')}` : null;

    if (media?.type === 'series' || (media?.type === 'documentary' && epCode)) {
        if (epCode) parts.push(epCode);
    } else if (media?.release_year) {
        const ym = String(media.release_year).match(/(19\d{2}|20\d{2})/);
        if (ym) parts.push(ym[1]);
    }

    const edToken = sanitizeDotToken(edition);
    if (edToken) parts.push(edToken);

    const kbps = formatKbps(bitrate);
    if (kbps) parts.push(kbps);

    const fpsTok = formatFpsToken(fps);
    if (fpsTok) parts.push(fpsTok);

    const chTok = formatChannelsToken(channels);
    if (chTok) parts.push(chTok);

    const fmtTok = formatCodecToken(codec);
    if (fmtTok) parts.push(fmtTok);

    const srcTok = sanitizeDotToken(sourceRelease);
    if (srcTok) parts.push(srcTok);

    parts.push('TR', 'Audio', 'TSI');

    const cleanExt = String(ext || 'ac3').replace(/^\./, '').toLowerCase() || 'ac3';
    return `${parts.filter(Boolean).join('.')}.${cleanExt}`;
}

/**
 * Build canonical TSI subtitle filename matching App\Services\AudioFileNamer::buildSubtitleNameForTrack().
 * Also ensures TrackUploadContext's normalizeReleaseStem() matches the paired audio file!
 */
export function buildTsiSubtitleFileName({ audioFileName, media, seasonNumber, episodeNumber, subtitleExt, isForced }) {
    const cleanExt = String(subtitleExt || 'srt').replace(/^\./, '').toLowerCase() || 'srt';
    const dotIdx = String(audioFileName || '').lastIndexOf('.');
    const audioStem = dotIdx > 0 ? audioFileName.slice(0, dotIdx) : String(audioFileName || 'Subtitle');

    if (!isForced) {
        return `${audioStem}.${cleanExt}`;
    }

    const s = parseInt(seasonNumber, 10);
    const e = parseInt(episodeNumber, 10);
    if (media?.type === 'series' || (s > 0 && e > 0)) {
        const epMatch = audioStem.match(/((?:^|[._-])S\d{1,2}E\d{1,2})(?=[._-]|$)/i);
        if (epMatch) {
            const pos = epMatch.index + epMatch[1].length;
            return `${audioStem.slice(0, pos)}.Forced${audioStem.slice(pos)}.${cleanExt}`;
        }
    }

    const yearMatch = String(media?.release_year || '').match(/(19\d{2}|20\d{2})/);
    if (yearMatch) {
        const ym = audioStem.match(new RegExp(`(?:^|[._-])(${yearMatch[1]})(?=[._-]|$)`));
        if (ym) {
            const pos = ym.index + ym[0].length;
            return `${audioStem.slice(0, pos)}.Forced${audioStem.slice(pos)}.${cleanExt}`;
        }
    }

    if (audioStem.includes('.TR.Audio.TSI')) {
        return `${audioStem.replace('.TR.Audio.TSI', '.Forced.TR.Audio.TSI')}.${cleanExt}`;
    }

    return `${audioStem}.Forced.${cleanExt}`;
}

function escapeRegExp(str) {
    return str.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
}

function matchesSourceKeyword(haystackLower, keywordLower) {
    if (!keywordLower) return false;
    // Short keys (e.g. "nf", "tv", "dsnp") require non-alphanumeric/+ boundaries to avoid false hits like "info" or "tv+".
    if (keywordLower.length <= 3) {
        const re = new RegExp(`(?:^|[^a-z0-9+])${escapeRegExp(keywordLower)}(?=$|[^a-z0-9+])`, 'i');
        return re.test(haystackLower);
    }
    return haystackLower.includes(keywordLower);
}

/**
 * Match an audio source from a filename or path against AudioSource records,
 * mirroring App\Services\TrackTaxonomyMatcher::matchAudioSource().
 */
export function matchAudioSourceFromText(audioSources = [], haystack = '') {
    const normalized = String(haystack || '').toLowerCase().trim();
    if (!normalized || !Array.isArray(audioSources) || audioSources.length === 0) {
        return null;
    }

    let bestItem = null;
    let bestLen = -1;

    for (const item of audioSources) {
        if (!item || item.is_active === false) continue;

        const candidates = [];
        if (Array.isArray(item.matching_keys)) {
            candidates.push(...item.matching_keys);
        }
        if (item.name) candidates.push(item.name);
        if (item.file_label) candidates.push(item.file_label);

        for (const rawKey of candidates) {
            const key = String(rawKey || '').toLowerCase().trim();
            if (!key) continue;
            if (key.length > bestLen && matchesSourceKeyword(normalized, key)) {
                bestItem = item;
                bestLen = key.length;
            }
        }
    }

    return bestItem;
}
