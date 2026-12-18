<?php

declare(strict_types=1);

namespace VelaClinic\AmoCrm;

use InvalidArgumentException;
use RuntimeException;

/**
 * HTTP-клиент AmoCRM API v4 с OAuth2, автообновлением refresh_token под блокировкой
 * и повторными попытками при лимитах частоты (HTTP 429) и кратковременных сбоях (5xx).
 */
final class AmoCrmClient
{
    private readonly string $baseUrl;
    private readonly string $clientId;
    private readonly string $clientSecret;
    private readonly string $redirectUri;
    private readonly TokenStorage $tokenStorage;
    private readonly int $timeoutSeconds;
    private readonly int $maxRetries;

    /**
     * @param array{
     *     subdomain: string,
     *     client_id: string,
     *     client_secret: string,
     *     redirect_uri: string,
     *     token_store_path?: string,
     *     timeout_seconds?: int,
     *     max_retries?: int
     * } $config
     */
    public function __construct(array $config, ?TokenStorage $tokenStorage = null)
    {
        $subdomain = trim((string) ($config['subdomain'] ?? ''));
        if ($subdomain === '' || !preg_match('/^[a-z0-9-]+$/i', $subdomain)) {
            throw new InvalidArgumentException('Некорректный subdomain AmoCRM.');
        }

        $this->baseUrl        = "https://{$subdomain}.amocrm.ru";
        $this->clientId       = (string) ($config['client_id'] ?? '');
        $this->clientSecret   = (string) ($config['client_secret'] ?? '');
        $this->redirectUri    = (string) ($config['redirect_uri'] ?? '');
        $this->timeoutSeconds = max(3, (int) ($config['timeout_seconds'] ?? 10));
        $this->maxRetries     = max(1, (int) ($config['max_retries'] ?? 3));

        if ($this->clientId === '' || $this->clientSecret === '' || $this->redirectUri === '') {
            throw new InvalidArgumentException('Параметры OAuth2 (client_id, client_secret, redirect_uri) обязательны.');
        }

        $this->tokenStorage = $tokenStorage
            ?? new TokenStorage((string) ($config['token_store_path'] ?? (__DIR__ . '/storage/amocrm_tokens.json')));
    }

    /**
     * Первичный обмен authorization_code на пару access_token / refresh_token.
     *
     * @return array<string, mixed>
     */
    public function exchangeAuthorizationCode(string $authorizationCode): array
    {
        $payload = $this->requestTokenEndpoint([
            'client_id'     => $this->clientId,
            'client_secret' => $this->clientSecret,
            'grant_type'    => 'authorization_code',
            'code'          => trim($authorizationCode),
            'redirect_uri'  => $this->redirectUri,
        ]);

        $this->tokenStorage->save($payload);
        return $payload;
    }

    /**
     * Поиск контактов по строке запроса (телефон, e-mail или ФИО).
     *
     * @return list<array<string, mixed>>
     */
    public function searchContacts(string $query, int $limit = 10): array
    {
        $qs = http_build_query([
            'query' => $query,
            'limit' => max(1, min(50, $limit)),
            'with'  => 'leads',
        ]);
        $resp = $this->request('GET', "/api/v4/contacts?{$qs}");
        $items = $resp['_embedded']['contacts'] ?? [];
        return is_array($items) ? array_values($items) : [];
    }

    /**
     * Создать новый контакт пациента.
     *
     * @param array<string, mixed> $contactData
     * @return array<string, mixed>
     */
    public function createContact(array $contactData): array
    {
        $resp = $this->request('POST', '/api/v4/contacts', [$contactData]);
        $contact = $resp['_embedded']['contacts'][0] ?? null;
        if (!is_array($contact) || empty($contact['id'])) {
            throw new RuntimeException('AmoCRM не вернул ID созданного контакта.');
        }
        return $contact;
    }

    /**
     * Обновить поля существующего контакта.
     *
     * @param array<string, mixed> $patchData
     * @return array<string, mixed>
     */
    public function updateContact(int $contactId, array $patchData): array
    {
        return $this->request('PATCH', "/api/v4/contacts/{$contactId}", $patchData);
    }

    /**
     * Создать новую сделку (запись на приём).
     *
     * @param array<string, mixed> $leadData
     * @return array<string, mixed>
     */
    public function createLead(array $leadData): array
    {
        $resp = $this->request('POST', '/api/v4/leads', [$leadData]);
        $lead = $resp['_embedded']['leads'][0] ?? null;
        if (!is_array($lead) || empty($lead['id'])) {
            throw new RuntimeException('AmoCRM не вернул ID созданной сделки.');
        }
        return $lead;
    }

    /**
     * Добавить примечание к сделке (например, подробности выбранного плана лечения и слота).
     *
     * @return array<string, mixed>
     */
    public function addLeadNote(int $leadId, string $text): array
    {
        return $this->request('POST', "/api/v4/leads/{$leadId}/notes", [[
            'note_type' => 'common',
            'params'    => ['text' => $text],
        ]]);
    }

    /**
     * Создать задачу координатору клиники.
     *
     * @param array<string, mixed> $taskData
     * @return array<string, mixed>
     */
    public function createTask(array $taskData): array
    {
        $resp = $this->request('POST', '/api/v4/tasks', [$taskData]);
        return $resp['_embedded']['tasks'][0] ?? [];
    }

    /**
     * Универсальный авторизованный запрос к AmoCRM API v4 с retry и автообновлением токена при 401.
     *
     * @param array<string, mixed>|list<array<string, mixed>>|null $payload
     * @return array<string, mixed>
     */
    public function request(string $method, string $path, ?array $payload = null): array
    {
        $url = $this->baseUrl . $path;
        $forceRefresh = false;

        for ($attempt = 1; $attempt <= $this->maxRetries; $attempt++) {
            $accessToken = $this->getValidAccessToken($forceRefresh);
            $forceRefresh = false;

            [$statusCode, $body, $curlError] = $this->executeCurl($method, $url, [
                'Authorization: Bearer ' . $accessToken,
                'Content-Type: application/json',
                'Accept: application/json',
            ], $payload);

            if ($curlError !== null) {
                if ($attempt < $this->maxRetries) {
                    usleep($attempt * 300_000);
                    continue;
                }
                throw new RuntimeException("Сетевая ошибка при обращении к AmoCRM: {$curlError}");
            }

            if ($statusCode === 204 || $body === '') {
                return [];
            }

            if ($statusCode === 401 && $attempt < $this->maxRetries) {
                $forceRefresh = true;
                continue;
            }

            if (($statusCode === 429 || $statusCode >= 500) && $attempt < $this->maxRetries) {
                usleep($attempt * 450_000);
                continue;
            }

            if ($statusCode >= 400) {
                throw new RuntimeException("Ошибка AmoCRM API HTTP {$statusCode}: {$body}");
            }

            $decoded = json_decode($body, true);
            if (!is_array($decoded)) {
                throw new RuntimeException("Невалидный JSON в ответе AmoCRM API ({$method} {$path}).");
            }

            return $decoded;
        }

        throw new RuntimeException("Превышено число попыток запроса к AmoCRM API ({$method} {$path}).");
    }

    private function getValidAccessToken(bool $forceRefresh = false): string
    {
        $tokens = $this->tokenStorage->load();
        if (!$forceRefresh && $tokens !== null && !$this->tokenStorage->isExpired($tokens)) {
            return $tokens['access_token'];
        }

        return $this->tokenStorage->withRefreshLock(function () use ($forceRefresh): string {
            $fresh = $this->tokenStorage->load();
            if ($fresh === null) {
                throw new RuntimeException('Токены AmoCRM не инициализированы. Выполните exchangeAuthorizationCode().');
            }

            if (!$forceRefresh && !$this->tokenStorage->isExpired($fresh)) {
                return $fresh['access_token'];
            }

            $refreshed = $this->requestTokenEndpoint([
                'client_id'     => $this->clientId,
                'client_secret' => $this->clientSecret,
                'grant_type'    => 'refresh_token',
                'refresh_token' => $fresh['refresh_token'],
                'redirect_uri'  => $this->redirectUri,
            ]);

            $this->tokenStorage->save($refreshed);
            return (string) $refreshed['access_token'];
        });
    }

    /**
     * @param array<string, string> $data
     * @return array<string, mixed>
     */
    private function requestTokenEndpoint(array $data): array
    {
        [$statusCode, $body, $curlError] = $this->executeCurl(
            'POST',
            $this->baseUrl . '/oauth2/access_token',
            ['Content-Type: application/json', 'Accept: application/json'],
            $data,
        );

        if ($curlError !== null) {
            throw new RuntimeException("Ошибка обновления OAuth2-токена AmoCRM: {$curlError}");
        }

        $decoded = json_decode($body, true);
        if ($statusCode >= 400 || !is_array($decoded) || empty($decoded['access_token'])) {
            throw new RuntimeException("OAuth2 ошибка HTTP {$statusCode}: {$body}");
        }

        return $decoded;
    }

    /**
     * @param list<string> $headers
     * @param array<mixed>|null $payload
     * @return array{0: int, 1: string, 2: ?string}
     */
    private function executeCurl(string $method, string $url, array $headers, ?array $payload): array
    {
        $ch = curl_init($url);
        if ($ch === false) {
            return [0, '', 'curl_init failed'];
        }

        $options = [
            CURLOPT_CUSTOMREQUEST  => strtoupper($method),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => $this->timeoutSeconds,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ];

        if ($payload !== null) {
            $options[CURLOPT_POSTFIELDS] = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        }

        curl_setopt_array($ch, $options);
        $rawBody = curl_exec($ch);
        $errno   = curl_errno($ch);
        $error   = $errno !== 0 ? curl_error($ch) : null;
        $code    = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        return [$code, is_string($rawBody) ? $rawBody : '', $error];
    }
}
