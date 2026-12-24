/**
 * Streaming ISOBMFF / MP4 (.mp4, .m4v, .mov) Analyzer & Demuxer.
 * Jumps over mdat during analysis and streams only selected sample ranges during extraction.
 */
import { buildAdtsHeader, inspectAudioFrames, parseAacAudioSpecificConfig } from './audioFrameParser.js';
import { buildSubtitleBytes } from './subtitleFormatter.js';

const textDecoder = new TextDecoder('utf-8', { fatal: false });
const asciiDecoder = new TextDecoder('ascii', { fatal: false });

function u16(b, o) {
    return (b[o] << 8) | b[o + 1];
}
function u32(b, o) {
    return ((b[o] << 24) | (b[o + 1] << 16) | (b[o + 2] << 8) | b[o + 3]) >>> 0;
}
function u64(b, o) {
    return u32(b, o) * 4294967296 + u32(b, o + 4);
}
function fourcc(b, o) {
    return asciiDecoder.decode(b.subarray(o, o + 4));
}

function decodeMdhdLanguage(packed) {
    if (!packed) return 'und';
    const c1 = ((packed >> 10) & 0x1f) + 0x60;
    const c2 = ((packed >> 5) & 0x1f) + 0x60;
    const c3 = (packed & 0x1f) + 0x60;
    const code = String.fromCharCode(c1, c2, c3);
    return /^[a-z]{3}$/.test(code) ? code : 'und';
}

function iterBoxes(buf, start, end) {
    const boxes = [];
    let pos = start;
    while (pos + 8 <= end) {
        let size = u32(buf, pos);
        const type = fourcc(buf, pos + 4);
        let hdrSize = 8;
        if (size === 1) {
            if (pos + 16 > end) break;
            size = u64(buf, pos + 8);
            hdrSize = 16;
        } else if (size === 0) {
            size = end - pos;
        }
        if (size < hdrSize || pos + size > end) break;
        boxes.push({ type, start: pos + hdrSize, end: pos + size });
        pos += size;
    }
    return boxes;
}

function findBox(buf, start, end, type) {
    return iterBoxes(buf, start, end).find((b) => b.type === type) || null;
}

function readDescrSize(buf, pos, end) {
    let len = 0;
    let bytesRead = 0;
    while (bytesRead < 4 && pos + bytesRead < end) {
        const b = buf[pos + bytesRead++];
        len = (len << 7) | (b & 0x7f);
        if (!(b & 0x80)) break;
    }
    return { len, bytesRead };
}

function parseEsdsAudioSpecificConfig(buf, start, end) {
    let pos = start + 4; // skip version + flags
    while (pos + 2 < end) {
        const tag = buf[pos++];
        const { len, bytesRead } = readDescrSize(buf, pos, end);
        pos += bytesRead;
        const descrEnd = Math.min(end, pos + len);

        if (tag === 0x03) {
            // ES_Descriptor
            if (pos + 3 > descrEnd) break;
            pos += 2; // ES_ID
            const flags = buf[pos++];
            if (flags & 0x80) pos += 2; // streamDependenceFlag
            if (flags & 0x40 && pos < descrEnd) pos += 1 + buf[pos]; // URL_Flag
            if (flags & 0x20) pos += 2; // OCRstreamFlag
            continue;
        }
        if (tag === 0x04) {
            // DecoderConfigDescriptor (13 fixed bytes before sub-descriptors)
            if (pos + 13 > descrEnd) break;
            pos += 13;
            continue;
        }
        if (tag === 0x05) {
            // DecoderSpecificInfo = AudioSpecificConfig
            if (len >= 2 && pos + len <= end) {
                return new Uint8Array(buf.subarray(pos, pos + len));
            }
            break;
        }
        pos = descrEnd;
    }
    return null;
}

function parseStsd(buf, start, end) {
    if (start + 8 > end) return null;
    const entryCount = u32(buf, start + 4);
    if (entryCount < 1) return null;
    const entries = iterBoxes(buf, start + 8, end);
    if (!entries.length) return null;
    const e = entries[0];
    const type = e.type;
    let width = 0;
    let height = 0;
    let channels = 0;
    let sampleRate = 0;
    let codecPrivate = null;
    let isAtmos = false;

    if (e.start + 78 <= e.end && (type.startsWith('avc') || type.startsWith('hvc') || type.startsWith('hev') || type === 'av01' || type === 'mp4v' || type === 'vp09')) {
        width = u16(buf, e.start + 24);
        height = u16(buf, e.start + 26);
    } else if (e.start + 28 <= e.end) {
        channels = u16(buf, e.start + 16);
        sampleRate = u32(buf, e.start + 24) >>> 16;
        for (const sub of iterBoxes(buf, e.start + 28, e.end)) {
            if (sub.type === 'esds') {
                codecPrivate = parseEsdsAudioSpecificConfig(buf, sub.start, sub.end);
            } else if (sub.type === 'wave') {
                const innerEsds = findBox(buf, sub.start, sub.end, 'esds');
                if (innerEsds) {
                    codecPrivate = parseEsdsAudioSpecificConfig(buf, innerEsds.start, innerEsds.end);
                }
            } else if (sub.type === 'dec3' && sub.start + 2 <= sub.end) {
                // Dolby Digital Plus Specific Box: check flag_ec3_extension_type_a (Atmos JOC)
                if (sub.end - sub.start >= 6) {
                    const lastByte = buf[sub.end - 1];
                    if (lastByte & 0x01) isAtmos = true;
                }
            }
        }
    }

    return { type, width, height, channels, sampleRate, codecPrivate, isAtmos };
}

function parseStts(buf, start, end) {
    if (start + 8 > end) return [];
    const count = u32(buf, start + 4);
    const entries = [];
    let pos = start + 8;
    for (let i = 0; i < count && pos + 8 <= end; i++) {
        entries.push({ sampleCount: u32(buf, pos), sampleDelta: u32(buf, pos + 4) });
        pos += 8;
    }
    return entries;
}

function parseStsc(buf, start, end) {
    if (start + 8 > end) return [];
    const count = u32(buf, start + 4);
    const entries = [];
    let pos = start + 8;
    for (let i = 0; i < count && pos + 12 <= end; i++) {
        entries.push({
            firstChunk: u32(buf, pos),
            samplesPerChunk: u32(buf, pos + 4),
            sampleDescIndex: u32(buf, pos + 8),
        });
        pos += 12;
    }
    return entries;
}

function parseStsz(buf, start, end) {
    if (start + 12 > end) return { sampleSize: 0, sizes: [] };
    const sampleSize = u32(buf, start + 4);
    const count = u32(buf, start + 8);
    if (sampleSize > 0) {
        return { sampleSize, count, sizes: null };
    }
    const sizes = new Uint32Array(count);
    let pos = start + 12;
    for (let i = 0; i < count && pos + 4 <= end; i++) {
        sizes[i] = u32(buf, pos);
        pos += 4;
    }
    return { sampleSize: 0, count, sizes };
}

function parseStco(buf, start, end, is64) {
    if (start + 8 > end) return [];
    const count = u32(buf, start + 4);
    const offsets = new Float64Array(count);
    let pos = start + 8;
    const step = is64 ? 8 : 4;
    for (let i = 0; i < count && pos + step <= end; i++) {
        offsets[i] = is64 ? u64(buf, pos) : u32(buf, pos);
        pos += step;
    }
    return offsets;
}

function buildSampleTable(stsc, stsz, chunkOffsets) {
    const totalSamples = stsz.count || (stsz.sizes ? stsz.sizes.length : 0);
    const samples = [];
    let sampleIdx = 0;
    for (let chunkIdx = 0; chunkIdx < chunkOffsets.length && sampleIdx < totalSamples; chunkIdx++) {
        const chunkNum = chunkIdx + 1;
        let samplesInChunk = 1;
        for (let i = stsc.length - 1; i >= 0; i--) {
            if (chunkNum >= stsc[i].firstChunk) {
                samplesInChunk = stsc[i].samplesPerChunk;
                break;
            }
        }
        let offset = chunkOffsets[chunkIdx];
        for (let s = 0; s < samplesInChunk && sampleIdx < totalSamples; s++) {
            const size = stsz.sampleSize > 0 ? stsz.sampleSize : stsz.sizes[sampleIdx];
            samples.push({ offset, size });
            offset += size;
            sampleIdx++;
        }
    }
    return samples;
}

function formatFps(fps) {
    if (!fps || fps <= 0) return null;
    if (Math.abs(fps - 23.976) < 0.012) return '23.976 FPS';
    if (Math.abs(fps - 24) < 0.012) return '24 FPS';
    if (Math.abs(fps - 25) < 0.05) return '25 FPS';
    if (Math.abs(fps - 29.97) < 0.015) return '29.97 FPS';
    if (Math.abs(fps - 30) < 0.015) return '30 FPS';
    if (Math.abs(fps - 50) < 0.1) return '50 FPS';
    if (Math.abs(fps - 59.94) < 0.03) return '59.94 FPS';
    if (Math.abs(fps - 60) < 0.03) return '60 FPS';
    return `${fps.toFixed(3).replace(/\.?0+$/, '')} FPS`;
}

/**
 * Analyze MP4/M4V/MOV by reading only box headers + moov box.
 */
export async function analyzeMp4(reader, onProgress) {
    onProgress?.(10, 'MP4 kutu yapısı taranıyor...');
    let pos = 0;
    let moovBox = null;

    while (pos + 8 <= reader.size) {
        reader.assertNotCancelled();
        const hdr = await reader.readBytes(pos, 16);
        if (hdr.length < 8) break;
        let size = u32(hdr, 0);
        const type = fourcc(hdr, 4);
        let hdrSize = 8;
        if (size === 1) {
            if (hdr.length < 16) break;
            size = u64(hdr, 8);
            hdrSize = 16;
        } else if (size === 0) {
            size = reader.size - pos;
        }
        if (size < hdrSize) break;
        if (type === 'moov') {
            moovBox = { start: pos + hdrSize, end: pos + size };
            break;
        }
        pos += size;
    }

    if (!moovBox) {
        throw new Error('Geçersiz MP4 dosyası: moov başlığı bulunamadı.');
    }

    onProgress?.(35, 'moov meta verisi okunuyor...');
    const moovLen = moovBox.end - moovBox.start;
    if (moovLen > 64 * 1024 * 1024) {
        throw new Error('MP4 moov başlığı beklenenden büyük.');
    }
    const moov = await reader.readBytes(moovBox.start, moovLen);

    let movieTimescale = 1000;
    let movieDuration = 0;
    const mvhd = findBox(moov, 0, moov.length, 'mvhd');
    if (mvhd && mvhd.start + 20 <= mvhd.end) {
        const version = moov[mvhd.start];
        if (version === 1 && mvhd.start + 32 <= mvhd.end) {
            movieTimescale = u32(moov, mvhd.start + 20) || 1000;
            movieDuration = u64(moov, mvhd.start + 24);
        } else {
            movieTimescale = u32(moov, mvhd.start + 12) || 1000;
            movieDuration = u32(moov, mvhd.start + 16);
        }
    }
    const durationSec = movieDuration / movieTimescale;

    let videoInfo = null;
    const audioTracks = [];
    const subtitleTracks = [];
    let trackCounter = 0;

    onProgress?.(60, 'Ses ve altyazı parçaları çözümleniyor...');
    for (const trak of iterBoxes(moov, 0, moov.length)) {
        if (trak.type !== 'trak') continue;
        trackCounter++;

        const tkhd = findBox(moov, trak.start, trak.end, 'tkhd');
        let trackId = trackCounter;
        let flagDefault = true;
        if (tkhd && tkhd.start + 24 <= tkhd.end) {
            const ver = moov[tkhd.start];
            const flags = (moov[tkhd.start + 1] << 16) | (moov[tkhd.start + 2] << 8) | moov[tkhd.start + 3];
            flagDefault = (flags & 0x01) !== 0;
            trackId = ver === 1 ? u32(moov, tkhd.start + 20) : u32(moov, tkhd.start + 12);
        }

        const mdia = findBox(moov, trak.start, trak.end, 'mdia');
        if (!mdia) continue;

        const mdhd = findBox(moov, mdia.start, mdia.end, 'mdhd');
        let mdiaTimescale = 1000;
        let mdiaDuration = 0;
        let language = 'und';
        if (mdhd && mdhd.start + 24 <= mdhd.end) {
            const ver = moov[mdhd.start];
            if (ver === 1 && mdhd.start + 36 <= mdhd.end) {
                mdiaTimescale = u32(moov, mdhd.start + 20) || 1000;
                mdiaDuration = u64(moov, mdhd.start + 24);
                language = decodeMdhdLanguage(u16(moov, mdhd.start + 32));
            } else {
                mdiaTimescale = u32(moov, mdhd.start + 12) || 1000;
                mdiaDuration = u32(moov, mdhd.start + 16);
                language = decodeMdhdLanguage(u16(moov, mdhd.start + 20));
            }
        }

        const hdlr = findBox(moov, mdia.start, mdia.end, 'hdlr');
        if (!hdlr || hdlr.start + 12 > hdlr.end) continue;
        const handlerType = fourcc(moov, hdlr.start + 8);
        const hdlrName = hdlr.end > hdlr.start + 24
            ? textDecoder.decode(moov.subarray(hdlr.start + 24, hdlr.end)).replace(/\0+$/, '').trim()
            : '';

        const minf = findBox(moov, mdia.start, mdia.end, 'minf');
        const stbl = minf ? findBox(moov, minf.start, minf.end, 'stbl') : null;
        if (!stbl) continue;

        const stsdBox = findBox(moov, stbl.start, stbl.end, 'stsd');
        const stsd = stsdBox ? parseStsd(moov, stsdBox.start, stsdBox.end) : null;
        const sttsBox = findBox(moov, stbl.start, stbl.end, 'stts');
        const stts = sttsBox ? parseStts(moov, sttsBox.start, sttsBox.end) : [];
        const stscBox = findBox(moov, stbl.start, stbl.end, 'stsc');
        const stsc = stscBox ? parseStsc(moov, stscBox.start, stscBox.end) : [];
        const stszBox = findBox(moov, stbl.start, stbl.end, 'stsz');
        const stsz = stszBox ? parseStsz(moov, stszBox.start, stszBox.end) : { sampleSize: 0, count: 0, sizes: [] };
        const co64Box = findBox(moov, stbl.start, stbl.end, 'co64');
        const stcoBox = findBox(moov, stbl.start, stbl.end, 'stco');
        const chunkOffsets = co64Box
            ? parseStco(moov, co64Box.start, co64Box.end, true)
            : (stcoBox ? parseStco(moov, stcoBox.start, stcoBox.end, false) : []);

        if (handlerType === 'vide' && !videoInfo) {
            let dominantEntry = null;
            let totalSamples = 0;
            let totalDelta = 0;
            for (const s of stts) {
                totalSamples += s.sampleCount;
                totalDelta += s.sampleCount * s.sampleDelta;
                if (!dominantEntry || s.sampleCount > dominantEntry.sampleCount) {
                    dominantEntry = s;
                }
            }
            let avgFps = 0;
            if (dominantEntry && dominantEntry.sampleDelta > 0 && dominantEntry.sampleCount > 0) {
                avgFps = mdiaTimescale / dominantEntry.sampleDelta;
            } else if (totalDelta > 0 && totalSamples > 0) {
                avgFps = (totalSamples * mdiaTimescale) / totalDelta;
            } else if (stsz.count > 0) {
                const trDur = mdiaDuration > 0 ? mdiaDuration / mdiaTimescale : durationSec;
                if (trDur > 0) avgFps = stsz.count / trDur;
            }
            videoInfo = {
                codec: stsd?.type?.toUpperCase() || 'VIDEO',
                width: stsd?.width || 0,
                height: stsd?.height || 0,
                fps: formatFps(avgFps),
            };
        } else if (handlerType === 'soun') {
            const samples = buildSampleTable(stsc, stsz, chunkOffsets);
            const totalAudioBytes = samples.reduce((acc, s) => acc + s.size, 0);
            const trDurSec = mdiaDuration > 0 ? mdiaDuration / mdiaTimescale : durationSec;
            const avgBitrateBps = trDurSec > 0 ? Math.round((totalAudioBytes * 8) / trDurSec) : 0;

            const sampleBuffers = [];
            for (let i = 0; i < Math.min(6, samples.length); i++) {
                const sm = samples[i];
                if (sm.size > 0 && sm.size < 1024 * 1024) {
                    sampleBuffers.push(await reader.readBytes(sm.offset, sm.size));
                }
            }

            const inspected = inspectAudioFrames(sampleBuffers, {
                codecId: stsd?.type || '',
                name: hdlrName,
                channels: stsd?.channels,
                sampleRate: stsd?.sampleRate,
                bitrateBps: avgBitrateBps,
                codecPrivate: stsd?.codecPrivate,
                isAtmos: stsd?.isAtmos,
            });

            audioTracks.push({
                trackNumber: trackId,
                language,
                name: hdlrName,
                flagDefault,
                flagForced: false,
                codecId: stsd?.type || '',
                codec: inspected.codec,
                ext: inspected.ext,
                channels: inspected.channelsLabel,
                channelsCount: inspected.channels,
                sampleRate: inspected.sampleRateLabel,
                sampleRateHz: inspected.sampleRate,
                bitrate: inspected.bitrateLabel,
                bitrateBps: inspected.bitrateBps || avgBitrateBps,
                isAtmos: inspected.isAtmos,
                codecPrivate: stsd?.codecPrivate || null,
                _samples: samples,
            });
        } else if (handlerType === 'sbtl' || handlerType === 'text') {
            const subType = stsd?.type || '';
            const supported = subType === 'tx3g' || subType === 'wvtt';
            const format = subType === 'wvtt' ? 'vtt' : 'srt';
            const samples = buildSampleTable(stsc, stsz, chunkOffsets);
            subtitleTracks.push({
                trackNumber: trackId,
                language,
                name: hdlrName,
                flagDefault,
                flagForced: false,
                codecId: subType,
                format,
                supported,
                unsupportedReason: supported ? null : `Desteklenmeyen MP4 altyazı biçimi (${subType})`,
                _samples: samples,
                _stts: stts,
                _timescale: mdiaTimescale,
            });
        }
    }

    onProgress?.(95, 'Analiz tamamlanıyor...');
    return {
        container: 'MP4',
        durationSec,
        video: videoInfo,
        audioTracks,
        subtitleTracks,
    };
}

/**
 * Extract selected audio and subtitle tracks from MP4 using sample tables.
 */
export async function extractMp4Tracks(reader, analysis, selectedAudioNumbers, selectedSubtitleNumbers, onProgress) {
    const audioSet = new Set(selectedAudioNumbers);
    const subSet = new Set(selectedSubtitleNumbers);

    const selectedAudio = analysis.audioTracks.filter((t) => audioSet.has(t.trackNumber));
    const selectedSubs = analysis.subtitleTracks.filter((t) => subSet.has(t.trackNumber));

    const totalOps = selectedAudio.reduce((a, t) => a + t._samples.length, 0)
        + selectedSubs.reduce((a, t) => a + t._samples.length, 0);
    let doneOps = 0;

    const extractedAudio = [];
    for (const track of selectedAudio) {
        const chunks = [];
        const isAac = track.ext === 'aac';
        const aacCfg = isAac ? parseAacAudioSpecificConfig(track.codecPrivate) : null;
        let totalBytes = 0;

        for (const sm of track._samples) {
            reader.assertNotCancelled();
            if (sm.size > 0) {
                const raw = await reader.readBytes(sm.offset, sm.size);
                if (isAac) {
                    const adts = buildAdtsHeader(raw.length, aacCfg);
                    chunks.push(adts, new Uint8Array(raw));
                    totalBytes += adts.length + raw.length;
                } else {
                    chunks.push(new Uint8Array(raw));
                    totalBytes += raw.length;
                }
            }
            doneOps++;
            if (doneOps % 200 === 0) {
                onProgress?.(Math.min(98, Math.floor((doneOps / Math.max(1, totalOps)) * 100)));
            }
        }

        extractedAudio.push({
            trackNumber: track.trackNumber,
            blob: new Blob(chunks),
            ext: track.ext,
            codec: track.codec,
            channels: track.channels,
            sampleRate: track.sampleRate,
            bitrateBps: track.bitrateBps,
            dataBytes: totalBytes,
        });
    }

    const extractedSubtitles = [];
    for (const track of selectedSubs) {
        const cues = [];
        let sampleIdx = 0;
        let curTick = 0;
        const ts = track._timescale || 1000;

        for (const st of track._stts) {
            for (let k = 0; k < st.sampleCount && sampleIdx < track._samples.length; k++) {
                reader.assertNotCancelled();
                const sm = track._samples[sampleIdx++];
                const startMs = (curTick / ts) * 1000;
                const endMs = ((curTick + st.sampleDelta) / ts) * 1000;
                curTick += st.sampleDelta;

                if (sm.size > 2) {
                    const raw = await reader.readBytes(sm.offset, sm.size);
                    if (track.codecId === 'tx3g') {
                        const txtLen = u16(raw, 0);
                        if (txtLen > 0 && 2 + txtLen <= raw.length) {
                            cues.push({ startMs, endMs, data: new Uint8Array(raw.subarray(2, 2 + txtLen)) });
                        }
                    } else if (track.codecId === 'wvtt') {
                        // Parse vttc/payl box inside wvtt sample
                        const payl = findBox(raw, 0, raw.length, 'payl');
                        if (payl) {
                            cues.push({ startMs, endMs, data: new Uint8Array(raw.subarray(payl.start, payl.end)) });
                        }
                    }
                }
                doneOps++;
            }
        }

        const built = buildSubtitleBytes(cues, track.format, null);
        extractedSubtitles.push({
            trackNumber: track.trackNumber,
            blob: new Blob([built.bytes], { type: 'text/plain;charset=utf-8' }),
            format: track.format,
            cueCount: built.cueCount,
        });
    }

    onProgress?.(100);
    return { audio: extractedAudio, subtitles: extractedSubtitles };
}
