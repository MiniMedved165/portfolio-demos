<?php
/**
 * ГРИФОН · ПРАВО — HTTP-точка приёма конфиденциальных обращений (PHP 8.3).
 *
 * Принимает JSON POST с формы сайта, проверяет honeypot и rate-limit по IP,
 * передаёт обращение в NdaLeadRouter -> EspoCrmSelfHostedClient (контур РФ, 152-ФЗ).
 */

declare(strict_types=1);

use GrifonPravo\EspoCrm\EspoCrmSelfHostedClient;
use GrifonPravo\EspoCrm\NdaLeadRouter;

require_once __DIR__ . '/EspoCrmSelfHostedClient.php';
require_once __DIR__ . '/NdaLeadRouter.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store, no-cache, must-revalidate');

$allowedOrigin = getenv('GRIFON_ALLOWED_ORIGIN') ?: 'https://grifon-pravo.ru';
$requestOrigin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($requestOrigin !== '' && $requestOrigin === $allowedOrigin) {
    header('Access-Control-Allow-Origin: ' . $allowedOrigin);
    header('Access-Control-Allow-Methods: POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, X-Requested-With');
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Метод не поддерживается.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$rawBody = file_get_contents('php://input');
if ($rawBody === false || strlen($rawBody) > 32768) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Превышен допустимый размер запроса.'], JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $payload = json_decode($rawBody, true, 16, JSON_THROW_ON_ERROR);
} catch (JsonException) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Некорректный формат JSON.'], JSON_UNESCAPED_UNICODE);
    exit;
}

if (!is_array($payload)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Ожидается JSON-объект.'], JSON_UNESCAPED_UNICODE);
    exit;
}

// Защита от автоматического спама (honeypot-поле)
if (trim((string) ($payload['website'] ?? '')) !== '') {
    http_response_code(200);
    echo json_encode([
        'ok'          => true,
        'case_number' => 'GRF-' . random_int(1000, 9999),
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

$clientIp  = (string) ($_SERVER['HTTP_X_REAL_IP'] ?? $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
$userAgent = (string) ($_SERVER['HTTP_USER_AGENT'] ?? 'unknown');

// Простой файловый rate-limit: не более 5 обращений за 10 минут с одного IP
$rateFile = sys_get_temp_dir() . '/grifon_rl_' . hash('sha256', $clientIp) . '.json';
$now      = time();
$hits     = [];
if (is_file($rateFile)) {
    $decodedHits = json_decode((string) file_get_contents($rateFile), true);
    if (is_array($decodedHits)) {
        $hits = array_values(array_filter($decodedHits, static fn (mixed $ts): bool => is_int($ts) && ($now - $ts) < 600));
    }
}
if (count($hits) >= 5) {
    http_response_code(429);
    echo json_encode([
        'ok'    => false,
        'error' => 'Слишком много запросов. Повторите попытку через несколько минут или позвоните в приёмную бюро.',
    ], JSON_UNESCAPED_UNICODE);
    exit;
}
$hits[] = $now;
@file_put_contents($rateFile, json_encode($hits), LOCK_EX);

$espoUrl    = getenv('ESPO_BASE_URL') ?: 'http://127.0.0.1:8088';
$espoApiKey = getenv('ESPO_API_KEY') ?: '';
$espoSecret = getenv('ESPO_SECRET_KEY') ?: '';
$auditSalt  = getenv('GRIFON_AUDIT_SALT') ?: 'grifon-ru-contour-salt';

if ($espoApiKey === '' || $espoSecret === '') {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Контур CRM не сконфигурирован на сервере.'], JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $client = new EspoCrmSelfHostedClient(
        baseUrl: $espoUrl,
        apiKey: $espoApiKey,
        secretKey: $espoSecret,
        verifyTls: str_starts_with($espoUrl, 'https://'),
    );

    $router = new NdaLeadRouter(
        client: $client,
        auditSalt: $auditSalt,
        auditLogPath: getenv('GRIFON_AUDIT_LOG') ?: '/var/log/grifon/consent_152fz.ndjson',
    );

    $result = $router->route($payload, $clientIp, $userAgent);

    http_response_code(201);
    echo json_encode([
        'ok'             => true,
        'case_number'    => $result['case_number'],
        'practice_label' => $result['practice_label'],
        'security_mode'  => $result['security_mode'],
        'sla_minutes'    => $result['sla_minutes'],
    ], JSON_UNESCAPED_UNICODE);
} catch (InvalidArgumentException $e) {
    http_response_code(422);
    echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    error_log('[GRIFON_INTAKE_ERROR] ' . $e->getMessage());
    http_response_code(502);
    echo json_encode([
        'ok'    => false,
        'error' => 'Временная ошибка регистрации обращения. Пожалуйста, свяжитесь с дежурным партнёром по телефону.',
    ], JSON_UNESCAPED_UNICODE);
}
