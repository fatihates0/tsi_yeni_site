<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Symfony\Component\Process\Process;
use ZipArchive;

class SystemDiagnosticsService
{
    public function __construct(private readonly AudioProbeService $probe = new AudioProbeService) {}

    public function status(): array
    {
        $binDir = storage_path('app/bin');
        $ffprobePath = $this->probe->resolveFfprobe();
        $ffmpegPath = $this->resolveBinary('ffmpeg');
        $subtitleEditPath = $this->resolveSubtitleEdit();

        $ffprobeSource = $this->detectSource($ffprobePath);
        $ffmpegSource = $this->detectSource($ffmpegPath);
        $subtitleEditSource = $this->detectSource($subtitleEditPath);

        $extensions = ['curl', 'openssl', 'pdo_mysql', 'mbstring', 'fileinfo', 'json', 'zip'];
        $extStatus = [];
        foreach ($extensions as $ext) {
            $extStatus[] = [
                'name' => $ext,
                'ok' => extension_loaded($ext),
            ];
        }

        $procOpenOk = function_exists('proc_open');
        $popenOk = function_exists('popen');
        $phpOk = version_compare(PHP_VERSION, '8.3.0', '>=');
        $storageWritable = is_writable(storage_path('app')) && (! is_dir($binDir) || is_writable($binDir));

        $checks = [
            ['key' => 'php', 'label' => 'PHP Sürümü (8.3+)', 'value' => PHP_VERSION, 'ok' => $phpOk, 'critical' => true],
            ['key' => 'ffprobe', 'label' => 'ffprobe (Ses & Video Analizi)', 'value' => $ffprobePath ?: 'Yüklü değil', 'ok' => $ffprobePath !== null, 'critical' => true],
            ['key' => 'ffmpeg', 'label' => 'ffmpeg (Dönüştürücü)', 'value' => $ffmpegPath ?: 'Yüklü değil', 'ok' => $ffmpegPath !== null, 'critical' => false],
            ['key' => 'subtitle_edit', 'label' => 'Subtitle Edit CLI / seconv (Altyazı SUP/OCR)', 'value' => $subtitleEditPath ?: 'Yüklü değil', 'ok' => $subtitleEditPath !== null, 'critical' => false],
            ['key' => 'proc_open', 'label' => 'proc_open() Fonksiyonu', 'value' => $procOpenOk ? 'Aktif' : 'Kapalı', 'ok' => $procOpenOk, 'critical' => false],
            ['key' => 'popen', 'label' => 'popen() Fonksiyonu (Tam Tarama)', 'value' => $popenOk ? 'Aktif' : 'Kapalı', 'ok' => $popenOk, 'critical' => false],
            ['key' => 'storage', 'label' => 'storage/app Yazma İzni', 'value' => $storageWritable ? 'Yazılabilir' : 'Yazılamıyor', 'ok' => $storageWritable, 'critical' => true],
            ['key' => 'pure_php', 'label' => 'Saf PHP Ayrıştırıcı (AC3/E-AC3/DTS/TrueHD)', 'value' => 'Hazır (ffprobe olmadan da çalışır)', 'ok' => true, 'critical' => false],
            ['key' => 'upload_max', 'label' => 'upload_max_filesize / post_max_size', 'value' => ini_get('upload_max_filesize').' / '.ini_get('post_max_size'), 'ok' => true, 'critical' => false],
        ];

        $hasCriticalIssue = collect($checks)->contains(fn ($c) => $c['critical'] && ! $c['ok'])
            || collect($extStatus)->contains(fn ($e) => ! $e['ok']);

        $arch = php_uname('m');
        $pendingJobs = Schema::hasTable('jobs') ? DB::table('jobs')->count() : 0;
        $failedJobs = Schema::hasTable('failed_jobs') ? DB::table('failed_jobs')->count() : 0;
        $workerMode = (string) config('queue.worker_mode', 'cron');

        return [
            'healthy' => ! $hasCriticalIssue,
            'os' => PHP_OS_FAMILY,
            'arch' => $arch,
            'bin_dir' => $binDir,
            'can_auto_install' => $storageWritable && extension_loaded('curl') && in_array(PHP_OS_FAMILY, ['Linux', 'Windows'], true),
            'queue' => [
                'connection' => (string) config('queue.default'),
                'worker_mode' => $workerMode,
                'pending_jobs' => $pendingJobs,
                'failed_jobs' => $failedJobs,
            ],
            'ffprobe' => [
                'installed' => $ffprobePath !== null,
                'path' => $ffprobePath,
                'source' => $ffprobeSource,
                'version' => $ffprobePath ? $this->readVersion($ffprobePath) : null,
            ],
            'ffmpeg' => [
                'installed' => $ffmpegPath !== null,
                'path' => $ffmpegPath,
                'source' => $ffmpegSource,
                'version' => $ffmpegPath ? $this->readVersion($ffmpegPath) : null,
            ],
            'subtitle_edit' => [
                'installed' => $subtitleEditPath !== null,
                'path' => $subtitleEditPath,
                'source' => $subtitleEditSource,
                'version' => $subtitleEditPath ? $this->readVersion($subtitleEditPath, '--version') : null,
            ],
            'extensions' => $extStatus,
            'checks' => $checks,
        ];
    }

    /**
     * Downloads static ffprobe + ffmpeg binaries directly into storage/app/bin/ (no sudo/root required).
     *
     * @return array{message: string, status: array}
     */
    public function installMediaBinaries(): array
    {
        @set_time_limit(0);

        if (! extension_loaded('curl')) {
            throw new RuntimeException('Otomatik kurulum için PHP curl eklentisi etkin olmalıdır.');
        }

        $binDir = storage_path('app/bin');
        if (! is_dir($binDir) && ! mkdir($binDir, 0755, true) && ! is_dir($binDir)) {
            throw new RuntimeException("'{$binDir}' klasörü oluşturulamadı. Yazma iznini kontrol edin.");
        }

        if (PHP_OS_FAMILY === 'Linux') {
            $this->installLinuxStatic($binDir);
        } elseif (PHP_OS_FAMILY === 'Windows') {
            $this->installWindowsStatic($binDir);
        } else {
            throw new RuntimeException('Otomatik ikili kurulumu yalnızca Linux ve Windows için destekleniyor.');
        }

        $status = $this->status();
        if (! $status['ffprobe']['installed']) {
            throw new RuntimeException('Kurulum tamamlandı ancak ffprobe çalıştırılamadı. Sunucuda çalıştırma iznini (chmod / exec) kontrol edin.');
        }

        return [
            'message' => 'ffprobe ve ffmpeg başarıyla projeye (storage/app/bin/) kuruldu.',
            'status' => $status,
        ];
    }

    /**
     * Downloads headless Subtitle Edit CLI (seconv) into storage/app/bin/subtitleedit/.
     *
     * @return array{message: string, status: array}
     */
    public function installSubtitleBinaries(): array
    {
        @set_time_limit(0);

        if (! extension_loaded('curl')) {
            throw new RuntimeException('Otomatik kurulum için PHP curl eklentisi etkin olmalıdır.');
        }

        $targetDir = storage_path('app/bin/subtitleedit');
        if (! is_dir($targetDir) && ! mkdir($targetDir, 0755, true) && ! is_dir($targetDir)) {
            throw new RuntimeException("'{$targetDir}' klasörü oluşturulamadı. Yazma iznini kontrol edin.");
        }

        $assetUrl = $this->resolveSubtitleEditAssetUrl();

        if (PHP_OS_FAMILY === 'Windows') {
            if (! class_exists(ZipArchive::class)) {
                throw new RuntimeException('Windows otomatik kurulumu için PHP zip eklentisi gereklidir.');
            }

            $tmpZip = tempnam(sys_get_temp_dir(), 'tsi_seconv_').'.zip';
            try {
                $this->downloadFile($assetUrl, $tmpZip);
                $zip = new ZipArchive;
                if ($zip->open($tmpZip) !== true) {
                    throw new RuntimeException('İndirilen seconv zip arşivi açılamadı.');
                }
                File::cleanDirectory($targetDir);
                $zip->extractTo($targetDir);
                $zip->close();
            } finally {
                @unlink($tmpZip);
            }
        } elseif (PHP_OS_FAMILY === 'Linux') {
            if (! function_exists('proc_open')) {
                throw new RuntimeException('Arşivi açmak için proc_open() gerekli. SSH üzerinden "php artisan system:install-subtitle-tools" çalıştırabilirsiniz.');
            }

            $tmpArchive = tempnam(sys_get_temp_dir(), 'tsi_seconv_').'.tar.gz';
            try {
                $this->downloadFile($assetUrl, $tmpArchive);
                File::cleanDirectory($targetDir);
                $proc = new Process(['tar', '-xzf', $tmpArchive, '-C', $targetDir]);
                $proc->setTimeout(180);
                $proc->run();

                if (! $proc->isSuccessful()) {
                    throw new RuntimeException('seconv arşivi açılamadı: '.trim($proc->getErrorOutput() ?: $proc->getOutput()));
                }

                $bin = $targetDir.'/seconv';
                if (is_file($bin)) {
                    @chmod($bin, 0755);
                }
            } finally {
                @unlink($tmpArchive);
            }
        } else {
            throw new RuntimeException('Otomatik ikili kurulumu yalnızca Linux ve Windows için destekleniyor.');
        }

        $status = $this->status();
        if (! $status['subtitle_edit']['installed']) {
            throw new RuntimeException('Kurulum tamamlandı ancak seconv / Subtitle Edit CLI çalıştırılamadı.');
        }

        return [
            'message' => 'Subtitle Edit CLI (seconv) başarıyla projeye (storage/app/bin/subtitleedit/) kuruldu.',
            'status' => $status,
        ];
    }

    private function resolveSubtitleEditAssetUrl(): string
    {
        $ch = curl_init('https://api.github.com/repos/SubtitleEdit/subtitleedit/releases/latest');
        try {
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_CONNECTTIMEOUT => 15,
                CURLOPT_TIMEOUT => 30,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_USERAGENT => 'TSI-System-Installer/1.0',
            ]);
            $body = curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            if ($body === false || $code < 200 || $code >= 300) {
                throw new RuntimeException("Subtitle Edit sürüm bilgisi GitHub üzerinden alınamadı (HTTP {$code}).");
            }
        } finally {
            curl_close($ch);
        }

        $release = json_decode((string) $body, true);
        $assets = is_array($release['assets'] ?? null) ? $release['assets'] : [];

        $arch = strtolower(php_uname('m'));
        $isArm = str_contains($arch, 'aarch64') || str_contains($arch, 'arm64');

        $preferredPatterns = PHP_OS_FAMILY === 'Windows'
            ? ['/^SeConv-Windows-x64\.zip$/i', '/^SeConv-Windows.*\.zip$/i']
            : ($isArm
                ? ['/^SeConv-Linux-ARM64\.tar\.gz$/i', '/^SeConv-Linux.*arm.*\.tar\.gz$/i']
                : ['/^SeConv-Linux-x64\.tar\.gz$/i', '/^SeConv-Linux.*64.*\.tar\.gz$/i']);

        foreach ($preferredPatterns as $pattern) {
            foreach ($assets as $asset) {
                $name = (string) ($asset['name'] ?? '');
                $url = (string) ($asset['browser_download_url'] ?? '');
                if ($name !== '' && $url !== '' && preg_match($pattern, $name)) {
                    return $url;
                }
            }
        }

        throw new RuntimeException('Bu işletim sistemi/mimari için uygun SeConv CLI paketi bulunamadı.');
    }

    public function resolveSubtitleEdit(): ?string
    {
        $ext = PHP_OS_FAMILY === 'Windows' ? '.exe' : '';
        $candidates = [
            storage_path("app/bin/subtitleedit/seconv{$ext}"),
            storage_path("app/bin/seconv{$ext}"),
            storage_path("app/bin/subtitleedit/SubtitleEdit{$ext}"),
            storage_path("app/bin/SubtitleEdit{$ext}"),
        ];

        foreach ($candidates as $path) {
            if (is_file($path) && (PHP_OS_FAMILY === 'Windows' || is_executable($path))) {
                return $path;
            }
        }

        return $this->resolveBinary('seconv') ?? $this->resolveBinary('subtitleedit');
    }

    private function installLinuxStatic(string $binDir): void
    {
        $arch = strtolower(php_uname('m'));
        $isArm = str_contains($arch, 'aarch64') || str_contains($arch, 'arm64');
        $url = $isArm
            ? 'https://johnvansickle.com/ffmpeg/releases/ffmpeg-release-arm64-static.tar.xz'
            : 'https://johnvansickle.com/ffmpeg/releases/ffmpeg-release-amd64-static.tar.xz';

        $tmpArchive = tempnam(sys_get_temp_dir(), 'tsi_ffmpeg_').'.tar.xz';
        $tmpExtract = sys_get_temp_dir().'/tsi_ffmpeg_ext_'.uniqid();

        try {
            $this->downloadFile($url, $tmpArchive);
            if (! mkdir($tmpExtract, 0755, true) && ! is_dir($tmpExtract)) {
                throw new RuntimeException('Geçici açma dizini oluşturulamadı.');
            }

            if (! function_exists('proc_open')) {
                throw new RuntimeException('Arşivi açmak için proc_open() gerekli. SSH üzerinden "php artisan system:install-ffprobe" çalıştırabilirsiniz.');
            }

            $proc = new Process(['tar', '-xf', $tmpArchive, '-C', $tmpExtract, '--strip-components=1']);
            $proc->setTimeout(180);
            $proc->run();

            if (! $proc->isSuccessful()) {
                throw new RuntimeException('tar.xz arşivi açılamadı: '.trim($proc->getErrorOutput() ?: $proc->getOutput()));
            }

            foreach (['ffprobe', 'ffmpeg'] as $bin) {
                $src = "{$tmpExtract}/{$bin}";
                $dst = "{$binDir}/{$bin}";
                if (is_file($src)) {
                    copy($src, $dst);
                    @chmod($dst, 0755);
                }
            }
        } finally {
            @unlink($tmpArchive);
            if (is_dir($tmpExtract)) {
                File::deleteDirectory($tmpExtract);
            }
        }
    }

    private function installWindowsStatic(string $binDir): void
    {
        if (! class_exists(ZipArchive::class)) {
            throw new RuntimeException('Windows otomatik kurulumu için PHP zip eklentisi gereklidir.');
        }

        $url = 'https://www.gyan.dev/ffmpeg/builds/ffmpeg-release-essentials.zip';
        $tmpZip = tempnam(sys_get_temp_dir(), 'tsi_ffmpeg_').'.zip';

        try {
            $this->downloadFile($url, $tmpZip);

            $zip = new ZipArchive;
            if ($zip->open($tmpZip) !== true) {
                throw new RuntimeException('İndirilen zip arşivi açılamadı.');
            }

            for ($i = 0; $i < $zip->numFiles; $i++) {
                $entry = $zip->getNameIndex($i);
                $base = basename($entry);
                if (in_array(strtolower($base), ['ffprobe.exe', 'ffmpeg.exe'], true)) {
                    $stream = $zip->getStream($entry);
                    if ($stream) {
                        file_put_contents("{$binDir}/{$base}", stream_get_contents($stream));
                        fclose($stream);
                    }
                }
            }

            $zip->close();
        } finally {
            @unlink($tmpZip);
        }
    }

    private function downloadFile(string $url, string $destPath): void
    {
        $fh = fopen($destPath, 'wb');
        if (! $fh) {
            throw new RuntimeException('İndirme hedef dosyası açılamadı.');
        }

        $ch = curl_init($url);
        try {
            curl_setopt_array($ch, [
                CURLOPT_FILE => $fh,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS => 5,
                CURLOPT_CONNECTTIMEOUT => 20,
                CURLOPT_TIMEOUT => 300,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_USERAGENT => 'TSI-System-Installer/1.0',
            ]);

            $ok = curl_exec($ch);
            $err = curl_error($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

            if ($ok === false || $err !== '') {
                throw new RuntimeException("İndirme hatası: {$err}");
            }
            if ($code < 200 || $code >= 300) {
                throw new RuntimeException("İndirme başarısız (HTTP {$code}).");
            }
        } finally {
            curl_close($ch);
            fclose($fh);
        }
    }

    private function resolveBinary(string $name): ?string
    {
        $binName = PHP_OS_FAMILY === 'Windows' ? "{$name}.exe" : $name;
        $localBin = storage_path('app/bin/'.$binName);
        if (is_file($localBin) && (PHP_OS_FAMILY === 'Windows' || is_executable($localBin))) {
            return $localBin;
        }

        if (! function_exists('proc_open')) {
            return null;
        }

        $check = PHP_OS_FAMILY === 'Windows' ? ['where', $name] : ['which', $name];
        try {
            $proc = new Process($check);
            $proc->setTimeout(5);
            $proc->run();
            if ($proc->isSuccessful()) {
                $path = trim(strtok($proc->getOutput(), "\r\n"));
                if ($path !== '' && is_file($path)) {
                    return $path;
                }
            }
        } catch (\Throwable) {
            return null;
        }

        return null;
    }

    private function detectSource(?string $path): string
    {
        if ($path === null) {
            return 'missing';
        }

        $normPath = str_replace('\\', '/', $path);
        $normLocal = str_replace('\\', '/', storage_path('app/bin'));

        return str_starts_with($normPath, $normLocal) ? 'local' : 'system';
    }

    private function readVersion(string $binaryPath, string $flag = '-version'): ?string
    {
        if (! function_exists('proc_open')) {
            return null;
        }

        try {
            $proc = new Process([$binaryPath, $flag]);
            $proc->setTimeout(5);
            $proc->run();
            if ($proc->isSuccessful()) {
                return trim(strtok($proc->getOutput(), "\r\n")) ?: null;
            }
        } catch (\Throwable) {
            return null;
        }

        return null;
    }
}
