<?php
/**
 * STAHLBERG — AJAX-контроллер каталога, теплового расчёта и дилерского КП (/local/ajax/stahlberg_quote.php)
 */

declare(strict_types=1);

define('NO_KEEP_STATISTIC', true);
define('NOT_CHECK_PERMISSIONS', true);
define('PUBLIC_AJAX_MODE', true);

require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_before.php';

use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Stahlberg\Catalog\RadiatorCatalogService;

header('Content-Type: application/json; charset=utf-8');

$sendJson = static function (array $payload, int $status = 200): never {
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/epilog_after.php';
    exit;
};

$request = Application::getInstance()->getContext()->getRequest();
if (!$request->isPost()) {
    $sendJson(['ok' => false, 'error' => 'Разрешён только метод POST'], 405);
}

if (!check_bitrix_sessid()) {
    $sendJson(['ok' => false, 'error' => 'Истекла сессия безопасности. Обновите страницу.'], 403);
}

$rawBody = file_get_contents('php://input');
$payload = is_string($rawBody) && trim($rawBody) !== ''
    ? (json_decode($rawBody, true) ?: [])
    : $request->getPostList()->toArray();

$action = (string) ($payload['action'] ?? 'quote');

// Простой rate-limit: не более 15 запросов за 60 секунд в рамках сессии
$now = time();
$bucket = $_SESSION['STAHLBERG_RATE_LIMIT'] ?? [];
$bucket = array_values(array_filter($bucket, static fn(int $ts): bool => ($now - $ts) < 60));
if (count($bucket) >= 15) {
    $sendJson(['ok' => false, 'error' => 'Слишком много запросов. Повторите через минуту.'], 429);
}
$bucket[] = $now;
$_SESSION['STAHLBERG_RATE_LIMIT'] = $bucket;

$webhookUrl = (string) Option::get('stahlberg.catalog', 'b24_webhook_url', '');
if ($webhookUrl === '' && in_array($action, ['quote', 'urgent_calc'], true)) {
    $sendJson(['ok' => false, 'error' => 'Не задан webhook CRM в настройках модуля stahlberg.catalog'], 500);
}

try {
    $service = new RadiatorCatalogService($webhookUrl);

    switch ($action) {
        case 'filter':
            $result = $service->filterModels((array) ($payload['filter'] ?? []));
            $sendJson(['ok' => true, 'result' => $result]);

        case 'facets':
            $sendJson(['ok' => true, 'facets' => $service->getFacetSummary()]);

        case 'calculate':
            $area = (float) ($payload['area_sqm'] ?? 24.0);
            $height = (float) ($payload['ceiling_height_m'] ?? 3.0);
            $glazing = (string) ($payload['glazing_type'] ?? 'standard');
            $climate = (string) ($payload['climate_zone'] ?? 'center');
            $units = (int) ($payload['units_count'] ?? 1);

            $calc = $service->calculateThermalSpec($area, $height, $glazing, $climate, $units);
            $sendJson(['ok' => true, 'calculation' => $calc]);

        case 'urgent_calc':
        case 'quote':
            $phone = trim((string) ($payload['phone'] ?? ''));
            $inn = trim((string) ($payload['inn'] ?? ''));
            $contactName = trim((string) ($payload['contact_name'] ?? ''));

            if ($phone === '' && $inn === '') {
                $sendJson(['ok' => false, 'error' => 'Укажите телефон или ИНН организации для выставления КП'], 422);
            }

            if ($inn !== '' && !$service->getGateway()->isValidInn($inn)) {
                $sendJson(['ok' => false, 'error' => 'Некорректная контрольная сумма ИНН (ожидается 10 или 12 цифр)'], 422);
            }

            $quoteData = [
                'model'         => trim((string) ($payload['model'] ?? 'Спецификация STAHLBERG')),
                'qty'           => max(1, (int) ($payload['qty'] ?? 1)),
                'unit_price'    => max(0.0, (float) ($payload['unit_price'] ?? 0)),
                'items'         => is_array($payload['items'] ?? null) ? $payload['items'] : [],
                'ral_code'      => trim((string) ($payload['ral_code'] ?? 'RAL 7016')),
                'inn'           => $inn,
                'company_name'  => trim((string) ($payload['company_name'] ?? '')),
                'contact_name'  => $contactName !== '' ? $contactName : 'Клиент сайта',
                'phone'         => $phone,
                'area_sqm'      => (float) ($payload['area_sqm'] ?? 0),
                'required_watt' => (int) ($payload['required_watt'] ?? 0),
                'comment'       => trim((string) ($payload['comment'] ?? '')),
                'urgent_calc'   => $action === 'urgent_calc' || !empty($payload['urgent_calc']),
            ];

            $res = $service->createBitrix24Quote($quoteData);
            $sendJson($res, !empty($res['ok']) ? 200 : 502);

        default:
            $sendJson(['ok' => false, 'error' => 'Неизвестное действие: ' . $action], 400);
    }
} catch (\Throwable $e) {
    $sendJson([
        'ok'    => false,
        'error' => 'Внутренняя ошибка обработки запроса: ' . $e->getMessage(),
    ], 500);
}
