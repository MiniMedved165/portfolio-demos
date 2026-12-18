<?php
/**
 * STAHLBERG — Шлюз интеграции с Битрикс24 REST API (сделки, реквизиты по ИНН, товарные позиции и SLA-задачи)
 */

declare(strict_types=1);

namespace Stahlberg\Catalog;

use Bitrix\Main\Web\HttpClient;

final class Bitrix24DealGateway
{
    private const DEAL_CATEGORY_B2B = 2; // Воронка «Дилеры, архитекторы и объекты»
    private const DEAL_STAGE_NEW = 'C2:NEW';
    private const DEAL_STAGE_URGENT = 'C2:PREPARATION';
    private const MAX_RETRIES = 3;

    private string $webhookUrl;
    private int $defaultResponsibleId;

    public function __construct(string $webhookUrl, int $defaultResponsibleId = 12)
    {
        $this->webhookUrl = rtrim($webhookUrl, '/');
        $this->defaultResponsibleId = $defaultResponsibleId;
    }

    /**
     * Создать сделку КП в Битрикс24 с антидублем контакта/компании по ИНН, привязкой позиций и SLA-задачей
     *
     * @param array<string, mixed> $quote
     * @return array<string, mixed>
     */
    public function createDealerQuoteDeal(array $quote): array
    {
        $phone = $this->normalizePhone((string) ($quote['phone'] ?? ''));
        $inn = $this->sanitizeInn((string) ($quote['inn'] ?? ''));
        $isUrgent = !empty($quote['urgent_calc']);

        $companyId = $inn !== '' ? $this->findOrCreateCompanyByInn($inn, (string) ($quote['company_name'] ?? '')) : 0;
        $contactId = $phone !== '' ? $this->findOrCreateContact($phone, (string) ($quote['contact_name'] ?? 'Клиент сайта'), $companyId) : 0;

        $items = $this->normalizeItems($quote);
        $totalRub = array_reduce($items, static fn(float $acc, array $row): float => $acc + ($row['PRICE'] * $row['QUANTITY']), 0.0);
        if ($totalRub <= 0 && !empty($quote['total_rub'])) {
            $totalRub = (float) $quote['total_rub'];
        }

        $titlePrefix = $isUrgent ? '[СРОЧНО 2ч] Расчёт STAHLBERG' : 'КП STAHLBERG';
        $primaryModel = (string) ($quote['model'] ?? ($items[0]['PRODUCT_NAME'] ?? 'Спецификация радиаторов'));
        $totalQty = array_reduce($items, static fn(int $acc, array $row): int => $acc + (int) $row['QUANTITY'], 0);

        $dealPayload = [
            'fields' => [
                'TITLE'                => sprintf('%s: %s (%d шт.)', $titlePrefix, $primaryModel, max(1, $totalQty)),
                'CATEGORY_ID'          => self::DEAL_CATEGORY_B2B,
                'STAGE_ID'             => $isUrgent ? self::DEAL_STAGE_URGENT : self::DEAL_STAGE_NEW,
                'ASSIGNED_BY_ID'       => $this->defaultResponsibleId,
                'COMPANY_ID'           => $companyId > 0 ? $companyId : null,
                'CONTACT_ID'           => $contactId > 0 ? $contactId : null,
                'OPPORTUNITY'          => round($totalRub, 2),
                'CURRENCY_ID'          => 'RUB',
                'SOURCE_ID'            => 'WEB',
                'SOURCE_DESCRIPTION'   => $isUrgent ? 'Срочный тепловой расчёт за 2 часа' : 'Конфигуратор каталога STAHLBERG',
                'UF_CRM_DEALER_INN'    => $inn,
                'UF_CRM_FINISH_RAL'    => (string) ($quote['ral_code'] ?? $quote['finish'] ?? 'RAL 7016'),
                'UF_CRM_AREA_SQM'      => (float) ($quote['area_sqm'] ?? 0),
                'UF_CRM_POWER_WATT'    => (int) ($quote['required_watt'] ?? 0),
                'COMMENTS'             => $this->buildDealComment($quote, $phone, $inn, $isUrgent),
            ],
            'params' => ['REGISTER_SONET_EVENT' => 'Y'],
        ];

        $dealResp = $this->callMethod('crm.deal.add', $dealPayload);
        $dealId = (int) ($dealResp['result'] ?? 0);

        if ($dealId <= 0) {
            return [
                'ok'    => false,
                'error' => (string) ($dealResp['error_description'] ?? 'Не удалось создать сделку в Битрикс24'),
            ];
        }

        if (!empty($items)) {
            $this->callMethod('crm.deal.productrows.set', [
                'id'   => $dealId,
                'rows' => $items,
            ]);
        }

        $taskId = 0;
        if ($isUrgent) {
            $taskId = $this->createUrgentEngineeringTask($dealId, $primaryModel, $phone);
        }

        return [
            'ok'          => true,
            'b24_deal_id' => $dealId,
            'company_id'  => $companyId,
            'contact_id'  => $contactId,
            'task_id'     => $taskId,
            'total_rub'   => round($totalRub, 2),
            'quote_code'  => sprintf('STB-%s-%d', date('ym'), $dealId),
        ];
    }

    /**
     * Проверка контрольной суммы ИНН РФ (10 цифр для ЮЛ, 12 цифр для ИП)
     */
    public function isValidInn(string $inn): bool
    {
        $digits = $this->sanitizeInn($inn);
        $len = strlen($digits);

        if ($len === 10) {
            $weights = [2, 4, 10, 3, 5, 9, 4, 6, 8];
            $sum = 0;
            for ($i = 0; $i < 9; $i++) {
                $sum += (int) $digits[$i] * $weights[$i];
            }
            return (($sum % 11) % 10) === (int) $digits[9];
        }

        if ($len === 12) {
            $w11 = [7, 2, 4, 10, 3, 5, 9, 4, 6, 8];
            $w12 = [3, 7, 2, 4, 10, 3, 5, 9, 4, 6, 8];
            $sum11 = 0;
            $sum12 = 0;
            for ($i = 0; $i < 10; $i++) {
                $sum11 += (int) $digits[$i] * $w11[$i];
            }
            for ($i = 0; $i < 11; $i++) {
                $sum12 += (int) $digits[$i] * $w12[$i];
            }
            return (($sum11 % 11) % 10) === (int) $digits[10]
                && (($sum12 % 11) % 10) === (int) $digits[11];
        }

        return false;
    }

    public function normalizePhone(string $raw): string
    {
        $digits = preg_replace('/\D+/', '', $raw) ?? '';
        if ($digits === '') {
            return '';
        }
        if (strlen($digits) === 11 && $digits[0] === '8') {
            $digits = '7' . substr($digits, 1);
        } elseif (strlen($digits) === 10) {
            $digits = '7' . $digits;
        }
        return '+' . $digits;
    }

    public function sanitizeInn(string $raw): string
    {
        return preg_replace('/\D+/', '', $raw) ?? '';
    }

    private function findOrCreateCompanyByInn(string $inn, string $companyName): int
    {
        $reqResp = $this->callMethod('crm.requisite.list', [
            'filter' => [
                'ENTITY_TYPE_ID' => 4, // Компания
                'RQ_INN'         => $inn,
            ],
            'select' => ['ENTITY_ID'],
        ]);

        if (!empty($reqResp['result'][0]['ENTITY_ID'])) {
            return (int) $reqResp['result'][0]['ENTITY_ID'];
        }

        $title = trim($companyName) !== '' ? trim($companyName) : ('Организация ИНН ' . $inn);
        $createResp = $this->callMethod('crm.company.add', [
            'fields' => [
                'TITLE'          => $title,
                'COMPANY_TYPE'   => 'CUSTOMER',
                'ASSIGNED_BY_ID' => $this->defaultResponsibleId,
                'COMMENTS'       => 'Создано автоматически по ИНН ' . $inn,
            ],
        ]);

        $companyId = (int) ($createResp['result'] ?? 0);
        if ($companyId > 0) {
            $this->callMethod('crm.requisite.add', [
                'fields' => [
                    'ENTITY_TYPE_ID' => 4,
                    'ENTITY_ID'      => $companyId,
                    'PRESET_ID'      => strlen($inn) === 12 ? 2 : 1,
                    'NAME'           => $title,
                    'RQ_INN'         => $inn,
                ],
            ]);
        }

        return $companyId;
    }

    private function findOrCreateContact(string $phone, string $name, int $companyId): int
    {
        $searchResp = $this->callMethod('crm.contact.list', [
            'filter' => ['PHONE' => $phone],
            'select' => ['ID'],
        ]);

        if (!empty($searchResp['result'][0]['ID'])) {
            return (int) $searchResp['result'][0]['ID'];
        }

        $createResp = $this->callMethod('crm.contact.add', [
            'fields' => [
                'NAME'           => trim($name) !== '' ? trim($name) : 'Контакт с сайта',
                'COMPANY_ID'     => $companyId > 0 ? $companyId : null,
                'ASSIGNED_BY_ID' => $this->defaultResponsibleId,
                'PHONE'          => [['VALUE' => $phone, 'VALUE_TYPE' => 'WORK']],
            ],
        ]);

        return (int) ($createResp['result'] ?? 0);
    }

    private function createUrgentEngineeringTask(int $dealId, string $subject, string $phone): int
    {
        $deadline = date('c', time() + 7200); // SLA 2 часа
        $resp = $this->callMethod('tasks.task.add', [
            'fields' => [
                'TITLE'          => sprintf('Срочный тепловой расчёт за 2 часа — %s (сделка #%d)', $subject, $dealId),
                'DESCRIPTION'    => sprintf('Клиент запросил экспресс-расчёт теплопотерь и спецификацию. Телефон: %s.', $phone),
                'RESPONSIBLE_ID' => $this->defaultResponsibleId,
                'DEADLINE'       => $deadline,
                'PRIORITY'       => 2,
                'UF_CRM_TASK'    => ['D_' . $dealId],
            ],
        ]);

        return (int) ($resp['result']['task']['id'] ?? 0);
    }

    /**
     * @param array<string, mixed> $quote
     * @return list<array<string, mixed>>
     */
    private function normalizeItems(array $quote): array
    {
        if (!empty($quote['items']) && is_array($quote['items'])) {
            $rows = [];
            foreach ($quote['items'] as $item) {
                $qty = max(1, (int) ($item['qty'] ?? 1));
                $price = max(0.0, (float) ($item['unit_price'] ?? 0));
                $rows[] = [
                    'PRODUCT_NAME' => (string) ($item['name'] ?? 'Радиатор STAHLBERG'),
                    'PRICE'        => $price,
                    'QUANTITY'     => $qty,
                    'TAX_RATE'     => 20,
                    'TAX_INCLUDED' => 'Y',
                ];
            }
            return $rows;
        }

        if (!empty($quote['model'])) {
            return [[
                'PRODUCT_NAME' => (string) $quote['model'],
                'PRICE'        => max(0.0, (float) ($quote['unit_price'] ?? 0)),
                'QUANTITY'     => max(1, (int) ($quote['qty'] ?? 1)),
                'TAX_RATE'     => 20,
                'TAX_INCLUDED' => 'Y',
            ]];
        }

        return [];
    }

    /**
     * @param array<string, mixed> $quote
     */
    private function buildDealComment(array $quote, string $phone, string $inn, bool $isUrgent): string
    {
        $lines = [
            'Заявка с сайта STAHLBERG (' . ($isUrgent ? 'Срочный расчёт 2 часа' : 'Дилерское КП') . ')',
            'Контакт: ' . trim((string) ($quote['contact_name'] ?? 'Не указано')),
            'Телефон: ' . ($phone !== '' ? $phone : 'Не указан'),
        ];

        if ($inn !== '') {
            $lines[] = 'ИНН организации: ' . $inn . ($this->isValidInn($inn) ? ' (контрольная сумма верна)' : ' (требует проверки)');
        }
        if (!empty($quote['ral_code'])) {
            $lines[] = 'Отделка / RAL: ' . (string) $quote['ral_code'];
        }
        if (!empty($quote['comment'])) {
            $lines[] = 'Комментарий клиента: ' . trim((string) $quote['comment']);
        }

        return implode("\n", $lines);
    }

    /**
     * Выполнение REST-запроса к Битрикс24 с экспоненциальным повтором при 429/503
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function callMethod(string $method, array $payload): array
    {
        $endpoint = sprintf('%s/%s.json', $this->webhookUrl, ltrim($method, '/'));
        $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        for ($attempt = 1; $attempt <= self::MAX_RETRIES; $attempt++) {
            $http = new HttpClient([
                'socketTimeout' => 5,
                'streamTimeout' => 10,
            ]);
            $http->setHeader('Content-Type', 'application/json');

            $raw = $http->post($endpoint, $body);
            $status = $http->getStatus();
            $decoded = is_string($raw) ? (json_decode($raw, true) ?: []) : [];

            $isRateLimit = $status === 429
                || $status >= 500
                || (($decoded['error'] ?? '') === 'QUERY_LIMIT_EXCEEDED');

            if (!$isRateLimit) {
                return $decoded;
            }

            if ($attempt < self::MAX_RETRIES) {
                usleep($attempt * 450_000);
            }
        }

        return [
            'error'             => 'GATEWAY_TIMEOUT',
            'error_description' => 'Битрикс24 временно недоступен после ' . self::MAX_RETRIES . ' попыток',
        ];
    }
}
