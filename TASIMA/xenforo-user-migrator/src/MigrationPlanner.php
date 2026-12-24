<?php

declare(strict_types=1);

final class MigrationPlanner
{
    public const DEFAULT_AVATAR_URL = '/assets/images/d504ae5316acbd04.png';

    /**
     * Discovers all unique primary/secondary XenForo group IDs seen across fetched users.
     *
     * @param  list<array<string, mixed>>  $xfUsers
     * @param  array<int, string>  $apiGroupNames
     * @return list<array{
     *     group_id: int,
     *     api_title: string|null,
     *     total_users: int,
     *     eligible_users: int,
     *     primary_count: int,
     *     secondary_count: int,
     *     samples: list<string>
     * }>
     */
    public static function discoverGroups(array $xfUsers, array $apiGroupNames = []): array
    {
        $groups = [];

        foreach ($xfUsers as $user) {
            $username = trim((string) ($user['username'] ?? ''));
            $isEligible = self::isUserBasicallyEligible($user);

            $primaryId = (int) ($user['user_group_id'] ?? 0);
            $secondaryIds = [];
            if (isset($user['secondary_group_ids']) && is_array($user['secondary_group_ids'])) {
                foreach ($user['secondary_group_ids'] as $sid) {
                    $sidInt = (int) $sid;
                    if ($sidInt > 0 && $sidInt !== $primaryId) {
                        $secondaryIds[$sidInt] = $sidInt;
                    }
                }
            }

            if ($primaryId > 0) {
                self::recordGroupHit($groups, $primaryId, $apiGroupNames, $isEligible, true, $username);
            }

            foreach ($secondaryIds as $sidInt) {
                self::recordGroupHit($groups, $sidInt, $apiGroupNames, $isEligible, false, $username);
            }
        }

        ksort($groups);

        return array_values($groups);
    }

    /**
     * Builds a deterministic dry-run migration plan without writing to any database.
     *
     * @param  list<array<string, mixed>>  $xfUsers
     * @param  array{emails: array<string, true>, names: array<string, true>}  $existingIdentities
     * @param  list<array<string, mixed>>  $vipPlans
     * @param  array<int|string, array<string, mixed>>  $groupRules
     * @param  array{use_xf_avatar?: bool}  $options
     * @return array{
     *     counts: array<string, int>,
     *     vip_distribution: array<string, int>,
     *     ready: list<array<string, mixed>>,
     *     skipped: list<array<string, mixed>>,
     *     preview_hash: string
     * }
     */
    public static function buildDryRunPlan(
        array $xfUsers,
        array $existingIdentities,
        array $vipPlans,
        array $groupRules,
        array $options = [],
        ?DateTimeImmutable $now = null,
    ): array {
        $now ??= new DateTimeImmutable('now');
        $nowStr = $now->format('Y-m-d H:i:s');
        $useXfAvatar = ! empty($options['use_xf_avatar']);

        $plansById = [];
        foreach ($vipPlans as $plan) {
            $plansById[(int) $plan['id']] = $plan;
        }

        $defaultPlan = TargetDatabase::findDefaultPlan($vipPlans);
        $defaultPlanId = $defaultPlan !== null ? (int) $defaultPlan['id'] : null;

        $normalizedRules = self::normalizeGroupRules($groupRules);

        $seenEmails = [];
        $seenNames = [];

        $ready = [];
        $skipped = [];
        $vipDistribution = [];

        $counts = [
            'total_fetched' => count($xfUsers),
            'ready' => 0,
            'skipped' => 0,
            'banned' => 0,
            'unverified_email' => 0,
            'invalid_email' => 0,
            'invalid_username' => 0,
            'group_skipped' => 0,
            'duplicate_email_db' => 0,
            'duplicate_name_db' => 0,
            'duplicate_in_batch' => 0,
            'password_preserved' => 0,
            'password_reset_required' => 0,
        ];

        $existingEmails = $existingIdentities['emails'] ?? [];
        $existingNames = $existingIdentities['names'] ?? [];

        foreach ($xfUsers as $u) {
            $xfUserId = (int) ($u['user_id'] ?? 0);
            $rawUsername = trim((string) ($u['username'] ?? ''));
            $rawEmail = strtolower(trim((string) ($u['email'] ?? '')));
            $primaryGroupId = (int) ($u['user_group_id'] ?? 0);
            $secondaryGroupIds = self::normalizeSecondaryGroupIds($u['secondary_group_ids'] ?? [], $primaryGroupId);
            $allGroupIds = array_values(array_filter(
                array_merge([$primaryGroupId], $secondaryGroupIds),
                static fn (int $gid): bool => $gid > 0
            ));

            if (! empty($u['is_banned'])) {
                self::pushSkipped($skipped, $counts, $xfUserId, $rawUsername, $rawEmail, $allGroupIds, 'banned', 'Banlı üye');

                continue;
            }

            $userState = (string) ($u['user_state'] ?? '');
            if ($userState !== 'valid') {
                $label = 'E-posta onaysız ('.($userState !== '' ? $userState : 'bilinmiyor').')';
                self::pushSkipped($skipped, $counts, $xfUserId, $rawUsername, $rawEmail, $allGroupIds, 'unverified_email', $label);

                continue;
            }

            if ($rawEmail === '' || filter_var($rawEmail, FILTER_VALIDATE_EMAIL) === false) {
                self::pushSkipped($skipped, $counts, $xfUserId, $rawUsername, $rawEmail, $allGroupIds, 'invalid_email', 'Geçersiz veya boş e-posta');

                continue;
            }

            if ($rawUsername === '') {
                self::pushSkipped($skipped, $counts, $xfUserId, $rawUsername, $rawEmail, $allGroupIds, 'invalid_username', 'Boş kullanıcı adı');

                continue;
            }

            $name = mb_substr($rawUsername, 0, 255, 'UTF-8');
            $nameKey = mb_strtolower($name, 'UTF-8');

            $winningRule = self::resolveWinningRule($primaryGroupId, $secondaryGroupIds, $normalizedRules);

            if ($winningRule !== null && $winningRule['action'] === 'skip') {
                $label = 'Grup kuralı ile hariç tutuldu (Grup #'.$winningRule['group_id'].')';
                self::pushSkipped($skipped, $counts, $xfUserId, $name, $rawEmail, $allGroupIds, 'group_skipped', $label);

                continue;
            }

            if (isset($existingEmails[$rawEmail])) {
                self::pushSkipped($skipped, $counts, $xfUserId, $name, $rawEmail, $allGroupIds, 'duplicate_email_db', "Hedef DB'de aynı e-posta mevcut");

                continue;
            }

            if (isset($existingNames[$nameKey])) {
                self::pushSkipped($skipped, $counts, $xfUserId, $name, $rawEmail, $allGroupIds, 'duplicate_name_db', "Hedef DB'de aynı kullanıcı adı mevcut");

                continue;
            }

            if (isset($seenEmails[$rawEmail]) || isset($seenNames[$nameKey])) {
                self::pushSkipped($skipped, $counts, $xfUserId, $name, $rawEmail, $allGroupIds, 'duplicate_in_batch', 'XenForo listesinde mükerrer kayıt');

                continue;
            }

            $assignedPlan = $defaultPlan;
            $assignedCycle = null;
            $vipStartsAt = $nowStr;
            $vipExpiresAt = null;
            $matchedGroupId = null;

            if ($winningRule !== null && $winningRule['action'] === 'map' && isset($plansById[$winningRule['vip_plan_id']])) {
                $assignedPlan = $plansById[$winningRule['vip_plan_id']];
                $assignedCycle = $winningRule['vip_billing_cycle'];
                $matchedGroupId = $winningRule['group_id'];
                if ($winningRule['duration_mode'] === 'xf_upgrade_end') {
                    $upgradeDates = is_array($u['upgrade_dates'] ?? null) ? $u['upgrade_dates'] : [];
                    $window = $upgradeDates[$matchedGroupId] ?? $upgradeDates['any'] ?? null;
                    if (is_array($window)) {
                        $startTs = (int) ($window['start_date'] ?? 0);
                        $endTs = (int) ($window['end_date'] ?? 0);
                        if ($startTs > 0) {
                            $vipStartsAt = (new DateTimeImmutable('@'.$startTs))->setTimezone($now->getTimezone())->format('Y-m-d H:i:s');
                        }
                        $vipExpiresAt = $endTs > 0
                            ? (new DateTimeImmutable('@'.$endTs))->setTimezone($now->getTimezone())->format('Y-m-d H:i:s')
                            : null;
                    } else {
                        $vipExpiresAt = self::computeExpiry($assignedPlan, 'plan_default', 0, $now, $assignedCycle);
                    }
                } else {
                    $vipExpiresAt = self::computeExpiry(
                        $assignedPlan,
                        $winningRule['duration_mode'],
                        $winningRule['custom_days'],
                        $now,
                        $assignedCycle
                    );
                }
            }

            $assignedPlanId = $assignedPlan !== null ? (int) $assignedPlan['id'] : null;
            $assignedPlanName = $assignedPlan !== null ? (string) $assignedPlan['name'] : 'Standart Üye';
            $isNonStandardVip = $assignedPlanId !== null && $assignedPlanId !== $defaultPlanId;

            $candidateHash = $u['password_hash'] ?? null;
            $passwordPreserved = is_string($candidateHash)
                && strlen($candidateHash) === 60
                && (password_get_info($candidateHash)['algoName'] ?? '') === 'bcrypt';
            $passwordScheme = (string) ($u['password_scheme'] ?? 'none');
            if ($passwordPreserved) {
                $counts['password_preserved']++;
            } else {
                $counts['password_reset_required']++;
            }

            $registerTs = (int) ($u['register_date'] ?? 0);
            $createdAt = $registerTs > 0
                ? (new DateTimeImmutable('@'.$registerTs))->setTimezone($now->getTimezone())->format('Y-m-d H:i:s')
                : $nowStr;

            $avatarUrl = self::DEFAULT_AVATAR_URL;
            if ($useXfAvatar) {
                $xfAvatar = trim((string) ($u['avatar_url'] ?? ''));
                if ($xfAvatar !== '' && mb_strlen($xfAvatar, 'UTF-8') <= 255 && preg_match('#^https?://#i', $xfAvatar)) {
                    $avatarUrl = $xfAvatar;
                }
            }

            $vipNotes = $xfUserId > 0
                ? "XenForo aktarımı (XF ID: #{$xfUserId})"
                : 'XenForo aktarımı';
            if ($matchedGroupId !== null) {
                $vipNotes .= " • Grup #{$matchedGroupId}";
            }

            $seenEmails[$rawEmail] = true;
            $seenNames[$nameKey] = true;

            $counts['ready']++;
            $distLabel = self::formatPlanLabel($assignedPlanName, $assignedCycle);
            $vipDistribution[$distLabel] = ($vipDistribution[$distLabel] ?? 0) + 1;

            $ready[] = [
                'xf_user_id' => $xfUserId,
                'name' => $name,
                'email' => $rawEmail,
                'group_ids' => $allGroupIds,
                'matched_group_id' => $matchedGroupId,
                'vip_plan_id' => $assignedPlanId,
                'vip_plan' => $assignedPlanName,
                'vip_billing_cycle' => $assignedCycle,
                'vip_starts_at' => $assignedPlanId !== null ? $vipStartsAt : null,
                'vip_expires_at' => $vipExpiresAt,
                'is_non_standard_vip' => $isNonStandardVip,
                'vip_notes' => $vipNotes,
                'avatar_url' => $avatarUrl,
                'password_preserved' => $passwordPreserved,
                'password_scheme' => $passwordScheme,
                'password_hash' => $passwordPreserved ? $candidateHash : null,
                'created_at' => $createdAt,
                'email_verified_at' => $createdAt,
                'updated_at' => $nowStr,
            ];
        }

        arsort($vipDistribution);

        $digestItems = array_map(
            static fn (array $r): string => implode('|', [
                (string) $r['xf_user_id'],
                $r['name'],
                $r['email'],
                (string) ($r['vip_plan_id'] ?? ''),
                (string) ($r['vip_billing_cycle'] ?? ''),
                (string) ($r['vip_expires_at'] ?? ''),
                $r['avatar_url'],
                $r['password_preserved'] ? '1' : '0',
            ]),
            $ready
        );
        $previewHash = hash('sha256', json_encode([
            'ready' => $digestItems,
            'counts' => $counts,
            'use_xf_avatar' => $useXfAvatar,
        ], JSON_UNESCAPED_UNICODE) ?: '');

        return [
            'counts' => $counts,
            'vip_distribution' => $vipDistribution,
            'ready' => $ready,
            'skipped' => $skipped,
            'preview_hash' => $previewHash,
        ];
    }

    /**
     * @param  array<string, mixed>  $user
     */
    private static function isUserBasicallyEligible(array $user): bool
    {
        if (! empty($user['is_banned'])) {
            return false;
        }
        if ((string) ($user['user_state'] ?? '') !== 'valid') {
            return false;
        }
        $email = strtolower(trim((string) ($user['email'] ?? '')));

        return $email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
    }

    /**
     * @param  array<int, array{group_id: int, api_title: string|null, total_users: int, eligible_users: int, primary_count: int, secondary_count: int, samples: list<string>}>  $groups
     * @param  array<int, string>  $apiGroupNames
     */
    private static function recordGroupHit(
        array &$groups,
        int $groupId,
        array $apiGroupNames,
        bool $isEligible,
        bool $isPrimary,
        string $username,
    ): void {
        if (! isset($groups[$groupId])) {
            $groups[$groupId] = [
                'group_id' => $groupId,
                'api_title' => $apiGroupNames[$groupId] ?? null,
                'total_users' => 0,
                'eligible_users' => 0,
                'primary_count' => 0,
                'secondary_count' => 0,
                'samples' => [],
            ];
        }

        $groups[$groupId]['total_users']++;
        if ($isEligible) {
            $groups[$groupId]['eligible_users']++;
        }
        if ($isPrimary) {
            $groups[$groupId]['primary_count']++;
        } else {
            $groups[$groupId]['secondary_count']++;
        }
        if ($username !== '' && count($groups[$groupId]['samples']) < 3 && ! in_array($username, $groups[$groupId]['samples'], true)) {
            $groups[$groupId]['samples'][] = $username;
        }
    }

    /**
     * @return list<int>
     */
    private static function normalizeSecondaryGroupIds(mixed $raw, int $primaryGroupId): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $result = [];
        foreach ($raw as $gid) {
            $gidInt = (int) $gid;
            if ($gidInt > 0 && $gidInt !== $primaryGroupId) {
                $result[$gidInt] = $gidInt;
            }
        }

        return array_values($result);
    }

    /**
     * @param  array<int|string, array<string, mixed>>  $groupRules
     * @return array<int, array{group_id: int, action: string, vip_plan_id: int, vip_billing_cycle: string|null, duration_mode: string, custom_days: int, priority: int}>
     */
    private static function normalizeGroupRules(array $groupRules): array
    {
        $normalized = [];

        foreach ($groupRules as $key => $rule) {
            if (! is_array($rule)) {
                continue;
            }

            $groupId = isset($rule['group_id']) ? (int) $rule['group_id'] : (int) $key;
            if ($groupId <= 0) {
                continue;
            }

            $action = (string) ($rule['action'] ?? 'default');
            if ($action !== 'map' && $action !== 'skip') {
                continue;
            }

            $durationMode = (string) ($rule['duration_mode'] ?? 'unlimited');
            if (! in_array($durationMode, ['unlimited', 'plan_default', 'custom_days', 'xf_upgrade_end'], true)) {
                $durationMode = 'unlimited';
            }

            $rawCycle = isset($rule['vip_billing_cycle']) ? (string) $rule['vip_billing_cycle'] : '';
            $billingCycle = in_array($rawCycle, ['1', '3', '6', '12', 'lifetime'], true) ? $rawCycle : null;

            $normalized[$groupId] = [
                'group_id' => $groupId,
                'action' => $action,
                'vip_plan_id' => (int) ($rule['vip_plan_id'] ?? 0),
                'vip_billing_cycle' => $billingCycle,
                'duration_mode' => $durationMode,
                'custom_days' => max(0, (int) ($rule['custom_days'] ?? 0)),
                'priority' => (int) ($rule['priority'] ?? 0),
            ];
        }

        return $normalized;
    }

    /**
     * Resolves winning rule by priority DESC, primary match DESC, group_id ASC.
     *
     * @param  list<int>  $secondaryGroupIds
     * @param  array<int, array{group_id: int, action: string, vip_plan_id: int, vip_billing_cycle: string|null, duration_mode: string, custom_days: int, priority: int}>  $normalizedRules
     * @return array{group_id: int, action: string, vip_plan_id: int, vip_billing_cycle: string|null, duration_mode: string, custom_days: int, priority: int}|null
     */
    private static function resolveWinningRule(
        int $primaryGroupId,
        array $secondaryGroupIds,
        array $normalizedRules,
    ): ?array {
        $candidates = [];

        if ($primaryGroupId > 0 && isset($normalizedRules[$primaryGroupId])) {
            $rule = $normalizedRules[$primaryGroupId];
            $rule['_is_primary'] = 1;
            $candidates[] = $rule;
        }

        foreach ($secondaryGroupIds as $gid) {
            if (isset($normalizedRules[$gid])) {
                $rule = $normalizedRules[$gid];
                $rule['_is_primary'] = 0;
                $candidates[] = $rule;
            }
        }

        if ($candidates === []) {
            return null;
        }

        usort($candidates, static function (array $a, array $b): int {
            if ($a['priority'] !== $b['priority']) {
                return $b['priority'] <=> $a['priority'];
            }
            if ($a['_is_primary'] !== $b['_is_primary']) {
                return $b['_is_primary'] <=> $a['_is_primary'];
            }

            return $a['group_id'] <=> $b['group_id'];
        });

        $winner = $candidates[0];
        unset($winner['_is_primary']);

        return $winner;
    }

    private static function formatPlanLabel(string $planName, ?string $billingCycle): string
    {
        if ($billingCycle === null || $billingCycle === '') {
            return $planName;
        }
        if ($billingCycle === 'lifetime') {
            return $planName.' (Lifetime)';
        }

        return $planName." ({$billingCycle} Aylık)";
    }

    /**
     * @param  array<string, mixed>  $plan
     */
    private static function computeExpiry(
        array $plan,
        string $durationMode,
        int $customDays,
        DateTimeImmutable $now,
        ?string $billingCycle = null,
    ): ?string {
        if ($durationMode === 'unlimited') {
            return null;
        }

        if ($durationMode === 'plan_default') {
            if ($billingCycle === 'lifetime') {
                return null;
            }
            if ($billingCycle !== null && ctype_digit($billingCycle) && (int) $billingCycle > 0) {
                $months = (int) $billingCycle;

                return $now->modify("+{$months} months")->format('Y-m-d H:i:s');
            }
            if (! empty($plan['is_lifetime']) || empty($plan['duration_days'])) {
                return null;
            }
            $days = (int) $plan['duration_days'];

            return $days > 0 ? $now->modify("+{$days} days")->format('Y-m-d H:i:s') : null;
        }

        if ($durationMode === 'custom_days' && $customDays > 0) {
            return $now->modify("+{$customDays} days")->format('Y-m-d H:i:s');
        }

        return null;
    }

    /**
     * Strips raw password hashes before returning preview payloads to the browser or exporting reports.
     *
     * @param  array<string, mixed>  $plan
     * @return array<string, mixed>
     */
    public static function sanitizePreviewForClient(array $plan): array
    {
        if (isset($plan['ready']) && is_array($plan['ready'])) {
            $plan['ready'] = array_map(static function (array $row): array {
                unset($row['password_hash']);

                return $row;
            }, $plan['ready']);
        }

        return $plan;
    }

    /**
     * @param  list<array<string, mixed>>  $skipped
     * @param  array<string, int>  $counts
     * @param  list<int>  $groupIds
     */
    private static function pushSkipped(
        array &$skipped,
        array &$counts,
        int $xfUserId,
        string $name,
        string $email,
        array $groupIds,
        string $reasonCode,
        string $reasonLabel,
    ): void {
        $counts['skipped']++;
        if (isset($counts[$reasonCode])) {
            $counts[$reasonCode]++;
        }

        $skipped[] = [
            'xf_user_id' => $xfUserId,
            'name' => $name,
            'email' => $email,
            'group_ids' => $groupIds,
            'reason_code' => $reasonCode,
            'reason_label' => $reasonLabel,
        ];
    }
}
