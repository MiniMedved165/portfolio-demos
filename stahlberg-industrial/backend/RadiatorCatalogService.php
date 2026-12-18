<?php
/**
 * STAHLBERG — 1С-Битрикс D7: Сервис каталога радиаторов, фасетного фильтра и инженерного расчёта теплопотерь
 */

declare(strict_types=1);

namespace Stahlberg\Catalog;

use Bitrix\Iblock\Elements\ElementRadiatorsTable;
use Bitrix\Main\Loader;

final class RadiatorCatalogService
{
    private const IBLOCK_ID = 14;
    private const BASE_WATT_PER_SQM = 100.0;

    private SmartFilterCache $cache;
    private Bitrix24DealGateway $b24Gateway;

    public function __construct(
        string $b24WebhookUrl,
        ?SmartFilterCache $cache = null,
        ?Bitrix24DealGateway $b24Gateway = null
    ) {
        $this->cache = $cache ?? new SmartFilterCache(self::IBLOCK_ID);
        $this->b24Gateway = $b24Gateway ?? new Bitrix24DealGateway($b24WebhookUrl);
    }

    /**
     * Фасетная выборка моделей радиаторов через Bitrix D7 ORM с тегированным кешированием
     *
     * @param array<string, mixed> $filter
     * @return array<string, mixed>
     */
    public function filterModels(array $filter): array
    {
        $normalized = [
            'min_watt'      => isset($filter['min_watt']) ? (int) $filter['min_watt'] : 0,
            'max_watt'      => isset($filter['max_watt']) ? (int) $filter['max_watt'] : 0,
            'material'      => isset($filter['material']) ? trim((string) $filter['material']) : 'all',
            'finish'        => isset($filter['finish']) ? trim((string) $filter['finish']) : 'all',
            'ral_code'      => isset($filter['ral_code']) ? trim((string) $filter['ral_code']) : 'all',
            'height_mm'     => isset($filter['height_mm']) ? (int) $filter['height_mm'] : 0,
            'connection'    => isset($filter['connection']) ? trim((string) $filter['connection']) : 'all',
            'only_in_stock' => !empty($filter['only_in_stock']),
            'sort'          => (string) ($filter['sort'] ?? 'popular'),
            'limit'         => min(50, max(1, (int) ($filter['limit'] ?? 24))),
        ];

        $cached = $this->cache->remember('models', $normalized, function () use ($normalized): array {
            if (!Loader::includeModule('iblock')) {
                throw new \RuntimeException('Модуль iblock не подключён');
            }

            $ormFilter = ['=ACTIVE' => 'Y'];

            if ($normalized['min_watt'] > 0) {
                $ormFilter['>=POWER_WATT.VALUE'] = $normalized['min_watt'];
            }
            if ($normalized['max_watt'] > 0) {
                $ormFilter['<=POWER_WATT.VALUE'] = $normalized['max_watt'];
            }
            if ($normalized['material'] !== '' && $normalized['material'] !== 'all') {
                $ormFilter['=MATERIAL_CODE.VALUE'] = $normalized['material'];
            }
            if ($normalized['finish'] !== '' && $normalized['finish'] !== 'all') {
                $ormFilter['=FINISH_CODE.VALUE'] = $normalized['finish'];
            }
            if ($normalized['ral_code'] !== '' && $normalized['ral_code'] !== 'all') {
                $ormFilter['=RAL_CODE.VALUE'] = $normalized['ral_code'];
            }
            if ($normalized['height_mm'] > 0) {
                $ormFilter['=HEIGHT_MM.VALUE'] = $normalized['height_mm'];
            }
            if ($normalized['connection'] !== '' && $normalized['connection'] !== 'all') {
                $ormFilter['=CONNECTION_TYPE.VALUE'] = $normalized['connection'];
            }
            if ($normalized['only_in_stock']) {
                $ormFilter['>STOCK_BALANCE.VALUE'] = 0;
            }

            $order = match ($normalized['sort']) {
                'price_asc'  => ['BASE_PRICE.VALUE' => 'ASC', 'ID' => 'DESC'],
                'price_desc' => ['BASE_PRICE.VALUE' => 'DESC', 'ID' => 'DESC'],
                'power_desc' => ['POWER_WATT.VALUE' => 'DESC', 'ID' => 'DESC'],
                default      => ['SORT' => 'ASC', 'ID' => 'DESC'],
            };

            $res = ElementRadiatorsTable::getList([
                'select' => [
                    'ID',
                    'NAME',
                    'CODE',
                    'POWER_WATT'  => 'POWER_WATT.VALUE',
                    'HEIGHT_MM'   => 'HEIGHT_MM.VALUE',
                    'WIDTH_MM'    => 'WIDTH_MM.VALUE',
                    'MATERIAL'    => 'MATERIAL_CODE.VALUE',
                    'FINISH'      => 'FINISH_CODE.VALUE',
                    'RAL_CODE'    => 'RAL_CODE.VALUE',
                    'CONNECTION'  => 'CONNECTION_TYPE.VALUE',
                    'PRESSURE'    => 'WORK_PRESSURE.VALUE',
                    'PRICE_RUB'   => 'BASE_PRICE.VALUE',
                    'STOCK_QTY'   => 'STOCK_BALANCE.VALUE',
                ],
                'filter' => $ormFilter,
                'order'  => $order,
                'limit'  => $normalized['limit'],
                'cache'  => ['ttl' => 3600, 'cache_joins' => true],
            ]);

            $rows = [];
            while ($item = $res->fetch()) {
                $rows[] = [
                    'id'          => (int) $item['ID'],
                    'name'        => (string) $item['NAME'],
                    'code'        => (string) $item['CODE'],
                    'power_watt'  => (int) $item['POWER_WATT'],
                    'height_mm'   => (int) $item['HEIGHT_MM'],
                    'width_mm'    => (int) ($item['WIDTH_MM'] ?? 456),
                    'material'    => (string) ($item['MATERIAL'] ?? 'steel'),
                    'finish'      => (string) ($item['FINISH'] ?? 'anthracite'),
                    'ral_code'    => (string) ($item['RAL_CODE'] ?? 'RAL 7016'),
                    'connection'  => (string) ($item['CONNECTION'] ?? 'bottom'),
                    'pressure'    => (int) ($item['PRESSURE'] ?? 16),
                    'price_rub'   => (float) $item['PRICE_RUB'],
                    'stock_qty'   => (int) $item['STOCK_QTY'],
                ];
            }

            return $rows;
        });

        return [
            'items'     => $cached['data'],
            'total'     => count($cached['data']),
            'fromCache' => $cached['fromCache'],
        ];
    }

    /**
     * Сводка доступных фасетов (материалы, оттенки RAL, высоты, диапазоны мощности)
     *
     * @return array<string, mixed>
     */
    public function getFacetSummary(): array
    {
        $cached = $this->cache->remember('facets', ['iblock' => self::IBLOCK_ID], function (): array {
            $all = $this->filterModels(['limit' => 50])['items'];
            $materials = [];
            $ralCodes = [];
            $heights = [];
            $minWatt = PHP_INT_MAX;
            $maxWatt = 0;

            foreach ($all as $item) {
                $materials[$item['material']] = ($materials[$item['material']] ?? 0) + 1;
                $ralCodes[$item['ral_code']] = ($ralCodes[$item['ral_code']] ?? 0) + 1;
                $heights[$item['height_mm']] = ($heights[$item['height_mm']] ?? 0) + 1;
                $minWatt = min($minWatt, $item['power_watt']);
                $maxWatt = max($maxWatt, $item['power_watt']);
            }

            ksort($heights);

            return [
                'materials' => $materials,
                'ral_codes' => $ralCodes,
                'heights'   => $heights,
                'watt_min'  => $minWatt === PHP_INT_MAX ? 0 : $minWatt,
                'watt_max'  => $maxWatt,
            ];
        });

        return $cached['data'];
    }

    /**
     * Инженерный тепловой расчёт (EN 442 / СП 60.13330) с подбором моделей и расчётом дилерской скидки
     *
     * @return array<string, mixed>
     */
    public function calculateThermalSpec(
        float $areaSqm,
        float $ceilingHeightM = 3.0,
        string $glazingType = 'standard',
        string $climateZone = 'center',
        int $unitsCount = 1
    ): array {
        $safeArea = max(6.0, min(2500.0, $areaSqm));
        $safeHeight = max(2.4, min(8.0, $ceilingHeightM));
        $safeUnits = max(1, min(60, $unitsCount));

        $heightFactor = $safeHeight / 2.7;
        $glazingFactor = match ($glazingType) {
            'panoramic' => 1.28,
            'corner'    => 1.15,
            default     => 1.0,
        };
        $climateFactor = match ($climateZone) {
            'north' => 1.25,
            'south' => 0.85,
            default => 1.0,
        };

        $rawWatt = $safeArea * self::BASE_WATT_PER_SQM * $heightFactor * $glazingFactor * $climateFactor;
        $requiredTotalWatt = (int) (ceil(($rawWatt * 1.12) / 50) * 50); // запас 12% по EN 442
        $wattPerUnit = (int) ceil($requiredTotalWatt / $safeUnits);

        $recommended = $this->filterModels([
            'min_watt'      => max(800, (int) ($wattPerUnit * 0.9)),
            'only_in_stock' => true,
            'sort'          => 'price_asc',
            'limit'         => 4,
        ])['items'];

        $discountPercent = $this->resolveDealerDiscount($safeUnits);

        return [
            'area_sqm'            => $safeArea,
            'ceiling_height_m'    => $safeHeight,
            'required_total_watt' => $requiredTotalWatt,
            'required_per_unit'   => $wattPerUnit,
            'units_count'         => $safeUnits,
            'dealer_discount_pct' => $discountPercent,
            'recommended_models'  => $recommended,
        ];
    }

    /**
     * Сформировать коммерческое предложение и передать сделку в Битрикс24
     *
     * @param array<string, mixed> $quote
     * @return array<string, mixed>
     */
    public function createBitrix24Quote(array $quote): array
    {
        $qty = max(1, (int) ($quote['qty'] ?? 1));
        $unitPrice = max(0.0, (float) ($quote['unit_price'] ?? 0));
        $discountPct = $this->resolveDealerDiscount($qty);
        $netUnitPrice = round($unitPrice * (1 - $discountPct / 100), 2);

        $quote['qty'] = $qty;
        $quote['unit_price'] = $netUnitPrice;
        $quote['total_rub'] = round($netUnitPrice * $qty, 2);

        $result = $this->b24Gateway->createDealerQuoteDeal($quote);
        $result['discount_pct'] = $discountPct;

        return $result;
    }

    public function resolveDealerDiscount(int $totalUnits): int
    {
        return match (true) {
            $totalUnits >= 20 => 15,
            $totalUnits >= 10 => 10,
            $totalUnits >= 5  => 5,
            default           => 0,
        };
    }

    public function getGateway(): Bitrix24DealGateway
    {
        return $this->b24Gateway;
    }
}
