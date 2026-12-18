<?php
/**
 * VELA CLINIC — Интеграция с AmoCRM API v4 (OAuth2, Refresh Token, антидубль по телефону, автозадача)
 */

declare(strict_types=1);

final class AmoCrmClient
{
    private string $subdomain;
    private string $clientId;
    private string $clientSecret;
    private string $redirectUri;
    private string $tokenStorePath;

    public function __construct(array $config)
    {
        $this->subdomain      = $config['subdomain'];
        $this->clientId       = $config['client_id'];
        $this->clientSecret   = $config['client_secret'];
        $this->redirectUri    = $config['redirect_uri'];
        $this->tokenStorePath = $config['token_store_path'];
    }

    /**
     * Нормализация РФ-телефона в формат +79991234567 для точного поиска дублей
     */
    public static function normalizePhone(string $raw): string
    {
        $digits = preg_replace('/\D+/', '', $raw) ?? '';
        if (strlen($digits) === 11 && $digits[0] === '8') {
            $digits = '7' . substr($digits, 1);
        } elseif (strlen($digits) === 10) {
            $digits = '7' . $digits;
        }
        return '+' . $digits;
    }

    /**
     * Создание заявки: поиск существующего контакта → создание/привязка сделки → задача координатору
     */
    public function upsertClinicLead(array $lead): array
    {
        $phone     = self::normalizePhone((string) ($lead['phone'] ?? ''));
        $contactId = $this->findContactIdByPhone($phone);

        if ($contactId === null) {
            $contactResp = $this->request('POST', '/api/v4/contacts', [[
                'name'                 => trim((string) ($lead['name'] ?? 'Пациент с сайта')),
                'custom_fields_values' => [[
                    'field_code' => 'PHONE',
                    'values'     => [['value' => $phone, 'enum_code' => 'MOB']],
                ]],
            ]]);
            $contactId = (int) ($contactResp['_embedded']['contacts'][0]['id'] ?? 0);
        }

        $pipelineId = (int) ($lead['pipeline_id'] ?? 7814200);
        $statusId   = (int) ($lead['status_id'] ?? 64321100);
        $budget     = max(0, (int) ($lead['estimated_price'] ?? 0));

        $tags = [['name' => 'vela-clinic.ru']];
        if (!empty($lead['utm_source'])) {
            $tags[] = ['name' => 'utm:' . substr((string) $lead['utm_source'], 0, 32)];
        }
        if (!empty($lead['direction'])) {
            $tags[] = ['name' => (string) $lead['direction']];
        }

        $dealResp = $this->request('POST', '/api/v4/leads', [[
            'name'        => sprintf('Запись: %s (%s)', (string) ($lead['service'] ?? 'Консультация'), $phone),
            'price'       => $budget,
            'pipeline_id' => $pipelineId,
            'status_id'   => $statusId,
            '_embedded'   => [
                'contacts' => [['id' => $contactId]],
                'tags'     => $tags,
            ],
            'custom_fields_values' => [
                ['field_id' => 904112, 'values' => [['value' => (string) ($lead['doctor'] ?? 'Любой специалист')]]],
                ['field_id' => 904115, 'values' => [['value' => (string) ($lead['utm_campaign'] ?? 'direct')]]],
            ],
        ]]);

        $leadId = (int) ($dealResp['_embedded']['leads'][0]['id'] ?? 0);

        // Автозадача координатору клиники: перезвонить в течение 15 минут
        if ($leadId > 0) {
            $this->request('POST', '/api/v4/tasks', [[
                'entity_id'      => $leadId,
                'entity_type'    => 'leads',
                'task_type_id'   => 1,
                'complete_till'  => time() + 900,
                'text'           => sprintf(
                    'Связаться с пациентом (%s). Направление: %s. Врач: %s.',
                    $phone,
                    (string) ($lead['service'] ?? 'Первичный осмотр'),
                    (string) ($lead['doctor'] ?? 'Дежурный координатор')
                ),
            ]]);
        }

        return [
            'ok'            => $leadId > 0,
            'lead_id'       => $leadId,
            'contact_id'    => $contactId,
            'deduplicated'  => $contactId > 0,
            'pipeline_id'   => $pipelineId,
        ];
    }

    private function findContactIdByPhone(string $phone): ?int
    {
        $resp = $this->request('GET', '/api/v4/contacts?query=' . urlencode($phone));
        $id   = $resp['_embedded']['contacts'][0]['id'] ?? null;
        return $id !== null ? (int) $id : null;
    }

    private function getAccessToken(): string
    {
        $tokens = json_decode((string) file_get_contents($this->tokenStorePath), true) ?: [];
        if (($tokens['expires_at'] ?? 0) > time() + 60) {
            return (string) $tokens['access_token'];
        }

        $refreshed = $this->rawPost("https://{$this->subdomain}.amocrm.ru/oauth2/access_token", [
            'client_id'     => $this->clientId,
            'client_secret' => $this->clientSecret,
            'grant_type'    => 'refresh_token',
            'refresh_token' => $tokens['refresh_token'] ?? '',
            'redirect_uri'  => $this->redirectUri,
        ]);

        $refreshed['expires_at'] = time() + (int) ($refreshed['expires_in'] ?? 86400);
        file_put_contents($this->tokenStorePath, json_encode($refreshed, JSON_PRETTY_PRINT), LOCK_EX);
        return (string) $refreshed['access_token'];
    }

    private function request(string $method, string $path, ?array $payload = null): array
    {
        $ch = curl_init("https://{$this->subdomain}.amocrm.ru{$path}");
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 8,
            CURLOPT_HTTPHEADER     => [
                'Authorization: Bearer ' . $this->getAccessToken(),
                'Content-Type: application/json',
            ],
        ]);
        if ($payload !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload, JSON_UNESCAPED_UNICODE));
        }
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($code === 204 || $body === false) {
            return [];
        }
        if ($code >= 400) {
            throw new RuntimeException("AmoCRM API error HTTP {$code}: {$body}");
        }
        return json_decode((string) $body, true) ?: [];
    }

    private function rawPost(string $url, array $data): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS     => json_encode($data),
        ]);
        $res = curl_exec($ch);
        curl_close($ch);
        return json_decode((string) $res, true) ?: [];
    }
}
