<?php

declare(strict_types=1);

/**
 * Единая HTTP-точка входа VELA CLINIC:
 * - POST ?action=appointment — приём JSON-заявки на запись с сайта и отправка в AmoCRM API v4.
 * - POST ?action=amocrm_hook — приём входящих вебхуков смены статуса сделки из AmoCRM с проверкой секрета.
 */

require_once __DIR__ . '/TokenStorage.php';
require_once __DIR__ . '/AmoCrmClient.php';
require_once __DIR__ . '/LeadProcessor.php';

use VelaClinic\AmoCrm\AmoCrmClient;
use VelaClinic\AmoCrm\LeadProcessor;
use VelaClinic\AmoCrm\TokenStorage;

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respondJson(405, ['ok' => false, 'error' => 'Метод не поддерживается. Используйте POST.']);
}

$action = (string) ($_GET['action'] ?? 'appointment');

try {
    match ($action) {
        'appointment' => handleSiteAppointment(),
        'amocrm_hook' => handleAmoCrmWebhook(),
        default       => respondJson(400, ['ok' => false, 'error' => 'Неизвестное действие.']),
    };
} catch (InvalidArgumentException $e) {
    respondJson(422, ['ok' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('[VELA-CLINIC-AMOCRM] ' . $e->getMessage());
    respondJson(502, ['ok' => false, 'error' => 'Временная ошибка обработки записи. Попробуйте позже.']);
}

function handleSiteAppointment(): never
{
    $rawBody = file_get_contents('php://input');
    if ($rawBody === false || trim($rawBody) === '') {
        throw new InvalidArgumentException('Пустое тело запроса.');
    }

    $data = json_decode($rawBody, true, 16, JSON_THROW_ON_ERROR);
    if (!is_array($data)) {
        throw new InvalidArgumentException('Ожидался JSON-объект заявки.');
    }

    // Простая защита от спам-ботов (honeypot)
    if (!empty($data['website_url'])) {
        respondJson(200, ['ok' => true, 'accepted' => true]);
    }

    $storage = new TokenStorage(envString('AMOCRM_TOKEN_PATH', __DIR__ . '/storage/amocrm_tokens.json'));
    $client  = new AmoCrmClient([
        'subdomain'     => envString('AMOCRM_SUBDOMAIN', 'velaclinic'),
        'client_id'     => envString('AMOCRM_CLIENT_ID', ''),
        'client_secret' => envString('AMOCRM_CLIENT_SECRET', ''),
        'redirect_uri'  => envString('AMOCRM_REDIRECT_URI', 'https://vela-clinic.ru/api/amocrm/oauth'),
    ], $storage);

    $processor = new LeadProcessor($client, [
        'pipeline_id'         => (int) envString('AMOCRM_PIPELINE_ID', (string) LeadProcessor::DEFAULT_PIPELINE_ID),
        'status_id'           => (int) envString('AMOCRM_STATUS_ID', (string) LeadProcessor::DEFAULT_STATUS_ID),
        'responsible_user_id' => (int) envString('AMOCRM_RESPONSIBLE_ID', '0'),
    ]);

    $result = $processor->processAppointment($data);
    respondJson(201, $result);
}

function handleAmoCrmWebhook(): never
{
    $expectedSecret = envString('AMOCRM_WEBHOOK_SECRET', '');
    $providedSecret = (string) ($_SERVER['HTTP_X_VELA_WEBHOOK_SECRET'] ?? ($_GET['secret'] ?? ''));

    if ($expectedSecret === '' || !hash_equals($expectedSecret, $providedSecret)) {
        respondJson(403, ['ok' => false, 'error' => 'Неверный секрет вебхука.']);
    }

    // AmoCRM отправляет вебхуки в application/x-www-form-urlencoded
    $events = $_POST;
    if ($events === []) {
        $raw = (string) file_get_contents('php://input');
        parse_str($raw, $events);
    }

    $statusChanges = $events['leads']['status'] ?? [];
    $processed = [];

    if (is_array($statusChanges)) {
        foreach ($statusChanges as $leadEvent) {
            $processed[] = [
                'lead_id'       => (int) ($leadEvent['id'] ?? 0),
                'status_id'     => (int) ($leadEvent['status_id'] ?? 0),
                'old_status_id' => (int) ($leadEvent['old_status_id'] ?? 0),
                'pipeline_id'   => (int) ($leadEvent['pipeline_id'] ?? 0),
            ];
        }
    }

    logWebhookEvent([
        'received_at'    => gmdate('c'),
        'status_changes' => $processed,
    ]);

    respondJson(200, [
        'ok'        => true,
        'processed' => count($processed),
    ]);
}

/**
 * @param array<string, mixed> $record
 */
function logWebhookEvent(array $record): void
{
    $logDir = __DIR__ . '/storage';
    if (!is_dir($logDir)) {
        @mkdir($logDir, 0750, true);
    }
    $line = json_encode($record, JSON_UNESCAPED_UNICODE) . PHP_EOL;
    @file_put_contents($logDir . '/webhook_events.jsonl', $line, FILE_APPEND | LOCK_EX);
}

function envString(string $key, string $default = ''): string
{
    $value = getenv($key);
    return ($value === false || $value === '') ? $default : (string) $value;
}

/**
 * @param array<string, mixed> $payload
 */
function respondJson(int $statusCode, array $payload): never
{
    http_response_code($statusCode);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
