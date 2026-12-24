/**
 * Audio frame header & CodecPrivate inspector + elementary stream wrapper helpers.
 * Extracts codec, Atmos/DTS-HD flags, channels, sample rate, bitrate, and output extension.
 */

const AC3_SAMPLE_RATES = [48000, 44100, 32000, 0];
const AC3_BITRATES_KBPS = [
    32, 32, 40, 40, 48, 48, 56, 56, 64, 64, 80, 80, 96, 96, 112, 112,
    128, 128, 160, 160, 192, 192, 224, 224, 256, 256, 320, 320, 384, 384,
    448, 448, 512, 512, 576, 576, 640, 640,
];
const AC3_CHANNELS_BY_ACMOD = [2, 1, 2, 3, 3, 4, 4, 5];

const AAC_SAMPLE_RATES = [
    96000, 88200, 64000, 48000, 44100, 32000, 24000, 22050,
    16000, 12000, 11025, 8000, 7350, 0, 0, 0,
];

const DTS_SAMPLE_RATES = [
    0, 8000, 16000, 32000, 0, 0, 11025, 22050,
    44100, 0, 0, 12000, 24000, 48000, 0, 0,
];

const DTS_BITRATES_KBPS = [
    32, 56, 64, 96, 112, 128, 192, 224, 256, 320, 384, 448, 512, 576, 640,
    768, 960, 1024, 1152, 1280, 1344, 1408, 1411.2, 1472, 1536, 1920, 2048,
    3072, 3840, 0, 0, 0,
];

const MPEG1_L3_BITRATES = [0, 32, 40, 48, 56, 64, 80, 96, 112, 128, 160, 192, 224, 256, 320, 0];
const MPEG1_SAMPLE_RATES = [44100, 48000, 32000, 0];

export function formatChannelsLabel(count) {
    const n = Number(count);
    if (!Number.isFinite(n) || n <= 0) return '-';
    if (n === 1) return '1.0';
    if (n === 2) return '2.0';
    if (n === 6) return '5.1';
    if (n === 8) return '7.1';
    return `${n}ch`;
}

export function formatSampleRateLabel(hz) {
    const n = Number(hz);
    if (!Number.isFinite(n) || n <= 0) return '-';
    const khz = n / 1000;
    return Number.isInteger(khz) ? `${khz} kHz` : `${khz.toFixed(1)} kHz`;
}

export function formatBitrateLabel(bps) {
    const n = Number(bps);
    if (!Number.isFinite(n) || n <= 0) return 'VBR';
    return `${Math.round(n / 1000)} kbps`;
}

/**
 * Parse AAC AudioSpecificConfig (from MKV CodecPrivate or MP4 esds).
 */
export function parseAacAudioSpecificConfig(bytes) {
    if (!bytes || bytes.length < 2) {
        return { objectType: 2, freqIndex: 3, sampleRate: 48000, channelConfig: 2, channels: 2 };
    }
    let objectType = (bytes[0] >> 3) & 0x1f;
    let freqIndex = ((bytes[0] & 0x07) << 1) | ((bytes[1] >> 7) & 0x01);
    let channelConfig = (bytes[1] >> 3) & 0x0f;

    if (objectType === 31 && bytes.length >= 3) {
        objectType = 32 + (((bytes[0] & 0x07) << 3) | ((bytes[1] >> 5) & 0x07));
        freqIndex = (bytes[1] >> 1) & 0x0f;
        channelConfig = ((bytes[1] & 0x01) << 3) | ((bytes[2] >> 5) & 0x07);
    }

    // HE-AAC / SBR (5) or PS (29) -> ADTS profile must be AAC-LC (2)
    const adtsObjectType = (objectType === 5 || objectType === 29) ? 2 : (objectType > 0 && objectType <= 4 ? objectType : 2);
    const sampleRate = AAC_SAMPLE_RATES[freqIndex] || 48000;
    const channels = channelConfig === 7 ? 8 : (channelConfig > 0 ? channelConfig : 2);

    return {
        objectType: adtsObjectType,
        freqIndex: freqIndex < 13 ? freqIndex : 3,
        sampleRate,
        channelConfig: channelConfig > 0 && channelConfig <= 7 ? channelConfig : 2,
        channels,
    };
}

/**
 * Build 7-byte ADTS header for a raw AAC frame.
 */
export function buildAdtsHeader(frameLength, aacConfig) {
    const packetLen = frameLength + 7;
    const profile = Math.max(0, (aacConfig.objectType || 2) - 1) & 0x03;
    const freqIdx = (aacConfig.freqIndex ?? 3) & 0x0f;
    const chanCfg = (aacConfig.channelConfig ?? 2) & 0x07;

    const hdr = new Uint8Array(7);
    hdr[0] = 0xff;
    hdr[1] = 0xf1; // MPEG-4, Layer 0, no CRC
    hdr[2] = (profile << 6) | (freqIdx << 2) | ((chanCfg >> 2) & 0x01);
    hdr[3] = ((chanCfg & 0x03) << 6) | ((packetLen >> 11) & 0x03);
    hdr[4] = (packetLen >> 3) & 0xff;
    hdr[5] = ((packetLen & 0x07) << 5) | 0x1f;
    hdr[6] = 0xfc;
    return hdr;
}

/**
 * Build RIFF/WAV 44-byte header for PCM audio.
 */
export function buildWavHeader(dataBytes, sampleRate, channels, bitDepth = 16, isFloat = false) {
    const buf = new ArrayBuffer(44);
    const view = new DataView(buf);
    const writeStr = (offset, str) => {
        for (let i = 0; i < str.length; i++) view.setUint8(offset + i, str.charCodeAt(i));
    };
    const safeBytes = Math.min(dataBytes, 0xffffffff - 36);
    const blockAlign = channels * (bitDepth / 8);
    const byteRate = sampleRate * blockAlign;

    writeStr(0, 'RIFF');
    view.setUint32(4, 36 + safeBytes, true);
    writeStr(8, 'WAVE');
    writeStr(12, 'fmt ');
    view.setUint32(16, 16, true);
    view.setUint16(20, isFloat ? 3 : 1, true);
    view.setUint16(22, channels, true);
    view.setUint32(24, sampleRate, true);
    view.setUint32(28, byteRate, true);
    view.setUint16(32, blockAlign, true);
    view.setUint16(34, bitDepth, true);
    writeStr(36, 'data');
    view.setUint32(40, safeBytes, true);
    return new Uint8Array(buf);
}

/**
 * Inspect a sample of audio frame bytes + container metadata to determine exact codec,
 * channels, sampleRate, bitrate, Atmos/DTS-HD status, and canonical output extension.
 */
export function inspectAudioFrames(frameBuffers, containerMeta = {}) {
    const codecId = String(containerMeta.codecId || '').toUpperCase();
    const trackName = String(containerMeta.name || '');
    const codecPrivate = containerMeta.codecPrivate || null;

    let codec = containerMeta.codec || 'AUDIO';
    let ext = containerMeta.ext || 'bin';
    let channels = Number(containerMeta.channels) || 0;
    let sampleRate = Number(containerMeta.sampleRate) || 0;
    let bitrateBps = Number(containerMeta.bitrateBps) || 0;
    let isAtmos = /atmos|joc/i.test(trackName) || Boolean(containerMeta.isAtmos);

    const first = frameBuffers.find((b) => b && b.length >= 8) || null;

    // AC-3 / E-AC-3
    if (codecId.includes('AC3') || codecId.includes('AC-3') || codecId === 'EC-3' || codecId === 'AC-3') {
        if (first && first[0] === 0x0b && first[1] === 0x77) {
            const bsid = (first[5] >> 3) & 0x1f;
            if (bsid <= 10) {
                // Standard AC-3
                codec = 'AC3';
                ext = 'ac3';
                const fscod = (first[4] >> 6) & 0x03;
                const frmsizecod = first[4] & 0x3f;
                const acmod = (first[6] >> 5) & 0x07;
                // lfeon position depends on acmod
                let bitPos = 51; // byte 6 bit 3
                if ((acmod & 0x01) && acmod !== 1) bitPos += 2;
                if (acmod & 0x04) bitPos += 2;
                if (acmod === 2) bitPos += 2;
                const lfeon = (first[bitPos >> 3] >> (7 - (bitPos & 7))) & 0x01;
                if (AC3_SAMPLE_RATES[fscod]) sampleRate = AC3_SAMPLE_RATES[fscod];
                if (AC3_BITRATES_KBPS[frmsizecod]) bitrateBps = AC3_BITRATES_KBPS[frmsizecod] * 1000;
                const ch = (AC3_CHANNELS_BY_ACMOD[acmod] || 2) + lfeon;
                if (ch > 0) channels = ch;
            } else {
                // E-AC-3 (DD+)
                codec = isAtmos ? 'E-AC3 Atmos' : 'E-AC3';
                ext = 'eac3';
                const frmsiz = (((first[2] & 0x07) << 8) | first[3]) + 1;
                const frameBytes = frmsiz * 2;
                const fscod = (first[4] >> 6) & 0x03;
                let numblkscod = (first[4] >> 4) & 0x03;
                if (fscod === 3) {
                    const fscod2 = (first[4] >> 4) & 0x03;
                    sampleRate = [24000, 22050, 16000, 0][fscod2] || sampleRate || 48000;
                    numblkscod = 3;
                } else {
                    sampleRate = AC3_SAMPLE_RATES[fscod] || sampleRate || 48000;
                }
                const blocksPerFrame = [1, 2, 3, 6][numblkscod] || 6;
                const acmod = (first[4] >> 1) & 0x07;
                const lfeon = first[4] & 0x01;
                const ch = (AC3_CHANNELS_BY_ACMOD[acmod] || 2) + lfeon;
                if (ch > channels) channels = ch;
                if (sampleRate > 0 && frameBytes > 0) {
                    const frameDurationSec = (blocksPerFrame * 256) / sampleRate;
                    bitrateBps = Math.round((frameBytes * 8) / frameDurationSec);
                }
                // Detect dependent substreams (7.1 / Atmos) in subsequent frames
                for (const buf of frameBuffers) {
                    if (buf.length >= 4 && buf[0] === 0x0b && buf[1] === 0x77) {
                        const strmtyp = (buf[2] >> 6) & 0x03;
                        if (strmtyp === 1) {
                            // Dependent substream -> likely 7.1 or Atmos JOC
                            if (channels < 8) channels = Math.max(channels, 6);
                        }
                    }
                }
            }
        } else {
            const isEac3 = codecId.includes('EAC3') || codecId === 'EC-3';
            codec = isEac3 ? (isAtmos ? 'E-AC3 Atmos' : 'E-AC3') : 'AC3';
            ext = isEac3 ? 'eac3' : 'ac3';
        }
    } else if (codecId.includes('TRUEHD') || codecId.includes('MLP') || codecId === 'MLPA') {
        codec = isAtmos ? 'TrueHD Atmos' : 'TrueHD';
        ext = 'thd';
        // Scan first buffers for TrueHD major sync 0xF8 0x72 0x6F 0xBA
        for (const buf of frameBuffers) {
            for (let i = 0; i + 12 < buf.length; i++) {
                if (buf[i] === 0xf8 && buf[i + 1] === 0x72 && buf[i + 2] === 0x6f && buf[i + 3] === 0xba) {
                    const srCode = (buf[i + 4] >> 4) & 0x0f;
                    const srMap = { 0: 48000, 1: 96000, 2: 192000, 8: 44100, 9: 88200, 10: 176400 };
                    if (srMap[srCode]) sampleRate = srMap[srCode];
                    // Check Atmos / 16ch or 8ch indicator in major sync
                    const subStreams = (buf[i + 12] >> 4) & 0x0f;
                    if (subStreams >= 4) {
                        isAtmos = true;
                        codec = 'TrueHD Atmos';
                    }
                    break;
                }
            }
        }
    } else if (codecId.includes('DTS') || codecId === 'DTSC' || codecId === 'DTSH' || codecId === 'DTSL' || codecId === 'DTSE') {
        let hasHdExtension = codecId === 'DTSH' || codecId === 'DTSL' || /DTS[- ]?HD/i.test(trackName);
        for (const buf of frameBuffers) {
            // Check core sync 7F FE 80 01
            if (buf.length >= 10 && buf[0] === 0x7f && buf[1] === 0xfe && buf[2] === 0x80 && buf[3] === 0x01) {
                const sfreq = (buf[8] >> 2) & 0x0f;
                const rate = ((buf[8] & 0x03) << 3) | ((buf[9] >> 5) & 0x07);
                if (DTS_SAMPLE_RATES[sfreq]) sampleRate = DTS_SAMPLE_RATES[sfreq];
                if (DTS_BITRATES_KBPS[rate]) bitrateBps = DTS_BITRATES_KBPS[rate] * 1000;
            }
            // Check DTS-HD extension substream sync 64 58 20 25
            for (let i = 0; i + 4 <= buf.length; i++) {
                if (buf[i] === 0x64 && buf[i + 1] === 0x58 && buf[i + 2] === 0x20 && buf[i + 3] === 0x25) {
                    hasHdExtension = true;
                    break;
                }
            }
        }
        codec = hasHdExtension ? 'DTS-HD MA' : 'DTS';
        ext = hasHdExtension ? 'dtshd' : 'dts';
    } else if (codecId.includes('AAC') || codecId === 'MP4A') {
        codec = 'AAC';
        ext = 'aac';
        if (codecPrivate && codecPrivate.length >= 2) {
            const cfg = parseAacAudioSpecificConfig(codecPrivate);
            if (!sampleRate) sampleRate = cfg.sampleRate;
            if (!channels) channels = cfg.channels;
        }
    } else if (codecId.includes('FLAC')) {
        codec = 'FLAC';
        ext = 'flac';
        if (codecPrivate && codecPrivate.length >= 18) {
            // STREAMINFO block (skip 4-byte fLaC + 4-byte block header if present)
            const off = (codecPrivate[0] === 0x66 && codecPrivate[1] === 0x4c) ? 8 : 0;
            if (codecPrivate.length >= off + 18) {
                const sr = (codecPrivate[off + 10] << 12) | (codecPrivate[off + 11] << 4) | (codecPrivate[off + 12] >> 4);
                const ch = ((codecPrivate[off + 12] >> 1) & 0x07) + 1;
                if (sr > 0) sampleRate = sr;
                if (ch > 0) channels = ch;
            }
        }
    } else if (codecId.includes('MPEG/L3') || codecId === 'MP3') {
        codec = 'MP3';
        ext = 'mp3';
        if (first && first[0] === 0xff && (first[1] & 0xe0) === 0xe0) {
            const brIdx = (first[2] >> 4) & 0x0f;
            const srIdx = (first[2] >> 2) & 0x03;
            const mode = (first[3] >> 6) & 0x03;
            if (MPEG1_L3_BITRATES[brIdx]) bitrateBps = MPEG1_L3_BITRATES[brIdx] * 1000;
            if (MPEG1_SAMPLE_RATES[srIdx]) sampleRate = MPEG1_SAMPLE_RATES[srIdx];
            channels = mode === 3 ? 1 : 2;
        }
    } else if (codecId.includes('OPUS')) {
        codec = 'OPUS';
        ext = 'opus';
        if (!sampleRate) sampleRate = 48000;
    } else if (codecId.includes('VORBIS')) {
        codec = 'VORBIS';
        ext = 'ogg';
    } else if (codecId.includes('PCM')) {
        codec = 'PCM';
        ext = 'wav';
    }

    return {
        codec,
        ext,
        channels: channels || 2,
        channelsLabel: formatChannelsLabel(channels || 2),
        sampleRate: sampleRate || 48000,
        sampleRateLabel: formatSampleRateLabel(sampleRate || 48000),
        bitrateBps,
        bitrateLabel: formatBitrateLabel(bitrateBps),
        isAtmos,
    };
}
