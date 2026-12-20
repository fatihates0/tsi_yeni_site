<?php

declare(strict_types=1);

final class XenForoClient
{
    private string $apiBaseUrl;

    public function __construct(
        string $baseUrl,
        private readonly string $apiKey,
        private readonly ?int $apiUserId = 1,
        private readonly bool $sslVerify = true,
        private readonly int $timeoutSeconds = 25,
    ) {
        $trimmed = rtrim(trim($baseUrl), '/');
        if ($trimmed === '') {
            throw new InvalidArgumentException('XenForo forum URL boş olamaz.');
        }

        if (! preg_match('#^https?://#i', $trimmed)) {
            throw new InvalidArgumentException('XenForo forum URL http:// veya https:// ile başlamalıdır.');
        }

        $this->apiBaseUrl = preg_match('#/api$#i', $trimmed) ? $trimmed : $trimmed.'/api';

        if (trim($this->apiKey) === '') {
            throw new InvalidArgumentException('XenForo API anahtarı boş olamaz.');
        }
    }

    /**
     * Tests connectivity and permissions against /api/users and probes /api/user-groups.
     *
     * @return array{
     *     api_base_url: string,
     *     pagination: array<string, mixed>,
     *     sample_count: int,
     *     has_email_field: bool,
     *     has_group_field: bool,
     *     has_state_field: bool,
     *     has_banned_field: bool,
     *     api_group_names: array<int, string>,
     *     warnings: list<string>
     * }
     */
    public function testConnection(): array
    {
        $page = $this->fetchUsersPage(1);
        $users = $page['users'];
        $pagination = $page['pagination'];

        $warnings = [];
        $hasEmail = true;
        $hasGroup = true;
        $hasState = true;
        $hasBanned = true;

        if ($users !== []) {
            $first = $users[0];
            $hasEmail = array_key_exists('email', $first) && $first['email'] !== null && $first['email'] !== '';
            $hasGroup = array_key_exists('user_group_id', $first);
            $hasState = array_key_exists('user_state', $first);
            $hasBanned = array_key_exists('is_banned', $first);

            if (! $hasEmail) {
                $warnings[] = 'İlk kullanıcı kaydında "email" alanı gelmedi. Super User API Key kullanıldığından, "user:read" yetkisinin açık olduğundan ve geçerli bir yönetici XF-Api-User ID girildiğinden emin olun.';
            }
            if (! $hasGroup) {
                $warnings[] = 'İlk kullanıcı kaydında "user_group_id" alanı gelmedi. Grup eşleştirme için Super User API Key ve geçerli bir yönetici XF-Api-User ID gereklidir.';
            }
            if (! $hasState) {
                $warnings[] = 'İlk kullanıcı kaydında "user_state" alanı gelmedi. E-posta onayı filtresi doğru çalışmayabilir; admin yetkili API anahtarını kontrol edin.';
            }
            if (! $hasBanned) {
                $warnings[] = 'İlk kullanıcı kaydında "is_banned" alanı gelmedi. Banlı kullanıcı filtresi doğru çalışmayabilir; admin yetkili API anahtarını kontrol edin.';
            }
        } else {
            $warnings[] = 'XenForo API yanıt verdi ancak kullanıcı listesi boş döndü.';
        }

        $apiGroupNames = $this->probeUserGroupNames();
        if ($apiGroupNames === []) {
            $warnings[] = 'XenForo core REST API varsayılan olarak /api/user-groups ucu sunmadığı için grup adları otomatik alınamadı; bir sonraki adımda grup ID\'leri kullanıcı sayısı ve örnek adlarla listelenecek.';
        }

        return [
            'api_base_url' => $this->apiBaseUrl,
            'pagination' => $pagination,
            'sample_count' => count($users),
            'has_email_field' => $hasEmail,
            'has_group_field' => $hasGroup,
            'has_state_field' => $hasState,
            'has_banned_field' => $hasBanned,
            'api_group_names' => $apiGroupNames,
            'warnings' => $warnings,
        ];
    }

    /**
     * @return array{users: list<array<string, mixed>>, pagination: array<string, mixed>}
     */
    public function fetchUsersPage(int $page): array
    {
        if ($page < 1) {
            throw new InvalidArgumentException('Sayfa numarası 1 veya daha büyük olmalıdır.');
        }

        $data = $this->request('/users', [
            'page' => $page,
            'api_bypass_permissions' => 1,
        ]);

        if (! isset($data['users']) || ! is_array($data['users'])) {
            throw new RuntimeException('XenForo API yanıtında geçerli bir "users" dizisi bulunamadı.');
        }

        $pagination = isset($data['pagination']) && is_array($data['pagination'])
            ? $data['pagination']
            : [
                'current_page' => $page,
                'last_page' => $page,
                'per_page' => count($data['users']),
                'shown' => count($data['users']),
                'total' => count($data['users']),
            ];

        return [
            'users' => array_values($data['users']),
            'pagination' => $pagination,
        ];
    }

    /**
     * Attempts to fetch optional /api/user-groups (provided by add-ons like REST API Kit).
     *
     * @return array<int, string>
     */
    private function probeUserGroupNames(): array
    {
        try {
            $data = $this->request('/user-groups', [
                'api_bypass_permissions' => 1,
            ]);
        } catch (Throwable) {
            return [];
        }

        if (! isset($data['user_groups']) || ! is_array($data['user_groups'])) {
            return [];
        }

        $names = [];
        foreach ($data['user_groups'] as $group) {
            if (! is_array($group)) {
                continue;
            }
            $id = (int) ($group['user_group_id'] ?? 0);
            $title = trim((string) ($group['title'] ?? ''));
            if ($id > 0 && $title !== '') {
                $names[$id] = $title;
            }
        }

        return $names;
    }

    /**
     * @param  array<string, int|string>  $query
     * @return array<string, mixed>
     */
    private function request(string $path, array $query = []): array
    {
        $url = $this->apiBaseUrl.'/'.ltrim($path, '/');
        if ($query !== []) {
            $url .= '?'.http_build_query($query);
        }

        $headers = [
            'XF-Api-Key: '.$this->apiKey,
            'Accept: application/json',
        ];

        if ($this->apiUserId !== null && $this->apiUserId > 0) {
            $headers[] = 'XF-Api-User: '.$this->apiUserId;
        }

        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('cURL başlatılamadı.');
        }

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_TIMEOUT => $this->timeoutSeconds,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_SSL_VERIFYPEER => $this->sslVerify,
            CURLOPT_SSL_VERIFYHOST => $this->sslVerify ? 2 : 0,
            CURLOPT_USERAGENT => 'XenForoUserMigrator/1.0',
        ]);

        $rawBody = curl_exec($ch);
        $curlError = curl_error($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if ($rawBody === false) {
            throw new RuntimeException('XenForo bağlantı hatası: '.$curlError);
        }

        $decoded = json_decode($rawBody, true);
        if ($httpCode < 200 || $httpCode >= 300) {
            $apiMessage = null;
            if (is_array($decoded) && isset($decoded['errors'][0]['message'])) {
                $apiMessage = (string) $decoded['errors'][0]['message'];
            }
            $message = $apiMessage !== null && $apiMessage !== ''
                ? "XenForo API hatası (HTTP {$httpCode}): {$apiMessage}"
                : "XenForo API beklenmeyen HTTP {$httpCode} yanıtı döndürdü.";
            throw new RuntimeException($message);
        }

        if (! is_array($decoded)) {
            throw new RuntimeException('XenForo API yanıtı geçerli JSON formatında değil.');
        }

        return $decoded;
    }
}
