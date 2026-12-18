<?php
/**
 * KAMA STUDIO — Custom WordPress Theme Functions (CPT + ACF Pro + REST API)
 * Без тяжёлых конструкторов (Elementor/WPBakery): чистая вёрстка, строгие типы, кэширование.
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 1. Регистрация Custom Post Type "projects" и таксономии "project_type"
 */
add_action('init', function (): void {
    register_post_type('kama_project', [
        'labels' => [
            'name'          => 'Проекты бюро',
            'singular_name' => 'Проект',
            'add_new_item'  => 'Добавить проект',
            'edit_item'     => 'Редактировать проект',
        ],
        'public'        => true,
        'show_in_rest'  => true,
        'rest_base'     => 'projects',
        'menu_icon'     => 'dashicons-building',
        'supports'      => ['title', 'editor', 'thumbnail', 'excerpt', 'revisions'],
        'rewrite'       => ['slug' => 'projects', 'with_front' => false],
        'has_archive'   => true,
    ]);

    register_taxonomy('project_category', ['kama_project'], [
        'labels'       => ['name' => 'Типологии', 'singular_name' => 'Типология'],
        'hierarchical' => true,
        'show_in_rest' => true,
        'rewrite'      => ['slug' => 'typology'],
    ]);
});

/**
 * 2. Программная регистрация ACF Pro полей (JSON-синхронизация + версионирование в Git)
 */
add_action('acf/init', function (): void {
    if (!function_exists('acf_add_local_field_group')) {
        return;
    }

    acf_add_local_field_group([
        'key'      => 'group_kama_project_specs',
        'title'    => 'Архитектурные параметры объекта',
        'fields'   => [
            [
                'key'           => 'field_kama_area_sqm',
                'label'         => 'Площадь (м²)',
                'name'          => 'area_sqm',
                'type'          => 'number',
                'required'      => 1,
                'min'           => 20,
                'max'           => 25000,
            ],
            [
                'key'           => 'field_kama_year',
                'label'         => 'Год реализации',
                'name'          => 'completion_year',
                'type'          => 'number',
                'default_value' => 2026,
            ],
            [
                'key'           => 'field_kama_location',
                'label'         => 'Локация',
                'name'          => 'location',
                'type'          => 'text',
                'placeholder'   => 'Москва · Патриаршие пруды',
            ],
            [
                'key'           => 'field_kama_materials',
                'label'         => 'Ключевые материалы',
                'name'          => 'materials',
                'type'          => 'text',
                'placeholder'   => 'Травертин, бетон, копчёный дуб',
            ],
            [
                'key'           => 'field_kama_featured',
                'label'         => 'Закрепить на первом экране (Hero)',
                'name'          => 'is_hero_featured',
                'type'          => 'true_false',
                'ui'            => 1,
            ],
        ],
        'location' => [[['param' => 'post_type', 'operator' => '==', 'value' => 'kama_project']]],
    ]);
});

/**
 * 3. Кастомный WP REST API эндпоинт для мгновенной фильтрации портфолио с Transient-кэшем
 * GET /wp-json/kama/v1/projects?typology=residential&min_area=120
 */
add_action('rest_api_init', function (): void {
    register_rest_route('kama/v1', '/projects', [
        'methods'             => WP_REST_Server::READABLE,
        'permission_callback' => '__return_true',
        'args'                => [
            'typology' => [
                'type'              => 'string',
                'sanitize_callback' => 'sanitize_key',
            ],
            'min_area' => [
                'type'              => 'integer',
                'default'           => 0,
                'sanitize_callback' => 'absint',
            ],
        ],
        'callback'            => function (WP_REST_Request $req): WP_REST_Response {
            $typology = (string) $req->get_param('typology');
            $minArea  = (int) $req->get_param('min_area');
            $cacheKey = 'kama_proj_' . md5($typology . '|' . $minArea);

            $cached = get_transient($cacheKey);
            if ($cached !== false) {
                return new WP_REST_Response($cached, 200, ['X-Kama-Cache' => 'HIT']);
            }

            $args = [
                'post_type'      => 'kama_project',
                'post_status'    => 'publish',
                'posts_per_page' => 24,
                'no_found_rows'  => true,
            ];

            if ($typology !== '' && $typology !== 'all') {
                $args['tax_query'] = [[
                    'taxonomy' => 'project_category',
                    'field'    => 'slug',
                    'terms'    => $typology,
                ]];
            }

            if ($minArea > 0) {
                $args['meta_query'] = [[
                    'key'     => 'area_sqm',
                    'value'   => $minArea,
                    'type'    => 'NUMERIC',
                    'compare' => '>=',
                ]];
            }

            $query = new WP_Query($args);
            $items = [];
            foreach ($query->posts as $post) {
                $items[] = [
                    'id'        => $post->ID,
                    'title'     => get_the_title($post),
                    'slug'      => $post->post_name,
                    'area_sqm'  => (int) get_field('area_sqm', $post->ID),
                    'year'      => (int) get_field('completion_year', $post->ID),
                    'location'  => (string) get_field('location', $post->ID),
                    'materials' => (string) get_field('materials', $post->ID),
                    'cover_url' => get_the_post_thumbnail_url($post->ID, 'large') ?: '',
                    'permalink' => get_permalink($post->ID),
                ];
            }

            set_transient($cacheKey, $items, 10 * MINUTE_IN_SECONDS);
            return new WP_REST_Response($items, 200, ['X-Kama-Cache' => 'MISS']);
        },
    ]);
});

/**
 * 4. Автосброс transient-кэша при сохранении проекта в админке
 */
add_action('save_post_kama_project', function (): void {
    global $wpdb;
    $wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE '_transient_kama_proj_%'");
});
