<?php
/**
 * KAMA STUDIO — Bootstrap кастомной темы WordPress 6.7
 *
 * Архитектура без тяжёлых конструкторов (Elementor/WPBakery):
 * строгая типизация PHP 8.2+, модульное подключение в inc/,
 * оптимизация ассетов, WebP/AVIF и защита от лишнего вывода ядра.
 *
 * @package KamaStudio
 * @version 3.0.0
 */

declare(strict_types=1);

namespace KamaStudio;

if (!defined('ABSPATH')) {
    exit;
}

define('KAMA_THEME_VERSION', '3.0.0');
define('KAMA_THEME_DIR', get_template_directory());
define('KAMA_THEME_URI', get_template_directory_uri());

/**
 * Базовая настройка возможностей темы и форматов миниатюр.
 */
add_action('after_setup_theme', static function (): void {
    add_theme_support('title-tag');
    add_theme_support('post-thumbnails');
    add_theme_support('responsive-embeds');
    add_theme_support('html5', [
        'search-form',
        'gallery',
        'caption',
        'style',
        'script',
    ]);

    register_nav_menus([
        'primary' => __('Главное меню KAMA STUDIO', 'kama-studio'),
        'footer'  => __('Меню в футере', 'kama-studio'),
    ]);

    // Архитектурные пропорции изображений (под WebP-генерацию)
    add_image_size('kama-hero', 1600, 900, true);
    add_image_size('kama-panorama', 1600, 800, true);
    add_image_size('kama-interior', 800, 600, true);
    add_image_size('kama-card', 960, 640, true);
});

/**
 * Подключение стилей, скриптов и передача конфигурации REST API на клиент.
 */
add_action('wp_enqueue_scripts', static function (): void {
    wp_enqueue_style(
        'kama-studio-main',
        KAMA_THEME_URI . '/assets/css/kama.min.css',
        [],
        KAMA_THEME_VERSION
    );

    wp_enqueue_script(
        'kama-studio-app',
        KAMA_THEME_URI . '/assets/js/kama.min.js',
        [],
        KAMA_THEME_VERSION,
        [
            'in_footer' => true,
            'strategy'  => 'defer',
        ]
    );

    wp_localize_script('kama-studio-app', 'KAMA_CONFIG', [
        'restUrl' => esc_url_raw(rest_url('kama/v1/')),
        'nonce'   => wp_create_nonce('wp_rest'),
        'rates'   => [
            'concept' => 6500,
            'full'    => 11500,
            'turnkey' => 16500,
        ],
    ]);
});

/**
 * Очистка <head> от лишних мета-тегов и скриптов emoji ради максимального Core Web Vitals.
 */
add_action('init', static function (): void {
    remove_action('wp_head', 'print_emoji_detection_script', 7);
    remove_action('wp_print_styles', 'print_emoji_styles');
    remove_action('wp_head', 'wp_generator');
    remove_action('wp_head', 'wlwmanifest_link');
    remove_action('wp_head', 'rsd_link');
});

/**
 * Модули темы:
 * 1. Кастомные типы записей и таксономии (проекты, интерьеры, заявки).
 * 2. Программные группы полей ACF Pro + Local JSON.
 * 3. Кастомные REST API эндпоинты с transient-кэшем и калькулятором.
 */
$modules = [
    KAMA_THEME_DIR . '/inc/cpt-projects.php',
    KAMA_THEME_DIR . '/inc/acf-fields.php',
    KAMA_THEME_DIR . '/inc/rest-endpoints.php',
];

foreach ($modules as $module) {
    if (file_exists($module)) {
        require_once $module;
    }
}
