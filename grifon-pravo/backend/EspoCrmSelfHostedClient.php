<?php
/**
 * ГРИФОН · ПРАВО — Интеграция с локальной Self-Hosted EspoCRM (РФ-сервер, 152-ФЗ, HMAC-аутентификация, ACL)
 * Все персональные данные остаются строго внутри контура заказчика без трансграничной передачи.
 */

declare(strict_types=1);

final class EspoCrmSelfHostedClient
{
    private string $baseUrl;
    private string $apiKey;
    private string $secretKey;

    public function __construct(string $baseUrl, string $apiKey, string $secretKey)
    {
        $this->baseUrl   = rtrim($baseUrl, '/');
        $this->apiKey    = $apiKey;
        $this->secretKey = $secretKey;
    }

    /**
     * Создание конфиденциального обращения (Lead) с привязкой к профильной команде (ACL Team)
     * и записью согласия 152-ФЗ в аудит-лог EspoCRM.
     */
    public function createConfidentialLead(array $input): array
    {
        $practiceMap = [
            'tax'       => ['teamId' => '65a10001tax000001', 'label' => 'Налоговые споры'],
            'corporate' => ['teamId' => '65a10001corp00002', 'label' => 'Корпоративное право и M&A'],
            'defense'   => ['teamId' => '65a10001def000003', 'label' => 'Защита активов'],
        ];

        $practiceKey = (string) ($input['practice'] ?? 'corporate');
        $practice    = $practiceMap[$practiceKey] ?? $practiceMap['corporate'];

        // Формируем строго изолированную сущность Lead в локальном EspoCRM
        $payload = [
            'firstName'             => mb_substr(trim((string) ($input['name'] ?? 'Доверитель')), 0, 80),
            'lastName'              => mb_substr(trim((string) ($input['company'] ?? 'Частный запрос')), 0, 100),
            'phoneNumber'           => preg_replace('/[^0-9+\-\s()]/', '', (string) ($input['phone'] ?? '')),
            'status'                => 'New',
            'source'                => 'Web Site (RF Contour)',
            'description'           => mb_substr(trim((string) ($input['summary'] ?? '')), 0, 2000),
            'teamsIds'              => [$practice['teamId']],
            'cPracticeArea'         => $practice['label'],
            'cConsent152Fz'         => true,
            'cConsentTimestamp'     => gmdate('Y-m-d H:i:s'),
            'cClientIpHash'         => hash('sha256', (string) ($input['client_ip'] ?? '') . '|rf_salt'),
            'cSecurityLevel'        => (string) ($input['nda'] ? 'NDA-Restricted' : 'Standard-RF'),
        ];

        $lead = $this->request('POST', '/api/v1/Lead', $payload);

        // Запись события в собственный журнал безопасности (Note / Audit Trail)
        if (!empty($lead['id'])) {
            $this->request('POST', '/api/v1/Note', [
                'type'       => 'Post',
                'parentType' => 'Lead',
                'parentId'   => $lead['id'],
                'post'       => sprintf(
                    'Первичная запись выполнена в локальном контуре РФ (152-ФЗ). Назначена ACL-команда: %s. Режим: %s.',
                    $practice['label'],
                    $payload['cSecurityLevel']
                ),
            ]);
        }

        return [
            'ok'          => !empty($lead['id']),
            'espo_id'     => $lead['id'] ?? null,
            'acl_team'    => $practice['label'],
            'contour'     => 'RU-DC-LOCAL',
            'encrypted'   => true,
        ];
    }

    /**
     * Подписанный HMAC-SHA256 запрос к EspoCRM API (X-Hmac-Authorization)
     */
    private function request(string $method, string $uri, array $body): array
    {
        $hmacRaw = hash_hmac('sha256', "{$method} {$uri}", $this->secretKey, true);
        $hmacHdr = base64_encode($this->apiKey . ':' . $hmacRaw);

        $ch = curl_init($this->baseUrl . $uri);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 6,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_HTTPHEADER     => [
                'Content-Type: application/json',
                'X-Api-Key: ' . $this->apiKey,
                'X-Hmac-Authorization: ' . $hmacHdr,
            ],
            CURLOPT_POSTFIELDS     => json_encode($body, JSON_UNESCAPED_UNICODE),
        ]);

        $response = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($response === false || $httpCode >= 400) {
            throw new RuntimeException("EspoCRM HTTP {$httpCode}: " . (string) $response);
        }

        return json_decode((string) $response, true) ?: [];
    }
}
