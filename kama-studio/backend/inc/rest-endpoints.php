<?php
/**
 * KAMA STUDIO — Кастомные WP REST API эндпоинты с Transient-кэшированием.
 *
 * Эндпоинты:
 * - GET  /wp-json/kama/v1/projects              — каталог объектов с фильтрацией и кэшем (15 мин)
 * - GET  /wp-json/kama/v1/projects/(?P<slug>...) — детальная карточка проекта
 * - POST /wp-json/kama/v1/estimate              — серверный расчёт стоимости проектирования по м²
 * - POST /wp-json/kama/v1/inquiries             — приём заявки архитектору с rate-limiting
 *
 * @package KamaStudio
 */

declare(strict_types=1);

namespace KamaStudio\REST;

use WP_Error;
use WP_Post;
use WP_Query;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

if (!defined('ABSPATH')) {
    exit;
}

const CACHE_GROUP_VERSION_OPTION = 'kama_rest_cache_ver';
const CACHE_TTL_SECONDS          = 900; // 15 минут

/**
 * Возвращает текущую версию transient-кэша для O(1)-инвалидации без LIKE-запросов по wp_options.
 */
function get_cache_version(): int
{
    $ver = (int) get_option(CACHE_GROUP_VERSION_OPTION, 1);
    return $ver > 0 ? $ver : 1;
}

/**
 * Форматирует WP_Post проекта в компактный JSON-объект для фронтенда.
 *
 * @return array<string, mixed>
 */
function serialize_project(WP_Post $post, bool $includeGallery = false): array
{
    $terms = get_the_terms($post->ID, 'project_category');
    $primaryTerm = (is_array($terms) && !empty($terms)) ? $terms[0] : null;

    $field = static fn(string $name, mixed $fallback = ''): mixed =>
        function_exists('get_field') ? (get_field($name, $post->ID) ?: $fallback) : $fallback;

    $payload = [
        'id'           => $post->ID,
        'slug'         => $post->post_name,
        'title'        => get_the_title($post),
        'excerpt'      => wp_strip_all_tags(get_the_excerpt($post)),
        'category'     => $primaryTerm ? $primaryTerm->slug : 'residences',
        'categoryName' => $primaryTerm ? $primaryTerm->name : 'Резиденции',
        'areaSqm'      => (int) $field('area_sqm', 0),
        'year'         => (int) $field('completion_year', 2026),
        'levels'       => (int) $field('levels_count', 2),
        'status'       => (string) $field('project_status', 'completed'),
        'location'     => (string) $field('location', ''),
        'materials'    => (string) $field('materials', ''),
        'budgetMln'    => (float) $field('budget_mln', 0),
        'videoTourUrl' => (string) $field('video_tour_url', ''),
        'isFeatured'   => (bool) $field('is_hero_featured', false),
        'coverUrl'     => get_the_post_thumbnail_url($post->ID, 'kama-card') ?: '',
        'permalink'    => get_permalink($post->ID),
    ];

    if ($includeGallery) {
        $rawGallery = $field('project_gallery', []);
        $payload['content'] = apply_filters('the_content', $post->post_content);
        $payload['gallery'] = is_array($rawGallery)
            ? array_values(array_map(
                static fn(array $img): array => [
                    'url' => (string) ($img['sizes']['kama-interior'] ?? $img['url'] ?? ''),
                    'alt' => (string) ($img['alt'] ?? $post->post_title),
                ],
                $rawGallery
            ))
            : [];
    }

    return $payload;
}

add_action('rest_api_init', static function (): void {
    // 1. Каталог проектов с фильтрами и transient-кэшем
    register_rest_route('kama/v1', '/projects', [
        'methods'             => WP_REST_Server::READABLE,
        'permission_callback' => '__return_true',
        'args'                => [
            'category' => [
                'type'              => 'string',
                'default'           => 'all',
                'sanitize_callback' => 'sanitize_key',
            ],
            'min_area' => [
                'type'              => 'integer',
                'default'           => 0,
                'sanitize_callback' => 'absint',
            ],
            'max_area' => [
                'type'              => 'integer',
                'default'           => 0,
                'sanitize_callback' => 'absint',
            ],
            'per_page' => [
                'type'              => 'integer',
                'default'           => 24,
                'sanitize_callback' => static fn($v): int => min(48, max(1, absint($v))),
            ],
        ],
        'callback'            => static function (WP_REST_Request $req): WP_REST_Response {
            $category = (string) $req->get_param('category');
            $minArea  = (int) $req->get_param('min_area');
            $maxArea  = (int) $req->get_param('max_area');
            $perPage  = (int) $req->get_param('per_page');

            $cacheKey = sprintf(
                'kama_v%d_proj_%s',
                get_cache_version(),
                md5("{$category}|{$minArea}|{$maxArea}|{$perPage}")
            );

            $cached = get_transient($cacheKey);
            if ($cached !== false) {
                return new WP_REST_Response($cached, 200, [
                    'X-Kama-Cache'  => 'HIT',
                    'Cache-Control' => 'public, max-age=300',
                ]);
            }

            $queryArgs = [
                'post_type'      => 'kama_project',
                'post_status'    => 'publish',
                'posts_per_page' => $perPage,
                'orderby'        => ['menu_order' => 'ASC', 'date' => 'DESC'],
                'no_found_rows'  => true,
            ];

            if ($category !== '' && $category !== 'all') {
                $queryArgs['tax_query'] = [[
                    'taxonomy' => 'project_category',
                    'field'    => 'slug',
                    'terms'    => $category,
                ]];
            }

            $metaQuery = [];
            if ($minArea > 0) {
                $metaQuery[] = [
                    'key'     => 'area_sqm',
                    'value'   => $minArea,
                    'type'    => 'NUMERIC',
                    'compare' => '>=',
                ];
            }
            if ($maxArea > 0 && $maxArea >= $minArea) {
                $metaQuery[] = [
                    'key'     => 'area_sqm',
                    'value'   => $maxArea,
                    'type'    => 'NUMERIC',
                    'compare' => '<=',
                ];
            }
            if (!empty($metaQuery)) {
                $queryArgs['meta_query'] = $metaQuery;
            }

            $query = new WP_Query($queryArgs);
            $items = array_map(
                static fn(WP_Post $p): array => serialize_project($p, false),
                $query->posts
            );

            $responsePayload = [
                'count'    => count($items),
                'category' => $category,
                'items'    => $items,
            ];

            set_transient($cacheKey, $responsePayload, CACHE_TTL_SECONDS);

            return new WP_REST_Response($responsePayload, 200, [
                'X-Kama-Cache'  => 'MISS',
                'Cache-Control' => 'public, max-age=300',
            ]);
        },
    ]);

    // 2. Детальная карточка объекта по slug
    register_rest_route('kama/v1', '/projects/(?P<slug>[a-z0-9-]+)', [
        'methods'             => WP_REST_Server::READABLE,
        'permission_callback' => '__return_true',
        'callback'            => static function (WP_REST_Request $req): WP_REST_Response|WP_Error {
            $slug = sanitize_title((string) $req->get_param('slug'));
            $cacheKey = sprintf('kama_v%d_single_%s', get_cache_version(), md5($slug));

            $cached = get_transient($cacheKey);
            if ($cached !== false) {
                return new WP_REST_Response($cached, 200, ['X-Kama-Cache' => 'HIT']);
            }

            $post = get_page_by_path($slug, OBJECT, 'kama_project');
            if (!$post instanceof WP_Post || $post->post_status !== 'publish') {
                return new WP_Error('kama_not_found', 'Проект не найден.', ['status' => 404]);
            }

            $data = serialize_project($post, true);
            set_transient($cacheKey, $data, CACHE_TTL_SECONDS);

            return new WP_REST_Response($data, 200, ['X-Kama-Cache' => 'MISS']);
        },
    ]);

    // 3. Серверный калькулятор стоимости проектирования по площади и формату работы
    register_rest_route('kama/v1', '/estimate', [
        'methods'             => WP_REST_Server::CREATABLE,
        'permission_callback' => '__return_true',
        'args'                => [
            'area_sqm' => [
                'type'              => 'integer',
                'required'          => true,
                'sanitize_callback' => static fn($v): int => min(5000, max(60, absint($v))),
            ],
            'package' => [
                'type'              => 'string',
                'default'           => 'full',
                'enum'              => ['concept', 'full', 'turnkey'],
                'sanitize_callback' => 'sanitize_key',
            ],
            'with_interior' => [
                'type'    => 'boolean',
                'default' => true,
            ],
        ],
        'callback'            => static function (WP_REST_Request $req): WP_REST_Response {
            $area         = (int) $req->get_param('area_sqm');
            $package      = (string) $req->get_param('package');
            $withInterior = (bool) $req->get_param('with_interior');

            $baseRates = [
                'concept' => 6500,
                'full'    => 11500,
                'turnkey' => 16500,
            ];

            $ratePerSqm = $baseRates[$package] ?? 11500;
            if ($withInterior) {
                $ratePerSqm += 4200;
            }

            // Масштабный коэффициент для крупных резиденций свыше 600 м²
            $scaleFactor = $area >= 600 ? 0.92 : 1.0;
            $totalRub    = (int) round($area * $ratePerSqm * $scaleFactor, -3);
            $months      = match ($package) {
                'concept' => 2,
                'full'    => $area > 500 ? 5 : 4,
                'turnkey' => $area > 500 ? 8 : 6,
                default   => 4,
            };

            return new WP_REST_Response([
                'areaSqm'       => $area,
                'package'       => $package,
                'withInterior'  => $withInterior,
                'ratePerSqmRub' => $ratePerSqm,
                'totalRub'      => $totalRub,
                'timelineMonth' => $months,
            ], 200);
        },
    ]);

    // 4. Приём заявки архитектору с антиспам-ограничением (rate limit по IP)
    register_rest_route('kama/v1', '/inquiries', [
        'methods'             => WP_REST_Server::CREATABLE,
        'permission_callback' => '__return_true',
        'args'                => [
            'name'    => ['type' => 'string', 'required' => true, 'sanitize_callback' => 'sanitize_text_field'],
            'phone'   => ['type' => 'string', 'required' => true, 'sanitize_callback' => 'sanitize_text_field'],
            'area'    => ['type' => 'integer', 'default' => 350, 'sanitize_callback' => 'absint'],
            'package' => ['type' => 'string', 'default' => 'full', 'sanitize_callback' => 'sanitize_key'],
            'message' => ['type' => 'string', 'default' => '', 'sanitize_callback' => 'sanitize_textarea_field'],
        ],
        'callback'            => static function (WP_REST_Request $req): WP_REST_Response|WP_Error {
            $ipHash   = md5((string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'));
            $rateKey  = 'kama_lead_rl_' . $ipHash;
            $attempts = (int) get_transient($rateKey);

            if ($attempts >= 5) {
                return new WP_Error(
                    'kama_rate_limited',
                    'Слишком много обращений. Повторите попытку через 10 минут.',
                    ['status' => 429]
                );
            }

            $name    = trim((string) $req->get_param('name'));
            $phone   = trim((string) $req->get_param('phone'));
            $area    = (int) $req->get_param('area');
            $package = (string) $req->get_param('package');
            $message = (string) $req->get_param('message');

            if (mb_strlen($name) < 2 || mb_strlen($phone) < 6) {
                return new WP_Error('kama_invalid_lead', 'Укажите корректное имя и телефон.', ['status' => 422]);
            }

            $leadId = wp_insert_post([
                'post_type'   => 'kama_lead',
                'post_status' => 'private',
                'post_title'  => sprintf('%s — %d м² (%s)', $name, $area, current_time('d.m.Y H:i')),
                'meta_input'  => [
                    '_kama_lead_name'    => $name,
                    '_kama_lead_phone'   => $phone,
                    '_kama_lead_area'    => $area,
                    '_kama_lead_package' => $package,
                    '_kama_lead_message' => $message,
                ],
            ], true);

            if (is_wp_error($leadId)) {
                return $leadId;
            }

            set_transient($rateKey, $attempts + 1, 10 * MINUTE_IN_SECONDS);

            return new WP_REST_Response([
                'ok'     => true,
                'leadId' => $leadId,
                'status' => 'Заявка зарегистрирована. Ведущий архитектор свяжется с вами в течение дня.',
            ], 201);
        },
    ]);
});

/**
 * Автоматическая инвалидация transient-кэша при изменении проектов или таксономий.
 */
$bumpCacheVersion = static function (): void {
    update_option(CACHE_GROUP_VERSION_OPTION, get_cache_version() + 1, false);
};

add_action('save_post_kama_project', $bumpCacheVersion);
add_action('deleted_post', $bumpCacheVersion);
add_action('edited_project_category', $bumpCacheVersion);
add_action('created_project_category', $bumpCacheVersion);
