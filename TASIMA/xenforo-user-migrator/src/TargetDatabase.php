<?php

declare(strict_types=1);

final class TargetDatabase
{
    private const DEFAULT_AVATAR_URL = '/assets/images/d504ae5316acbd04.png';

    private const DEFAULT_FORMAT = 'EAC3 5.1 / AC3';

    private const DEFAULT_FPS = '23.976 FPS (BluRay)';

    private const DEFAULT_CDN_SERVER = 'İstanbul / Avrupa CDN';

    public function __construct(
        private readonly PDO $pdo,
    ) {
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    }

    /**
     * @param  array{host?: string, port?: int|string, database?: string, username?: string, password?: string}  $config
     */
    public static function fromConfig(array $config): self
    {
        $host = trim((string) ($config['host'] ?? '127.0.0.1'));
        $port = (int) ($config['port'] ?? 3306);
        $database = trim((string) ($config['database'] ?? ''));
        $username = (string) ($config['username'] ?? '');
        $password = (string) ($config['password'] ?? '');

        if ($host === '' || $database === '' || $username === '') {
            throw new InvalidArgumentException('MySQL host, veritabanı adı ve kullanıcı adı zorunludur.');
        }

        if ($port < 1 || $port > 65535) {
            throw new InvalidArgumentException('MySQL port 1 ile 65535 arasında olmalıdır.');
        }

        $dsn = "mysql:host={$host};port={$port};dbname={$database};charset=utf8mb4";
        $pdo = new PDO($dsn, $username, $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_TIMEOUT => 15,
        ]);

        return new self($pdo);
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

    private function columnExists(string $table, string $column): bool
    {
        $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);

        if ($driver === 'sqlite') {
            $stmt = $this->pdo->query('PRAGMA table_info('.str_replace('"', '""', $table).')');
            foreach ($stmt->fetchAll() as $col) {
                if (($col['name'] ?? '') === $column) {
                    return true;
                }
            }

            return false;
        }

        $stmt = $this->pdo->prepare(
            'SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = :table AND column_name = :column LIMIT 1'
        );
        $stmt->execute(['table' => $table, 'column' => $column]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * Read-only schema & data readiness check.
     *
     * @return array{
     *     users_count: int,
     *     vip_plans: list<array<string, mixed>>,
     *     default_plan_id: int|null,
     *     has_vip_history_table: bool
     * }
     */
    public function testConnection(): array
    {
        if (! $this->tableExists('users')) {
            throw new RuntimeException('Hedef veritabanında "users" tablosu bulunamadı.');
        }

        if (! $this->tableExists('vip_plans')) {
            throw new RuntimeException('Hedef veritabanında "vip_plans" tablosu bulunamadı.');
        }

        $usersCount = (int) $this->pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
        $vipPlans = $this->getVipPlans();
        $defaultPlan = self::findDefaultPlan($vipPlans);

        return [
            'users_count' => $usersCount,
            'vip_plans' => $vipPlans,
            'default_plan_id' => $defaultPlan !== null ? (int) $defaultPlan['id'] : null,
            'has_vip_history_table' => $this->tableExists('vip_subscriptions_history'),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getVipPlans(): array
    {
        $hasPricingOptions = $this->columnExists('vip_plans', 'pricing_options');
        $hasYearlyPrice = $this->columnExists('vip_plans', 'yearly_price');

        $cols = 'id, name, slug, duration_days, is_lifetime, monthly_price, is_active, sort_order';
        if ($hasYearlyPrice) {
            $cols .= ', yearly_price';
        }
        if ($hasPricingOptions) {
            $cols .= ', pricing_options';
        }

        $stmt = $this->pdo->query(
            "SELECT {$cols}
             FROM vip_plans
             ORDER BY sort_order ASC, id ASC"
        );

        $cycleLabels = [
            '1' => '1 Aylık',
            '3' => '3 Aylık',
            '6' => '6 Aylık',
            '12' => '12 Aylık',
            'lifetime' => 'Lifetime (Süresiz)',
        ];

        $plans = [];
        foreach ($stmt->fetchAll() as $row) {
            $pricingOptions = null;
            if ($hasPricingOptions && ! empty($row['pricing_options'])) {
                $decoded = json_decode((string) $row['pricing_options'], true);
                if (is_array($decoded)) {
                    $pricingOptions = $decoded;
                }
            }

            $cycles = [];
            if (is_array($pricingOptions) && count($pricingOptions) > 0) {
                foreach ($cycleLabels as $key => $label) {
                    $val = $pricingOptions[$key] ?? null;
                    if ($val !== null && $val !== '') {
                        $cycles[] = [
                            'key' => (string) $key,
                            'label' => $label,
                            'price' => (int) $val,
                        ];
                    }
                }
            } else {
                $monthly = (int) ($row['monthly_price'] ?? 0);
                $yearly = $hasYearlyPrice ? (int) ($row['yearly_price'] ?? 0) : 0;
                $isLifetime = ! empty($row['is_lifetime']);
                if ($monthly > 0) {
                    $cycles[] = ['key' => '1', 'label' => $cycleLabels['1'], 'price' => $monthly];
                }
                if ($yearly > 0) {
                    $cycles[] = ['key' => '12', 'label' => $cycleLabels['12'], 'price' => $yearly];
                }
                if ($isLifetime) {
                    $cycles[] = ['key' => 'lifetime', 'label' => $cycleLabels['lifetime'], 'price' => $yearly ?: $monthly];
                }
            }

            $plans[] = [
                'id' => (int) $row['id'],
                'name' => (string) $row['name'],
                'slug' => (string) $row['slug'],
                'duration_days' => $row['duration_days'] !== null ? (int) $row['duration_days'] : null,
                'is_lifetime' => (bool) $row['is_lifetime'],
                'monthly_price' => (int) $row['monthly_price'],
                'is_active' => (bool) $row['is_active'],
                'sort_order' => (int) $row['sort_order'],
                'cycles' => $cycles,
            ];
        }

        return $plans;
    }

    /**
     * Mirrors AuthController default plan resolution: active 'standart-uye', else active free plan.
     *
     * @param  list<array<string, mixed>>  $vipPlans
     * @return array<string, mixed>|null
     */
    public static function findDefaultPlan(array $vipPlans): ?array
    {
        foreach ($vipPlans as $plan) {
            if (($plan['slug'] ?? '') === 'standart-uye' && ! empty($plan['is_active'])) {
                return $plan;
            }
        }

        foreach ($vipPlans as $plan) {
            if (! empty($plan['is_active']) && (int) ($plan['monthly_price'] ?? 0) === 0) {
                return $plan;
            }
        }

        return null;
    }

    /**
     * @return array{emails: array<string, true>, names: array<string, true>}
     */
    public function getExistingIdentities(): array
    {
        $emails = [];
        $names = [];

        $stmt = $this->pdo->query('SELECT name, email FROM users');
        while (($row = $stmt->fetch()) !== false) {
            $email = strtolower(trim((string) ($row['email'] ?? '')));
            if ($email !== '') {
                $emails[$email] = true;
            }

            $name = mb_strtolower(trim((string) ($row['name'] ?? '')), 'UTF-8');
            if ($name !== '') {
                $names[$name] = true;
            }
        }

        return [
            'emails' => $emails,
            'names' => $names,
        ];
    }

    public static function isValidBcryptHash(?string $hash): bool
    {
        if ($hash === null || strlen($hash) !== 60) {
            return false;
        }

        $info = password_get_info($hash);

        return ($info['algoName'] ?? '') === 'bcrypt';
    }

    /**
     * Inserts approved users strictly via INSERT inside a single transaction.
     * Never runs UPDATE or DELETE on any table.
     *
     * @param  list<array<string, mixed>>  $preparedUsers
     * @return array{
     *     inserted: list<array<string, mixed>>,
     *     skipped_at_commit: list<array<string, mixed>>,
     *     inserted_count: int,
     *     history_count: int,
     *     preserved_password_count: int,
     *     random_password_count: int
     * }
     */
    public function insertUsers(array $preparedUsers, bool $writeVipHistory = true): array
    {
        $liveExisting = $this->getExistingIdentities();
        $hasHistoryTable = $writeVipHistory && $this->tableExists('vip_subscriptions_history');

        $seenEmails = $liveExisting['emails'];
        $seenNames = $liveExisting['names'];

        $insertUserStmt = $this->pdo->prepare(
            'INSERT INTO users (
                name, email, email_verified_at, password,
                role, is_super_admin, admin_status, hierarchy_level,
                vip_plan, vip_plan_id, vip_starts_at, vip_expires_at,
                vip_status, vip_billing_cycle, vip_is_installment,
                vip_bonus_convert, vip_bonus_request, vip_bonus_download, vip_notes,
                avatar_url, default_format, default_fps, auto_extract, cdn_server,
                created_at, updated_at
            ) VALUES (
                :name, :email, :email_verified_at, :password,
                :role, :is_super_admin, :admin_status, :hierarchy_level,
                :vip_plan, :vip_plan_id, :vip_starts_at, :vip_expires_at,
                :vip_status, :vip_billing_cycle, :vip_is_installment,
                :vip_bonus_convert, :vip_bonus_request, :vip_bonus_download, :vip_notes,
                :avatar_url, :default_format, :default_fps, :auto_extract, :cdn_server,
                :created_at, :updated_at
            )'
        );

        $insertHistoryStmt = $hasHistoryTable
            ? $this->pdo->prepare(
                'INSERT INTO vip_subscriptions_history (
                    user_id, vip_plan_id, previous_plan_id, actor_id,
                    action, transfer_mode, starts_at, expires_at,
                    previous_expires_at, meta, note, created_at, updated_at
                ) VALUES (
                    :user_id, :vip_plan_id, :previous_plan_id, :actor_id,
                    :action, :transfer_mode, :starts_at, :expires_at,
                    :previous_expires_at, :meta, :note, :created_at, :updated_at
                )'
            )
            : null;

        $inserted = [];
        $skippedAtCommit = [];
        $historyCount = 0;
        $preservedPasswordCount = 0;
        $randomPasswordCount = 0;

        $this->pdo->beginTransaction();

        try {
            foreach ($preparedUsers as $user) {
                $emailKey = strtolower(trim((string) ($user['email'] ?? '')));
                $nameKey = mb_strtolower(trim((string) ($user['name'] ?? '')), 'UTF-8');

                if ($emailKey === '' || isset($seenEmails[$emailKey])) {
                    $skippedAtCommit[] = [
                        'xf_user_id' => $user['xf_user_id'] ?? null,
                        'name' => $user['name'] ?? '',
                        'email' => $user['email'] ?? '',
                        'reason_code' => 'duplicate_email_commit',
                        'reason_label' => 'Aktarım anında aynı e-posta mevcut olduğu için atlandı',
                    ];

                    continue;
                }

                if ($nameKey === '' || isset($seenNames[$nameKey])) {
                    $skippedAtCommit[] = [
                        'xf_user_id' => $user['xf_user_id'] ?? null,
                        'name' => $user['name'] ?? '',
                        'email' => $user['email'] ?? '',
                        'reason_code' => 'duplicate_name_commit',
                        'reason_label' => 'Aktarım anında aynı kullanıcı adı mevcut olduğu için atlandı',
                    ];

                    continue;
                }

                $nowStr = (new DateTimeImmutable('now'))->format('Y-m-d H:i:s');
                $vipPlanId = isset($user['vip_plan_id']) && $user['vip_plan_id'] !== null
                    ? (int) $user['vip_plan_id']
                    : null;
                $vipStatus = $vipPlanId !== null ? 'active' : 'none';
                $createdAt = (string) ($user['created_at'] ?? $nowStr);
                $updatedAt = (string) ($user['updated_at'] ?? $nowStr);
                $emailVerifiedAt = (string) ($user['email_verified_at'] ?? $nowStr);
                $vipStartsAt = $vipPlanId !== null ? ($user['vip_starts_at'] ?? $nowStr) : null;
                $vipExpiresAt = $vipPlanId !== null ? ($user['vip_expires_at'] ?? null) : null;

                $candidateHash = $user['password_hash'] ?? null;
                if (is_string($candidateHash) && self::isValidBcryptHash($candidateHash)) {
                    $passwordHash = $candidateHash;
                    $passwordMode = 'preserved_bcrypt';
                    $preservedPasswordCount++;
                } else {
                    // Cost 8 is safe for an unrecoverable 192-bit random secret and keeps bulk imports fast; Laravel accepts any valid $2y$ bcrypt hash.
                    $passwordHash = password_hash(bin2hex(random_bytes(24)), PASSWORD_BCRYPT, ['cost' => 8]);
                    $passwordMode = 'random_reset_required';
                    $randomPasswordCount++;
                }

                $insertUserStmt->execute([
                    'name' => (string) $user['name'],
                    'email' => $emailKey,
                    'email_verified_at' => $emailVerifiedAt,
                    'password' => $passwordHash,
                    'role' => 'user',
                    'is_super_admin' => 0,
                    'admin_status' => 'active',
                    'hierarchy_level' => 0,
                    'vip_plan' => (string) ($user['vip_plan'] ?? 'Standart Üye'),
                    'vip_plan_id' => $vipPlanId,
                    'vip_starts_at' => $vipStartsAt,
                    'vip_expires_at' => $vipExpiresAt,
                    'vip_status' => $vipStatus,
                    'vip_billing_cycle' => $vipPlanId !== null ? ($user['vip_billing_cycle'] ?? null) : null,
                    'vip_is_installment' => 0,
                    'vip_bonus_convert' => 0,
                    'vip_bonus_request' => 0,
                    'vip_bonus_download' => 0,
                    'vip_notes' => $user['vip_notes'] ?? null,
                    'avatar_url' => (string) ($user['avatar_url'] ?? self::DEFAULT_AVATAR_URL),
                    'default_format' => self::DEFAULT_FORMAT,
                    'default_fps' => self::DEFAULT_FPS,
                    'auto_extract' => 1,
                    'cdn_server' => self::DEFAULT_CDN_SERVER,
                    'created_at' => $createdAt,
                    'updated_at' => $updatedAt,
                ]);

                $newUserId = (int) $this->pdo->lastInsertId();
                $seenEmails[$emailKey] = true;
                $seenNames[$nameKey] = true;

                if (
                    $insertHistoryStmt !== null
                    && ! empty($user['is_non_standard_vip'])
                    && $vipPlanId !== null
                ) {
                    $metaPayload = [
                        'source' => 'xenforo_api',
                        'xf_user_id' => $user['xf_user_id'] ?? null,
                        'xf_group_id' => $user['matched_group_id'] ?? null,
                    ];
                    if (! empty($user['vip_billing_cycle'])) {
                        $metaPayload['billing_cycle'] = (string) $user['vip_billing_cycle'];
                    }
                    $meta = json_encode($metaPayload, JSON_UNESCAPED_UNICODE);

                    $insertHistoryStmt->execute([
                        'user_id' => $newUserId,
                        'vip_plan_id' => $vipPlanId,
                        'previous_plan_id' => null,
                        'actor_id' => null,
                        'action' => 'assigned',
                        'transfer_mode' => 'keep_usage',
                        'starts_at' => $vipStartsAt,
                        'expires_at' => $vipExpiresAt,
                        'previous_expires_at' => null,
                        'meta' => $meta !== false ? $meta : null,
                        'note' => (string) ($user['vip_notes'] ?? 'XenForo aktarımı'),
                        'created_at' => $nowStr,
                        'updated_at' => $nowStr,
                    ]);
                    $historyCount++;
                }

                $inserted[] = [
                    'new_user_id' => $newUserId,
                    'xf_user_id' => $user['xf_user_id'] ?? null,
                    'name' => (string) $user['name'],
                    'email' => $emailKey,
                    'vip_plan' => (string) ($user['vip_plan'] ?? 'Standart Üye'),
                    'vip_billing_cycle' => $vipPlanId !== null ? ($user['vip_billing_cycle'] ?? null) : null,
                    'vip_starts_at' => $vipStartsAt,
                    'vip_expires_at' => $vipExpiresAt,
                    'password_mode' => $passwordMode,
                ];
            }

            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        return [
            'inserted' => $inserted,
            'skipped_at_commit' => $skippedAtCommit,
            'inserted_count' => count($inserted),
            'history_count' => $historyCount,
            'preserved_password_count' => $preservedPasswordCount,
            'random_password_count' => $randomPasswordCount,
        ];
    }
}
