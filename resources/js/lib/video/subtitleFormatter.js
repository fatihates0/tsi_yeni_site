/**
 * Subtitle formatting (SRT, ASS/SSA, VTT) and Full vs Forced classification.
 */

const textDecoder = new TextDecoder('utf-8', { fatal: false });
const textEncoder = new TextEncoder();

export function formatSrtTime(ms) {
    const safe = Math.max(0, Math.round(ms));
    const h = Math.floor(safe / 3600000);
    const m = Math.floor((safe % 3600000) / 60000);
    const s = Math.floor((safe % 60000) / 1000);
    const rem = safe % 1000;
    return `${String(h).padStart(2, '0')}:${String(m).padStart(2, '0')}:${String(s).padStart(2, '0')},${String(rem).padStart(3, '0')}`;
}

export function formatVttTime(ms) {
    const safe = Math.max(0, Math.round(ms));
    const h = Math.floor(safe / 3600000);
    const m = Math.floor((safe % 3600000) / 60000);
    const s = Math.floor((safe % 60000) / 1000);
    const rem = safe % 1000;
    return `${String(h).padStart(2, '0')}:${String(m).padStart(2, '0')}:${String(s).padStart(2, '0')}.${String(rem).padStart(3, '0')}`;
}

export function formatAssTime(ms) {
    const safe = Math.max(0, Math.round(ms));
    const h = Math.floor(safe / 3600000);
    const m = Math.floor((safe % 3600000) / 60000);
    const s = Math.floor((safe % 60000) / 1000);
    const cs = Math.floor((safe % 1000) / 10);
    return `${h}:${String(m).padStart(2, '0')}:${String(s).padStart(2, '0')}.${String(cs).padStart(2, '0')}`;
}

/**
 * Build final subtitle Uint8Array from collected cues.
 * @param {Array<{startMs: number, endMs: number, data: Uint8Array}>} cues
 * @param {'srt'|'ass'|'ssa'|'vtt'} format
 * @param {Uint8Array|null} codecPrivate
 * @returns {{ bytes: Uint8Array, cueCount: number }}
 */
export function buildSubtitleBytes(cues, format, codecPrivate = null) {
    const sorted = [...cues].sort((a, b) => a.startMs - b.startMs);

    if (format === 'ass' || format === 'ssa') {
        let header = codecPrivate && codecPrivate.length > 0
            ? textDecoder.decode(codecPrivate).replace(/\r\n/g, '\n').trimEnd()
            : `[Script Info]\nScriptType: v4.00+\n\n[V4+ Styles]\nFormat: Name, Fontname, Fontsize, PrimaryColour, SecondaryColour, OutlineColour, BackColour, Bold, Italic, Underline, StrikeOut, ScaleX, ScaleY, Spacing, Angle, BorderStyle, Outline, Shadow, Alignment, MarginL, MarginR, MarginV, Encoding\nStyle: Default,Arial,20,&H00FFFFFF,&H000000FF,&H00000000,&H00000000,0,0,0,0,100,100,0,0,1,2,2,2,10,10,10,1\n\n[Events]\nFormat: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text`;

        if (!/\[Events\]/i.test(header)) {
            header += '\n\n[Events]\nFormat: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text';
        }

        const lines = [header];
        let count = 0;
        for (const cue of sorted) {
            const raw = textDecoder.decode(cue.data).replace(/\r\n/g, '\n').trim();
            if (!raw) continue;
            // Matroska ASS block: ReadOrder,Layer,Style,Name,MarginL,MarginR,MarginV,Effect,Text
            const parts = raw.split(',');
            if (parts.length >= 9) {
                const layer = parts[1] || '0';
                const style = parts[2] || 'Default';
                const name = parts[3] || '';
                const mL = parts[4] || '0';
                const mR = parts[5] || '0';
                const mV = parts[6] || '0';
                const effect = parts[7] || '';
                const text = parts.slice(8).join(',');
                const start = formatAssTime(cue.startMs);
                const end = formatAssTime(Math.max(cue.endMs, cue.startMs + 500));
                lines.push(`Dialogue: ${layer},${start},${end},${style},${name},${mL},${mR},${mV},${effect},${text}`);
            } else {
                const start = formatAssTime(cue.startMs);
                const end = formatAssTime(Math.max(cue.endMs, cue.startMs + 500));
                lines.push(`Dialogue: 0,${start},${end},Default,,0,0,0,,${raw.replace(/\n/g, '\\N')}`);
            }
            count++;
        }
        return { bytes: textEncoder.encode(lines.join('\n') + '\n'), cueCount: count };
    }

    if (format === 'vtt') {
        const chunks = ['WEBVTT\n\n'];
        let count = 0;
        for (const cue of sorted) {
            const text = textDecoder.decode(cue.data).replace(/\r\n/g, '\n').trim();
            if (!text) continue;
            const start = formatVttTime(cue.startMs);
            const end = formatVttTime(Math.max(cue.endMs, cue.startMs + 500));
            chunks.push(`${start} --> ${end}\n${text}\n\n`);
            count++;
        }
        return { bytes: textEncoder.encode(chunks.join('')), cueCount: count };
    }

    // Default: SRT
    const chunks = [];
    let idx = 1;
    for (const cue of sorted) {
        const text = textDecoder.decode(cue.data).replace(/\r\n/g, '\n').trim();
        if (!text) continue;
        const start = formatSrtTime(cue.startMs);
        const end = formatSrtTime(Math.max(cue.endMs, cue.startMs + 500));
        chunks.push(`${idx}\n${start} --> ${end}\n${text}\n\n`);
        idx++;
    }
    return { bytes: textEncoder.encode(chunks.join('')), cueCount: idx - 1 };
}

/**
 * Classify subtitle tracks as 'full' or 'forced' using metadata first,
 * then title keywords, then cue count / density / size heuristics.
 * Never relies solely on file size without considering cue density & context.
 *
 * @param {Array<object>} subtitleTracks
 * @param {number} durationSec
 * @returns {Array<object>}
 */
export function classifySubtitles(subtitleTracks, durationSec = 0) {
    const durationMin = durationSec > 0 ? durationSec / 60 : 0;

    // Find max cue count among non-metadata-forced tracks in the same language for relative density
    const maxCuesByLang = new Map();
    for (const t of subtitleTracks) {
        const lang = (t.langGroup || t.language || 'und').toLowerCase();
        const cues = Number(t.cueCount || 0);
        if (cues > (maxCuesByLang.get(lang) || 0)) {
            maxCuesByLang.set(lang, cues);
        }
    }

    return subtitleTracks.map((t) => {
        const nameLower = String(t.name || '').toLowerCase();

        // Priority 1: Container Forced flag
        if (t.flagForced === true) {
            return {
                ...t,
                subtitleType: 'forced',
                classificationSource: 'metadata',
                classificationReason: 'Konteyner Forced metadata bayrağı',
            };
        }

        // Priority 2: Explicit title keywords
        if (/\b(forced|zorunlu|signs?|songs?|foreign|yabanc[ıi]|tabela)\b/i.test(nameLower)) {
            return {
                ...t,
                subtitleType: 'forced',
                classificationSource: 'title',
                classificationReason: `Parça başlığı ("${t.name}")`,
            };
        }

        if (/\b(full|tam|sdh|cc)\b/i.test(nameLower)) {
            return {
                ...t,
                subtitleType: 'full',
                classificationSource: 'title',
                classificationReason: `Parça başlığı ("${t.name}")`,
            };
        }

        // Priority 3: Cue count + density + relative comparison (when cues were sampled/extracted)
        const cueCount = Number(t.cueCount || 0);
        if (cueCount > 0) {
            const lang = (t.langGroup || t.language || 'und').toLowerCase();
            const maxSameLang = maxCuesByLang.get(lang) || cueCount;
            const cuesPerMin = durationMin > 0 ? cueCount / durationMin : null;

            const isRelativelySparse = maxSameLang >= 200 && cueCount <= maxSameLang * 0.25;
            const isLowDensity = cuesPerMin !== null ? (cueCount < 160 && cuesPerMin < 2.2) : cueCount < 100;

            if (isRelativelySparse || isLowDensity) {
                const densityNote = cuesPerMin !== null ? `${cuesPerMin.toFixed(1)} satır/dk` : `${cueCount} satır`;
                return {
                    ...t,
                    subtitleType: 'forced',
                    classificationSource: 'heuristic',
                    classificationReason: `Düşük satır yoğunluğu (${cueCount} satır, ${densityNote})`,
                };
            }

            return {
                ...t,
                subtitleType: 'full',
                classificationSource: 'heuristic',
                classificationReason: `Tam altyazı yoğunluğu (${cueCount} satır)`,
            };
        }

        // Default fallback before extraction if no metadata/title hint
        return {
            ...t,
            subtitleType: 'full',
            classificationSource: 'default',
            classificationReason: 'Varsayılan (Forced etiketi yok)',
        };
    });
}
