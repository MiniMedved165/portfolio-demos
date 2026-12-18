<?php
/**
 * KAMA STUDIO — Регистрация Custom Post Types и таксономий.
 *
 * Содержит:
 * - CPT `kama_project`: архитектурные резиденции, интерьеры и павильоны
 * - CPT `kama_lead`: приватный реестр заявок на проектирование из формы
 * - Таксономия `project_category`: типологии (residences, interiors, pavilions)
 * - Таксономия `project_material`: основные материалы (бетон, травертин, дерево)
 *
 * @package KamaStudio
 */

declare(strict_types=1);

namespace KamaStudio\CPT;

if (!defined('ABSPATH')) {
    exit;
}

add_action('init', static function (): void {
    register_post_type('kama_project', [
        'labels' => [
            'name'               => 'Проекты бюро',
            'singular_name'      => 'Проект',
            'add_new'            => 'Добавить объект',
            'add_new_item'       => 'Новый архитектурный объект',
            'edit_item'          => 'Редактировать объект',
            'view_item'          => 'Открыть объект',
            'search_items'       => 'Найти проект',
            'not_found'          => 'Проекты не найдены',
            'menu_name'          => 'Резиденции',
        ],
        'public'             => true,
        'show_in_rest'       => true,
        'rest_base'          => 'projects',
        'menu_position'      => 5,
        'menu_icon'          => 'dashicons-building',
        'supports'           => ['title', 'editor', 'thumbnail', 'excerpt', 'revisions', 'page-attributes'],
        'rewrite'            => ['slug' => 'projects', 'with_front' => false],
        'has_archive'        => true,
        'show_in_nav_menus'  => true,
    ]);

    register_post_type('kama_lead', [
        'labels' => [
            'name'          => 'Заявки архитектору',
            'singular_name' => 'Заявка',
            'menu_name'     => 'Заявки KAMA',
        ],
        'public'              => false,
        'show_ui'             => true,
        'show_in_rest'        => false,
        'exclude_from_search' => true,
        'menu_position'       => 26,
        'menu_icon'           => 'dashicons-email-alt',
        'supports'            => ['title', 'custom-fields'],
        'capabilities'        => [
            'create_posts' => 'do_not_allow',
        ],
        'map_meta_cap'        => true,
    ]);

    register_taxonomy('project_category', ['kama_project'], [
        'labels' => [
            'name'          => 'Категории объектов',
            'singular_name' => 'Категория',
            'add_new_item'  => 'Добавить категорию',
        ],
        'hierarchical'      => true,
        'show_in_rest'      => true,
        'show_admin_column' => true,
        'rewrite'           => ['slug' => 'typology', 'with_front' => false],
    ]);

    register_taxonomy('project_material', ['kama_project'], [
        'labels' => [
            'name'          => 'Ключевые материалы',
            'singular_name' => 'Материал',
        ],
        'hierarchical'      => false,
        'show_in_rest'      => true,
        'show_admin_column' => true,
        'rewrite'           => ['slug' => 'material', 'with_front' => false],
    ]);
});

/**
 * Предустановленные термины таксономии при активации темы.
 */
add_action('after_switch_theme', static function (): void {
    $defaults = [
        'residences' => 'Резиденции',
        'interiors'  => 'Интерьеры',
        'pavilions'  => 'Павильоны',
    ];

    foreach ($defaults as $slug => $label) {
        if (!term_exists($slug, 'project_category')) {
            wp_insert_term($label, 'project_category', ['slug' => $slug]);
        }
    }

    flush_rewrite_rules();
});

/**
 * Дополнительные колонки в админ-таблице проектов (площадь, локация, статус).
 */
add_filter('manage_kama_project_posts_columns', static function (array $columns): array {
    $inserted = [];
    foreach ($columns as $key => $title) {
        $inserted[$key] = $title;
        if ($key === 'title') {
            $inserted['kama_area']     = 'Площадь';
            $inserted['kama_location'] = 'Локация';
            $inserted['kama_year']     = 'Год';
        }
    }
    return $inserted;
});

add_action('manage_kama_project_posts_custom_column', static function (string $column, int $postId): void {
    if (!function_exists('get_field')) {
        return;
    }

    match ($column) {
        'kama_area'     => print esc_html((string) get_field('area_sqm', $postId)) . ' м²',
        'kama_location' => print esc_html((string) get_field('location', $postId)),
        'kama_year'     => print esc_html((string) get_field('completion_year', $postId)),
        default         => null,
    };
}, 10, 2);
