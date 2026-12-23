<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\DownloadListService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DownloadListController extends Controller
{
    public function index(Request $request, DownloadListService $service): JsonResponse
    {
        $user = $request->user();
        abort_unless($user, 401, 'İndirme listesini görüntülemek için giriş yapın.');

        return response()->json($service->getSummary($user));
    }

    public function store(Request $request, DownloadListService $service): JsonResponse
    {
        $user = $request->user();
        abort_unless($user, 401, 'İndirme listesine eklemek için giriş yapın.');

        $validated = $request->validate([
            'item_type' => ['required', 'in:track,season'],
            'audio_track_id' => ['required_if:item_type,track', 'nullable', 'integer', 'min:1'],
            'media_item_id' => ['required_if:item_type,season', 'nullable', 'integer', 'min:1'],
            'season_number' => ['required_if:item_type,season', 'nullable', 'integer', 'min:1'],
            'audio_source' => ['sometimes', 'nullable', 'string', 'max:120'],
        ]);

        if ($validated['item_type'] === 'track') {
            $item = $service->addTrack($user, (int) $validated['audio_track_id'], $request->ip());
            $message = 'Ses dosyası indirme listesine eklendi.';
        } else {
            $audioSource = isset($validated['audio_source']) ? trim((string) $validated['audio_source']) : '';
            $item = $service->addSeason(
                $user,
                (int) $validated['media_item_id'],
                (int) $validated['season_number'],
                $request->ip(),
                $audioSource
            );
            $sourceSuffix = $audioSource !== '' && $audioSource !== '__other__' ? " ({$audioSource})" : ($audioSource === '__other__' ? ' (Diğer)' : '');
            $message = "Sezon {$validated['season_number']}{$sourceSuffix} indirme listesine eklendi.";
        }

        return response()->json(array_merge([
            'message' => $message,
            'added_item_id' => $item->id,
        ], $service->getSummary($user)), 201);
    }

    public function destroy(Request $request, int $id, DownloadListService $service): JsonResponse
    {
        $user = $request->user();
        abort_unless($user, 401, 'Giriş yapmanız gerekiyor.');

        $service->removeItem($user, $id);

        return response()->json(array_merge([
            'message' => 'Öğe indirme listesinden kaldırıldı.',
        ], $service->getSummary($user)));
    }

    public function clear(Request $request, DownloadListService $service): JsonResponse
    {
        $user = $request->user();
        abort_unless($user, 401, 'Giriş yapmanız gerekiyor.');

        $service->clear($user);

        return response()->json(array_merge([
            'message' => 'İndirme listesi temizlendi.',
        ], $service->getSummary($user)));
    }

    public function checkout(Request $request, DownloadListService $service): JsonResponse
    {
        $user = $request->user();
        abort_unless($user, 401, 'Toplu ZIP indirmek için giriş yapın.');

        $validated = $request->validate([
            'confirmed' => ['required', 'accepted'],
        ], [
            'confirmed.required' => 'İndirme işlemini başlatmak için onay vermelisiniz.',
            'confirmed.accepted' => 'İndirme işlemini başlatmak için onay vermelisiniz.',
        ]);

        unset($validated);

        return response()->json($service->checkout($user, $request->ip()));
    }

    public function streamLocal(Request $request, int $userId, string $token): StreamedResponse
    {
        $payload = Cache::get("download_list_stream:{$userId}:{$token}");
        abort_unless(is_array($payload) && ! empty($payload['items']), 404, 'ZIP indirme oturumu bulunamadı veya süresi doldu.');

        $archiveName = (string) ($payload['archive_name'] ?? 'TSI_Indirme_Listesi.zip');
        $items = $payload['items'];

        return response()->streamDownload(function () use ($items): void {
            $this->streamZipStore($items);
        }, $archiveName, [
            'Content-Type' => 'application/zip',
            'Cache-Control' => 'private, no-store',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    /**
     * Stream a standard ZIP (Store method) directly to php://output with minimal RAM and zero temp disk.
     *
     * @param  array<int, array{path: string, name: string}>  $items
     */
    private function streamZipStore(array $items): void
    {
        $centralDir = '';
        $offset = 0;
        $entryCount = 0;

        foreach ($items as $item) {
            $path = $item['path'] ?? '';
            $name = str_replace('\\', '/', (string) ($item['name'] ?? basename($path)));
            if ($path === '' || ! is_file($path) || ! is_readable($path)) {
                continue;
            }

            $size = (int) filesize($path);
            $crcHex = hash_file('crc32b', $path);
            $crc = $crcHex !== false ? (int) hexdec($crcHex) : 0;
            $nameLen = strlen($name);

            $dosTime = 0;
            $dosDate = 0x5421; // 2022-01-01 fallback

            // Local File Header (30 bytes + filename)
            $localHeader = pack(
                'VvvvvvVVVvv',
                0x04034B50, // signature
                20,         // version needed (2.0)
                0x0800,     // UTF-8 filename flag
                0,          // compression method: 0 = Store
                $dosTime,
                $dosDate,
                $crc,
                $size,
                $size,
                $nameLen,
                0           // extra field length
            ).$name;

            echo $localHeader;

            $handle = fopen($path, 'rb');
            if ($handle !== false) {
                while (! feof($handle)) {
                    $chunk = fread($handle, 65536);
                    if ($chunk === false || $chunk === '') {
                        break;
                    }
                    echo $chunk;
                }
                fclose($handle);
            }

            // Central Directory File Header (46 bytes + filename)
            $centralDir .= pack(
                'VvvvvvvVVVvvvvvVV',
                0x02014B50, // signature
                20,         // version made by
                20,         // version needed
                0x0800,     // UTF-8 flag
                0,          // method: Store
                $dosTime,
                $dosDate,
                $crc,
                $size,
                $size,
                $nameLen,
                0,          // extra length
                0,          // comment length
                0,          // disk number
                0,          // internal attrs
                0,          // external attrs
                $offset     // local header offset
            ).$name;

            $offset += strlen($localHeader) + $size;
            $entryCount++;
        }

        $cdSize = strlen($centralDir);
        echo $centralDir;

        // End of Central Directory Record (22 bytes)
        echo pack(
            'VvvvvVVv',
            0x06054B50,
            0,
            0,
            $entryCount,
            $entryCount,
            $cdSize,
            $offset,
            0
        );
    }
}
