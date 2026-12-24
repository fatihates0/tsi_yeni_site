/**
 * Streaming EBML / Matroska (.mkv, .mka) Analyzer & Demuxer.
 * Uses StreamingFileReader (File.slice) so multi-GB files are never loaded into RAM.
 */
import { buildAdtsHeader, buildWavHeader, inspectAudioFrames, parseAacAudioSpecificConfig } from './audioFrameParser.js';
import { buildSubtitleBytes } from './subtitleFormatter.js';

const textDecoder = new TextDecoder('utf-8', { fatal: false });
const asciiDecoder = new TextDecoder('ascii', { fatal: false });

// EBML Element IDs
const ID_EBML = 0x1a45dfa3;
const ID_DOCTYPE = 0x4282;
const ID_SEGMENT = 0x18538067;
const ID_SEEK_HEAD = 0x114d9b74;
const ID_SEEK = 0x4dbb;
const ID_SEEK_ID = 0x53ab;
const ID_SEEK_POS = 0x53ac;
const ID_INFO = 0x1549a966;
const ID_TIMECODE_SCALE = 0x2ad7b1;
const ID_DURATION = 0x4489;
const ID_TRACKS = 0x1654ae6b;
const ID_TRACK_ENTRY = 0xae;
const ID_TRACK_NUMBER = 0xd7;
const ID_TRACK_TYPE = 0x83;
const ID_FLAG_DEFAULT = 0x88;
const ID_FLAG_FORCED = 0x55aa;
const ID_CODEC_ID = 0x86;
const ID_CODEC_PRIVATE = 0x63a2;
const ID_NAME = 0x536e;
const ID_LANGUAGE = 0x22b59c;
const ID_LANGUAGE_IETF = 0x22b59d;
const ID_VIDEO = 0xe0;
const ID_PIXEL_WIDTH = 0xb0;
const ID_PIXEL_HEIGHT = 0xba;
const ID_DEFAULT_DURATION = 0x23e383;
const ID_AUDIO = 0xe1;
const ID_SAMPLING_FREQ = 0xb5;
const ID_CHANNELS = 0x9f;
const ID_BIT_DEPTH = 0x6264;
const ID_CLUSTER = 0x1f43b675;
const ID_CLUSTER_TIMECODE = 0xe7;
const ID_SIMPLE_BLOCK = 0xa3;
const ID_BLOCK_GROUP = 0xa0;
const ID_BLOCK = 0xa1;
const ID_BLOCK_DURATION = 0x9b;

// Master elements that contain child elements
const MASTER_IDS = new Set([
    ID_EBML, ID_SEGMENT, ID_SEEK_HEAD, ID_SEEK, ID_INFO,
    ID_TRACKS, ID_TRACK_ENTRY, ID_VIDEO, ID_AUDIO,
    ID_CLUSTER, ID_BLOCK_GROUP,
]);

function readVintId(buf, pos) {
    if (pos >= buf.length) return null;
    const first = buf[pos];
    if (first === 0) return null;
    let len = 1;
    let mask = 0x80;
    while (len <= 4 && !(first & mask)) {
        mask >>= 1;
        len++;
    }
    if (len > 4 || pos + len > buf.length) return null;
    let val = 0;
    for (let i = 0; i < len; i++) {
        val = val * 256 + buf[pos + i];
    }
    return { id: val, length: len };
}

function readVintSize(buf, pos) {
    if (pos >= buf.length) return null;
    const first = buf[pos];
    if (first === 0) return null;
    let len = 1;
    let mask = 0x80;
    while (len <= 8 && !(first & mask)) {
        mask >>= 1;
        len++;
    }
    if (len > 8 || pos + len > buf.length) return null;
    let val = first & (mask - 1);
    let allOnes = val === (mask - 1);
    for (let i = 1; i < len; i++) {
        const b = buf[pos + i];
        if (b !== 0xff) allOnes = false;
        val = val * 256 + b;
    }
    return { size: allOnes ? -1 : val, length: len };
}

function readUint(buf) {
    let val = 0;
    for (let i = 0; i < buf.length; i++) {
        val = val * 256 + buf[i];
    }
    return val;
}

function readFloat(buf) {
    const view = new DataView(buf.buffer, buf.byteOffset, buf.byteLength);
    if (buf.length === 4) return view.getFloat32(0, false);
    if (buf.length === 8) return view.getFloat64(0, false);
    return 0;
}

function readSignedInt16(buf, pos) {
    const val = (buf[pos] << 8) | buf[pos + 1];
    return val >= 0x8000 ? val - 0x10000 : val;
}

function parseEbmlChildren(buf, start, end) {
    const items = [];
    let pos = start;
    while (pos < end) {
        const idInfo = readVintId(buf, pos);
        if (!idInfo) break;
        const sizeInfo = readVintSize(buf, pos + idInfo.length);
        if (!sizeInfo) break;
        const headerLen = idInfo.length + sizeInfo.length;
        const dataStart = pos + headerLen;
        const dataEnd = sizeInfo.size < 0 ? end : Math.min(end, dataStart + sizeInfo.size);
        items.push({ id: idInfo.id, start: dataStart, end: dataEnd, size: sizeInfo.size });
        if (dataEnd <= pos) break;
        pos = dataEnd;
    }
    return items;
}

function formatFpsFromNumber(fps) {
    if (!fps || !Number.isFinite(fps) || fps < 10 || fps > 240) return null;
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

function formatFpsFromDefaultDuration(ns) {
    if (!ns || ns <= 0) return null;
    return formatFpsFromNumber(1e9 / ns);
}

function extractFramesFromBlock(blockBytes) {
    if (blockBytes.length < 4) return null;
    const vint = readVintSize(blockBytes, 0);
    if (!vint || vint.length + 3 > blockBytes.length) return null;
    const trackNumber = vint.size;
    const timecodeOffset = readSignedInt16(blockBytes, vint.length);
    const flags = blockBytes[vint.length + 2];
    const lacing = (flags >> 1) & 0x03;
    let pos = vint.length + 3;

    if (lacing === 0) {
        return { trackNumber, timecodeOffset, frames: [blockBytes.subarray(pos)] };
    }

    if (pos >= blockBytes.length) return null;
    const numFrames = blockBytes[pos++] + 1;
    const sizes = [];

    if (lacing === 1) {
        // Xiph lacing
        for (let i = 0; i < numFrames - 1; i++) {
            let s = 0;
            while (pos < blockBytes.length) {
                const b = blockBytes[pos++];
                s += b;
                if (b < 255) break;
            }
            sizes.push(s);
        }
    } else if (lacing === 2) {
        // Fixed-size lacing
        const rem = blockBytes.length - pos;
        const frameSize = Math.floor(rem / numFrames);
        for (let i = 0; i < numFrames - 1; i++) {
            sizes.push(frameSize);
        }
    } else if (lacing === 3) {
        // EBML lacing
        const first = readVintSize(blockBytes, pos);
        if (!first) return null;
        pos += first.length;
        let prevSize = first.size;
        sizes.push(prevSize);
        for (let i = 1; i < numFrames - 1; i++) {
            const deltaVint = readVintSize(blockBytes, pos);
            if (!deltaVint) return null;
            pos += deltaVint.length;
            const bias = Math.pow(2, 7 * deltaVint.length - 1) - 1;
            prevSize += deltaVint.size - bias;
            sizes.push(Math.max(0, prevSize));
        }
    }

    const frames = [];
    for (const s of sizes) {
        const end = Math.min(blockBytes.length, pos + s);
        frames.push(blockBytes.subarray(pos, end));
        pos = end;
    }
    if (pos < blockBytes.length) {
        frames.push(blockBytes.subarray(pos));
    }
    return { trackNumber, timecodeOffset, frames };
}

function mapSubtitleCodec(codecId) {
    const id = String(codecId || '').toUpperCase();
    if (id === 'S_TEXT/UTF8' || id === 'S_TEXT/ASCII') return { format: 'srt', supported: true };
    if (id === 'S_TEXT/ASS') return { format: 'ass', supported: true };
    if (id === 'S_TEXT/SSA') return { format: 'ssa', supported: true };
    if (id === 'S_TEXT/WEBVTT') return { format: 'vtt', supported: true };
    if (id.includes('PGS')) return { format: 'sup', supported: false, reason: 'Görsel tabanlı PGS altyazı (metin çıkarılamaz)' };
    if (id.includes('VOBSUB')) return { format: 'sub', supported: false, reason: 'Görsel tabanlı VobSub altyazı (metin çıkarılamaz)' };
    return { format: 'srt', supported: false, reason: `Desteklenmeyen altyazı codec'i (${codecId})` };
}

function parseInfoElement(buf) {
    let timecodeScale = 1000000;
    let durationRaw = 0;
    for (const child of parseEbmlChildren(buf, 0, buf.length)) {
        if (child.id === ID_TIMECODE_SCALE) timecodeScale = readUint(buf.subarray(child.start, child.end)) || 1000000;
        if (child.id === ID_DURATION) durationRaw = readFloat(buf.subarray(child.start, child.end));
    }
    const durationSec = (durationRaw * timecodeScale) / 1e9;
    return { timecodeScale, durationSec };
}

function parseTracksElement(buf) {
    const tracks = [];
    for (const entry of parseEbmlChildren(buf, 0, buf.length)) {
        if (entry.id !== ID_TRACK_ENTRY) continue;
        const track = {
            trackNumber: 0,
            trackType: 0,
            codecId: '',
            codecPrivate: null,
            name: '',
            language: 'und',
            languageIetf: '',
            flagDefault: false,
            flagForced: false,
            video: null,
            audio: null,
        };
        for (const f of parseEbmlChildren(buf, entry.start, entry.end)) {
            const slice = buf.subarray(f.start, f.end);
            if (f.id === ID_TRACK_NUMBER) track.trackNumber = readUint(slice);
            else if (f.id === ID_TRACK_TYPE) track.trackType = readUint(slice);
            else if (f.id === ID_FLAG_DEFAULT) track.flagDefault = readUint(slice) === 1;
            else if (f.id === ID_FLAG_FORCED) track.flagForced = readUint(slice) === 1;
            else if (f.id === ID_CODEC_ID) track.codecId = asciiDecoder.decode(slice).replace(/\0+$/, '');
            else if (f.id === ID_CODEC_PRIVATE) track.codecPrivate = new Uint8Array(slice);
            else if (f.id === ID_NAME) track.name = textDecoder.decode(slice).replace(/\0+$/, '');
            else if (f.id === ID_LANGUAGE) track.language = asciiDecoder.decode(slice).replace(/\0+$/, '');
            else if (f.id === ID_LANGUAGE_IETF) track.languageIetf = asciiDecoder.decode(slice).replace(/\0+$/, '');
            else if (f.id === ID_VIDEO) {
                const v = { width: 0, height: 0, defaultDuration: 0 };
                for (const vf of parseEbmlChildren(buf, f.start, f.end)) {
                    const vs = buf.subarray(vf.start, vf.end);
                    if (vf.id === ID_PIXEL_WIDTH) v.width = readUint(vs);
                    else if (vf.id === ID_PIXEL_HEIGHT) v.height = readUint(vs);
                    else if (vf.id === ID_DEFAULT_DURATION) v.defaultDuration = readUint(vs);
                }
                track.video = v;
            } else if (f.id === ID_AUDIO) {
                const a = { sampleRate: 0, channels: 0, bitDepth: 0 };
                for (const af of parseEbmlChildren(buf, f.start, f.end)) {
                    const as = buf.subarray(af.start, af.end);
                    if (af.id === ID_SAMPLING_FREQ) a.sampleRate = Math.round(readFloat(as));
                    else if (af.id === ID_CHANNELS) a.channels = readUint(as);
                    else if (af.id === ID_BIT_DEPTH) a.bitDepth = readUint(as);
                }
                track.audio = a;
            }
        }
        tracks.push(track);
    }
    return tracks;
}

async function readElementHeaderAt(reader, offset) {
    const hdr = await reader.readBytes(offset, 16);
    if (hdr.length < 2) return null;
    const idInfo = readVintId(hdr, 0);
    if (!idInfo) return null;
    const sizeInfo = readVintSize(hdr, idInfo.length);
    if (!sizeInfo) return null;
    const headerLen = idInfo.length + sizeInfo.length;
    const dataStart = offset + headerLen;
    const dataEnd = sizeInfo.size < 0 ? reader.size : Math.min(reader.size, dataStart + sizeInfo.size);
    return { id: idInfo.id, dataStart, dataEnd, size: sizeInfo.size };
}

/**
 * Analyze an MKV/MKA file without reading the entire file into RAM.
 */
export async function analyzeMkv(reader, onProgress) {
    onProgress?.(5, 'EBML başlığı okunuyor...');
    const ebmlHdr = await readElementHeaderAt(reader, 0);
    if (!ebmlHdr || ebmlHdr.id !== ID_EBML) {
        throw new Error('Geçersiz MKV/EBML dosyası.');
    }

    let pos = ebmlHdr.dataEnd;
    const segHdr = await readElementHeaderAt(reader, pos);
    if (!segHdr || segHdr.id !== ID_SEGMENT) {
        throw new Error('MKV Segment yapısı bulunamadı.');
    }

    const segmentDataStart = segHdr.dataStart;
    const segmentEnd = segHdr.dataEnd;
    pos = segmentDataStart;

    let info = { timecodeScale: 1000000, durationSec: 0 };
    let tracks = [];
    let firstClusterOffset = -1;
    const seekPositions = [];

    onProgress?.(20, 'Parça ve süre bilgileri okunuyor...');
    // Scan top-level elements before the first Cluster (or follow SeekHead if needed)
    let scannedCount = 0;
    while (pos < segmentEnd && scannedCount < 64) {
        reader.assertNotCancelled();
        const el = await readElementHeaderAt(reader, pos);
        if (!el) break;
        scannedCount++;

        if (el.id === ID_CLUSTER) {
            firstClusterOffset = pos;
            break;
        }

        const len = el.dataEnd - el.dataStart;
        if (el.id === ID_INFO && len > 0 && len < 1024 * 1024) {
            const buf = await reader.readBytes(el.dataStart, len);
            info = parseInfoElement(buf);
        } else if (el.id === ID_TRACKS && len > 0 && len < 8 * 1024 * 1024) {
            const buf = await reader.readBytes(el.dataStart, len);
            tracks = parseTracksElement(buf);
        } else if (el.id === ID_SEEK_HEAD && len > 0 && len < 1024 * 1024) {
            const buf = await reader.readBytes(el.dataStart, len);
            for (const s of parseEbmlChildren(buf, 0, buf.length)) {
                if (s.id !== ID_SEEK) continue;
                let seekId = 0;
                let seekPos = -1;
                for (const sf of parseEbmlChildren(buf, s.start, s.end)) {
                    const sl = buf.subarray(sf.start, sf.end);
                    if (sf.id === ID_SEEK_ID) seekId = readUint(sl);
                    else if (sf.id === ID_SEEK_POS) seekPos = readUint(sl);
                }
                if (seekId && seekPos >= 0) seekPositions.push({ id: seekId, offset: segmentDataStart + seekPos });
            }
        }

        pos = el.dataEnd;
        if (tracks.length > 0 && info.durationSec > 0 && firstClusterOffset >= 0) break;
    }

    // If Info or Tracks were at the end of the file, jump via SeekHead
    if (tracks.length === 0) {
        const tracksSeek = seekPositions.find((s) => s.id === ID_TRACKS);
        if (tracksSeek) {
            const el = await readElementHeaderAt(reader, tracksSeek.offset);
            if (el && el.id === ID_TRACKS && el.dataEnd - el.dataStart < 8 * 1024 * 1024) {
                const buf = await reader.readBytes(el.dataStart, el.dataEnd - el.dataStart);
                tracks = parseTracksElement(buf);
            }
        }
    }
    if (info.durationSec === 0) {
        const infoSeek = seekPositions.find((s) => s.id === ID_INFO);
        if (infoSeek) {
            const el = await readElementHeaderAt(reader, infoSeek.offset);
            if (el && el.id === ID_INFO && el.dataEnd - el.dataStart < 1024 * 1024) {
                const buf = await reader.readBytes(el.dataStart, el.dataEnd - el.dataStart);
                info = parseInfoElement(buf);
            }
        }
    }

    onProgress?.(60, 'Ses kare başlıkları inceleniyor...');
    const videoTrackNum = tracks.find((t) => t.trackType === 1)?.trackNumber || null;
    const videoTimestampsNs = [];

    // Sample first ~2 MB of first Cluster to inspect audio frame headers & fallback video FPS
    const sampleFramesByTrack = new Map();
    if (firstClusterOffset >= 0) {
        const sampleLimit = Math.min(segmentEnd, firstClusterOffset + 2 * 1024 * 1024);
        let cPos = firstClusterOffset;
        while (cPos < sampleLimit) {
            const cEl = await readElementHeaderAt(reader, cPos);
            if (!cEl || cEl.id !== ID_CLUSTER) break;
            const cLen = Math.min(cEl.dataEnd - cEl.dataStart, sampleLimit - cEl.dataStart);
            if (cLen <= 0) break;
            const cBuf = await reader.readBytes(cEl.dataStart, cLen);
            let clusterTc = 0;
            for (const child of parseEbmlChildren(cBuf, 0, cBuf.length)) {
                if (child.id === ID_CLUSTER_TIMECODE) {
                    clusterTc = readUint(cBuf.subarray(child.start, child.end));
                    continue;
                }
                let blk = null;
                if (child.id === ID_SIMPLE_BLOCK) {
                    blk = extractFramesFromBlock(cBuf.subarray(child.start, child.end));
                } else if (child.id === ID_BLOCK_GROUP) {
                    for (const bg of parseEbmlChildren(cBuf, child.start, child.end)) {
                        if (bg.id === ID_BLOCK) {
                            blk = extractFramesFromBlock(cBuf.subarray(bg.start, bg.end));
                        }
                    }
                }
                if (blk && blk.frames.length > 0) {
                    if (videoTrackNum && blk.trackNumber === videoTrackNum && videoTimestampsNs.length < 60) {
                        videoTimestampsNs.push((clusterTc + blk.timecodeOffset) * info.timecodeScale);
                    } else if (blk.trackNumber !== videoTrackNum) {
                        const arr = sampleFramesByTrack.get(blk.trackNumber) || [];
                        if (arr.length < 8) {
                            arr.push(new Uint8Array(blk.frames[0]));
                            sampleFramesByTrack.set(blk.trackNumber, arr);
                        }
                    }
                }
            }
            cPos = cEl.dataEnd;
        }
    }

    onProgress?.(95, 'Analiz tamamlanıyor...');
    const videoTrack = tracks.find((t) => t.trackType === 1) || null;
    let detectedVideoFps = formatFpsFromDefaultDuration(videoTrack?.video?.defaultDuration);
    if (!detectedVideoFps && videoTimestampsNs.length >= 6) {
        const sortedTs = [...videoTimestampsNs].sort((a, b) => a - b);
        const deltas = [];
        for (let i = 1; i < sortedTs.length; i++) {
            const d = sortedTs[i] - sortedTs[i - 1];
            if (d > 4000000 && d < 200000000) deltas.push(d);
        }
        if (deltas.length >= 4) {
            deltas.sort((a, b) => a - b);
            const medianNs = deltas[Math.floor(deltas.length / 2)];
            detectedVideoFps = formatFpsFromDefaultDuration(medianNs);
        }
    }
    const videoInfo = videoTrack ? {
        codec: videoTrack.codecId.replace(/^V_/, ''),
        width: videoTrack.video?.width || 0,
        height: videoTrack.video?.height || 0,
        fps: detectedVideoFps,
    } : null;

    const audioTracks = tracks
        .filter((t) => t.trackType === 2)
        .map((t) => {
            const samples = sampleFramesByTrack.get(t.trackNumber) || [];
            const inspected = inspectAudioFrames(samples, {
                codecId: t.codecId,
                name: t.name,
                channels: t.audio?.channels,
                sampleRate: t.audio?.sampleRate,
                codecPrivate: t.codecPrivate,
            });
            return {
                trackNumber: t.trackNumber,
                language: t.languageIetf || t.language || 'und',
                name: t.name || '',
                flagDefault: t.flagDefault,
                flagForced: t.flagForced,
                codecId: t.codecId,
                codec: inspected.codec,
                ext: inspected.ext,
                channels: inspected.channelsLabel,
                channelsCount: inspected.channels,
                sampleRate: inspected.sampleRateLabel,
                sampleRateHz: inspected.sampleRate,
                bitrate: inspected.bitrateLabel,
                bitrateBps: inspected.bitrateBps,
                isAtmos: inspected.isAtmos,
                codecPrivate: t.codecPrivate,
                audioMeta: t.audio,
            };
        });

    const subtitleTracks = tracks
        .filter((t) => t.trackType === 17)
        .map((t) => {
            const subFmt = mapSubtitleCodec(t.codecId);
            return {
                trackNumber: t.trackNumber,
                language: t.languageIetf || t.language || 'und',
                name: t.name || '',
                flagDefault: t.flagDefault,
                flagForced: t.flagForced,
                codecId: t.codecId,
                format: subFmt.format,
                supported: subFmt.supported,
                unsupportedReason: subFmt.reason || null,
                codecPrivate: t.codecPrivate,
            };
        });

    return {
        container: 'MKV',
        durationSec: info.durationSec,
        video: videoInfo,
        audioTracks,
        subtitleTracks,
        _internal: {
            timecodeScale: info.timecodeScale,
            segmentDataStart,
            segmentEnd,
            firstClusterOffset: firstClusterOffset >= 0 ? firstClusterOffset : segmentDataStart,
        },
    };
}

/**
 * Extract selected audio and subtitle tracks from MKV by streaming Clusters.
 */
export async function extractMkvTracks(reader, analysis, selectedAudioNumbers, selectedSubtitleNumbers, onProgress) {
    const audioSet = new Set(selectedAudioNumbers);
    const subSet = new Set(selectedSubtitleNumbers);
    const wantedSet = new Set([...audioSet, ...subSet]);

    const audioMetaMap = new Map(analysis.audioTracks.map((t) => [t.trackNumber, t]));
    const subMetaMap = new Map(analysis.subtitleTracks.map((t) => [t.trackNumber, t]));

    const audioChunks = new Map();
    const audioTotalBytes = new Map();
    const aacConfigs = new Map();
    for (const num of audioSet) {
        const meta = audioMetaMap.get(num);
        const chunks = [];
        if (meta?.ext === 'flac' && meta.codecPrivate?.length) {
            if (meta.codecPrivate[0] === 0x66 && meta.codecPrivate[1] === 0x4c) {
                chunks.push(meta.codecPrivate);
            } else {
                const hdr = new Uint8Array(8 + meta.codecPrivate.length);
                hdr.set([0x66, 0x4c, 0x61, 0x43, 0x80, 0, 0, meta.codecPrivate.length & 0xff]);
                hdr.set(meta.codecPrivate, 8);
                chunks.push(hdr);
            }
        } else if (meta?.ext === 'aac') {
            aacConfigs.set(num, parseAacAudioSpecificConfig(meta.codecPrivate));
        }
        audioChunks.set(num, chunks);
        audioTotalBytes.set(num, 0);
    }

    const subtitleCues = new Map();
    for (const num of subSet) {
        subtitleCues.set(num, []);
    }

    const { timecodeScale, firstClusterOffset, segmentEnd } = analysis._internal;
    const totalBytes = Math.max(1, segmentEnd - firstClusterOffset);
    let pos = firstClusterOffset;
    let lastProgressPct = -1;

    while (pos < segmentEnd) {
        reader.assertNotCancelled();
        const el = await readElementHeaderAt(reader, pos);
        if (!el) break;

        if (el.id === ID_CLUSTER) {
            const clusterLen = el.dataEnd - el.dataStart;
            if (clusterLen > 0) {
                // Read cluster in full if reasonable (<= 64MB), otherwise stream
                const buf = await reader.readBytes(el.dataStart, clusterLen);
                let clusterTimecode = 0;

                for (const child of parseEbmlChildren(buf, 0, buf.length)) {
                    if (child.id === ID_CLUSTER_TIMECODE) {
                        clusterTimecode = readUint(buf.subarray(child.start, child.end));
                    } else if (child.id === ID_SIMPLE_BLOCK) {
                        const blk = extractFramesFromBlock(buf.subarray(child.start, child.end));
                        if (blk && wantedSet.has(blk.trackNumber)) {
                            if (audioSet.has(blk.trackNumber)) {
                                const chunks = audioChunks.get(blk.trackNumber);
                                const aacCfg = aacConfigs.get(blk.trackNumber);
                                let added = 0;
                                for (const f of blk.frames) {
                                    if (aacCfg) {
                                        const adts = buildAdtsHeader(f.length, aacCfg);
                                        chunks.push(adts, new Uint8Array(f));
                                        added += adts.length + f.length;
                                    } else {
                                        chunks.push(new Uint8Array(f));
                                        added += f.length;
                                    }
                                }
                                audioTotalBytes.set(blk.trackNumber, (audioTotalBytes.get(blk.trackNumber) || 0) + added);
                            } else if (subSet.has(blk.trackNumber)) {
                                const startMs = ((clusterTimecode + blk.timecodeOffset) * timecodeScale) / 1e6;
                                const cues = subtitleCues.get(blk.trackNumber);
                                for (const f of blk.frames) {
                                    cues.push({ startMs, endMs: startMs + 2500, data: new Uint8Array(f) });
                                }
                            }
                        }
                    } else if (child.id === ID_BLOCK_GROUP) {
                        let blk = null;
                        let blockDuration = 0;
                        for (const bg of parseEbmlChildren(buf, child.start, child.end)) {
                            if (bg.id === ID_BLOCK) {
                                blk = extractFramesFromBlock(buf.subarray(bg.start, bg.end));
                            } else if (bg.id === ID_BLOCK_DURATION) {
                                blockDuration = readUint(buf.subarray(bg.start, bg.end));
                            }
                        }
                        if (blk && wantedSet.has(blk.trackNumber)) {
                            if (audioSet.has(blk.trackNumber)) {
                                const chunks = audioChunks.get(blk.trackNumber);
                                const aacCfg = aacConfigs.get(blk.trackNumber);
                                let added = 0;
                                for (const f of blk.frames) {
                                    if (aacCfg) {
                                        const adts = buildAdtsHeader(f.length, aacCfg);
                                        chunks.push(adts, new Uint8Array(f));
                                        added += adts.length + f.length;
                                    } else {
                                        chunks.push(new Uint8Array(f));
                                        added += f.length;
                                    }
                                }
                                audioTotalBytes.set(blk.trackNumber, (audioTotalBytes.get(blk.trackNumber) || 0) + added);
                            } else if (subSet.has(blk.trackNumber)) {
                                const startMs = ((clusterTimecode + blk.timecodeOffset) * timecodeScale) / 1e6;
                                const durMs = blockDuration > 0 ? (blockDuration * timecodeScale) / 1e6 : 2500;
                                const cues = subtitleCues.get(blk.trackNumber);
                                for (const f of blk.frames) {
                                    cues.push({ startMs, endMs: startMs + durMs, data: new Uint8Array(f) });
                                }
                            }
                        }
                    }
                }
            }
        }

        pos = el.dataEnd;
        const pct = Math.min(99, Math.floor(((pos - firstClusterOffset) / totalBytes) * 100));
        if (pct !== lastProgressPct) {
            lastProgressPct = pct;
            onProgress?.(pct, pos - firstClusterOffset, totalBytes);
        }
    }

    const extractedAudio = [];
    for (const num of audioSet) {
        const meta = audioMetaMap.get(num);
        const chunks = audioChunks.get(num) || [];
        const dataBytes = audioTotalBytes.get(num) || 0;
        if (meta?.ext === 'wav') {
            const wavHdr = buildWavHeader(dataBytes, meta.sampleRateHz || 48000, meta.channelsCount || 2, meta.audioMeta?.bitDepth || 16, meta.codecId.includes('FLOAT'));
            chunks.unshift(wavHdr);
        }
        const computedBitrateBps = (analysis.durationSec > 0 && dataBytes > 0)
            ? Math.round((dataBytes * 8) / analysis.durationSec)
            : meta.bitrateBps;
        extractedAudio.push({
            trackNumber: num,
            blob: new Blob(chunks),
            ext: meta.ext,
            codec: meta.codec,
            channels: meta.channels,
            sampleRate: meta.sampleRate,
            bitrateBps: meta.bitrateBps > 0 ? meta.bitrateBps : computedBitrateBps,
        });
    }

    const extractedSubtitles = [];
    for (const num of subSet) {
        const meta = subMetaMap.get(num);
        const cues = subtitleCues.get(num) || [];
        const built = buildSubtitleBytes(cues, meta.format, meta.codecPrivate);
        extractedSubtitles.push({
            trackNumber: num,
            blob: new Blob([built.bytes], { type: 'text/plain;charset=utf-8' }),
            format: meta.format,
            cueCount: built.cueCount,
        });
    }

    onProgress?.(100, totalBytes, totalBytes);
    return { audio: extractedAudio, subtitles: extractedSubtitles };
}
