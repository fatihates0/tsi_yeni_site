<?php

declare(strict_types=1);

$remoteAddr = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
if (! in_array($remoteAddr, ['127.0.0.1', '::1'], true)) {
    http_response_code(403);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => 'Bu araç yalnızca localhost (127.0.0.1) üzerinden çalıştırılabilir.'], JSON_UNESCAPED_UNICODE);
    exit;
}

ini_set('session.use_strict_mode', '1');
session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/',
    'httponly' => true,
    'samesite' => 'Lax',
]);
session_start();

if (! isset($_SESSION['csrf_token']) || ! is_string($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

require_once __DIR__.'/../src/XenForoClient.php';
require_once __DIR__.'/../src/XenForoDatabase.php';
require_once __DIR__.'/../src/TargetDatabase.php';
require_once __DIR__.'/../src/MigrationPlanner.php';

$action = (string) ($_GET['action'] ?? '');
$method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');

function jsonResponse(array $payload, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/**
 * @return array<string, mixed>
 */
function readJsonBody(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        return [];
    }

    $decoded = json_decode($raw, true);
    if (! is_array($decoded)) {
        throw new InvalidArgumentException('Geçersiz JSON isteği.');
    }

    return $decoded;
}

function requirePostAndCsrf(): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        jsonResponse(['error' => 'Bu işlem için POST metodu gereklidir.'], 405);
    }

    $headerToken = (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    $sessionToken = (string) ($_SESSION['csrf_token'] ?? '');

    if ($headerToken === '' || $sessionToken === '' || ! hash_equals($sessionToken, $headerToken)) {
        jsonResponse(['error' => 'Güvenlik doğrulaması (CSRF) başarısız. Sayfayı yenileyip tekrar deneyin.'], 419);
    }
}

/**
 * @param  array<string, mixed>  $raw
 * @return array<string, mixed>
 */
function normalizeSlimXfUser(array $raw): array
{
    $secondary = [];
    if (isset($raw['secondary_group_ids']) && is_array($raw['secondary_group_ids'])) {
        foreach ($raw['secondary_group_ids'] as $gid) {
            $gidInt = (int) $gid;
            if ($gidInt > 0) {
                $secondary[] = $gidInt;
            }
        }
    }

    $avatarUrl = '';
    if (isset($raw['avatar_urls']) && is_array($raw['avatar_urls'])) {
        $avatarUrl = (string) ($raw['avatar_urls']['m'] ?? $raw['avatar_urls']['l'] ?? $raw['avatar_urls']['s'] ?? '');
    }

    return [
        'user_id' => (int) ($raw['user_id'] ?? 0),
        'username' => (string) ($raw['username'] ?? ''),
        'email' => (string) ($raw['email'] ?? ''),
        'user_state' => (string) ($raw['user_state'] ?? ''),
        'is_banned' => ! empty($raw['is_banned']),
        'user_group_id' => (int) ($raw['user_group_id'] ?? 0),
        'secondary_group_ids' => array_values(array_unique($secondary)),
        'register_date' => (int) ($raw['register_date'] ?? 0),
        'avatar_url' => $avatarUrl,
    ];
}

try {
    if ($action === 'bootstrap' && $method === 'GET') {
        $config = $_SESSION['config'] ?? null;
        if (
            is_array($config)
            && is_array($config['db'] ?? null)
            && isset($_SESSION['vip_plans'][0])
            && is_array($_SESSION['vip_plans'][0])
            && ! array_key_exists('cycles', $_SESSION['vip_plans'][0])
        ) {
            try {
                $_SESSION['vip_plans'] = TargetDatabase::fromConfig($config['db'])->getVipPlans();
            } catch (Throwable $ignored) {
                // Keep cached plans if target DB is temporarily unreachable during bootstrap.
            }
        }
        jsonResponse([
            'csrf_token' => $_SESSION['csrf_token'],
            'has_connections' => is_array($config),
            'source_type' => is_array($config) ? (string) ($config['source_type'] ?? 'mysql') : 'mysql',
            'has_xf_upgrades' => ! empty($_SESSION['has_xf_upgrades']),
            'fetched_count' => isset($_SESSION['xf_users']) && is_array($_SESSION['xf_users']) ? count($_SESSION['xf_users']) : 0,
            'vip_plans' => $_SESSION['vip_plans'] ?? [],
            'default_plan_id' => $_SESSION['default_plan_id'] ?? null,
            'discovered_groups' => $_SESSION['discovered_groups'] ?? [],
            'has_preview' => isset($_SESSION['last_preview_hash']),
            'has_report' => isset($_SESSION['last_report']),
        ]);
    }

    if ($action === 'test_connections') {
        requirePostAndCsrf();
        $body = readJsonBody();

        $sourceType = (string) ($body['source_type'] ?? 'mysql');
        if ($sourceType !== 'mysql' && $sourceType !== 'api') {
            throw new InvalidArgumentException('Geçersiz kaynak türü.');
        }

        $dbConfig = is_array($body['db'] ?? null) ? $body['db'] : [];
        $sessionConfig = [
            'source_type' => $sourceType,
            'db' => [
                'host' => (string) ($dbConfig['host'] ?? '127.0.0.1'),
                'port' => (int) ($dbConfig['port'] ?? 3306),
                'database' => (string) ($dbConfig['database'] ?? ''),
                'username' => (string) ($dbConfig['username'] ?? ''),
                'password' => (string) ($dbConfig['password'] ?? ''),
            ],
        ];

        if ($sourceType === 'mysql') {
            $xfDbConfig = is_array($body['xenforo_db'] ?? null) ? $body['xenforo_db'] : [];
            $cleanXfDb = [
                'host' => (string) ($xfDbConfig['host'] ?? '127.0.0.1'),
                'port' => (int) ($xfDbConfig['port'] ?? 3306),
                'database' => (string) ($xfDbConfig['database'] ?? ''),
                'username' => (string) ($xfDbConfig['username'] ?? ''),
                'password' => (string) ($xfDbConfig['password'] ?? ''),
                'prefix' => (string) ($xfDbConfig['prefix'] ?? 'xf_'),
            ];

            $xfDb = XenForoDatabase::fromConfig($cleanXfDb);
            $xfResult = $xfDb->testConnection();
            $sessionConfig['xenforo_db'] = $cleanXfDb;
            $_SESSION['api_group_names'] = [];
            $_SESSION['has_xf_upgrades'] = ! empty($xfResult['has_upgrade_table']);
        } else {
            $xfConfig = is_array($body['xenforo'] ?? null) ? $body['xenforo'] : [];
            $xfBaseUrl = (string) ($xfConfig['base_url'] ?? '');
            $xfApiKey = (string) ($xfConfig['api_key'] ?? '');
            $xfApiUserIdRaw = $xfConfig['api_user_id'] ?? 1;
            $xfApiUserId = ($xfApiUserIdRaw === '' || $xfApiUserIdRaw === null) ? null : (int) $xfApiUserIdRaw;
            $xfSslVerify = ! array_key_exists('ssl_verify', $xfConfig) || (bool) $xfConfig['ssl_verify'];

            $xfClient = new XenForoClient($xfBaseUrl, $xfApiKey, $xfApiUserId, $xfSslVerify);
            $xfResult = $xfClient->testConnection();
            $sessionConfig['xenforo'] = [
                'base_url' => $xfBaseUrl,
                'api_key' => $xfApiKey,
                'api_user_id' => $xfApiUserId,
                'ssl_verify' => $xfSslVerify,
            ];
            $_SESSION['api_group_names'] = $xfResult['api_group_names'];
            $_SESSION['has_xf_upgrades'] = false;
        }

        $targetDb = TargetDatabase::fromConfig($dbConfig);
        $dbResult = $targetDb->testConnection();

        $_SESSION['config'] = $sessionConfig;
        $_SESSION['vip_plans'] = $dbResult['vip_plans'];
        $_SESSION['default_plan_id'] = $dbResult['default_plan_id'];
        unset($_SESSION['xf_users'], $_SESSION['discovered_groups'], $_SESSION['last_preview'], $_SESSION['last_preview_hash']);

        jsonResponse([
            'ok' => true,
            'source_type' => $sourceType,
            'xenforo' => $xfResult,
            'db' => $dbResult,
        ]);
    }

    if ($action === 'fetch_mysql') {
        requirePostAndCsrf();
        $config = $_SESSION['config'] ?? null;
        if (! is_array($config) || ($config['source_type'] ?? '') !== 'mysql' || ! is_array($config['xenforo_db'] ?? null)) {
            jsonResponse(['error' => 'Önce Adım 1\'de XenForo MySQL bağlantısını doğrulayın.'], 400);
        }

        set_time_limit(0);
        $xfDb = XenForoDatabase::fromConfig($config['xenforo_db']);
        $fetched = $xfDb->fetchAllUsersAndGroups();

        $_SESSION['xf_users'] = $fetched['users'];
        $_SESSION['api_group_names'] = $fetched['group_names'];
        $discoveredGroups = MigrationPlanner::discoverGroups($fetched['users'], $fetched['group_names']);
        $_SESSION['discovered_groups'] = $discoveredGroups;
        unset($_SESSION['last_preview'], $_SESSION['last_preview_hash']);

        jsonResponse([
            'ok' => true,
            'fetched_total' => count($fetched['users']),
            'stats' => $fetched['stats'],
            'discovered_groups' => $discoveredGroups,
        ]);
    }

    if ($action === 'fetch_page') {
        requirePostAndCsrf();
        $config = $_SESSION['config'] ?? null;
        if (! is_array($config) || ($config['source_type'] ?? 'api') !== 'api') {
            jsonResponse(['error' => 'Önce Adım 1\'de XenForo REST API bağlantısını doğrulayın.'], 400);
        }

        $body = readJsonBody();
        $page = max(1, (int) ($body['page'] ?? 1));
        $reset = ! empty($body['reset']);

        if ($reset || ! isset($_SESSION['xf_users']) || ! is_array($_SESSION['xf_users'])) {
            $_SESSION['xf_users'] = [];
            unset($_SESSION['discovered_groups'], $_SESSION['last_preview'], $_SESSION['last_preview_hash']);
        }

        $xfCfg = $config['xenforo'];
        $xfClient = new XenForoClient(
            (string) $xfCfg['base_url'],
            (string) $xfCfg['api_key'],
            $xfCfg['api_user_id'] !== null ? (int) $xfCfg['api_user_id'] : null,
            (bool) $xfCfg['ssl_verify'],
        );

        $result = $xfClient->fetchUsersPage($page);
        $batch = [];
        foreach ($result['users'] as $rawUser) {
            if (is_array($rawUser)) {
                $batch[] = normalizeSlimXfUser($rawUser);
            }
        }

        array_push($_SESSION['xf_users'], ...$batch);

        $pagination = $result['pagination'];
        $currentPage = (int) ($pagination['current_page'] ?? $page);
        $lastPage = max($currentPage, (int) ($pagination['last_page'] ?? $currentPage));
        $isLast = $currentPage >= $lastPage || $batch === [];

        $discoveredGroups = [];
        if ($isLast) {
            $apiGroupNames = is_array($_SESSION['api_group_names'] ?? null) ? $_SESSION['api_group_names'] : [];
            $discoveredGroups = MigrationPlanner::discoverGroups($_SESSION['xf_users'], $apiGroupNames);
            $_SESSION['discovered_groups'] = $discoveredGroups;
        }

        jsonResponse([
            'ok' => true,
            'current_page' => $currentPage,
            'last_page' => $lastPage,
            'total_reported' => (int) ($pagination['total'] ?? count($_SESSION['xf_users'])),
            'fetched_this_page' => count($batch),
            'fetched_total' => count($_SESSION['xf_users']),
            'is_last' => $isLast,
            'discovered_groups' => $discoveredGroups,
        ]);
    }

    if ($action === 'preview') {
        requirePostAndCsrf();
        $config = $_SESSION['config'] ?? null;
        $xfUsers = $_SESSION['xf_users'] ?? null;

        if (! is_array($config) || ! is_array($xfUsers) || $xfUsers === []) {
            jsonResponse(['error' => 'Önizleme oluşturmak için önce kullanıcıları çekin.'], 400);
        }

        $body = readJsonBody();
        $groupRules = is_array($body['group_rules'] ?? null) ? $body['group_rules'] : [];
        $options = is_array($body['options'] ?? null) ? $body['options'] : [];

        $targetDb = TargetDatabase::fromConfig($config['db']);
        $vipPlans = $targetDb->getVipPlans();
        $existing = $targetDb->getExistingIdentities();

        $plan = MigrationPlanner::buildDryRunPlan($xfUsers, $existing, $vipPlans, $groupRules, [
            'use_xf_avatar' => ! empty($options['use_xf_avatar']),
        ]);

        $_SESSION['vip_plans'] = $vipPlans;
        $_SESSION['default_plan_id'] = TargetDatabase::findDefaultPlan($vipPlans)['id'] ?? null;
        $_SESSION['last_preview'] = $plan;
        $_SESSION['last_preview_hash'] = $plan['preview_hash'];

        jsonResponse([
            'ok' => true,
            'preview' => MigrationPlanner::sanitizePreviewForClient($plan),
        ]);
    }

    if ($action === 'execute') {
        requirePostAndCsrf();
        $config = $_SESSION['config'] ?? null;
        $lastPreview = $_SESSION['last_preview'] ?? null;
        $sessionHash = (string) ($_SESSION['last_preview_hash'] ?? '');

        if (! is_array($config) || ! is_array($lastPreview) || $sessionHash === '') {
            jsonResponse(['error' => 'Geçerli bir dry-run önizlemesi bulunamadı. Lütfen yeniden önizleme oluşturun.'], 400);
        }

        $body = readJsonBody();
        $confirmChecked = ($body['confirm_checked'] ?? false) === true;
        $confirmText = trim((string) ($body['confirm_text'] ?? ''));
        $previewHash = (string) ($body['preview_hash'] ?? '');
        $writeVipHistory = ! array_key_exists('write_vip_history', $body) || (bool) $body['write_vip_history'];

        if (! $confirmChecked || $confirmText !== 'ONAYLIYORUM') {
            jsonResponse(['error' => 'Aktarım için onay kutusunu işaretleyin ve ONAYLIYORUM yazın.'], 422);
        }

        if ($previewHash === '' || ! hash_equals($sessionHash, $previewHash)) {
            jsonResponse(['error' => 'Önizleme doğrulama kodu (hash) eşleşmiyor. Güvenlik gereği aktarım iptal edildi; yeni önizleme oluşturun.'], 409);
        }

        $excludedSet = [];
        if (isset($body['excluded_xf_ids']) && is_array($body['excluded_xf_ids'])) {
            foreach ($body['excluded_xf_ids'] as $id) {
                $excludedSet[(int) $id] = true;
            }
        }

        $toInsert = [];
        $manuallyExcluded = [];
        foreach ($lastPreview['ready'] as $row) {
            $xfId = (int) ($row['xf_user_id'] ?? 0);
            if ($xfId > 0 && isset($excludedSet[$xfId])) {
                $manuallyExcluded[] = [
                    'xf_user_id' => $xfId,
                    'name' => $row['name'],
                    'email' => $row['email'],
                    'reason_code' => 'manual_excluded',
                    'reason_label' => 'Önizlemede kullanıcı tarafından çıkarıldı',
                ];

                continue;
            }
            $toInsert[] = $row;
        }

        if ($toInsert === []) {
            jsonResponse(['error' => 'Seçili aktarılacak kullanıcı kalmadı.'], 422);
        }

        set_time_limit(0);
        $targetDb = TargetDatabase::fromConfig($config['db']);
        $result = $targetDb->insertUsers($toInsert, $writeVipHistory);

        $report = [
            'executed_at' => (new DateTimeImmutable('now'))->format(DATE_ATOM),
            'summary' => [
                'total_fetched' => $lastPreview['counts']['total_fetched'],
                'inserted_count' => $result['inserted_count'],
                'history_count' => $result['history_count'],
                'preserved_password_count' => $result['preserved_password_count'],
                'random_password_count' => $result['random_password_count'],
                'manual_excluded_count' => count($manuallyExcluded),
                'skipped_at_commit_count' => count($result['skipped_at_commit']),
                'skipped_in_preview_count' => $lastPreview['counts']['skipped'],
            ],
            'inserted' => $result['inserted'],
            'skipped' => array_merge(
                $lastPreview['skipped'],
                $manuallyExcluded,
                $result['skipped_at_commit']
            ),
        ];

        $_SESSION['last_report'] = $report;
        // Prevent accidental double-submit of the same preview.
        unset($_SESSION['last_preview_hash'], $_SESSION['last_preview']);

        jsonResponse([
            'ok' => true,
            'report' => $report,
        ]);
    }

    if ($action === 'download_report' && $method === 'GET') {
        $format = strtolower((string) ($_GET['format'] ?? 'json'));
        $scope = strtolower((string) ($_GET['scope'] ?? 'report'));

        if ($scope === 'preview') {
            $data = $_SESSION['last_preview'] ?? null;
            $baseName = 'xenforo-dry-run-onizleme';
        } else {
            $data = $_SESSION['last_report'] ?? null;
            $baseName = 'xenforo-aktarim-raporu';
        }

        if (! is_array($data)) {
            jsonResponse(['error' => 'İndirilecek rapor bulunamadı.'], 404);
        }

        $stamp = date('Ymd-His');
        if ($format === 'csv') {
            header('Content-Type: text/csv; charset=utf-8');
            header("Content-Disposition: attachment; filename=\"{$baseName}-{$stamp}.csv\"");
            header('Cache-Control: no-store');

            $out = fopen('php://output', 'w');
            if ($out === false) {
                exit;
            }
            // UTF-8 BOM for proper Turkish characters in Excel.
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['Durum', 'XF User ID', 'Yeni DB ID', 'Kullanıcı Adı', 'E-posta', 'VIP Planı', 'VIP Bitiş', 'Şifre Durumu', 'Sebep Kodu', 'Açıklama']);

            if ($scope === 'preview') {
                foreach ($data['ready'] as $r) {
                    $pwStatus = ! empty($r['password_preserved']) ? 'Mevcut Şifre Korundu' : 'Şifre Sıfırlama Gerekir';
                    fputcsv($out, ['AKTARILACAK', $r['xf_user_id'], '', $r['name'], $r['email'], $r['vip_plan'], $r['vip_expires_at'] ?? 'Süresiz', $pwStatus, 'ready', 'Aktarıma hazır']);
                }
                foreach ($data['skipped'] as $s) {
                    fputcsv($out, ['ATLANACAK', $s['xf_user_id'], '', $s['name'], $s['email'], '', '', '', $s['reason_code'], $s['reason_label']]);
                }
            } else {
                foreach ($data['inserted'] as $r) {
                    $pwStatus = ($r['password_mode'] ?? '') === 'preserved_bcrypt' ? 'Mevcut Şifre Korundu' : 'Şifre Sıfırlama Gerekir';
                    fputcsv($out, ['EKLENDİ', $r['xf_user_id'], $r['new_user_id'], $r['name'], $r['email'], $r['vip_plan'], $r['vip_expires_at'] ?? 'Süresiz', $pwStatus, 'inserted', 'Başarıyla eklendi']);
                }
                foreach ($data['skipped'] as $s) {
                    fputcsv($out, ['ATLANDI', $s['xf_user_id'], '', $s['name'], $s['email'], '', '', '', $s['reason_code'], $s['reason_label']]);
                }
            }
            fclose($out);
            exit;
        }

        $exportData = $scope === 'preview' ? MigrationPlanner::sanitizePreviewForClient($data) : $data;
        header('Content-Type: application/json; charset=utf-8');
        header("Content-Disposition: attachment; filename=\"{$baseName}-{$stamp}.json\"");
        header('Cache-Control: no-store');
        echo json_encode($exportData, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($action === 'reset_session') {
        requirePostAndCsrf();
        $_SESSION = [];
        session_regenerate_id(true);
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        jsonResponse(['ok' => true, 'csrf_token' => $_SESSION['csrf_token']]);
    }

    jsonResponse(['error' => 'Bilinmeyen API işlemi: '.$action], 404);
} catch (InvalidArgumentException $e) {
    jsonResponse(['error' => $e->getMessage()], 422);
} catch (Throwable $e) {
    jsonResponse(['error' => $e->getMessage()], 500);
}
