<?php
/**
 * ГРИФОН · ПРАВО — Клиент локальной Self-Hosted EspoCRM (PHP 8.3, 152-ФЗ РФ).
 *
 * Все персональные данные и материалы доверителей обрабатываются строго внутри
 * собственного контура бюро на серверах в Российской Федерации без трансграничной передачи.
 * Аутентификация выполняется по схеме HMAC-SHA256 (X-Hmac-Authorization).
 */

declare(strict_types=1);

namespace GrifonPravo\EspoCrm;

use JsonException;
use RuntimeException;

final class EspoCrmSelfHostedClient
{
    private string $baseUrl;
    private string $apiKey;
    private string $secretKey;
    private int $timeoutSeconds;
    private bool $verifyTls;

    public function __construct(
        string $baseUrl,
        string $apiKey,
        string $secretKey,
        int $timeoutSeconds = 8,
        bool $verifyTls = true,
    ) {
        $this->baseUrl        = rtrim($baseUrl, '/');
        $this->apiKey         = $apiKey;
        $this->secretKey      = $secretKey;
        $this->timeoutSeconds = max(2, $timeoutSeconds);
        $this->verifyTls      = $verifyTls;
    }

    /**
     * Создание конфиденциального обращения (Lead) в локальной EspoCRM.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function createLead(array $payload): array
    {
        return $this->request('POST', '/api/v1/Lead', $payload);
    }

    /**
     * Поиск существующего обращения по нормализованному телефону для дедупликации.
     *
     * @return array<string, mixed>|null
     */
    public function findRecentLeadByPhone(string $normalizedPhone): ?array
    {
        $query = http_build_query([
            'maxSize' => 1,
            'orderBy' => 'createdAt',
            'order'   => 'desc',
            'where'   => [
                [
                    'type'      => 'equals',
                    'attribute' => 'phoneNumber',
                    'value'     => $normalizedPhone,
                ],
            ],
        ]);

        $response = $this->request('GET', '/api/v1/Lead?' . $query);
        $list     = $response['list'] ?? [];

        return is_array($list) && isset($list[0]) && is_array($list[0]) ? $list[0] : null;
    }

    /**
     * Фиксация неизменяемой записи в журнале безопасности (Note / Audit Trail) по 152-ФЗ.
     *
     * @return array<string, mixed>
     */
    public function appendAuditNote(string $parentType, string $parentId, string $message, array $teamIds = []): array
    {
        $payload = [
            'type'       => 'Post',
            'parentType' => $parentType,
            'parentId'   => $parentId,
            'post'       => $message,
        ];

        if ($teamIds !== []) {
            $payload['teamsIds'] = array_values($teamIds);
        }

        return $this->request('POST', '/api/v1/Note', $payload);
    }

    /**
     * Создание срочной задачи (Task) для дежурного партнёра выбранной ACL-команды.
     *
     * @param list<string> $teamIds
     * @return array<string, mixed>
     */
    public function createPartnerTask(
        string $leadId,
        string $title,
        string $description,
        string $priority,
        array $teamIds,
        string $assignedUserId,
        int $slaMinutes = 60,
    ): array {
        $dueUtc = gmdate('Y-m-d H:i:s', time() + max(15, $slaMinutes) * 60);

        return $this->request('POST', '/api/v1/Task', [
            'name'           => mb_substr($title, 0, 180),
            'status'         => 'Not Started',
            'priority'       => $priority,
            'dateEnd'        => $dueUtc,
            'parentType'     => 'Lead',
            'parentId'       => $leadId,
            'assignedUserId' => $assignedUserId,
            'teamsIds'       => array_values($teamIds),
            'description'    => mb_substr($description, 0, 2000),
        ]);
    }

    /**
     * Проверка доступности локального контура EspoCRM (health-check).
     */
    public function ping(): bool
    {
        try {
            $res = $this->request('GET', '/api/v1/App/user');
            return isset($res['user']['id']);
        } catch (RuntimeException) {
            return false;
        }
    }

    /**
     * Подписанный HMAC-SHA256 запрос к EspoCRM API (X-Hmac-Authorization).
     *
     * @param array<string, mixed>|null $body
     * @return array<string, mixed>
     */
    private function request(string $method, string $uri, ?array $body = null): array
    {
        $method   = strtoupper($method);
        $pathOnly = (string) parse_url($uri, PHP_URL_PATH);
        $hmacRaw  = hash_hmac('sha256', "{$method} {$pathOnly}", $this->secretKey, true);
        $hmacHdr  = base64_encode($this->apiKey . ':' . $hmacRaw);

        $headers = [
            'Accept: application/json',
            'X-Api-Key: ' . $this->apiKey,
            'X-Hmac-Authorization: ' . $hmacHdr,
        ];

        $ch = curl_init($this->baseUrl . $uri);
        if ($ch === false) {
            throw new RuntimeException('Не удалось инициализировать cURL для EspoCRM.');
        }

        $options = [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_TIMEOUT        => $this->timeoutSeconds,
            CURLOPT_SSL_VERIFYPEER => $this->verifyTls,
            CURLOPT_SSL_VERIFYHOST => $this->verifyTls ? 2 : 0,
        ];

        if ($body !== null) {
            try {
                $encoded = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            } catch (JsonException $e) {
                curl_close($ch);
                throw new RuntimeException('Ошибка сериализации JSON для EspoCRM: ' . $e->getMessage(), 0, $e);
            }
            $headers[]                   = 'Content-Type: application/json; charset=utf-8';
            $options[CURLOPT_POSTFIELDS] = $encoded;
        }

        $options[CURLOPT_HTTPHEADER] = $headers;
        curl_setopt_array($ch, $options);

        $response = curl_exec($ch);
        $curlErr  = curl_error($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($response === false) {
            throw new RuntimeException("Сетевая ошибка EspoCRM: {$curlErr}");
        }

        if ($httpCode >= 400) {
            throw new RuntimeException("EspoCRM HTTP {$httpCode}: " . mb_substr((string) $response, 0, 500));
        }

        if ($response === '') {
            return [];
        }

        try {
            $decoded = json_decode((string) $response, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException('Некорректный JSON-ответ EspoCRM: ' . $e->getMessage(), 0, $e);
        }

        return is_array($decoded) ? $decoded : [];
    }
}
