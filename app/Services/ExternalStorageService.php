<?php

namespace App\Services;

use App\Models\StorageServer;
use Closure;
use CurlHandle;
use Illuminate\Support\Str;
use RuntimeException;
use SimpleXMLElement;

class ExternalStorageService
{
    public function pickRandomActive(): ?StorageServer
    {
        return StorageServer::where('is_active', true)->inRandomOrder()->first();
    }

    /** @param list<int> $sourceServerIds */
    public function pickArchiveServer(array $sourceServerIds): ?StorageServer
    {
        $sources = StorageServer::where('is_active', true)->whereIn('id', $sourceServerIds)->get()->keyBy('id');
        foreach ($sourceServerIds as $serverId) {
            if ($server = $sources->get($serverId)) {
                return $server;
            }
        }

        return $this->pickRandomActive();
    }

    private function hasPublicHttpUrl(StorageServer $server): bool
    {
        $parts = parse_url((string) $server->public_url);

        return ! empty($parts['host']) && in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true);
    }

    public function directArchiveUrl(StorageServer $server, string $storedPath, string $fileName): ?string
    {
        if ($server->driver === 's3' && filled($server->bucket)) {
            return $this->presignGetUrl($server, $storedPath, 900, $fileName);
        }

        return $this->hasPublicHttpUrl($server) ? $this->buildPublicUrl($server, $storedPath) : null;
    }

    public function storedPath(StorageServer $server, string $remoteKey): string
    {
        return $this->normalizeKey($server->base_path, $remoteKey);
    }

    /** @return list<array{path: string, size: int}> */
    public function filesUnder(StorageServer $server, string $relativeDirectory): array
    {
        $directory = rtrim($this->storedPath($server, $relativeDirectory), '/');
        if ($server->driver === 's3') {
            $files = [];
            $token = null;
            do {
                $parameters = ['list-type' => '2', 'prefix' => $directory.'/'];
                if ($token !== null) {
                    $parameters['continuation-token'] = $token;
                }
                $xml = $this->storageXml($this->multipartRequest($server, '', 'GET', $parameters));
                foreach ($xml->Contents as $object) {
                    $path = (string) $object->Key;
                    if (str_starts_with($path, $directory.'/') && ! str_ends_with($path, '/')) {
                        $files[] = ['path' => $path, 'size' => (int) $object->Size];
                    }
                }
                $token = (string) $xml->IsTruncated === 'true' ? (string) $xml->NextContinuationToken : null;
                if ($token === '') {
                    throw new RuntimeException('Depolama sunucusu geçersiz bir sayfalama yanıtı döndürdü.');
                }
            } while ($token !== null);

            return $files;
        }

        return $this->directoryFiles($server, $directory);
    }

    /** @return list<array{path: string, size: int}> */
    private function directoryFiles(StorageServer $server, string $directory): array
    {
        $isDav = $server->driver === 'webdav';
        if (! $isDav && ! in_array($server->driver, ['ftp', 'ftps'], true)) {
            throw new RuntimeException('Desteklenmeyen depolama sürücüsü.');
        }
        $url = $isDav ? $this->buildWebDavUrl($server, $directory).'/' : $this->buildFtpUrl($server, $directory).'/';
        $handle = curl_init($url);
        try {
            $options = [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_USERPWD => ($server->username ?? '').':'.($server->password ?? ''),
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT => 120,
                CURLOPT_SSL_VERIFYPEER => (bool) $server->verify_ssl,
                CURLOPT_SSL_VERIFYHOST => $server->verify_ssl ? 2 : 0,
                CURLOPT_CUSTOMREQUEST => $isDav ? 'PROPFIND' : 'MLSD',
            ];
            if ($isDav) {
                $options[CURLOPT_HTTPHEADER] = ['Depth: 1'];
            } elseif ($server->driver === 'ftps') {
                $options[CURLOPT_USE_SSL] = CURLUSESSL_ALL;
            }
            curl_setopt_array($handle, $options);
            $body = curl_exec($handle);
            $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
            if (($isDav && $status === 404) || (! $isDav && $status === 550)) {
                return [];
            }
            if ($body === false || $status < 200 || $status >= 300) {
                throw new RuntimeException('Depolama klasörü listelenemedi.');
            }
        } finally {
            curl_close($handle);
        }

        $files = [];
        if ($isDav) {
            $xml = $this->storageXml((string) $body);
            $xml->registerXPathNamespace('d', 'DAV:');
            $basePath = rawurldecode((string) parse_url($url, PHP_URL_PATH));
            foreach ($xml->xpath('//d:response') ?: [] as $response) {
                $response->registerXPathNamespace('d', 'DAV:');
                $href = (string) (($response->xpath('./d:href') ?: [])[0] ?? '');
                $path = rawurldecode((string) parse_url($href, PHP_URL_PATH));
                if (! str_starts_with($path, $basePath)) {
                    continue;
                }
                $name = trim(substr($path, strlen($basePath)), '/');
                if ($name === '' || in_array($name, ['.', '..'], true) || str_contains($name, '/') || str_contains($name, '\\')) {
                    continue;
                }
                $child = $directory.'/'.$name;
                if ($response->xpath('.//d:resourcetype/d:collection')) {
                    $files = array_merge($files, $this->directoryFiles($server, $child));
                } else {
                    $sizes = $response->xpath('.//d:getcontentlength');
                    $files[] = ['path' => $child, 'size' => (int) ($sizes[0] ?? 0)];
                }
            }
        } else {
            foreach (preg_split('/\r?\n/', trim((string) $body)) as $line) {
                if (! preg_match('/^([^ ]+) (.+)$/', $line, $matches)) {
                    continue;
                }
                $facts = strtolower($matches[1]);
                $name = $matches[2];
                if (in_array($name, ['.', '..'], true) || str_contains($name, '/') || str_contains($name, '\\')) {
                    continue;
                }
                $child = $directory.'/'.$name;
                if (preg_match('/(?:^|;)type=dir;/', $facts)) {
                    $files = array_merge($files, $this->directoryFiles($server, $child));
                } elseif (preg_match('/(?:^|;)type=file;/', $facts)) {
                    preg_match('/(?:^|;)size=(\d+);/', $facts, $size);
                    $files[] = ['path' => $child, 'size' => (int) ($size[1] ?? 0)];
                }
            }
        }

        return $files;
    }

    public function transferRoot(StorageServer $server): string
    {
        [, $host, $prefix] = $this->parseEndpoint($server->host, $server->port, 'https');
        $base = trim(str_replace('\\', '/', (string) $server->base_path), '/');

        return match ($server->driver) {
            's3' => 's3://'.strtolower($host).'/'.$server->bucket.'/'.$base,
            'webdav' => 'dav://'.strtolower($host).'/'.trim($prefix.'/'.$base, '/'),
            'ftp', 'ftps' => 'ftp://'.strtolower((string) parse_url($this->buildFtpUrl($server, ''), PHP_URL_HOST))
                .':'.(parse_url($this->buildFtpUrl($server, ''), PHP_URL_PORT) ?: 21)
                .'/'.rawurlencode((string) $server->username).'/'.$base,
        };
    }

    public function relativeTransferPath(StorageServer $server, string $path): string
    {
        $path = ltrim($path, '/');
        $base = trim(str_replace('\\', '/', (string) $server->base_path), '/');
        $relative = $base !== '' && str_starts_with($path, $base.'/') ? substr($path, strlen($base) + 1) : $path;
        if ($relative === '' || preg_match('/[\x00-\x1f\x7f\\\\]/', $relative)
            || array_intersect(explode('/', $relative), ['.', '..', ''])) {
            throw new RuntimeException('Depolama envanterinde desteklenmeyen bir dosya yolu var.');
        }

        return $relative;
    }

    private function storageXml(string $body): SimpleXMLElement
    {
        $xml = simplexml_load_string(trim($body), SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        if ($xml === false) {
            throw new RuntimeException('Depolama sunucusu geçersiz bir XML yanıtı döndürdü.');
        }

        return $xml;
    }

    private function transferRequest(StorageServer $server, string $url, array $options): string
    {
        $handle = curl_init($url);
        try {
            curl_setopt_array($handle, $options + [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT => 120,
                CURLOPT_SSL_VERIFYPEER => (bool) $server->verify_ssl,
                CURLOPT_SSL_VERIFYHOST => $server->verify_ssl ? 2 : 0,
            ]);
            $body = curl_exec($handle);
            $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
            if ($body === false || $status < 200 || $status >= 300) {
                throw new RuntimeException("Depolama isteği tamamlanamadı (durum {$status}).");
            }

            return (string) $body;
        } finally {
            curl_close($handle);
        }
    }

    private function monitorUpload(CurlHandle $handle, ?Closure $onProgress, ?Closure $shouldCancel = null): void
    {
        if (! $onProgress && ! $shouldCancel) {
            return;
        }

        curl_setopt($handle, CURLOPT_NOPROGRESS, false);
        curl_setopt($handle, CURLOPT_XFERINFOFUNCTION, function (CurlHandle $handle, float $downloadTotal, float $downloaded, float $uploadTotal, float $uploaded) use ($onProgress, $shouldCancel): int {
            if ($shouldCancel && $shouldCancel()) {
                return 1;
            }

            if ($onProgress && $uploadTotal > 0) {
                $onProgress(min(1, $uploaded / $uploadTotal));
            }

            return 0;
        });
    }

    /**
     * Streams a local file directly to the external server without buffering it in memory.
     *
     * @return array{path: string, public_url: ?string}
     */
    public function upload(StorageServer $server, string $localPath, string $remoteKey, ?string $mimeType = null, ?Closure $onProgress = null, ?Closure $shouldCancel = null): array
    {
        if (! is_file($localPath)) {
            throw new RuntimeException('Yüklenecek yerel dosya bulunamadı.');
        }

        $key = $this->storedPath($server, $remoteKey);
        $mime = $mimeType ?: 'application/octet-stream';

        match ($server->driver) {
            'ftp', 'ftps' => $this->uploadFtp($server, $localPath, $key, $onProgress, $shouldCancel),
            'webdav' => $this->uploadWebDav($server, $localPath, $key, $mime, $onProgress, $shouldCancel),
            's3' => $this->uploadS3($server, $localPath, $key, $mime, $onProgress, $shouldCancel),
            default => throw new RuntimeException("Desteklenmeyen depolama sürücüsü: {$server->driver}"),
        };

        return [
            'path' => $key,
            'public_url' => $this->buildPublicUrl($server, $key),
        ];
    }

    public function delete(StorageServer $server, string $remoteKey): void
    {
        $key = ltrim(str_replace('\\', '/', $remoteKey), '/');
        if ($key === '') {
            return;
        }

        try {
            match ($server->driver) {
                'ftp', 'ftps' => $this->deleteFtp($server, $key),
                'webdav' => $this->deleteWebDav($server, $key),
                's3' => $this->deleteS3($server, $key),
                default => null,
            };
        } catch (\Throwable) {
            // Best-effort cleanup so DB deletion is not blocked if remote file is already gone
        }
    }

    /**
     * Renames/moves an existing object on the external storage server to a new key under base_path.
     *
     * @return array{path: string, public_url: ?string}
     */
    public function rename(StorageServer $server, string $oldStoredKey, string $newRelativeKey): array
    {
        $srcKey = ltrim(str_replace('\\', '/', $oldStoredKey), '/');
        $dstKey = $this->normalizeKey($server->base_path, $newRelativeKey);

        if ($srcKey === $dstKey) {
            return [
                'path' => $dstKey,
                'public_url' => $this->buildPublicUrl($server, $dstKey),
            ];
        }

        match ($server->driver) {
            'ftp', 'ftps' => $this->renameFtp($server, $srcKey, $dstKey),
            'webdav' => $this->renameWebDav($server, $srcKey, $dstKey),
            's3' => $this->renameS3($server, $srcKey, $dstKey),
            default => throw new RuntimeException("Desteklenmeyen depolama sürücüsü: {$server->driver}"),
        };

        return [
            'path' => $dstKey,
            'public_url' => $this->buildPublicUrl($server, $dstKey),
        ];
    }

    private function renameFtp(StorageServer $server, string $srcKey, string $dstKey): void
    {
        $this->ensureFtpDirs($server, dirname($dstKey));

        $url = $this->buildFtpUrl($server, '');
        $ch = curl_init($url);
        try {
            $opts = [
                CURLOPT_USERPWD => ($server->username ?? '').':'.($server->password ?? ''),
                CURLOPT_QUOTE => ['RNFR '.$srcKey, 'RNTO '.$dstKey],
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT => 30,
                CURLOPT_RETURNTRANSFER => true,
            ];
            if ($server->driver === 'ftps') {
                $opts[CURLOPT_USE_SSL] = CURLUSESSL_ALL;
                $opts[CURLOPT_SSL_VERIFYPEER] = (bool) $server->verify_ssl;
                $opts[CURLOPT_SSL_VERIFYHOST] = $server->verify_ssl ? 2 : 0;
            }
            curl_setopt_array($ch, $opts);
            $ok = curl_exec($ch);
            $err = curl_error($ch);
            if ($ok === false || $err !== '') {
                throw new RuntimeException("FTP yeniden adlandırma hatası: {$err}");
            }
        } finally {
            curl_close($ch);
        }
    }

    private function ensureFtpDirs(StorageServer $server, string $dir): void
    {
        $dir = trim(str_replace('\\', '/', $dir), '/.');
        if ($dir === '') {
            return;
        }

        $current = '';
        foreach (explode('/', $dir) as $segment) {
            if ($segment === '') {
                continue;
            }
            $current = $current === '' ? $segment : "{$current}/{$segment}";
            $ch = curl_init($this->buildFtpUrl($server, ''));
            $opts = [
                CURLOPT_USERPWD => ($server->username ?? '').':'.($server->password ?? ''),
                CURLOPT_QUOTE => ['MKD '.$current],
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT => 15,
                CURLOPT_RETURNTRANSFER => true,
            ];
            if ($server->driver === 'ftps') {
                $opts[CURLOPT_USE_SSL] = CURLUSESSL_ALL;
                $opts[CURLOPT_SSL_VERIFYPEER] = (bool) $server->verify_ssl;
                $opts[CURLOPT_SSL_VERIFYHOST] = $server->verify_ssl ? 2 : 0;
            }
            curl_setopt_array($ch, $opts);
            curl_exec($ch);
            curl_close($ch);
        }
    }

    private function renameWebDav(StorageServer $server, string $srcKey, string $dstKey): void
    {
        $this->ensureWebDavDirs($server, dirname($dstKey));

        $srcUrl = $this->buildWebDavUrl($server, $srcKey);
        $dstUrl = $this->buildWebDavUrl($server, $dstKey);
        $ch = curl_init($srcUrl);
        try {
            curl_setopt_array($ch, [
                CURLOPT_CUSTOMREQUEST => 'MOVE',
                CURLOPT_HTTPHEADER => ["Destination: {$dstUrl}", 'Overwrite: T'],
                CURLOPT_USERPWD => ($server->username ?? '').':'.($server->password ?? ''),
                CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
                CURLOPT_SSL_VERIFYPEER => (bool) $server->verify_ssl,
                CURLOPT_SSL_VERIFYHOST => $server->verify_ssl ? 2 : 0,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT => 30,
                CURLOPT_RETURNTRANSFER => true,
            ]);
            curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            if ($status < 200 || $status >= 300) {
                throw new RuntimeException("WebDAV yeniden adlandırma hatası: HTTP {$status}");
            }
        } finally {
            curl_close($ch);
        }
    }

    private function renameS3(StorageServer $server, string $srcKey, string $dstKey): void
    {
        if (empty($server->bucket)) {
            throw new RuntimeException("S3/RustFS sunucusu '{$server->name}' için bucket adı tanımlı değil.");
        }

        $target = $this->buildS3Target($server, $dstKey);
        $copySource = '/'.$server->bucket.'/'.$this->encodePath($srcKey);
        $headers = $this->signS3Request($server, 'PUT', $target['host'], $target['canonical_uri'], [
            'x-amz-copy-source' => $copySource,
        ]);

        $ch = curl_init($target['url']);
        try {
            curl_setopt_array($ch, [
                CURLOPT_CUSTOMREQUEST => 'PUT',
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_SSL_VERIFYPEER => (bool) $server->verify_ssl,
                CURLOPT_SSL_VERIFYHOST => $server->verify_ssl ? 2 : 0,
                CURLOPT_CONNECTTIMEOUT => 15,
                CURLOPT_TIMEOUT => 60,
                CURLOPT_RETURNTRANSFER => true,
            ]);
            $body = curl_exec($ch);
            $err = curl_error($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

            if ($body === false || $err !== '') {
                throw new RuntimeException("S3 kopyalama/yeniden adlandırma hatası: {$err}");
            }
            if ($status < 200 || $status >= 300) {
                throw new RuntimeException("S3 kopyalama/yeniden adlandırma hatası: HTTP {$status}");
            }
        } finally {
            curl_close($ch);
        }

        $this->deleteS3($server, $srcKey);
    }

    /**
     * Streams a remote FTP/FTPS/WebDAV object to a temporary local file for full-file ffprobe scanning.
     */
    public function downloadToTemp(StorageServer $server, string $remoteKey, ?Closure $shouldCancel = null): string
    {
        $key = ltrim(str_replace('\\', '/', $remoteKey), '/');
        $tmpFile = tempnam(sys_get_temp_dir(), 'tsi_scan_');
        if ($tmpFile === false) {
            throw new RuntimeException('Geçici tarama dosyası oluşturulamadı.');
        }

        $fh = fopen($tmpFile, 'wb');
        if (! $fh) {
            @unlink($tmpFile);
            throw new RuntimeException('Geçici tarama dosyası açılamadı.');
        }

        $url = match ($server->driver) {
            'ftp', 'ftps' => $this->buildFtpUrl($server, $key),
            'webdav' => $this->buildWebDavUrl($server, $key),
            's3' => $this->presignGetUrl($server, $key, 3600),
            default => throw new RuntimeException("Desteklenmeyen depolama sürücüsü: {$server->driver}"),
        };

        $ch = curl_init($url);
        try {
            $opts = [
                CURLOPT_FILE => $fh,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_CONNECTTIMEOUT => 15,
                CURLOPT_TIMEOUT => 0,
                CURLOPT_SSL_VERIFYPEER => (bool) $server->verify_ssl,
                CURLOPT_SSL_VERIFYHOST => $server->verify_ssl ? 2 : 0,
            ];

            if (in_array($server->driver, ['ftp', 'ftps', 'webdav'], true)) {
                $opts[CURLOPT_USERPWD] = ($server->username ?? '').':'.($server->password ?? '');
            }
            if ($server->driver === 'webdav') {
                $opts[CURLOPT_HTTPAUTH] = CURLAUTH_BASIC;
            }
            if ($server->driver === 'ftps') {
                $opts[CURLOPT_USE_SSL] = CURLUSESSL_ALL;
            }
            if ($shouldCancel) {
                $opts[CURLOPT_NOPROGRESS] = false;
                $opts[CURLOPT_XFERINFOFUNCTION] = static fn (): int => $shouldCancel() ? 1 : 0;
            }

            curl_setopt_array($ch, $opts);
            $ok = curl_exec($ch);
            $err = curl_error($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

            if ($ok === false || $err !== '') {
                throw new RuntimeException("Tam tarama için indirme hatası ({$server->name}): {$err}");
            }
            if (in_array($server->driver, ['webdav', 's3'], true) && ($status < 200 || $status >= 300)) {
                throw new RuntimeException("Tam tarama için indirme hatası ({$server->name}): HTTP {$status}");
            }

            return $tmpFile;
        } catch (\Throwable $e) {
            @unlink($tmpFile);
            throw $e;
        } finally {
            curl_close($ch);
            fclose($fh);
        }
    }

    /**
     * Streams a remote FTP/FTPS/WebDAV file straight to php://output without buffering in memory.
     */
    public function streamToOutput(StorageServer $server, string $remoteKey): void
    {
        $key = ltrim(str_replace('\\', '/', $remoteKey), '/');
        $url = match ($server->driver) {
            'ftp', 'ftps' => $this->buildFtpUrl($server, $key),
            'webdav' => $this->buildWebDavUrl($server, $key),
            's3' => $this->presignGetUrl($server, $key, 3600),
            default => throw new RuntimeException("Desteklenmeyen depolama sürücüsü: {$server->driver}"),
        };

        $ch = curl_init($url);
        try {
            $opts = [
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_CONNECTTIMEOUT => 15,
                CURLOPT_TIMEOUT => 0,
                CURLOPT_SSL_VERIFYPEER => (bool) $server->verify_ssl,
                CURLOPT_SSL_VERIFYHOST => $server->verify_ssl ? 2 : 0,
                CURLOPT_WRITEFUNCTION => function ($ch, $chunk) {
                    echo $chunk;
                    flush();

                    return strlen($chunk);
                },
            ];

            if (in_array($server->driver, ['ftp', 'ftps', 'webdav'], true)) {
                $opts[CURLOPT_USERPWD] = ($server->username ?? '').':'.($server->password ?? '');
            }
            if ($server->driver === 'webdav') {
                $opts[CURLOPT_HTTPAUTH] = CURLAUTH_BASIC;
            }
            if ($server->driver === 'ftps') {
                $opts[CURLOPT_USE_SSL] = CURLUSESSL_ALL;
            }
            if ($shouldCancel) {
                $opts[CURLOPT_NOPROGRESS] = false;
                $opts[CURLOPT_XFERINFOFUNCTION] = static fn (): int => $shouldCancel() ? 1 : 0;
            }

            curl_setopt_array($ch, $opts);
            curl_exec($ch);
        } finally {
            curl_close($ch);
        }
    }

    public function fileExists(StorageServer $server, string $storedKey): bool
    {
        $key = ltrim(str_replace('\\', '/', $storedKey), '/');
        $url = match ($server->driver) {
            'ftp', 'ftps' => $this->buildFtpUrl($server, $key),
            'webdav' => $this->buildWebDavUrl($server, $key),
            's3' => $this->buildS3PresignedUrl($server, 'HEAD', $key, 60),
        };

        $options = [
            CURLOPT_NOBODY => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_SSL_VERIFYPEER => (bool) $server->verify_ssl,
            CURLOPT_SSL_VERIFYHOST => $server->verify_ssl ? 2 : 0,
        ];
        if ($server->driver !== 's3') {
            $options[CURLOPT_USERPWD] = ($server->username ?? '').':'.($server->password ?? '');
        }
        if ($server->driver === 'ftps') {
            $options[CURLOPT_USE_SSL] = CURLUSESSL_ALL;
        }

        $handle = curl_init($url);
        try {
            curl_setopt_array($handle, $options);
            $result = curl_exec($handle);
            $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
            if ($status === 404 || $status === 550) {
                return false;
            }
            if ($result === false || $status < 200 || $status >= 300) {
                throw new RuntimeException('Depolama sunucusundaki dosya doğrulanamadı.');
            }

            return true;
        } finally {
            curl_close($handle);
        }
    }

    public function testConnection(StorageServer $server): array
    {
        $tmpFile = tempnam(sys_get_temp_dir(), 'tsi_probe_');
        if ($tmpFile === false) {
            throw new RuntimeException('Geçici test dosyası oluşturulamadı.');
        }

        $testKey = '.tsi_connection_test_'.Str::random(8).'.txt';
        file_put_contents($tmpFile, 'TSI storage connectivity test '.now()->toIso8601String());

        try {
            $result = $this->upload($server, $tmpFile, $testKey, 'text/plain');
            $this->delete($server, $result['path']);

            return [
                'ok' => true,
                'message' => "'{$server->name}' ({$server->driver}) bağlantısı ve yazma/silme testi başarılı.",
            ];
        } finally {
            @unlink($tmpFile);
        }
    }

    public function buildPublicUrl(StorageServer $server, string $key): ?string
    {
        $encodedKey = $this->encodePath($key);

        if (! empty($server->public_url)) {
            return rtrim($server->public_url, '/').'/'.$encodedKey;
        }

        if ($server->driver === 's3' && ! empty($server->bucket)) {
            [$scheme, $hostPort] = $this->parseEndpoint($server->host, $server->port, 'https');
            if ($server->use_path_style) {
                return "{$scheme}://{$hostPort}/{$server->bucket}/{$encodedKey}";
            }

            return "{$scheme}://{$server->bucket}.{$hostPort}/{$encodedKey}";
        }

        return null;
    }

    /**
     * Generates a SigV4 presigned PUT URL so the browser can upload directly to S3 / RustFS.
     *
     * @return array{upload_url: string, path: string, public_url: ?string}
     */
    public function presignPutUrl(StorageServer $server, string $remoteKey, int $expiresSeconds = 900): array
    {
        if ($server->driver !== 's3' || empty($server->bucket)) {
            throw new RuntimeException('Presigned URL yalnızca bucket tanımlı S3 / RustFS sunucuları için desteklenir.');
        }

        $key = $this->normalizeKey($server->base_path, $remoteKey);
        $uploadUrl = $this->buildS3PresignedUrl($server, 'PUT', $key, $expiresSeconds);

        return [
            'upload_url' => $uploadUrl,
            'path' => $key,
            'public_url' => $this->buildPublicUrl($server, $key),
        ];
    }

    /**
     * Generates a short-lived SigV4 presigned GET URL (for ffprobe or direct browser download).
     */
    public function presignGetUrl(
        StorageServer $server,
        string $storedKey,
        int $expiresSeconds = 600,
        ?string $downloadFileName = null
    ): string {
        if ($server->driver !== 's3' || empty($server->bucket)) {
            throw new RuntimeException('Presigned URL yalnızca bucket tanımlı S3 / RustFS sunucuları için desteklenir.');
        }

        $key = ltrim(str_replace('\\', '/', $storedKey), '/');
        $extraQuery = [];
        if ($downloadFileName !== null && $downloadFileName !== '') {
            $safeName = str_replace(['"', "\r", "\n"], '', $downloadFileName);
            $extraQuery['response-content-disposition'] = "attachment; filename=\"{$safeName}\"";
        }

        return $this->buildS3PresignedUrl($server, 'GET', $key, $expiresSeconds, $extraQuery);
    }

    private function buildS3PresignedUrl(
        StorageServer $server,
        string $method,
        string $key,
        int $expiresSeconds,
        array $extraQuery = []
    ): string {
        $target = $this->buildS3Target($server, $key);
        $accessKey = (string) ($server->username ?? '');
        $secretKey = (string) ($server->password ?? '');
        $region = trim((string) ($server->region ?: 'us-east-1'));
        $service = 's3';

        $amzDate = gmdate('Ymd\THis\Z');
        $dateStamp = gmdate('Ymd');
        $credentialScope = "{$dateStamp}/{$region}/{$service}/aws4_request";

        $queryParams = array_merge($extraQuery, [
            'X-Amz-Algorithm' => 'AWS4-HMAC-SHA256',
            'X-Amz-Credential' => "{$accessKey}/{$credentialScope}",
            'X-Amz-Date' => $amzDate,
            'X-Amz-Expires' => (string) $expiresSeconds,
            'X-Amz-SignedHeaders' => 'host',
        ]);
        ksort($queryParams);

        $canonicalQuery = http_build_query($queryParams, '', '&', PHP_QUERY_RFC3986);
        $canonicalHeaders = "host:{$target['host']}\n";

        $canonicalRequest = implode("\n", [
            $method,
            $target['canonical_uri'],
            $canonicalQuery,
            $canonicalHeaders,
            'host',
            'UNSIGNED-PAYLOAD',
        ]);

        $stringToSign = implode("\n", [
            'AWS4-HMAC-SHA256',
            $amzDate,
            $credentialScope,
            hash('sha256', $canonicalRequest),
        ]);

        $kDate = hash_hmac('sha256', $dateStamp, 'AWS4'.$secretKey, true);
        $kRegion = hash_hmac('sha256', $region, $kDate, true);
        $kService = hash_hmac('sha256', $service, $kRegion, true);
        $kSigning = hash_hmac('sha256', 'aws4_request', $kService, true);
        $signature = hash_hmac('sha256', $stringToSign, $kSigning);

        return "{$target['url']}?{$canonicalQuery}&X-Amz-Signature={$signature}";
    }

    private function uploadFtp(StorageServer $server, string $localPath, string $key, ?Closure $onProgress, ?Closure $shouldCancel = null): void
    {
        $url = $this->buildFtpUrl($server, $key);
        $size = filesize($localPath);
        $fh = fopen($localPath, 'rb');
        if (! $fh) {
            throw new RuntimeException('Yerel ses dosyası okunmak üzere açılamadı.');
        }

        $ch = curl_init($url);
        try {
            $opts = [
                CURLOPT_UPLOAD => true,
                CURLOPT_INFILE => $fh,
                CURLOPT_INFILESIZE => $size,
                CURLOPT_FTP_CREATE_MISSING_DIRS => CURLFTP_CREATE_MISSING_DIRS,
                CURLOPT_USERPWD => ($server->username ?? '').':'.($server->password ?? ''),
                CURLOPT_CONNECTTIMEOUT => 15,
                CURLOPT_TIMEOUT => 0,
                CURLOPT_RETURNTRANSFER => true,
            ];

            if ($server->driver === 'ftps') {
                $opts[CURLOPT_USE_SSL] = CURLUSESSL_ALL;
                $opts[CURLOPT_SSL_VERIFYPEER] = (bool) $server->verify_ssl;
                $opts[CURLOPT_SSL_VERIFYHOST] = $server->verify_ssl ? 2 : 0;
            }

            curl_setopt_array($ch, $opts);
            $this->monitorUpload($ch, $onProgress, $shouldCancel);
            $ok = curl_exec($ch);
            $err = curl_error($ch);
            $code = curl_errno($ch);

            if ($ok === false || $code !== 0) {
                throw new RuntimeException("FTP/FTPS yükleme hatası ({$server->name}): {$err}");
            }
        } finally {
            curl_close($ch);
            fclose($fh);
        }
    }

    private function deleteFtp(StorageServer $server, string $key): void
    {
        $url = $this->buildFtpUrl($server, '');
        $ch = curl_init($url);
        try {
            $opts = [
                CURLOPT_USERPWD => ($server->username ?? '').':'.($server->password ?? ''),
                CURLOPT_QUOTE => ['DELE '.$key],
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT => 20,
                CURLOPT_RETURNTRANSFER => true,
            ];

            if ($server->driver === 'ftps') {
                $opts[CURLOPT_USE_SSL] = CURLUSESSL_ALL;
                $opts[CURLOPT_SSL_VERIFYPEER] = (bool) $server->verify_ssl;
                $opts[CURLOPT_SSL_VERIFYHOST] = $server->verify_ssl ? 2 : 0;
            }

            curl_setopt_array($ch, $opts);
            curl_exec($ch);
        } finally {
            curl_close($ch);
        }
    }

    private function buildFtpUrl(StorageServer $server, string $key): string
    {
        $host = preg_replace('#^(ftps?|https?)://#i', '', trim($server->host));
        $host = rtrim($host, '/');
        $port = $server->port ?: 21;
        $scheme = ($server->driver === 'ftps' && $port === 990) ? 'ftps' : 'ftp';

        if (! str_contains($host, ':')) {
            $host = "{$host}:{$port}";
        }

        return "{$scheme}://{$host}/".($key !== '' ? $this->encodePath($key) : '');
    }

    private function uploadWebDav(StorageServer $server, string $localPath, string $key, string $mime, ?Closure $onProgress, ?Closure $shouldCancel = null): void
    {
        $this->ensureWebDavDirs($server, dirname($key));

        $url = $this->buildWebDavUrl($server, $key);
        $size = filesize($localPath);
        $fh = fopen($localPath, 'rb');
        if (! $fh) {
            throw new RuntimeException('Yerel ses dosyası okunmak üzere açılamadı.');
        }

        $ch = curl_init($url);
        try {
            curl_setopt_array($ch, [
                CURLOPT_UPLOAD => true,
                CURLOPT_INFILE => $fh,
                CURLOPT_INFILESIZE => $size,
                CURLOPT_HTTPHEADER => ["Content-Type: {$mime}"],
                CURLOPT_USERPWD => ($server->username ?? '').':'.($server->password ?? ''),
                CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
                CURLOPT_SSL_VERIFYPEER => (bool) $server->verify_ssl,
                CURLOPT_SSL_VERIFYHOST => $server->verify_ssl ? 2 : 0,
                CURLOPT_CONNECTTIMEOUT => 15,
                CURLOPT_TIMEOUT => 0,
                CURLOPT_RETURNTRANSFER => true,
            ]);
            $this->monitorUpload($ch, $onProgress, $shouldCancel);

            $body = curl_exec($ch);
            $err = curl_error($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

            if ($body === false || $err !== '') {
                throw new RuntimeException("WebDAV bağlantı hatası ({$server->name}): {$err}");
            }
            if ($status < 200 || $status >= 300) {
                throw new RuntimeException("WebDAV yükleme hatası ({$server->name}): HTTP {$status}");
            }
        } finally {
            curl_close($ch);
            fclose($fh);
        }
    }

    private function ensureWebDavDirs(StorageServer $server, string $dir): void
    {
        $dir = trim(str_replace('\\', '/', $dir), '/.');
        if ($dir === '') {
            return;
        }

        $current = '';
        foreach (explode('/', $dir) as $segment) {
            if ($segment === '') {
                continue;
            }
            $current = $current === '' ? $segment : "{$current}/{$segment}";
            $ch = curl_init($this->buildWebDavUrl($server, $current).'/');
            curl_setopt_array($ch, [
                CURLOPT_CUSTOMREQUEST => 'MKCOL',
                CURLOPT_USERPWD => ($server->username ?? '').':'.($server->password ?? ''),
                CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
                CURLOPT_SSL_VERIFYPEER => (bool) $server->verify_ssl,
                CURLOPT_SSL_VERIFYHOST => $server->verify_ssl ? 2 : 0,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT => 15,
                CURLOPT_RETURNTRANSFER => true,
            ]);
            curl_exec($ch);
            curl_close($ch);
        }
    }

    private function deleteWebDav(StorageServer $server, string $key): void
    {
        $ch = curl_init($this->buildWebDavUrl($server, $key));
        try {
            curl_setopt_array($ch, [
                CURLOPT_CUSTOMREQUEST => 'DELETE',
                CURLOPT_USERPWD => ($server->username ?? '').':'.($server->password ?? ''),
                CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
                CURLOPT_SSL_VERIFYPEER => (bool) $server->verify_ssl,
                CURLOPT_SSL_VERIFYHOST => $server->verify_ssl ? 2 : 0,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT => 20,
                CURLOPT_RETURNTRANSFER => true,
            ]);
            curl_exec($ch);
        } finally {
            curl_close($ch);
        }
    }

    private function buildWebDavUrl(StorageServer $server, string $key): string
    {
        [$scheme, $hostPort, $prefix] = $this->parseEndpoint($server->host, $server->port, 'https');
        $base = "{$scheme}://{$hostPort}".($prefix !== '' ? "/{$prefix}" : '');

        return rtrim($base, '/').'/'.$this->encodePath($key);
    }

    private function uploadS3(StorageServer $server, string $localPath, string $key, string $mime, ?Closure $onProgress, ?Closure $shouldCancel = null): void
    {
        if (empty($server->bucket)) {
            throw new RuntimeException("S3/RustFS sunucusu '{$server->name}' için bucket adı tanımlı değil.");
        }

        $size = filesize($localPath);
        if ($size === false) {
            throw new RuntimeException('Yüklenecek dosyanın boyutu okunamadı.');
        }
        if ($size >= 4 * 1024 ** 3) {
            $this->uploadS3Parts($server, $localPath, $key, $mime, $size, $onProgress, $shouldCancel);

            return;
        }

        $target = $this->buildS3Target($server, $key);
        $headers = $this->signS3Request($server, 'PUT', $target['host'], $target['canonical_uri'], [
            'content-type' => $mime,
        ]);
        $fh = fopen($localPath, 'rb');
        if (! $fh) {
            throw new RuntimeException('Yerel ses dosyası okunmak üzere açılamadı.');
        }

        $ch = curl_init($target['url']);
        try {
            curl_setopt_array($ch, [
                CURLOPT_UPLOAD => true,
                CURLOPT_INFILE => $fh,
                CURLOPT_INFILESIZE => $size,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_SSL_VERIFYPEER => (bool) $server->verify_ssl,
                CURLOPT_SSL_VERIFYHOST => $server->verify_ssl ? 2 : 0,
                CURLOPT_CONNECTTIMEOUT => 15,
                CURLOPT_TIMEOUT => 0,
                CURLOPT_RETURNTRANSFER => true,
            ]);
            $this->monitorUpload($ch, $onProgress, $shouldCancel);

            $body = curl_exec($ch);
            $err = curl_error($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

            if ($body === false || $err !== '') {
                throw new RuntimeException("S3/RustFS bağlantı hatası ({$server->name}): {$err}");
            }
            if ($status < 200 || $status >= 300) {
                $detail = trim(strip_tags(substr((string) $body, 0, 240)));
                throw new RuntimeException("S3/RustFS yükleme hatası ({$server->name}): HTTP {$status}".($detail ? " — {$detail}" : ''));
            }
        } finally {
            curl_close($ch);
            fclose($fh);
        }
    }

    private function uploadS3Parts(StorageServer $server, string $localPath, string $key, string $mime, int $size, ?Closure $onProgress, ?Closure $shouldCancel = null): void
    {
        $stream = fopen($localPath, 'rb');
        if (! $stream) {
            throw new RuntimeException('Parçalı yükleme için yerel dosya açılamadı.');
        }

        $uploadId = null;
        try {
            $start = $this->storageXml($this->multipartRequest($server, $key, 'POST', ['uploads' => ''],
                [CURLOPT_POSTFIELDS => ''], ['content-type' => $mime]));
            $uploadId = (string) $start->UploadId;
            if ($uploadId === '') {
                throw new RuntimeException('Depolama sunucusu parçalı yükleme kimliği döndürmedi.');
            }

            $parts = '';
            $partSize = max(32 * 1024 ** 2, (int) ceil($size / 10000));
            for ($position = 0, $number = 1; $position < $size; $position += $partSize, $number++) {
                if ($shouldCancel && $shouldCancel()) {
                    throw new RuntimeException('Yükleme iptal edildi.');
                }
                $length = min($partSize, $size - $position);
                $remaining = $length;
                $etag = '';
                $options = [
                    CURLOPT_UPLOAD => true,
                    CURLOPT_INFILE => $stream,
                    CURLOPT_INFILESIZE => $length,
                    CURLOPT_TIMEOUT => 300,
                    CURLOPT_READFUNCTION => function (CurlHandle $handle, mixed $file, int $maxBytes) use ($stream, &$remaining): string {
                        $chunk = $remaining > 0 ? fread($stream, min($maxBytes, $remaining)) : '';
                        if ($chunk === false) {
                            return '';
                        }
                        $remaining -= strlen($chunk);

                        return $chunk;
                    },
                    CURLOPT_HEADERFUNCTION => function (CurlHandle $handle, string $header) use (&$etag): int {
                        if (str_starts_with(strtolower($header), 'etag:')) {
                            $etag = trim(substr($header, 5));
                        }

                        return strlen($header);
                    },
                ];
                if ($onProgress || $shouldCancel) {
                    $options[CURLOPT_NOPROGRESS] = false;
                    $options[CURLOPT_XFERINFOFUNCTION] = function (CurlHandle $handle, float $downloadTotal, float $downloaded, float $uploadTotal, float $uploaded) use ($onProgress, $shouldCancel, $position, $size): int {
                        if ($shouldCancel && $shouldCancel()) {
                            return 1;
                        }

                        if ($onProgress) {
                            $onProgress(min(1, ($position + $uploaded) / $size));
                        }

                        return 0;
                    };
                }
                $this->multipartRequest($server, $key, 'PUT', ['partNumber' => $number, 'uploadId' => $uploadId], $options);
                if ($etag === '' || $remaining !== 0) {
                    throw new RuntimeException('Parçalı yüklemenin bir bölümü doğrulanamadı.');
                }
                $parts .= '<Part><PartNumber>'.$number.'</PartNumber><ETag>'
                    .htmlspecialchars($etag, ENT_QUOTES | ENT_XML1, 'UTF-8').'</ETag></Part>';
            }

            $response = $this->storageXml($this->multipartRequest($server, $key, 'POST', ['uploadId' => $uploadId], [
                CURLOPT_POSTFIELDS => '<CompleteMultipartUpload>'.$parts.'</CompleteMultipartUpload>',
                CURLOPT_TIMEOUT => 300,
            ], ['content-type' => 'application/xml']));
            if ($response->getName() !== 'CompleteMultipartUploadResult') {
                throw new RuntimeException('Depolama sunucusu parçalı yüklemeyi tamamlayamadı.');
            }
        } catch (\Throwable $error) {
            if ($uploadId) {
                try {
                    $this->multipartRequest($server, $key, 'DELETE', ['uploadId' => $uploadId]);
                } catch (RuntimeException $cleanupError) {
                    report($cleanupError);
                }
            }

            throw $error;
        } finally {
            fclose($stream);
        }
    }

    private function multipartRequest(StorageServer $server, string $key, string $method, array $parameters, array $options = [], array $headers = []): string
    {
        ksort($parameters);
        $query = http_build_query($parameters, '', '&', PHP_QUERY_RFC3986);
        $target = $this->buildS3Target($server, $key);

        return $this->transferRequest($server, $target['url'].'?'.$query, $options + [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $this->signS3Request($server, $method, $target['host'], $target['canonical_uri'], $headers, $query),
        ]);
    }

    private function deleteS3(StorageServer $server, string $key): void
    {
        if (empty($server->bucket)) {
            return;
        }

        $target = $this->buildS3Target($server, $key);
        $headers = $this->signS3Request($server, 'DELETE', $target['host'], $target['canonical_uri']);

        $ch = curl_init($target['url']);
        try {
            curl_setopt_array($ch, [
                CURLOPT_CUSTOMREQUEST => 'DELETE',
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_SSL_VERIFYPEER => (bool) $server->verify_ssl,
                CURLOPT_SSL_VERIFYHOST => $server->verify_ssl ? 2 : 0,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT => 20,
                CURLOPT_RETURNTRANSFER => true,
            ]);
            curl_exec($ch);
        } finally {
            curl_close($ch);
        }
    }

    /**
     * Applies a bucket-level S3 CORS policy (PutBucketCors) for direct browser uploads and downloads.
     *
     * @param  list<string>  $allowedOrigins
     * @return array{ok: bool, message: string, origins: list<string>}
     */
    public function configureS3Cors(StorageServer $server, array $allowedOrigins = []): array
    {
        if ($server->driver !== 's3' || empty($server->bucket)) {
            throw new RuntimeException('CORS yapılandırması yalnızca bucket tanımlı S3 / RustFS sunucuları için desteklenir.');
        }

        $origins = array_values(array_unique(array_filter(array_map('trim', $allowedOrigins))));
        if (empty($origins)) {
            $origins = ['*'];
        }

        $originXml = implode('', array_map(
            fn (string $o) => '<AllowedOrigin>'.htmlspecialchars($o, ENT_XML1 | ENT_QUOTES, 'UTF-8').'</AllowedOrigin>',
            $origins
        ));

        $xml = '<?xml version="1.0" encoding="UTF-8"?>'
            .'<CORSConfiguration xmlns="http://s3.amazonaws.com/doc/2006-03-01/">'
            .'<CORSRule>'
            .$originXml
            .'<AllowedMethod>GET</AllowedMethod>'
            .'<AllowedMethod>HEAD</AllowedMethod>'
            .'<AllowedMethod>PUT</AllowedMethod>'
            .'<AllowedMethod>POST</AllowedMethod>'
            .'<AllowedHeader>*</AllowedHeader>'
            .'<ExposeHeader>ETag</ExposeHeader>'
            .'<ExposeHeader>Content-Length</ExposeHeader>'
            .'<ExposeHeader>Content-Range</ExposeHeader>'
            .'<ExposeHeader>Accept-Ranges</ExposeHeader>'
            .'<MaxAgeSeconds>3600</MaxAgeSeconds>'
            .'</CORSRule>'
            .'</CORSConfiguration>';

        $target = $this->buildS3Target($server, '');
        $canonicalQuery = 'cors=';
        $contentMd5 = base64_encode(md5($xml, true));
        $payloadHash = hash('sha256', $xml);

        $headers = $this->signS3Request(
            $server,
            'PUT',
            $target['host'],
            $target['canonical_uri'],
            [
                'content-md5' => $contentMd5,
                'content-type' => 'application/xml',
            ],
            $canonicalQuery,
            $payloadHash
        );

        $ch = curl_init("{$target['url']}?cors");
        try {
            curl_setopt_array($ch, [
                CURLOPT_CUSTOMREQUEST => 'PUT',
                CURLOPT_POSTFIELDS => $xml,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_SSL_VERIFYPEER => (bool) $server->verify_ssl,
                CURLOPT_SSL_VERIFYHOST => $server->verify_ssl ? 2 : 0,
                CURLOPT_CONNECTTIMEOUT => 15,
                CURLOPT_TIMEOUT => 30,
                CURLOPT_RETURNTRANSFER => true,
            ]);

            $body = curl_exec($ch);
            $err = curl_error($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

            if ($body === false || $err !== '') {
                throw new RuntimeException("S3/RustFS CORS bağlantı hatası ({$server->name}): {$err}");
            }
            if ($status < 200 || $status >= 300) {
                $detail = trim(strip_tags(substr((string) $body, 0, 240)));
                throw new RuntimeException("S3/RustFS CORS hatası ({$server->name}): HTTP {$status}".($detail ? " — {$detail}" : ''));
            }
        } finally {
            curl_close($ch);
        }

        return [
            'ok' => true,
            'message' => "'{$server->name}' ({$server->bucket}) için CORS yapılandırması uygulandı.",
            'origins' => $origins,
        ];
    }

    /**
     * @return array{url: string, host: string, canonical_uri: string}
     */
    private function buildS3Target(StorageServer $server, string $key): array
    {
        [$scheme, $hostPort] = $this->parseEndpoint($server->host, $server->port, 'https');
        $encodedKey = $this->encodePath($key);
        $bucket = trim($server->bucket, '/');

        if ($server->use_path_style) {
            $canonicalUri = "/{$bucket}/{$encodedKey}";
            $hostHeader = $hostPort;
        } else {
            $canonicalUri = "/{$encodedKey}";
            $hostHeader = "{$bucket}.{$hostPort}";
        }

        return [
            'url' => "{$scheme}://{$hostHeader}{$canonicalUri}",
            'host' => $hostHeader,
            'canonical_uri' => $canonicalUri,
        ];
    }

    /**
     * AWS Signature Version 4 headers using UNSIGNED-PAYLOAD for zero-memory streaming uploads.
     * Compatible with AWS S3, RustFS, MinIO, Cloudflare R2, Wasabi, etc.
     *
     * @return list<string>
     */
    private function signS3Request(
        StorageServer $server,
        string $method,
        string $host,
        string $canonicalUri,
        array $extraHeaders = [],
        string $canonicalQuery = '',
        string $payloadHash = 'UNSIGNED-PAYLOAD'
    ): array {
        $accessKey = (string) ($server->username ?? '');
        $secretKey = (string) ($server->password ?? '');
        $region = trim((string) ($server->region ?: 'us-east-1'));
        $service = 's3';

        $amzDate = gmdate('Ymd\THis\Z');
        $dateStamp = gmdate('Ymd');

        $headers = array_merge($extraHeaders, [
            'host' => $host,
            'x-amz-content-sha256' => $payloadHash,
            'x-amz-date' => $amzDate,
        ]);
        ksort($headers);

        $canonicalHeaders = '';
        foreach ($headers as $k => $v) {
            $canonicalHeaders .= strtolower($k).':'.trim((string) $v)."\n";
        }
        $signedHeaders = implode(';', array_map('strtolower', array_keys($headers)));

        $canonicalRequest = implode("\n", [
            $method,
            $canonicalUri,
            $canonicalQuery,
            $canonicalHeaders,
            $signedHeaders,
            $payloadHash,
        ]);

        $credentialScope = "{$dateStamp}/{$region}/{$service}/aws4_request";
        $stringToSign = implode("\n", [
            'AWS4-HMAC-SHA256',
            $amzDate,
            $credentialScope,
            hash('sha256', $canonicalRequest),
        ]);

        $kDate = hash_hmac('sha256', $dateStamp, 'AWS4'.$secretKey, true);
        $kRegion = hash_hmac('sha256', $region, $kDate, true);
        $kService = hash_hmac('sha256', $service, $kRegion, true);
        $kSigning = hash_hmac('sha256', 'aws4_request', $kService, true);
        $signature = hash_hmac('sha256', $stringToSign, $kSigning);

        $auth = "AWS4-HMAC-SHA256 Credential={$accessKey}/{$credentialScope}, SignedHeaders={$signedHeaders}, Signature={$signature}";

        $curlHeaders = ["Authorization: {$auth}"];
        foreach ($headers as $k => $v) {
            if ($k === 'host') {
                continue;
            }
            $curlHeaders[] = "{$k}: {$v}";
        }

        return $curlHeaders;
    }

    /**
     * @return array{0: string, 1: string, 2: string}
     */
    private function parseEndpoint(string $rawHost, ?int $port, string $defaultScheme): array
    {
        $raw = trim($rawHost);
        if (! preg_match('#^https?://#i', $raw)) {
            $raw = "{$defaultScheme}://{$raw}";
        }

        $parts = parse_url($raw);
        $scheme = strtolower($parts['scheme'] ?? $defaultScheme);
        $host = $parts['host'] ?? '';
        $parsedPort = $parts['port'] ?? $port;
        $path = trim($parts['path'] ?? '', '/');

        $isDefaultPort = ($scheme === 'https' && $parsedPort === 443) || ($scheme === 'http' && $parsedPort === 80);
        $hostPort = ($parsedPort && ! $isDefaultPort) ? "{$host}:{$parsedPort}" : $host;

        return [$scheme, $hostPort, $path];
    }

    private function normalizeKey(?string $basePath, string $remoteKey): string
    {
        $base = trim(str_replace('\\', '/', (string) $basePath), '/');
        $key = ltrim(str_replace('\\', '/', $remoteKey), '/');

        return $base !== '' ? "{$base}/{$key}" : $key;
    }

    private function encodePath(string $path): string
    {
        return implode('/', array_map('rawurlencode', explode('/', ltrim($path, '/'))));
    }
}
