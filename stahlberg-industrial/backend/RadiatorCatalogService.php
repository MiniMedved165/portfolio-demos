<?php
/**
 * STAHLBERG — 1С-Битрикс (D7 ORM + Фасетный умный фильтр каталога + Вебхук КП в Битрикс24)
 */

declare(strict_types=1);

namespace Stahlberg\Catalog;

use Bitrix\Main\Loader;
use Bitrix\Iblock\Elements\ElementRadiatorsTable;
use Bitrix\Main\Web\HttpClient;

final class RadiatorCatalogService
{
    private const IBLOCK_ID = 14;
    private string $b24WebhookUrl;

    public function __construct(string $b24WebhookUrl)
    {
        $this->b24WebhookUrl = rtrim($b24WebhookUrl, '/');
    }

    /**
     * Фасетная выборка моделей радиаторов через Bitrix D7 ORM с кешированием тегов инфоблока
     */
    public function filterModels(array $filter): array
    {
        if (!Loader::includeModule('iblock')) {
            throw new \RuntimeException('Модуль iblock не подключён');
        }

        $ormFilter = ['=ACTIVE' => 'Y'];

        if (!empty($filter['min_watt'])) {
            $ormFilter['>=POWER_WATT.VALUE'] = (int) $filter['min_watt'];
        }
        if (!empty($filter['max_watt'])) {
            $ormFilter['<=POWER_WATT.VALUE'] = (int) $filter['max_watt'];
        }
        if (!empty($filter['finish'])) {
            $ormFilter['=FINISH_CODE.VALUE'] = (string) $filter['finish'];
        }
        if (!empty($filter['connection'])) {
            $ormFilter['=CONNECTION_TYPE.VALUE'] = (string) $filter['connection'];
        }

        $res = ElementRadiatorsTable::getList([
            'select' => [
                'ID',
                'NAME',
                'CODE',
                'POWER'      => 'POWER_WATT.VALUE',
                'HEIGHT_MM'  => 'HEIGHT_MM.VALUE',
                'FINISH'     => 'FINISH_CODE.VALUE',
                'PRICE_RUB'  => 'BASE_PRICE.VALUE',
                'STOCK_QTY'  => 'STOCK_BALANCE.VALUE',
            ],
            'filter' => $ormFilter,
            'order'  => ['SORT' => 'ASC', 'ID' => 'DESC'],
            'cache'  => ['ttl' => 3600, 'cache_joins' => true],
        ]);

        return $res->fetchAll();
    }

    /**
     * Формирование дилерского КП и мгновенная передача сделки в Битрикс24 (crm.deal.add + productrows.set)
     */
    public function createBitrix24Quote(array $quote): array
    {
        $http = new HttpClient(['socketTimeout' => 5, 'streamTimeout' => 8]);
        $http->setHeader('Content-Type', 'application/json');

        $dealPayload = [
            'fields' => [
                'TITLE'               => sprintf('КП STAHLBERG: %s (%d шт.)', $quote['model'], (int) $quote['qty']),
                'CATEGORY_ID'         => 2, // Воронка «Дилеры и архитекторы»
                'STAGE_ID'            => 'C2:NEW',
                'OPPORTUNITY'         => (float) $quote['total_rub'],
                'CURRENCY_ID'         => 'RUB',
                'UF_CRM_DEALER_INN'   => (string) ($quote['inn'] ?? ''),
                'UF_CRM_FINISH_RAL'   => (string) ($quote['finish'] ?? 'Matte Copper'),
                'COMMENTS'            => sprintf(
                    'Запрос КП с сайта stahlberg.ru. Контакт: %s, тел: %s.',
                    $quote['contact_name'],
                    $quote['phone']
                ),
            ],
            'params' => ['REGISTER_SONET_EVENT' => 'Y'],
        ];

        $raw = $http->post($this->b24WebhookUrl . '/crm.deal.add.json', json_encode($dealPayload, JSON_UNESCAPED_UNICODE));
        $data = json_decode((string) $raw, true) ?: [];
        $dealId = (int) ($data['result'] ?? 0);

        if ($dealId > 0) {
            $http->post($this->b24WebhookUrl . '/crm.deal.productrows.set.json', json_encode([
                'id'   => $dealId,
                'rows' => [[
                    'PRODUCT_NAME' => (string) $quote['model'],
                    'PRICE'        => (float) $quote['unit_price'],
                    'QUANTITY'     => (int) $quote['qty'],
                ]],
            ], JSON_UNESCAPED_UNICODE));
        }

        return ['ok' => $dealId > 0, 'b24_deal_id' => $dealId];
    }
}
