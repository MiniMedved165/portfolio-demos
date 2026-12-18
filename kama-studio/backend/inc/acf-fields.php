<?php
/**
 * KAMA STUDIO — Программная регистрация полей ACF Pro + Local JSON.
 *
 * Поля версионируются в Git и синхронизируются с админкой WordPress:
 * - Параметры архитектурного объекта (площадь, локация, материалы, этажность, статус)
 * - Галерея и видео-тур панорамной виллы
 * - Опции главной страницы (Hero-заголовок, метрики бюро, блок 3 интерьеров)
 *
 * @package KamaStudio
 */

declare(strict_types=1);

namespace KamaStudio\ACF;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Хранение ACF Local JSON внутри темы для деплоя без ручных миграций БД.
 */
add_filter('acf/settings/save_json', static fn(): string => KAMA_THEME_DIR . '/acf-json');
add_filter('acf/settings/load_json', static function (array $paths): array {
    $paths[] = KAMA_THEME_DIR . '/acf-json';
    return $paths;
});

add_action('acf/init', static function (): void {
    if (!function_exists('acf_add_local_field_group')) {
        return;
    }

    // Страница глобальных настроек бюро в админке
    if (function_exists('acf_add_options_page')) {
        acf_add_options_page([
            'page_title' => 'Настройки KAMA STUDIO',
            'menu_title' => 'KAMA Настройки',
            'menu_slug'  => 'kama-studio-settings',
            'capability' => 'edit_posts',
            'icon_url'   => 'dashicons-admin-home',
            'redirect'   => false,
        ]);
    }

    // Группа 1: Архитектурные параметры объекта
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
                'min'           => 40,
                'max'           => 15000,
                'wrapper'       => ['width' => '25'],
            ],
            [
                'key'           => 'field_kama_year',
                'label'         => 'Год реализации',
                'name'          => 'completion_year',
                'type'          => 'number',
                'default_value' => 2026,
                'min'           => 2012,
                'max'           => 2030,
                'wrapper'       => ['width' => '25'],
            ],
            [
                'key'           => 'field_kama_levels',
                'label'         => 'Этажность',
                'name'          => 'levels_count',
                'type'          => 'number',
                'default_value' => 2,
                'min'           => 1,
                'max'           => 6,
                'wrapper'       => ['width' => '25'],
            ],
            [
                'key'           => 'field_kama_status',
                'label'         => 'Статус объекта',
                'name'          => 'project_status',
                'type'          => 'select',
                'choices'       => [
                    'completed'   => 'Реализован',
                    'in_progress' => 'Строительство',
                    'concept'     => 'Авторский проект',
                ],
                'default_value' => 'completed',
                'wrapper'       => ['width' => '25'],
            ],
            [
                'key'         => 'field_kama_location',
                'label'       => 'Локация',
                'name'        => 'location',
                'type'        => 'text',
                'placeholder' => 'Подмосковье · Николина Гора',
                'wrapper'     => ['width' => '50'],
            ],
            [
                'key'         => 'field_kama_materials',
                'label'       => 'Ключевые материалы',
                'name'        => 'materials',
                'type'        => 'text',
                'placeholder' => 'Архитектурный бетон, травертин, дуб',
                'wrapper'     => ['width' => '50'],
            ],
            [
                'key'           => 'field_kama_budget_tier',
                'label'         => 'Ориентир бюджета (млн ₽)',
                'name'          => 'budget_mln',
                'type'          => 'number',
                'step'          => 0.5,
                'wrapper'       => ['width' => '33'],
            ],
            [
                'key'         => 'field_kama_tour_url',
                'label'       => 'Ссылка на видео-тур (MP4 / Vimeo)',
                'name'        => 'video_tour_url',
                'type'        => 'url',
                'wrapper'     => ['width' => '34'],
            ],
            [
                'key'     => 'field_kama_featured',
                'label'   => 'Показывать в Hero-превью',
                'name'    => 'is_hero_featured',
                'type'    => 'true_false',
                'ui'      => 1,
                'wrapper' => ['width' => '33'],
            ],
            [
                'key'           => 'field_kama_gallery',
                'label'         => 'Галерея интерьеров и фасадов',
                'name'          => 'project_gallery',
                'type'          => 'gallery',
                'return_format' => 'array',
                'preview_size'  => 'medium',
            ],
        ],
        'location' => [
            [
                [
                    'param'    => 'post_type',
                    'operator' => '==',
                    'value'    => 'kama_project',
                ],
            ],
        ],
    ]);

    // Группа 2: Глобальные метрики главной страницы (Hero + Манифест)
    acf_add_local_field_group([
        'key'      => 'group_kama_home_metrics',
        'title'    => 'Метрики и контент главной страницы',
        'fields'   => [
            [
                'key'           => 'field_kama_hero_headline',
                'label'         => 'Главный заголовок Hero',
                'name'          => 'hero_headline',
                'type'          => 'text',
                'default_value' => 'ВЫШЕ ПРИВЫЧНОГО',
            ],
            [
                'key'           => 'field_kama_metric_residences',
                'label'         => 'Количество резиденций',
                'name'          => 'metric_residences',
                'type'          => 'text',
                'default_value' => '94+',
                'wrapper'       => ['width' => '33'],
            ],
            [
                'key'           => 'field_kama_metric_residents',
                'label'         => 'Счастливых жителей',
                'name'          => 'metric_residents',
                'type'          => 'text',
                'default_value' => '500+',
                'wrapper'       => ['width' => '33'],
            ],
            [
                'key'           => 'field_kama_metric_years',
                'label'         => 'Лет опыта бюро',
                'name'          => 'metric_years',
                'type'          => 'text',
                'default_value' => '12+',
                'wrapper'       => ['width' => '34'],
            ],
        ],
        'location' => [
            [
                [
                    'param'    => 'options_page',
                    'operator' => '==',
                    'value'    => 'kama-studio-settings',
                ],
            ],
        ],
    ]);
});
