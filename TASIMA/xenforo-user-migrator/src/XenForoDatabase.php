<?php

declare(strict_types=1);

final class XenForoDatabase
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly string $prefix = 'xf_',
    ) {
        if (! preg_match('/^[A-Za-z0-9_]*$/', $this->prefix)) {
            throw new InvalidArgumentException('Tablo öneki yalnızca harf, rakam ve alt çizgi (_) içerebilir.');
        }

        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    }

    /**
     * @param  array{host?: string, port?: int|string, database?: string, username?: string, password?: string, prefix?: string}  $config
     */
    public static function fromConfig(array $config): self
    {
        $host = trim((string) ($config['host'] ?? '127.0.0.1'));
        $port = (int) ($config['port'] ?? 3306);
        $database = trim((string) ($config['database'] ?? ''));
        $username = (string) ($config['username'] ?? '');
        $password = (string) ($config['password'] ?? '');
        $prefix = (string) ($config['prefix'] ?? 'xf_');

        if ($host === '' || $database === '' || $username === '') {
            throw new InvalidArgumentException('XenForo MySQL host, veritabanı adı ve kullanıcı adı zorunludur.');
        }

        if ($port < 1 || $port > 65535) {
            throw new InvalidArgumentException('XenForo MySQL port 1 ile 65535 arasında olmalıdır.');
        }

        if (! preg_match('/^[A-Za-z0-9_]*$/', $prefix)) {
            throw new InvalidArgumentException('Tablo öneki yalnızca harf, rakam ve alt çizgi (_) içerebilir.');
        }

        $dsn = "mysql:host={$host};port={$port};dbname={$database};charset=utf8mb4";
        $pdo = new PDO($dsn, $username, $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_TIMEOUT => 15,
        ]);

        return new self($pdo, $prefix);
    }

    public static function isCompatibleBcryptHash(?string $hash): bool
    {
        if ($hash === null || strlen($hash) !== 60) {
            return false;
        }

        $info = password_get_info($hash);

        return ($info['algoName'] ?? '') === 'bcrypt';
    }

    public function tableExists(string $table): bool
    {
        $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);

        if ($driver === 'sqlite') {
            $stmt = $this->pdo->prepare(
                "SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = :name LIMIT 1"
            );
            $stmt->execute(['name' => $table]);

            return $stmt->fetchColumn() !== false;
        }

        $stmt = $this->pdo->prepare(
            'SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = :name LIMIT 1'
        );
        $stmt->execute(['name' => $table]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * Read-only inspection of XenForo MySQL tables, counts, and password schemes.
     *
     * @return array{
     *     prefix: string,
     *     total_users: int,
     *     eligible_users: int,
     *     groups_count: int,
     *     active_upgrades_count: int,
     *     has_auth_table: bool,
     *     has_group_table: bool,
     *     has_upgrade_table: bool,
     *     password_schemes: array<string, int>,
     *     warnings: list<string>
     * }
     */
    public function testConnection(): array
    {
        $userTable = $this->prefix.'user';
        $authTable = $this->prefix.'user_authenticate';
        $groupTable = $this->prefix.'user_group';
        $upgradeActiveTable = $this->prefix.'user_upgrade_active';

        if (! $this->tableExists($userTable)) {
            throw new RuntimeException("XenForo veritabanında \"{$userTable}\" tablosu bulunamadı. Veritabanı adını ve tablo önekini kontrol edin.");
        }

        $hasAuth = $this->tableExists($authTable);
        $hasGroups = $this->tableExists($groupTable);
        $hasUpgrades = $this->tableExists($upgradeActiveTable);

        $totalUsers = (int) $this->pdo->query("SELECT COUNT(*) FROM `{$userTable}`")->fetchColumn();
        $eligibleUsers = (int) $this->pdo->query(
            "SELECT COUNT(*) FROM `{$userTable}` WHERE is_banned = 0 AND user_state = 'valid' AND email <> ''"
        )->fetchColumn();

        $groupsCount = $hasGroups
            ? (int) $this->pdo->query("SELECT COUNT(*) FROM `{$groupTable}`")->fetchColumn()
            : 0;

        $activeUpgradesCount = $hasUpgrades
            ? (int) $this->pdo->query("SELECT COUNT(*) FROM `{$upgradeActiveTable}`")->fetchColumn()
            : 0;

        $schemes = [];
        $warnings = [];

        if ($hasAuth) {
            $stmt = $this->pdo->query("SELECT scheme_class, COUNT(*) AS cnt FROM `{$authTable}` GROUP BY scheme_class ORDER BY cnt DESC");
            while (($row = $stmt->fetch()) !== false) {
                $scheme = trim((string) ($row['scheme_class'] ?? '')) ?: 'unknown';
                $schemes[$scheme] = (int) $row['cnt'];
            }
        } else {
            $warnings[] = "\"{$authTable}\" tablosu bulunamadı. Mevcut şifreler taşınamayacak; aktarılan üyelerin şifre sıfırlaması gerekecek.";
        }

        if (! $hasGroups) {
            $warnings[] = "\"{$groupTable}\" tablosu bulunamadı. Grup adları yerine yalnızca grup ID'leri listelenecek.";
        }

        return [
            'prefix' => $this->prefix,
            'total_users' => $totalUsers,
            'eligible_users' => $eligibleUsers,
            'groups_count' => $groupsCount,
            'active_upgrades_count' => $activeUpgradesCount,
            'has_auth_table' => $hasAuth,
            'has_group_table' => $hasGroups,
            'has_upgrade_table' => $hasUpgrades,
            'password_schemes' => $schemes,
            'warnings' => $warnings,
        ];
    }

    /**
     * Fetches all users, group titles, active upgrade windows, and bcrypt hashes in bulk (read-only).
     *
     * @return array{
     *     users: list<array<string, mixed>>,
     *     group_names: array<int, string>,
     *     stats: array{total: int, bcrypt_compatible: int, reset_required: int, active_upgrades: int}
     * }
     */
    public function fetchAllUsersAndGroups(): array
    {
        $userTable = $this->prefix.'user';
        $authTable = $this->prefix.'user_authenticate';
        $groupTable = $this->prefix.'user_group';
        $upgradeActiveTable = $this->prefix.'user_upgrade_active';
        $upgradeTable = $this->prefix.'user_upgrade';

        if (! $this->tableExists($userTable)) {
            throw new RuntimeException("XenForo veritabanında \"{$userTable}\" tablosu bulunamadı.");
        }

        $groupNames = [];
        if ($this->tableExists($groupTable)) {
            $stmt = $this->pdo->query("SELECT user_group_id, title FROM `{$groupTable}` ORDER BY user_group_id ASC");
            while (($row = $stmt->fetch()) !== false) {
                $id = (int) $row['user_group_id'];
                $title = trim((string) ($row['title'] ?? ''));
                if ($id > 0 && $title !== '') {
                    $groupNames[$id] = $title;
                }
            }
        }

        $upgradeDatesByUser = [];
        $activeUpgradesCount = 0;
        if ($this->tableExists($upgradeActiveTable)) {
            $upgradeGroupFallback = [];
            if ($this->tableExists($upgradeTable)) {
                $uStmt = $this->pdo->query("SELECT user_upgrade_id, extra_group_ids FROM `{$upgradeTable}`");
                while (($uRow = $uStmt->fetch()) !== false) {
                    $upgradeGroupFallback[(int) $uRow['user_upgrade_id']] = self::parseIdList($uRow['extra_group_ids'] ?? '');
                }
            }

            $aStmt = $this->pdo->query("SELECT user_id, user_upgrade_id, extra, start_date, end_date FROM `{$upgradeActiveTable}`");
            while (($aRow = $aStmt->fetch()) !== false) {
                $activeUpgradesCount++;
                $userId = (int) $aRow['user_id'];
                $upgradeId = (int) $aRow['user_upgrade_id'];
                $startDate = (int) ($aRow['start_date'] ?? 0);
                $endDate = (int) ($aRow['end_date'] ?? 0);

                $extraRaw = $aRow['extra'] ?? null;
                $extraGroupIds = [];
                if (is_string($extraRaw) && $extraRaw !== '') {
                    $unExtra = @unserialize($extraRaw, ['allowed_classes' => false]);
                    if (is_array($unExtra) && isset($unExtra['extra_group_ids'])) {
                        $extraGroupIds = self::parseIdList($unExtra['extra_group_ids']);
                    }
                }
                if ($extraGroupIds === [] && isset($upgradeGroupFallback[$upgradeId])) {
                    $extraGroupIds = $upgradeGroupFallback[$upgradeId];
                }

                $window = ['start_date' => $startDate, 'end_date' => $endDate];
                self::mergeUpgradeWindow($upgradeDatesByUser, $userId, 'any', $window);
                foreach ($extraGroupIds as $gid) {
                    self::mergeUpgradeWindow($upgradeDatesByUser, $userId, $gid, $window);
                }
            }
        }

        $hasAuth = $this->tableExists($authTable);
        $sql = $hasAuth
            ? "SELECT u.user_id, u.username, u.email, u.user_state, u.is_banned, u.user_group_id, u.secondary_group_ids, u.register_date, a.scheme_class, a.data AS auth_data
               FROM `{$userTable}` u
               LEFT JOIN `{$authTable}` a ON a.user_id = u.user_id
               ORDER BY u.user_id ASC"
            : "SELECT u.user_id, u.username, u.email, u.user_state, u.is_banned, u.user_group_id, u.secondary_group_ids, u.register_date, NULL AS scheme_class, NULL AS auth_data
               FROM `{$userTable}` u
               ORDER BY u.user_id ASC";

        $stmt = $this->pdo->query($sql);
        $users = [];
        $bcryptCompatible = 0;
        $resetRequired = 0;

        while (($row = $stmt->fetch()) !== false) {
            $userId = (int) $row['user_id'];
            $scheme = trim((string) ($row['scheme_class'] ?? ''));
            $authRaw = $row['auth_data'] ?? null;
            $passwordHash = null;

            if (is_string($authRaw) && $authRaw !== '') {
                $un = @unserialize($authRaw, ['allowed_classes' => false]);
                if (is_array($un) && isset($un['hash']) && is_string($un['hash'])) {
                    $candidate = $un['hash'];
                    if (self::isCompatibleBcryptHash($candidate)) {
                        $passwordHash = $candidate;
                    }
                }
            }

            $compatible = $passwordHash !== null;
            if ($compatible) {
                $bcryptCompatible++;
            } else {
                $resetRequired++;
            }

            $users[] = [
                'user_id' => $userId,
                'username' => (string) ($row['username'] ?? ''),
                'email' => (string) ($row['email'] ?? ''),
                'user_state' => (string) ($row['user_state'] ?? ''),
                'is_banned' => ! empty($row['is_banned']),
                'user_group_id' => (int) ($row['user_group_id'] ?? 0),
                'secondary_group_ids' => self::parseIdList($row['secondary_group_ids'] ?? ''),
                'register_date' => (int) ($row['register_date'] ?? 0),
                'avatar_url' => '',
                'password_scheme' => $scheme !== '' ? $scheme : 'none',
                'password_compatible' => $compatible,
                'password_hash' => $passwordHash,
                'upgrade_dates' => $upgradeDatesByUser[$userId] ?? [],
            ];
        }

        return [
            'users' => $users,
            'group_names' => $groupNames,
            'stats' => [
                'total' => count($users),
                'bcrypt_compatible' => $bcryptCompatible,
                'reset_required' => $resetRequired,
                'active_upgrades' => $activeUpgradesCount,
            ],
        ];
    }

    /**
     * @return list<int>
     */
    private static function parseIdList(mixed $raw): array
    {
        $items = [];
        if (is_array($raw)) {
            $items = $raw;
        } elseif (is_string($raw) && trim($raw) !== '') {
            $items = explode(',', $raw);
        }

        $ids = [];
        foreach ($items as $item) {
            $id = (int) trim((string) $item);
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }

        return array_values($ids);
    }

    /**
     * Keeps the longest/permanent upgrade window (end_date === 0 beats any finite timestamp).
     *
     * @param  array<int, array<int|string, array{start_date: int, end_date: int}>>  $map
     * @param  array{start_date: int, end_date: int}  $candidate
     */
    private static function mergeUpgradeWindow(array &$map, int $userId, int|string $key, array $candidate): void
    {
        if (! isset($map[$userId][$key])) {
            $map[$userId][$key] = $candidate;

            return;
        }

        $current = $map[$userId][$key];
        if ($current['end_date'] === 0) {
            return;
        }
        if ($candidate['end_date'] === 0 || $candidate['end_date'] > $current['end_date']) {
            $map[$userId][$key] = $candidate;
        }
    }
}
