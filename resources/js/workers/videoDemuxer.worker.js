import { StreamingFileReader } from '../lib/video/byteReader.js';
import { analyzeMkv, extractMkvTracks } from '../lib/video/mkvParser.js';
import { analyzeMp4, extractMp4Tracks } from '../lib/video/mp4Parser.js';
import { classifySubtitles } from '../lib/video/subtitleFormatter.js';

let activeReader = null;
let activeFile = null;
let activeAnalysis = null;
let activeContainer = null;

async function detectContainer(reader) {
    const head = await reader.readBytes(0, 16);
    if (head.length < 8) {
        throw new Error('Video dosyası okunamadı veya dosya boş.');
    }
    // EBML / MKV: 1A 45 DF A3
    if (head[0] === 0x1a && head[1] === 0x45 && head[2] === 0xdf && head[3] === 0xa3) {
        return 'mkv';
    }
    // ISO BMFF / MP4 / MOV / M4V: 'ftyp' at offset 4
    const boxType = String.fromCharCode(head[4], head[5], head[6], head[7]);
    if (boxType === 'ftyp' || boxType === 'moov' || boxType === 'mdat' || boxType === 'wide') {
        return 'mp4';
    }
    throw new Error('Desteklenmeyen video konteyneri. Yalnızca MKV ve MP4/MOV/M4V dosyaları desteklenir.');
}

function serializeAnalysis(analysis) {
    return {
        container: analysis.container,
        durationSec: analysis.durationSec,
        video: analysis.video,
        audioTracks: analysis.audioTracks.map((t) => ({
            trackNumber: t.trackNumber,
            language: t.language,
            name: t.name,
            flagDefault: t.flagDefault,
            flagForced: t.flagForced,
            codecId: t.codecId,
            codec: t.codec,
            ext: t.ext,
            channels: t.channels,
            channelsCount: t.channelsCount,
            sampleRate: t.sampleRate,
            sampleRateHz: t.sampleRateHz,
            bitrate: t.bitrate,
            bitrateBps: t.bitrateBps,
            isAtmos: t.isAtmos,
        })),
        subtitleTracks: classifySubtitles(
            analysis.subtitleTracks.map((t) => ({
                trackNumber: t.trackNumber,
                language: t.language,
                name: t.name,
                flagDefault: t.flagDefault,
                flagForced: t.flagForced,
                codecId: t.codecId,
                format: t.format,
                supported: t.supported,
                unsupportedReason: t.unsupportedReason,
            })),
            analysis.durationSec
        ),
    };
}

self.onmessage = async (event) => {
    const { type, jobId, payload } = event.data || {};

    if (type === 'cancel') {
        activeReader?.cancel();
        return;
    }

    if (type === 'analyze') {
        try {
            const { file } = payload;
            activeFile = file;
            activeReader = new StreamingFileReader(file, 4 * 1024 * 1024);

            const container = await detectContainer(activeReader);
            activeContainer = container;

            const onProgress = (percent, stage) => {
                self.postMessage({ type: 'progress', jobId, phase: 'analyze', percent, stage });
            };

            activeAnalysis = container === 'mkv'
                ? await analyzeMkv(activeReader, onProgress)
                : await analyzeMp4(activeReader, onProgress);

            self.postMessage({
                type: 'analyzed',
                jobId,
                analysis: serializeAnalysis(activeAnalysis),
            });
        } catch (err) {
            self.postMessage({
                type: 'error',
                jobId,
                aborted: err?.name === 'AbortError',
                message: err?.message || 'Video analizi sırasında hata oluştu.',
            });
        } finally {
            activeReader = null;
        }
        return;
    }

    if (type === 'extract') {
        try {
            if (!activeFile || !activeAnalysis || !activeContainer) {
                throw new Error('Önce video analizi yapılmalıdır.');
            }
            const { audioTrackNumbers = [], subtitleTrackNumbers = [] } = payload;
            activeReader = new StreamingFileReader(activeFile, 8 * 1024 * 1024);

            const onProgress = (percent, processedBytes, totalBytes) => {
                self.postMessage({
                    type: 'progress',
                    jobId,
                    phase: 'extract',
                    percent,
                    processedBytes: processedBytes || 0,
                    totalBytes: totalBytes || 0,
                });
            };

            const result = activeContainer === 'mkv'
                ? await extractMkvTracks(activeReader, activeAnalysis, audioTrackNumbers, subtitleTrackNumbers, onProgress)
                : await extractMp4Tracks(activeReader, activeAnalysis, audioTrackNumbers, subtitleTrackNumbers, onProgress);

            self.postMessage({
                type: 'extracted',
                jobId,
                result,
            });
        } catch (err) {
            self.postMessage({
                type: 'error',
                jobId,
                aborted: err?.name === 'AbortError',
                message: err?.message || 'Ses ve altyazı çıkarılırken hata oluştu.',
            });
        } finally {
            activeReader = null;
        }
    }
};
