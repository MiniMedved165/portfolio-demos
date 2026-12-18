<?php
/**
 * STAHLBERG — Тегированное кеширование фасетного умного фильтра каталога (1С-Битрикс D7)
 */

declare(strict_types=1);

namespace Stahlberg\Catalog;

use Bitrix\Main\Application;
use Bitrix\Main\Data\Cache;

final class SmartFilterCache
{
    private const CACHE_BASE_DIR = '/stahlberg/smart_filter';
    private const DEFAULT_TTL = 3600;

    private int $iblockId;
    private int $defaultTtl;

    public function __construct(int $iblockId = 14, int $defaultTtl = self::DEFAULT_TTL)
    {
        $this->iblockId = $iblockId;
        $this->defaultTtl = max(60, $defaultTtl);
    }

    /**
     * Получить данные из тегированного кеша D7 или вычислить их через callback
     *
     * @param string               $namespace Пространство ключей ('models' | 'facets' | 'calc')
     * @param array<string, mixed> $params    Параметры фильтрации
     * @param callable             $resolver  Функция вычисления данных при промахе кеша
     * @param int|null             $ttl       Время жизни кеша в секундах
     * @return array<string, mixed>
     */
    public function remember(string $namespace, array $params, callable $resolver, ?int $ttl = null): array
    {
        $cacheTtl = $ttl ?? $this->defaultTtl;
        $cacheKey = $this->buildCacheKey($namespace, $params);
        $cacheDir = self::CACHE_BASE_DIR . '/' . preg_replace('/[^a-z0-9_-]/i', '', $namespace);

        $cache = Cache::createInstance();
        if ($cache->initCache($cacheTtl, $cacheKey, $cacheDir)) {
            $cached = $cache->getVars();
            if (is_array($cached)) {
                return [
                    'data'      => $cached['data'] ?? [],
                    'fromCache' => true,
                    'cacheKey'  => $cacheKey,
                ];
            }
        }

        if ($cache->startDataCache()) {
            $taggedCache = Application::getInstance()->getTaggedCache();
            $taggedCache->startTagCache($cacheDir);
            $taggedCache->registerTag('iblock_id_' . $this->iblockId);
            $taggedCache->registerTag('stahlberg_catalog_' . $namespace);

            try {
                $data = $resolver();
            } catch (\Throwable $e) {
                $taggedCache->abortTagCache();
                $cache->abortDataCache();
                throw $e;
            }

            if (empty($data)) {
                $taggedCache->abortTagCache();
                $cache->abortDataCache();
                return [
                    'data'      => [],
                    'fromCache' => false,
                    'cacheKey'  => $cacheKey,
                ];
            }

            $taggedCache->endTagCache();
            $cache->endDataCache([
                'data'      => $data,
                'createdAt' => time(),
            ]);

            return [
                'data'      => $data,
                'fromCache' => false,
                'cacheKey'  => $cacheKey,
            ];
        }

        return [
            'data'      => $resolver(),
            'fromCache' => false,
            'cacheKey'  => $cacheKey,
        ];
    }

    /**
     * Сбросить весь тегированный кеш каталога при обновлении элементов или остатков из 1С
     */
    public function invalidateCatalog(): void
    {
        $taggedCache = Application::getInstance()->getTaggedCache();
        $taggedCache->clearByTag('iblock_id_' . $this->iblockId);
        $taggedCache->clearByTag('stahlberg_catalog_models');
        $taggedCache->clearByTag('stahlberg_catalog_facets');
    }

    /**
     * Детерминированное построение ключа кеша с нормализацией порядка и типов параметров
     *
     * @param array<string, mixed> $params
     */
    public function buildCacheKey(string $namespace, array $params): string
    {
        $normalized = $this->normalizeParams($params);
        $hash = hash('sha256', json_encode($normalized, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        return sprintf('stahlberg_%d_%s_%s', $this->iblockId, $namespace, substr($hash, 0, 24));
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function normalizeParams(array $params): array
    {
        ksort($params);
        $out = [];

        foreach ($params as $key => $value) {
            if ($value === null || $value === '' || $value === 'all') {
                continue;
            }
            if (is_array($value)) {
                $out[$key] = $this->normalizeParams($value);
            } elseif (is_bool($value)) {
                $out[$key] = $value ? 1 : 0;
            } elseif (is_numeric($value)) {
                $out[$key] = (int) $value;
            } else {
                $out[$key] = trim((string) $value);
            }
        }

        return $out;
    }
}
