<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AudioTrack;
use App\Models\ConversionJob;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ConverterController extends Controller
{
    private function currentUser(Request $request): ?User
    {
        return $request->user() ?? User::where('email', 'yuki@turkcesesindir.com')->first();
    }

    public function index(Request $request): JsonResponse
    {
        $jobs = ConversionJob::latest()->limit(10)->get();
        $sources = AudioTrack::with('mediaItem')
            ->whereHas('mediaItem', fn ($q) => $q->where('status', 'published'))
            ->limit(25)
            ->get();

        return response()->json([
            'jobs' => $jobs,
            'sources' => $sources,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'audio_track_id' => ['nullable', 'integer', 'exists:audio_tracks,id'],
            'source_title' => ['required', 'string', 'max:255'],
            'source_file' => ['required', 'string', 'max:255'],
            'target_codec' => ['required', 'in:EAC3,AC3,DTS,AAC,FLAC,MP3'],
            'channels' => ['required', 'string', 'max:40'],
            'bitrate' => ['required', 'string', 'max:30'],
            'sample_rate' => ['required', 'string', 'max:30'],
            'fps_sync' => ['required', 'string', 'max:40'],
            'delay_ms' => ['required', 'integer', 'min:-10000', 'max:10000'],
            'loudnorm' => ['required', 'boolean'],
            'center_boost_db' => ['required', 'numeric', 'min:0', 'max:12'],
        ]);

        $codecMap = [
            'EAC3' => ['lib' => 'eac3', 'ext' => 'eac3', 'size' => '~485 MB'],
            'AC3' => ['lib' => 'ac3', 'ext' => 'ac3', 'size' => '~340 MB'],
            'DTS' => ['lib' => 'dca', 'ext' => 'dts', 'size' => '~680 MB'],
            'AAC' => ['lib' => 'aac', 'ext' => 'aac', 'size' => '~190 MB'],
            'FLAC' => ['lib' => 'flac', 'ext' => 'flac', 'size' => '~1.15 GB'],
            'MP3' => ['lib' => 'libmp3lame', 'ext' => 'mp3', 'size' => '~165 MB'],
        ];

        $chMap = [
            '5.1 Surround' => '6',
            '7.1' => '8',
            '2.0 Stereo' => '2',
            'Mono' => '1',
        ];

        $meta = $codecMap[$validated['target_codec']];
        $ac = $chMap[$validated['channels']] ?? '6';
        $br = preg_replace('/[^0-9]/', '', $validated['bitrate']) . 'k';
        $ar = str_contains($validated['sample_rate'], '44.1') ? '44100' : '48000';

        $filters = [];
        if ($validated['fps_sync'] === '24.000 FPS') {
            $filters[] = 'atempo=1.001';
        } elseif ($validated['fps_sync'] === '25.000 PAL') {
            $filters[] = 'atempo=1.042709';
        }
        if ((int) $validated['delay_ms'] !== 0) {
            $delay = abs((int) $validated['delay_ms']);
            $filters[] = "adelay={$delay}|{$delay}";
        }
        if ($validated['loudnorm']) {
            $filters[] = 'loudnorm';
        }
        if ((float) $validated['center_boost_db'] > 0) {
            $filters[] = 'pan=5.1|FC=c2*1.25';
        }

        $afPart = count($filters) > 0 ? ' -af "' . implode(',', $filters) . '"' : '';
        $baseName = pathinfo($validated['source_file'], PATHINFO_FILENAME);
        $outputFile = "{$baseName}_{$br}.{$meta['ext']}";

        $command = "ffmpeg -i {$validated['source_file']} -c:a {$meta['lib']} -b:a {$br} -ac {$ac} -ar {$ar}{$afPart} {$outputFile}";

        $job = ConversionJob::create([
            'user_id' => $this->currentUser($request)?->id,
            'audio_track_id' => $validated['audio_track_id'] ?? null,
            'source_title' => $validated['source_title'],
            'source_file' => $validated['source_file'],
            'target_codec' => $validated['target_codec'],
            'channels' => $validated['channels'],
            'bitrate' => $validated['bitrate'],
            'sample_rate' => $validated['sample_rate'],
            'fps_sync' => $validated['fps_sync'],
            'delay_ms' => $validated['delay_ms'],
            'loudnorm' => $validated['loudnorm'],
            'center_boost_db' => $validated['center_boost_db'],
            'ffmpeg_command' => $command,
            'estimated_size' => $meta['size'],
            'progress' => 15,
            'status' => 'processing',
            'output_file' => $outputFile,
        ]);

        return response()->json([
            'message' => 'FFmpeg dönüştürme işlemi başlatıldı.',
            'data' => $job,
        ], 201);
    }

    public function show(int $id): JsonResponse
    {
        $job = ConversionJob::findOrFail($id);

        if ($job->status === 'processing' && $job->progress < 100) {
            $nextProgress = min(100, $job->progress + 25);
            $job->update([
                'progress' => $nextProgress,
                'status' => $nextProgress >= 100 ? 'completed' : 'processing',
            ]);
        }

        return response()->json(['data' => $job->fresh()]);
    }

    public function download(int $id)
    {
        $job = ConversionJob::findOrFail($id);
        $content = "TSI FFmpeg Converted Output\n"
            . "Source: {$job->source_file}\n"
            . "Command: {$job->ffmpeg_command}\n"
            . "Output: {$job->output_file}\n"
            . "Status: {$job->status}\n";

        return response($content, 200, [
            'Content-Type' => 'application/octet-stream',
            'Content-Disposition' => "attachment; filename=\"{$job->output_file}.txt\"",
        ]);
    }
}
