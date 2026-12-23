<?php

declare(strict_types=1);

require_once __DIR__.'/../src/XenForoClient.php';
require_once __DIR__.'/../src/XenForoDatabase.php';
require_once __DIR__.'/../src/TargetDatabase.php';
require_once __DIR__.'/../src/MigrationPlanner.php';

$passed = 0;

function assertSameValue(mixed $expected, mixed $actual, string $label): void
{
    global $passed;
    if ($expected !== $actual) {
        fwrite(STDERR, "[FAIL] {$label}\n  Expected: ".json_encode($expected, JSON_UNESCAPED_UNICODE)."\n  Actual:   ".json_encode($actual, JSON_UNESCAPED_UNICODE)."\n");
        exit(1);
    }
    $passed++;
}

function assertTrue(bool $condition, string $label): void
{
    global $passed;
    if (! $condition) {
        fwrite(STDERR, "[FAIL] {$label}\n");
        exit(1);
    }
    $passed++;
}

$now = new DateTimeImmutable('2026-12-20 12:00:00', new DateTimeZone('UTC'));

$vipPlans = [
    ['id' => 1, 'name' => 'Standart Üye', 'slug' => 'standart-uye', 'duration_days' => null, 'is_lifetime' => true, 'monthly_price' => 0, 'is_active' => true, 'sort_order' => 1],
    ['id' => 2, 'name' => 'Gold VIP', 'slug' => 'gold-vip', 'duration_days' => 30, 'is_lifetime' => false, 'monthly_price' => 100, 'is_active' => true, 'sort_order' => 2],
    ['id' => 3, 'name' => 'Lifetime VIP', 'slug' => 'lifetime-vip', 'duration_days' => null, 'is_lifetime' => true, 'monthly_price' => 500, 'is_active' => true, 'sort_order' => 3],
];

$xfUsers = [
    // Valid standard user
    ['user_id' => 10, 'username' => 'Ali', 'email' => 'Ali@Example.com', 'user_state' => 'valid', 'is_banned' => false, 'user_group_id' => 2, 'secondary_group_ids' => [2], 'register_date' => 1700000000, 'avatar_url' => 'https://forum.test/avatars/ali.png'],
    // Multi-group user: primary 2 (low prio), secondary 5 (Gold, prio 20) & 6 (Lifetime, prio 50)
    ['user_id' => 11, 'username' => 'Veli', 'email' => 'veli@example.com', 'user_state' => 'valid', 'is_banned' => false, 'user_group_id' => 2, 'secondary_group_ids' => [5, 6], 'register_date' => 1700001000, 'avatar_url' => 'https://forum.test/'.str_repeat('a', 260).'.png'],
    // Group 5 only -> Gold VIP with plan_default (30 days)
    ['user_id' => 12, 'username' => 'Ayse', 'email' => 'ayse@example.com', 'user_state' => 'valid', 'is_banned' => false, 'user_group_id' => 5, 'secondary_group_ids' => [], 'register_date' => 1700002000, 'avatar_url' => ''],
    // Custom days rule (group 7)
    ['user_id' => 13, 'username' => 'Fatma', 'email' => 'fatma@example.com', 'user_state' => 'valid', 'is_banned' => false, 'user_group_id' => 7, 'secondary_group_ids' => [], 'register_date' => 0, 'avatar_url' => ''],
    // Banned user -> skipped
    ['user_id' => 14, 'username' => 'BanliKisi', 'email' => 'banli@example.com', 'user_state' => 'valid', 'is_banned' => true, 'user_group_id' => 2, 'secondary_group_ids' => []],
    // Unverified email -> skipped
    ['user_id' => 15, 'username' => 'Onaysiz', 'email' => 'onaysiz@example.com', 'user_state' => 'email_confirm', 'is_banned' => false, 'user_group_id' => 2, 'secondary_group_ids' => []],
    // Invalid email -> skipped
    ['user_id' => 16, 'username' => 'BozukMail', 'email' => 'not-an-email', 'user_state' => 'valid', 'is_banned' => false, 'user_group_id' => 2, 'secondary_group_ids' => []],
    // Group skip rule (group 9 has prio 99 -> beats group 5)
    ['user_id' => 17, 'username' => 'AtlananGrup', 'email' => 'grup@example.com', 'user_state' => 'valid', 'is_banned' => false, 'user_group_id' => 5, 'secondary_group_ids' => [9]],
    // Existing DB email conflict (case-insensitive)
    ['user_id' => 18, 'username' => 'YeniAd', 'email' => 'EXISTING@EXAMPLE.COM', 'user_state' => 'valid', 'is_banned' => false, 'user_group_id' => 2, 'secondary_group_ids' => []],
    // Existing DB username conflict (case-insensitive)
    ['user_id' => 19, 'username' => 'mevcutuye', 'email' => 'unique19@example.com', 'user_state' => 'valid', 'is_banned' => false, 'user_group_id' => 2, 'secondary_group_ids' => []],
    // Duplicate email within XenForo batch
    ['user_id' => 20, 'username' => 'AliKopya', 'email' => 'ali@example.com', 'user_state' => 'valid', 'is_banned' => false, 'user_group_id' => 2, 'secondary_group_ids' => []],
    // Duplicate username within XenForo batch
    ['user_id' => 21, 'username' => 'VELI', 'email' => 'veli2@example.com', 'user_state' => 'valid', 'is_banned' => false, 'user_group_id' => 2, 'secondary_group_ids' => []],
];

// 1. Test discoverGroups
$discovered = MigrationPlanner::discoverGroups($xfUsers, [2 => 'Registered', 5 => 'Gold']);
$byId = [];
foreach ($discovered as $g) {
    $byId[$g['group_id']] = $g;
}
assertSameValue('Registered', $byId[2]['api_title'], 'API title merged for group 2');
assertSameValue('Gold', $byId[5]['api_title'], 'API title merged for group 5');
assertSameValue(null, $byId[6]['api_title'], 'Missing API title is null for group 6');
assertSameValue(1, $byId[6]['secondary_count'], 'Group 6 secondary count');
assertSameValue(0, $byId[6]['primary_count'], 'Group 6 primary count');
// User 10 has primary=2 and secondary=[2], must not double count.
assertSameValue(0, $byId[2]['secondary_count'], 'Primary group duplicated in secondary_group_ids not double counted');
assertSameValue(6, $byId[2]['eligible_users'], 'Eligible user count for group 2 excludes banned/unverified/invalid email');

// 2. Test buildDryRunPlan
$existing = [
    'emails' => ['existing@example.com' => true],
    'names' => ['mevcutuye' => true],
];

$rules = [
    5 => ['group_id' => 5, 'action' => 'map', 'vip_plan_id' => 2, 'duration_mode' => 'plan_default', 'custom_days' => 0, 'priority' => 20],
    6 => ['group_id' => 6, 'action' => 'map', 'vip_plan_id' => 3, 'duration_mode' => 'unlimited', 'custom_days' => 0, 'priority' => 50],
    7 => ['group_id' => 7, 'action' => 'map', 'vip_plan_id' => 2, 'duration_mode' => 'custom_days', 'custom_days' => 15, 'priority' => 10],
    9 => ['group_id' => 9, 'action' => 'skip', 'vip_plan_id' => 0, 'duration_mode' => 'unlimited', 'custom_days' => 0, 'priority' => 99],
];

$plan = MigrationPlanner::buildDryRunPlan($xfUsers, $existing, $vipPlans, $rules, ['use_xf_avatar' => true], $now);

assertSameValue(12, $plan['counts']['total_fetched'], 'total_fetched');
assertSameValue(4, $plan['counts']['ready'], 'ready count');
assertSameValue(8, $plan['counts']['skipped'], 'skipped count');
assertSameValue(1, $plan['counts']['banned'], 'banned count');
assertSameValue(1, $plan['counts']['unverified_email'], 'unverified_email count');
assertSameValue(1, $plan['counts']['invalid_email'], 'invalid_email count');
assertSameValue(1, $plan['counts']['group_skipped'], 'group_skipped count');
assertSameValue(1, $plan['counts']['duplicate_email_db'], 'duplicate_email_db count');
assertSameValue(1, $plan['counts']['duplicate_name_db'], 'duplicate_name_db count');
assertSameValue(2, $plan['counts']['duplicate_in_batch'], 'duplicate_in_batch count');

$readyByXfId = [];
foreach ($plan['ready'] as $r) {
    $readyByXfId[$r['xf_user_id']] = $r;
}

assertSameValue('Standart Üye', $readyByXfId[10]['vip_plan'], 'Unmapped group defaults to Standart Üye');
assertSameValue(false, $readyByXfId[10]['is_non_standard_vip'], 'Standard plan flagged correctly');
assertSameValue('https://forum.test/avatars/ali.png', $readyByXfId[10]['avatar_url'], 'Valid XF avatar used when enabled');
assertSameValue('ali@example.com', $readyByXfId[10]['email'], 'Email lowercased');

assertSameValue('Lifetime VIP', $readyByXfId[11]['vip_plan'], 'Highest priority group wins');
assertSameValue(null, $readyByXfId[11]['vip_expires_at'], 'Unlimited expiry is null');
assertSameValue(MigrationPlanner::DEFAULT_AVATAR_URL, $readyByXfId[11]['avatar_url'], 'Overlong XF avatar falls back to default');

assertSameValue('Gold VIP', $readyByXfId[12]['vip_plan'], 'Gold VIP mapped');
assertSameValue('2027-01-19 12:00:00', $readyByXfId[12]['vip_expires_at'], 'plan_default adds 30 days');
assertSameValue(true, $readyByXfId[12]['is_non_standard_vip'], 'Non-standard VIP flagged true');

assertSameValue('2027-01-04 12:00:00', $readyByXfId[13]['vip_expires_at'], 'custom_days adds 15 days');
assertSameValue('2026-12-20 12:00:00', $readyByXfId[13]['created_at'], 'register_date=0 falls back to now');

// Default avatar option off
$planDefaultAvatar = MigrationPlanner::buildDryRunPlan($xfUsers, $existing, $vipPlans, $rules, ['use_xf_avatar' => false], $now);
assertSameValue(MigrationPlanner::DEFAULT_AVATAR_URL, $planDefaultAvatar['ready'][0]['avatar_url'], 'Default avatar when use_xf_avatar is false');
assertTrue($plan['preview_hash'] !== $planDefaultAvatar['preview_hash'], 'preview_hash changes when options change');

// 3. Test TargetDatabase on in-memory SQLite (zero touch to live MySQL!)
$pdo = new PDO('sqlite::memory:');
$pdo->exec('
    CREATE TABLE vip_plans (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT NOT NULL,
        slug TEXT NOT NULL UNIQUE,
        duration_days INTEGER NULL,
        is_lifetime INTEGER NOT NULL DEFAULT 0,
        monthly_price INTEGER NOT NULL DEFAULT 0,
        is_active INTEGER NOT NULL DEFAULT 1,
        sort_order INTEGER NOT NULL DEFAULT 0
    );
    CREATE TABLE users (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT NOT NULL,
        email TEXT NOT NULL UNIQUE,
        email_verified_at TEXT NULL,
        password TEXT NOT NULL,
        role TEXT NOT NULL DEFAULT "user",
        is_super_admin INTEGER NOT NULL DEFAULT 0,
        admin_status TEXT NOT NULL DEFAULT "active",
        hierarchy_level INTEGER NOT NULL DEFAULT 0,
        vip_plan TEXT NOT NULL DEFAULT "Premium",
        vip_plan_id INTEGER NULL,
        vip_starts_at TEXT NULL,
        vip_expires_at TEXT NULL,
        vip_status TEXT NOT NULL DEFAULT "none",
        vip_billing_cycle TEXT NULL,
        vip_is_installment INTEGER NOT NULL DEFAULT 0,
        vip_bonus_convert INTEGER NOT NULL DEFAULT 0,
        vip_bonus_request INTEGER NOT NULL DEFAULT 0,
        vip_bonus_download INTEGER NOT NULL DEFAULT 0,
        vip_notes TEXT NULL,
        avatar_url TEXT NULL,
        default_format TEXT NOT NULL DEFAULT "EAC3 5.1 / AC3",
        default_fps TEXT NOT NULL DEFAULT "23.976 FPS (BluRay)",
        auto_extract INTEGER NOT NULL DEFAULT 1,
        cdn_server TEXT NOT NULL DEFAULT "İstanbul / Avrupa CDN",
        remember_token TEXT NULL,
        created_at TEXT NULL,
        updated_at TEXT NULL
    );
    CREATE TABLE vip_subscriptions_history (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER NOT NULL,
        vip_plan_id INTEGER NULL,
        previous_plan_id INTEGER NULL,
        actor_id INTEGER NULL,
        action TEXT NOT NULL,
        transfer_mode TEXT NULL,
        starts_at TEXT NULL,
        expires_at TEXT NULL,
        previous_expires_at TEXT NULL,
        meta TEXT NULL,
        note TEXT NULL,
        created_at TEXT NULL,
        updated_at TEXT NULL
    );
');

foreach ($vipPlans as $vp) {
    $stmt = $pdo->prepare('INSERT INTO vip_plans (id, name, slug, duration_days, is_lifetime, monthly_price, is_active, sort_order) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
    $stmt->execute([$vp['id'], $vp['name'], $vp['slug'], $vp['duration_days'], $vp['is_lifetime'] ? 1 : 0, $vp['monthly_price'], $vp['is_active'] ? 1 : 0, $vp['sort_order']]);
}

// Pre-existing user row (also simulate race-condition row for ali@example.com)
$pdo->exec('INSERT INTO users (name, email, password, vip_plan, vip_plan_id, vip_status) VALUES ("MevcutUye", "existing@example.com", "KEEP_ME", "Standart Üye", 1, "active")');
$pdo->exec('INSERT INTO users (name, email, password, vip_plan, vip_plan_id, vip_status) VALUES ("RaceUser", "ali@example.com", "RACE_KEEP", "Standart Üye", 1, "active")');

$targetDb = new TargetDatabase($pdo);
$check = $targetDb->testConnection();
assertSameValue(2, $check['users_count'], 'testConnection counts existing users');
assertSameValue(1, $check['default_plan_id'], 'testConnection resolves standart-uye id');
assertSameValue(true, $check['has_vip_history_table'], 'testConnection detects vip_subscriptions_history');

$result = $targetDb->insertUsers($plan['ready'], true);
assertSameValue(3, $result['inserted_count'], 'Race duplicate skipped, other 3 inserted');
assertSameValue(1, count($result['skipped_at_commit']), '1 skipped at commit');
assertSameValue(3, $result['history_count'], 'History rows written for 3 non-standard VIP users');

// Verify pre-existing rows completely untouched
$existingHash = $pdo->query('SELECT password FROM users WHERE email = "existing@example.com"')->fetchColumn();
assertSameValue('KEEP_ME', $existingHash, 'Pre-existing user untouched');
$raceHash = $pdo->query('SELECT password FROM users WHERE email = "ali@example.com"')->fetchColumn();
assertSameValue('RACE_KEEP', $raceHash, 'Race-condition user untouched');

// Verify inserted user compatibility
$ayse = $pdo->query('SELECT * FROM users WHERE email = "ayse@example.com"')->fetch(PDO::FETCH_ASSOC);
assertSameValue('user', $ayse['role'], 'Role is always user');
assertSameValue(0, (int) $ayse['is_super_admin'], 'is_super_admin is 0');
assertSameValue('active', $ayse['vip_status'], 'vip_status is active');
assertSameValue('Gold VIP', $ayse['vip_plan'], 'vip_plan name matches');
assertSameValue(2, (int) $ayse['vip_plan_id'], 'vip_plan_id matches');
assertSameValue(0, (int) $ayse['vip_is_installment'], 'vip_is_installment is 0');
assertSameValue('2027-01-19 12:00:00', $ayse['vip_expires_at'], 'vip_expires_at stored');
assertTrue(str_starts_with((string) $ayse['password'], '$2y$'), 'Password is valid $2y$ bcrypt hash');
assertTrue($ayse['email_verified_at'] !== null && $ayse['email_verified_at'] !== '', 'email_verified_at populated');

// Verify vip_subscriptions_history row
$hist = $pdo->query('SELECT * FROM vip_subscriptions_history WHERE user_id = '.(int) $ayse['id'])->fetch(PDO::FETCH_ASSOC);
assertSameValue('assigned', $hist['action'], 'History action is assigned');
assertSameValue('keep_usage', $hist['transfer_mode'], 'History transfer_mode is keep_usage');
$meta = json_decode((string) $hist['meta'], true);
assertSameValue('xenforo_api', $meta['source'], 'History meta source');
assertSameValue(12, $meta['xf_user_id'], 'History meta xf_user_id');

// 4. Test standard user does NOT create history row
$stdUser = [
    'xf_user_id' => 99,
    'name' => 'StdOnly',
    'email' => 'stdonly@example.com',
    'group_ids' => [2],
    'matched_group_id' => null,
    'vip_plan_id' => 1,
    'vip_plan' => 'Standart Üye',
    'vip_starts_at' => '2026-12-20 12:00:00',
    'vip_expires_at' => null,
    'is_non_standard_vip' => false,
    'vip_notes' => 'XenForo aktarımı (XF ID: #99)',
    'avatar_url' => MigrationPlanner::DEFAULT_AVATAR_URL,
    'created_at' => '2026-12-20 12:00:00',
    'email_verified_at' => '2026-12-20 12:00:00',
    'updated_at' => '2026-12-20 12:00:00',
];
$resStd = $targetDb->insertUsers([$stdUser], true);
assertSameValue(1, $resStd['inserted_count'], 'Standard user inserted');
assertSameValue(0, $resStd['history_count'], 'No history row written for default Standart Üye');

// 5. Test full rollback on DB error (e.g., trigger abort on second user)
$pdo->exec('CREATE TRIGGER block_boom BEFORE INSERT ON users WHEN NEW.email = "boom@example.com" BEGIN SELECT RAISE(ABORT, "Simulated failure"); END;');
$countBefore = (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
$rolledBack = false;
try {
    $targetDb->insertUsers([
        array_merge($stdUser, ['xf_user_id' => 101, 'name' => 'RollbackOne', 'email' => 'rb1@example.com']),
        array_merge($stdUser, ['xf_user_id' => 102, 'name' => 'RollbackBoom', 'email' => 'boom@example.com']),
    ], true);
} catch (Throwable) {
    $rolledBack = true;
}
$countAfter = (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
assertTrue($rolledBack, 'DB error throws exception');
assertSameValue($countBefore, $countAfter, 'Transaction rolled back cleanly (first row not persisted)');

// 6. Test XenForoDatabase end-to-end on in-memory SQLite (bcrypt preservation, groups, upgrades)
$xfPdo = new PDO('sqlite::memory:');
$xfPdo->exec('
    CREATE TABLE xf_user (
        user_id INTEGER PRIMARY KEY,
        username TEXT NOT NULL,
        email TEXT NOT NULL,
        user_state TEXT NOT NULL,
        is_banned INTEGER NOT NULL DEFAULT 0,
        user_group_id INTEGER NOT NULL DEFAULT 2,
        secondary_group_ids TEXT NOT NULL DEFAULT "",
        register_date INTEGER NOT NULL DEFAULT 0
    );
    CREATE TABLE xf_user_authenticate (
        user_id INTEGER PRIMARY KEY,
        scheme_class TEXT NOT NULL,
        data BLOB NULL
    );
    CREATE TABLE xf_user_group (
        user_group_id INTEGER PRIMARY KEY,
        title TEXT NOT NULL
    );
    CREATE TABLE xf_user_upgrade (
        user_upgrade_id INTEGER PRIMARY KEY,
        extra_group_ids TEXT NOT NULL DEFAULT ""
    );
    CREATE TABLE xf_user_upgrade_active (
        user_upgrade_record_id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER NOT NULL,
        user_upgrade_id INTEGER NOT NULL,
        extra BLOB NULL,
        start_date INTEGER NOT NULL DEFAULT 0,
        end_date INTEGER NOT NULL DEFAULT 0
    );
');

$xfPdo->exec("INSERT INTO xf_user_group (user_group_id, title) VALUES (2, 'Kayıtlı Üye'), (5, 'Gold Destekçi'), (6, 'Ömür Boyu VIP')");
$xfPdo->exec("INSERT INTO xf_user_upgrade (user_upgrade_id, extra_group_ids) VALUES (1, '5'), (2, '6')");

$xfPdo->exec("
    INSERT INTO xf_user (user_id, username, email, user_state, is_banned, user_group_id, secondary_group_ids, register_date) VALUES
    (201, 'BcryptUye', 'bcrypt@example.com', 'valid', 0, 2, '5', 1700000000),
    (202, 'EskiHashUye', 'legacy@example.com', 'valid', 0, 2, '6', 1700001000)
");

$realBcrypt = password_hash('ForumSifre123!', PASSWORD_BCRYPT, ['cost' => 10]);
$stmtAuth = $xfPdo->prepare('INSERT INTO xf_user_authenticate (user_id, scheme_class, data) VALUES (?, ?, ?)');
$stmtAuth->execute([201, 'XF:Core12', serialize(['hash' => $realBcrypt])]);
$stmtAuth->execute([202, 'XF:Core', serialize(['hash' => hash('sha256', 'old'), 'salt' => 'xyz'])]);

$timedStart = 1766188800; // 2025-12-20 00:00:00 UTC
$timedEnd = 1800000000;   // 2027-01-15 08:00:00 UTC
$stmtUpg = $xfPdo->prepare('INSERT INTO xf_user_upgrade_active (user_id, user_upgrade_id, extra, start_date, end_date) VALUES (?, ?, ?, ?, ?)');
$stmtUpg->execute([201, 1, serialize(['extra_group_ids' => [5]]), $timedStart, $timedEnd]);
// Empty extra falls back to xf_user_upgrade.extra_group_ids = '6', end_date = 0 (permanent)
$stmtUpg->execute([202, 2, '', $timedStart, 0]);

$xfDb = new XenForoDatabase($xfPdo, 'xf_');
$xfCheck = $xfDb->testConnection();
assertSameValue(2, $xfCheck['total_users'], 'XF DB total_users');
assertSameValue(2, $xfCheck['eligible_users'], 'XF DB eligible_users');
assertSameValue(3, $xfCheck['groups_count'], 'XF DB groups_count');
assertSameValue(2, $xfCheck['active_upgrades_count'], 'XF DB active_upgrades_count');
assertSameValue(1, $xfCheck['password_schemes']['XF:Core12'], 'XF:Core12 count');
assertSameValue(1, $xfCheck['password_schemes']['XF:Core'], 'XF:Core count');

$fetched = $xfDb->fetchAllUsersAndGroups();
assertSameValue('Gold Destekçi', $fetched['group_names'][5], 'Real group title loaded from xf_user_group');
assertSameValue(1, $fetched['stats']['bcrypt_compatible'], '1 bcrypt compatible user');
assertSameValue(1, $fetched['stats']['reset_required'], '1 reset required user');

$xfRules = [
    5 => ['group_id' => 5, 'action' => 'map', 'vip_plan_id' => 2, 'duration_mode' => 'xf_upgrade_end', 'custom_days' => 0, 'priority' => 20],
    6 => ['group_id' => 6, 'action' => 'map', 'vip_plan_id' => 3, 'duration_mode' => 'xf_upgrade_end', 'custom_days' => 0, 'priority' => 30],
];

$xfPlan = MigrationPlanner::buildDryRunPlan($fetched['users'], ['emails' => [], 'names' => []], $vipPlans, $xfRules, [], $now);
assertSameValue(2, $xfPlan['counts']['ready'], 'XF DB ready count');
assertSameValue(1, $xfPlan['counts']['password_preserved'], 'XF DB password_preserved count');
assertSameValue(1, $xfPlan['counts']['password_reset_required'], 'XF DB password_reset_required count');

$sanitized = MigrationPlanner::sanitizePreviewForClient($xfPlan);
assertTrue(! array_key_exists('password_hash', $sanitized['ready'][0]), 'sanitizePreviewForClient strips password_hash');
assertSameValue(true, $sanitized['ready'][0]['password_preserved'], 'password_preserved flag remains in sanitized preview');

$xfInsert = $targetDb->insertUsers($xfPlan['ready'], true);
assertSameValue(2, $xfInsert['inserted_count'], 'Both XF DB users inserted');
assertSameValue(1, $xfInsert['preserved_password_count'], '1 password preserved on insert');
assertSameValue(1, $xfInsert['random_password_count'], '1 random password generated on insert');

$bcryptRow = $pdo->query('SELECT * FROM users WHERE email = "bcrypt@example.com"')->fetch(PDO::FETCH_ASSOC);
assertTrue(password_verify('ForumSifre123!', (string) $bcryptRow['password']), 'Preserved XenForo bcrypt password verifies directly!');
assertSameValue('2027-01-15 08:00:00', $bcryptRow['vip_expires_at'], 'Timed upgrade end_date mapped via xf_upgrade_end');
assertSameValue('2025-12-20 00:00:00', $bcryptRow['vip_starts_at'], 'Upgrade start_date mapped via xf_upgrade_end');

$legacyRow = $pdo->query('SELECT * FROM users WHERE email = "legacy@example.com"')->fetch(PDO::FETCH_ASSOC);
assertTrue(str_starts_with((string) $legacyRow['password'], '$2y$'), 'Legacy hash replaced with valid $2y$ bcrypt hash');
assertSameValue(null, $legacyRow['vip_expires_at'], 'Permanent upgrade end_date=0 maps to null (unlimited)');

// 5. Test multi-cycle pricing_options & vip_billing_cycle persistence (e.g., V.I.P Elmas 6 Aylık vs 12 Aylık)
$cyclePdo = new PDO('sqlite::memory:');
$cyclePdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$cyclePdo->exec('
    CREATE TABLE vip_plans (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT NOT NULL,
        slug TEXT NOT NULL UNIQUE,
        duration_days INTEGER NULL,
        is_lifetime INTEGER NOT NULL DEFAULT 0,
        monthly_price INTEGER NOT NULL DEFAULT 0,
        yearly_price INTEGER NOT NULL DEFAULT 0,
        pricing_options TEXT NULL,
        is_active INTEGER NOT NULL DEFAULT 1,
        sort_order INTEGER NOT NULL DEFAULT 0
    );
    CREATE TABLE users (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT NOT NULL,
        email TEXT NOT NULL UNIQUE,
        email_verified_at TEXT NULL,
        password TEXT NOT NULL,
        role TEXT NOT NULL DEFAULT "user",
        is_super_admin INTEGER NOT NULL DEFAULT 0,
        admin_status TEXT NOT NULL DEFAULT "active",
        hierarchy_level INTEGER NOT NULL DEFAULT 0,
        vip_plan TEXT NOT NULL DEFAULT "Premium",
        vip_plan_id INTEGER NULL,
        vip_starts_at TEXT NULL,
        vip_expires_at TEXT NULL,
        vip_status TEXT NOT NULL DEFAULT "none",
        vip_billing_cycle TEXT NULL,
        vip_is_installment INTEGER NOT NULL DEFAULT 0,
        vip_bonus_convert INTEGER NOT NULL DEFAULT 0,
        vip_bonus_request INTEGER NOT NULL DEFAULT 0,
        vip_bonus_download INTEGER NOT NULL DEFAULT 0,
        vip_notes TEXT NULL,
        avatar_url TEXT NULL,
        default_format TEXT NOT NULL DEFAULT "mp4",
        default_fps INTEGER NOT NULL DEFAULT 25,
        auto_extract INTEGER NOT NULL DEFAULT 1,
        cdn_server TEXT NOT NULL DEFAULT "tr",
        created_at TEXT NULL,
        updated_at TEXT NULL
    );
    CREATE TABLE vip_subscriptions_history (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER NOT NULL,
        vip_plan_id INTEGER NULL,
        previous_plan_id INTEGER NULL,
        actor_id INTEGER NULL,
        action TEXT NOT NULL,
        transfer_mode TEXT NULL,
        starts_at TEXT NULL,
        expires_at TEXT NULL,
        previous_expires_at TEXT NULL,
        meta TEXT NULL,
        note TEXT NULL,
        created_at TEXT NULL,
        updated_at TEXT NULL
    );
');

$cyclePdo->prepare('INSERT INTO vip_plans (id, name, slug, duration_days, is_lifetime, monthly_price, yearly_price, pricing_options, is_active, sort_order) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
    ->execute([1, 'Standart Üye', 'standart-uye', null, 1, 0, 0, json_encode(['1' => null, '3' => null, '6' => null, '12' => null, 'lifetime' => 0]), 1, 1]);
$cyclePdo->prepare('INSERT INTO vip_plans (id, name, slug, duration_days, is_lifetime, monthly_price, yearly_price, pricing_options, is_active, sort_order) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
    ->execute([3, 'V.I.P Elmas Üyelik', 'vip-elmas', 365, 0, 0, 5000, json_encode(['1' => null, '3' => null, '6' => 2000, '12' => 5000, 'lifetime' => null]), 1, 3]);

$cycleTargetDb = new TargetDatabase($cyclePdo);
$loadedPlans = $cycleTargetDb->getVipPlans();
assertSameValue(2, count($loadedPlans[1]['cycles']), 'Elmas plan exposes 2 cycles (6 and 12)');
assertSameValue('6', $loadedPlans[1]['cycles'][0]['key'], 'First Elmas cycle is 6');
assertSameValue('12', $loadedPlans[1]['cycles'][1]['key'], 'Second Elmas cycle is 12');

$cycleUsers = [
    ['user_id' => 101, 'username' => 'Elmas6User', 'email' => 'elmas6@example.com', 'user_state' => 'valid', 'is_banned' => false, 'user_group_id' => 10, 'secondary_group_ids' => [], 'register_date' => 1766200000],
    ['user_id' => 102, 'username' => 'Elmas12User', 'email' => 'elmas12@example.com', 'user_state' => 'valid', 'is_banned' => false, 'user_group_id' => 11, 'secondary_group_ids' => [], 'register_date' => 1766200000],
];
$cycleRules = [
    10 => ['group_id' => 10, 'action' => 'map', 'vip_plan_id' => 3, 'vip_billing_cycle' => '6', 'duration_mode' => 'plan_default', 'custom_days' => 0, 'priority' => 10],
    11 => ['group_id' => 11, 'action' => 'map', 'vip_plan_id' => 3, 'vip_billing_cycle' => '12', 'duration_mode' => 'plan_default', 'custom_days' => 0, 'priority' => 10],
];
$cycleDryPlan = MigrationPlanner::buildDryRunPlan($cycleUsers, ['emails' => [], 'names' => []], $loadedPlans, $cycleRules, [], $now);
assertSameValue('6', $cycleDryPlan['ready'][0]['vip_billing_cycle'], '6-month Elmas user gets vip_billing_cycle=6');
assertSameValue('2027-06-20 12:00:00', $cycleDryPlan['ready'][0]['vip_expires_at'], '6-month cycle adds 6 months');
assertSameValue('12', $cycleDryPlan['ready'][1]['vip_billing_cycle'], '12-month Elmas user gets vip_billing_cycle=12');
assertSameValue('2027-12-20 12:00:00', $cycleDryPlan['ready'][1]['vip_expires_at'], '12-month cycle adds 12 months');
assertSameValue(1, $cycleDryPlan['vip_distribution']['V.I.P Elmas Üyelik (6 Aylık)'] ?? 0, 'Distribution splits 6 Aylık');
assertSameValue(1, $cycleDryPlan['vip_distribution']['V.I.P Elmas Üyelik (12 Aylık)'] ?? 0, 'Distribution splits 12 Aylık');

$cycleTargetDb->insertUsers($cycleDryPlan['ready'], true);
$elmas6Row = $cyclePdo->query('SELECT vip_plan, vip_billing_cycle FROM users WHERE email = "elmas6@example.com"')->fetch(PDO::FETCH_ASSOC);
assertSameValue('V.I.P Elmas Üyelik', $elmas6Row['vip_plan'], 'DB vip_plan stores base plan name');
assertSameValue('6', $elmas6Row['vip_billing_cycle'], 'DB vip_billing_cycle stores 6');
$elmas6HistMeta = json_decode((string) $cyclePdo->query('SELECT meta FROM vip_subscriptions_history LIMIT 1')->fetchColumn(), true);
assertSameValue('6', $elmas6HistMeta['billing_cycle'] ?? null, 'History meta stores billing_cycle=6');

echo "OK: All {$passed} assertions passed.\n";
