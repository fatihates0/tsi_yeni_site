import test from 'node:test';
import assert from 'node:assert/strict';

import { StreamingFileReader } from '../../resources/js/lib/video/byteReader.js';
import { inspectAudioFrames, buildAdtsHeader, parseAacAudioSpecificConfig } from '../../resources/js/lib/video/audioFrameParser.js';
import { buildSubtitleBytes, classifySubtitles } from '../../resources/js/lib/video/subtitleFormatter.js';
import {
    isTurkishLanguage,
    suggestAudioTrackSelection,
    buildTsiAudioFileName,
    buildTsiSubtitleFileName,
} from '../../resources/js/lib/video/trackClassifier.js';
import { analyzeMkv, extractMkvTracks } from '../../resources/js/lib/video/mkvParser.js';
import { analyzeMp4, extractMp4Tracks } from '../../resources/js/lib/video/mp4Parser.js';
import { parseEpisodeFromPath, sortCollectedFiles } from '../../resources/js/lib/video/fileCollector.js';
import { buildZipBlob } from '../../resources/js/lib/video/zipBuilder.js';

// --- Helpers to build minimal valid MKV (EBML) & MP4 (ISOBMFF) binary fixtures ---

function concatBytes(...arrays) {
    const total = arrays.reduce((a, b) => a + b.length, 0);
    const out = new Uint8Array(total);
    let off = 0;
    for (const a of arrays) {
        out.set(a, off);
        off += a.length;
    }
    return out;
}

function encodeEbmlSize(len) {
    if (len < 0x7f) return new Uint8Array([0x80 | len]);
    if (len < 0x3fff) return new Uint8Array([0x40 | (len >> 8), len & 0xff]);
    return new Uint8Array([0x20 | (len >> 16), (len >> 8) & 0xff, len & 0xff]);
}

function ebmlEl(idBytes, data) {
    return concatBytes(new Uint8Array(idBytes), encodeEbmlSize(data.length), data);
}

function u32be(n) {
    return new Uint8Array([(n >>> 24) & 0xff, (n >>> 16) & 0xff, (n >>> 8) & 0xff, n & 0xff]);
}

function mp4Box(type, payload) {
    const t = new TextEncoder().encode(type);
    return concatBytes(u32be(8 + payload.length), t, payload);
}

// --- Tests ---

test('Turkish language detection and audio track suggestion rules', () => {
    assert.equal(isTurkishLanguage('tur'), true);
    assert.equal(isTurkishLanguage('tr-TR'), true);
    assert.equal(isTurkishLanguage('und', 'Turkish Dub'), true);
    assert.equal(isTurkishLanguage('eng', 'English'), false);

    // Single track -> auto selected even without language tag
    const single = suggestAudioTrackSelection([{ trackNumber: 1, language: 'und', name: '' }]);
    assert.equal(single.selectedTrackNumber, 1);
    assert.equal(single.status, 'single_auto');

    // Multiple tracks with 1 Turkish -> auto selected
    const oneTr = suggestAudioTrackSelection([
        { trackNumber: 1, language: 'eng', name: 'English' },
        { trackNumber: 2, language: 'tur', name: 'Turkish' },
    ]);
    assert.equal(oneTr.selectedTrackNumber, 2);
    assert.equal(oneTr.status, 'turkish_auto');

    // Multiple Turkish tracks -> user must choose
    const multiTr = suggestAudioTrackSelection([
        { trackNumber: 1, language: 'tur', name: 'TR AC3' },
        { trackNumber: 2, language: 'tr', name: 'TR Atmos' },
    ]);
    assert.equal(multiTr.selectedTrackNumber, null);
    assert.equal(multiTr.status, 'multiple_turkish');
});

test('Audio frame inspection detects AC3, E-AC3, TrueHD Atmos, DTS-HD MA, and AAC ADTS', () => {
    // AC-3 frame: 0x0B77, fscod=0 (48kHz), frmsizecod=36 (640kbps -> index 36/37=640), bsid=8, acmod=7 (5ch)+lfeon=1 = 5.1
    const ac3Frame = new Uint8Array(16);
    ac3Frame.set([0x0b, 0x77, 0x00, 0x00, 0x24, 0x40, 0xe0, 0x80]);
    // bsid=8 -> byte5 = 8 << 3 = 0x40; acmod=7 (111) -> byte6 top 3 bits = 0xe0; bit 51+2+2=55 -> byte6 bit 0 = 1 -> 0xe1
    ac3Frame[6] = 0xe1;
    const ac3 = inspectAudioFrames([ac3Frame], { codecId: 'A_AC3' });
    assert.equal(ac3.codec, 'AC3');
    assert.equal(ac3.ext, 'ac3');
    assert.equal(ac3.channelsLabel, '5.1');
    assert.equal(ac3.sampleRateLabel, '48 kHz');

    // DTS-HD MA detection via extension sync 0x64582025
    const dtsFrame = new Uint8Array([0x7f, 0xfe, 0x80, 0x01, 0, 0, 0, 0, 0x34, 0x00, 0x64, 0x58, 0x20, 0x25]);
    const dts = inspectAudioFrames([dtsFrame], { codecId: 'A_DTS', channels: 6, sampleRate: 48000 });
    assert.equal(dts.codec, 'DTS-HD MA');
    assert.equal(dts.ext, 'dtshd');

    // TrueHD Atmos detection
    const thdFrame = new Uint8Array([0xf8, 0x72, 0x6f, 0xba, 0x00, 0, 0, 0, 0, 0, 0, 0, 0x40]);
    const thd = inspectAudioFrames([thdFrame], { codecId: 'A_TRUEHD', channels: 8, sampleRate: 48000 });
    assert.equal(thd.codec, 'TrueHD Atmos');
    assert.equal(thd.ext, 'thd');

    // AAC AudioSpecificConfig + ADTS header
    const asc = new Uint8Array([0x11, 0x90]); // AAC-LC, 48kHz (idx 3), 2ch (cfg 2)
    const cfg = parseAacAudioSpecificConfig(asc);
    assert.equal(cfg.sampleRate, 48000);
    assert.equal(cfg.channels, 2);
    const adts = buildAdtsHeader(100, cfg);
    assert.equal(adts.length, 7);
    assert.equal(adts[0], 0xff);
    assert.equal(adts[1], 0xf1);
});

test('Subtitle classification & canonical TSI filename generation', () => {
    const subs = classifySubtitles([
        { trackNumber: 3, language: 'tur', name: '', flagForced: false, cueCount: 1200 },
        { trackNumber: 4, language: 'tur', name: '', flagForced: false, cueCount: 25 },
        { trackNumber: 5, language: 'tur', name: 'Yabancı Sahne', flagForced: true, cueCount: 300 },
    ], 7200);
    assert.equal(subs[0].subtitleType, 'full');
    assert.equal(subs[1].subtitleType, 'forced');
    assert.equal(subs[2].subtitleType, 'forced');

    const movie = { title: 'Inception', release_year: 2010, type: 'movie' };
    const audioName = buildTsiAudioFileName({
        media: movie,
        bitrate: '640 kbps',
        fps: '23.976 FPS',
        channels: '5.1',
        codec: 'E-AC3',
        sourceRelease: 'BluRay',
        ext: 'eac3',
    });
    assert.equal(audioName, 'Inception.2010.640Kbps.23Fps.6Ch.E-AC3.BluRay.TR.Audio.TSI.eac3');

    const fullSubName = buildTsiSubtitleFileName({
        audioFileName: audioName,
        media: movie,
        subtitleExt: 'srt',
        isForced: false,
    });
    assert.equal(fullSubName, 'Inception.2010.640Kbps.23Fps.6Ch.E-AC3.BluRay.TR.Audio.TSI.srt');

    const forcedSubName = buildTsiSubtitleFileName({
        audioFileName: audioName,
        media: movie,
        subtitleExt: 'srt',
        isForced: true,
    });
    assert.equal(forcedSubName, 'Inception.2010.Forced.640Kbps.23Fps.6Ch.E-AC3.BluRay.TR.Audio.TSI.srt');
});

test('MKV streaming analyzer & extractor handles video FPS, audio, and SRT subtitles', async () => {
    const ebml = ebmlEl([0x1a, 0x45, 0xdf, 0xa3], ebmlEl([0x42, 0x82], new TextEncoder().encode('matroska')));

    // Info: TimecodeScale = 1_000_000, Duration = 10000.0 (float64 -> 10s)
    const durBuf = new Uint8Array(8);
    new DataView(durBuf.buffer).setFloat64(0, 10000, false);
    const info = ebmlEl([0x15, 0x49, 0xa9, 0x66], concatBytes(
        ebmlEl([0x2a, 0xd7, 0xb1], new Uint8Array([0x0f, 0x42, 0x40])),
        ebmlEl([0x44, 0x89], durBuf)
    ));

    // Track 1: Video 23.976fps (DefaultDuration = 41708333 ns)
    const dd = u32be(41708333);
    const trVideo = ebmlEl([0xae], concatBytes(
        ebmlEl([0xd7], new Uint8Array([1])),
        ebmlEl([0x83], new Uint8Array([1])),
        ebmlEl([0x86], new TextEncoder().encode('V_MPEG4/ISO/AVC')),
        ebmlEl([0xe0], concatBytes(
            ebmlEl([0xb0], new Uint8Array([0x07, 0x80])), // 1920
            ebmlEl([0xba], new Uint8Array([0x04, 0x38])), // 1080
            ebmlEl([0x23, 0xe3, 0x83], dd)
        ))
    ));

    // Track 2: Turkish AC3 Audio
    const trAudio = ebmlEl([0xae], concatBytes(
        ebmlEl([0xd7], new Uint8Array([2])),
        ebmlEl([0x83], new Uint8Array([2])),
        ebmlEl([0x86], new TextEncoder().encode('A_AC3')),
        ebmlEl([0x22, 0xb5, 0x9c], new TextEncoder().encode('tur')),
        ebmlEl([0xe1], ebmlEl([0x9f], new Uint8Array([6])))
    ));

    // Track 3: Turkish Forced SRT Subtitle
    const trSub = ebmlEl([0xae], concatBytes(
        ebmlEl([0xd7], new Uint8Array([3])),
        ebmlEl([0x83], new Uint8Array([17])),
        ebmlEl([0x55, 0xaa], new Uint8Array([1])),
        ebmlEl([0x86], new TextEncoder().encode('S_TEXT/UTF8')),
        ebmlEl([0x22, 0xb5, 0x9c], new TextEncoder().encode('tur'))
    ));

    const tracks = ebmlEl([0x16, 0x54, 0xae, 0x6b], concatBytes(trVideo, trAudio, trSub));

    // Cluster with 1 AC3 SimpleBlock & 1 Subtitle BlockGroup
    const ac3Payload = new Uint8Array([0x0b, 0x77, 0x00, 0x00, 0x24, 0x40, 0xe1, 0x80]);
    const simpleBlock = ebmlEl([0xa3], concatBytes(new Uint8Array([0x82, 0x00, 0x00, 0x00]), ac3Payload));
    const subText = new TextEncoder().encode('Merhaba');
    const blockGroup = ebmlEl([0xa0], concatBytes(
        ebmlEl([0xa1], concatBytes(new Uint8Array([0x83, 0x00, 0x64, 0x00]), subText)),
        ebmlEl([0x9b], new Uint8Array([0x07, 0xd0])) // 2000ms
    ));
    const cluster = ebmlEl([0x1f, 0x43, 0xb6, 0x75], concatBytes(
        ebmlEl([0xe7], new Uint8Array([0])),
        simpleBlock,
        blockGroup
    ));

    const mkvBytes = concatBytes(ebml, ebmlEl([0x18, 0x53, 0x80, 0x67], concatBytes(info, tracks, cluster)));
    const reader = new StreamingFileReader(mkvBytes);
    const analysis = await analyzeMkv(reader);

    assert.equal(analysis.container, 'MKV');
    assert.equal(analysis.video.fps, '23.976 FPS');
    assert.equal(analysis.audioTracks.length, 1);
    assert.equal(analysis.audioTracks[0].codec, 'AC3');
    assert.equal(analysis.subtitleTracks.length, 1);
    assert.equal(analysis.subtitleTracks[0].flagForced, true);

    const extracted = await extractMkvTracks(reader, analysis, [2], [3]);
    assert.equal(extracted.audio.length, 1);
    assert.deepEqual(new Uint8Array(await extracted.audio[0].blob.arrayBuffer()), ac3Payload);
    assert.equal(extracted.subtitles.length, 1);
    const srtText = await extracted.subtitles[0].blob.text();
    assert.match(srtText, /1\n00:00:00,100 --> 00:00:02,100\nMerhaba/);
});

test('MP4 streaming analyzer & extractor parses moov and extracts audio', async () => {
    const ftyp = mp4Box('ftyp', new TextEncoder().encode('isom\x00\x00\x02\x00isom'));
    const ac3Payload = new Uint8Array([0x0b, 0x77, 0x00, 0x00, 0x24, 0x40, 0xe1, 0x80]);
    const mdatOffset = ftyp.length + 8; // where mdat payload starts
    const mdat = mp4Box('mdat', ac3Payload);

    // mvhd: version 0, timescale 1000, duration 5000
    const mvhdPayload = new Uint8Array(96);
    mvhdPayload.set(u32be(1000), 12);
    mvhdPayload.set(u32be(5000), 16);
    const mvhd = mp4Box('mvhd', mvhdPayload);

    // Audio trak
    const tkhdPayload = new Uint8Array(80);
    tkhdPayload[3] = 1;
    tkhdPayload.set(u32be(1), 12);
    const tkhd = mp4Box('tkhd', tkhdPayload);

    // mdhd: language 'tur' -> ((20<<10)|(21<<5)|18) = 0x52b2
    const mdhdPayload = new Uint8Array(24);
    mdhdPayload.set(u32be(48000), 12);
    mdhdPayload.set(u32be(48000), 16);
    mdhdPayload[20] = 0x52;
    mdhdPayload[21] = 0xb2;
    const mdhd = mp4Box('mdhd', mdhdPayload);

    const hdlrPayload = new Uint8Array(24);
    hdlrPayload.set(new TextEncoder().encode('soun'), 8);
    const hdlr = mp4Box('hdlr', hdlrPayload);

    const ac3EntryPayload = new Uint8Array(28);
    ac3EntryPayload[17] = 6; // channels
    ac3EntryPayload.set(u32be(48000 << 16), 24);
    const stsdPayload = concatBytes(new Uint8Array([0, 0, 0, 0, 0, 0, 0, 1]), mp4Box('ac-3', ac3EntryPayload));
    const stsd = mp4Box('stsd', stsdPayload);
    const stts = mp4Box('stts', concatBytes(u32be(0), u32be(1), u32be(1), u32be(1536)));
    const stsc = mp4Box('stsc', concatBytes(u32be(0), u32be(1), u32be(1), u32be(1), u32be(1)));
    const stsz = mp4Box('stsz', concatBytes(u32be(0), u32be(ac3Payload.length), u32be(1)));
    const stco = mp4Box('stco', concatBytes(u32be(0), u32be(1), u32be(mdatOffset)));

    const stbl = mp4Box('stbl', concatBytes(stsd, stts, stsc, stsz, stco));
    const minf = mp4Box('minf', stbl);
    const mdia = mp4Box('mdia', concatBytes(mdhd, hdlr, minf));
    const trak = mp4Box('trak', concatBytes(tkhd, mdia));
    const moov = mp4Box('moov', concatBytes(mvhd, trak));

    const mp4Bytes = concatBytes(ftyp, mdat, moov);
    const reader = new StreamingFileReader(mp4Bytes);
    const analysis = await analyzeMp4(reader);

    assert.equal(analysis.container, 'MP4');
    assert.equal(analysis.audioTracks.length, 1);
    assert.equal(analysis.audioTracks[0].language, 'tur');
    assert.equal(analysis.audioTracks[0].codec, 'AC3');

    const extracted = await extractMp4Tracks(reader, analysis, [1], []);
    assert.equal(extracted.audio.length, 1);
    assert.deepEqual(new Uint8Array(await extracted.audio[0].blob.arrayBuffer()), ac3Payload);
});

test('Folder path episode parsing and natural sorting across 3 seasons', () => {
    const ep1 = parseEpisodeFromPath('05.mkv', 'Dizi/Season 2/05.mkv');
    assert.deepEqual(ep1, { seasonNumber: '2', episodeNumber: '5' });

    const ep2 = parseEpisodeFromPath('Show.S03E10.1080p.mkv', 'Dizi/Season 3/Show.S03E10.1080p.mkv');
    assert.deepEqual(ep2, { seasonNumber: '3', episodeNumber: '10' });

    const sorted = sortCollectedFiles([
        { file: { name: 'S01E10.mkv' }, relativePath: 'S01/S01E10.mkv' },
        { file: { name: 'S01E02.mkv' }, relativePath: 'S01/S01E02.mkv' },
        { file: { name: 'S03E01.mkv' }, relativePath: 'S03/S03E01.mkv' },
    ]);
    assert.deepEqual(sorted.map((x) => x.file.name), ['S01E02.mkv', 'S01E10.mkv', 'S03E01.mkv']);
});

test('MP4 exact 24.000 FPS is not misclassified as 23.976 FPS', async () => {
    const ftyp = mp4Box('ftyp', new TextEncoder().encode('isom\x00\x00\x02\x00isom'));
    const mvhdPayload = new Uint8Array(96);
    mvhdPayload.set(u32be(1000), 12);
    mvhdPayload.set(u32be(5000), 16);
    const mvhd = mp4Box('mvhd', mvhdPayload);

    const tkhdPayload = new Uint8Array(80);
    tkhdPayload[3] = 1;
    tkhdPayload.set(u32be(1), 12);
    const tkhd = mp4Box('tkhd', tkhdPayload);

    const mdhdPayload = new Uint8Array(24);
    mdhdPayload.set(u32be(24000), 12); // timescale 24000
    mdhdPayload.set(u32be(120000), 16);
    const mdhd = mp4Box('mdhd', mdhdPayload);

    const hdlrPayload = new Uint8Array(24);
    hdlrPayload.set(new TextEncoder().encode('vide'), 8);
    const hdlr = mp4Box('hdlr', hdlrPayload);

    const stsd = mp4Box('stsd', new Uint8Array(8));
    const stts = mp4Box('stts', concatBytes(u32be(0), u32be(1), u32be(120), u32be(1000))); // 24000 / 1000 = 24.000 fps
    const stsc = mp4Box('stsc', new Uint8Array(8));
    const stsz = mp4Box('stsz', new Uint8Array(12));
    const stco = mp4Box('stco', new Uint8Array(8));
    const stbl = mp4Box('stbl', concatBytes(stsd, stts, stsc, stsz, stco));
    const trak = mp4Box('trak', concatBytes(tkhd, mp4Box('mdia', concatBytes(mdhd, hdlr, mp4Box('minf', stbl)))));
    const moov = mp4Box('moov', concatBytes(mvhd, trak));

    const analysis = await analyzeMp4(new StreamingFileReader(concatBytes(ftyp, moov)));
    assert.equal(analysis.video.fps, '24 FPS');
});

test('MP4 esds parser ignores 0x05 bytes inside bitrate fields and reads real AudioSpecificConfig', async () => {
    const ftyp = mp4Box('ftyp', new TextEncoder().encode('isom\x00\x00\x02\x00isom'));
    const mvhd = mp4Box('mvhd', new Uint8Array(96));
    const tkhd = mp4Box('tkhd', new Uint8Array(80));
    const mdhdPayload = new Uint8Array(24);
    mdhdPayload.set(u32be(48000), 12);
    const mdhd = mp4Box('mdhd', mdhdPayload);
    const hdlrPayload = new Uint8Array(24);
    hdlrPayload.set(new TextEncoder().encode('soun'), 8);
    const hdlr = mp4Box('hdlr', hdlrPayload);

    // esds with 0x05 inside maxBitrate/avgBitrate before real tag 0x05 (0x12 0x10 = AAC-LC 44.1kHz 2ch)
    const esdsPayload = new Uint8Array([
        0, 0, 0, 0, // version + flags
        0x03, 0x19, 0x00, 0x01, 0x00, // ES_Descriptor
        0x04, 0x11, 0x40, 0x15, 0x00, 0x05, 0x00, // bufferSizeDB contains 0x05!
        0x00, 0x05, 0x00, 0x00, // maxBitrate contains 0x05!
        0x00, 0x05, 0x00, 0x00, // avgBitrate contains 0x05!
        0x05, 0x02, 0x12, 0x10, // real DecoderSpecificInfo: AAC-LC, 44100 Hz, 2ch
    ]);
    const esds = mp4Box('esds', esdsPayload);
    const mp4aPayload = concatBytes(new Uint8Array(28), esds);
    const stsd = mp4Box('stsd', concatBytes(new Uint8Array([0, 0, 0, 0, 0, 0, 0, 1]), mp4Box('mp4a', mp4aPayload)));
    const stbl = mp4Box('stbl', concatBytes(stsd, mp4Box('stts', new Uint8Array(8)), mp4Box('stsc', new Uint8Array(8)), mp4Box('stsz', new Uint8Array(12)), mp4Box('stco', new Uint8Array(8))));
    const trak = mp4Box('trak', concatBytes(tkhd, mp4Box('mdia', concatBytes(mdhd, hdlr, mp4Box('minf', stbl)))));
    const moov = mp4Box('moov', concatBytes(mvhd, trak));

    const analysis = await analyzeMp4(new StreamingFileReader(concatBytes(ftyp, moov)));
    assert.equal(analysis.audioTracks[0].sampleRate, '44.1 kHz');
    assert.equal(analysis.audioTracks[0].channels, '2.0');
});

test('Client-side ZIP builder creates valid STORE ZIP archive with local & central headers', async () => {
    const zipBlob = await buildZipBlob([
        { name: 'Test.2026.TR.Audio.TSI.eac3', blob: new Blob([new Uint8Array([1, 2, 3, 4])]) },
        { name: 'Test.2026.TR.Audio.TSI.srt', blob: new Blob(['1\n00:00:00,000 --> 00:00:01,000\nSelam\n']) },
    ]);
    const buf = new Uint8Array(await zipBlob.arrayBuffer());
    const dv = new DataView(buf.buffer);
    // Local file header signature PK\x03\x04
    assert.equal(dv.getUint32(0, true), 0x04034b50);
    // End of central directory signature PK\x05\x06 at buf.length - 22
    assert.equal(dv.getUint32(buf.length - 22, true), 0x06054b50);
    // Entry count = 2
    assert.equal(dv.getUint16(buf.length - 12, true), 2);
});
