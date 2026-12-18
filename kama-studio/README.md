# KAMA STUDIO — Архитектурное бюро (WordPress 6.7 + ACF Pro + WP REST API)

Минималистичный сайт архитектурного бюро с кастомной темой **WordPress 6.7**, программной регистрацией полей **ACF Pro**, кастомным типом записей (CPT) и кэшируемым **WP REST API**.

## Ссылки
- **Live Demo:** [https://danil-butorov.ru/kama-studio/demo/](https://danil-butorov.ru/kama-studio/demo/)
- **Custom WordPress Theme:** [`backend/`](./backend/)

## Структура проекта
- `index.html` — архитектурная витрина резиденций и интерьеров с фильтрацией проектов, модал-просмотром, калькулятором стоимости проектирования по `м²` и формой заявки архитектору.
- `img/` — локальные WebP-визуалы вилл и интерьеров.
- `backend/style.css` — заголовок кастомной темы WordPress.
- `backend/functions.php` — точка входа темы, подключение модулей и оптимизация wp_head.
- `backend/inc/cpt-projects.php` — регистрация CPT `project` и таксономии категорий объектов.
- `backend/inc/acf-fields.php` — программная схема полей ACF Pro (площадь, локация, галерея, год реализации).
- `backend/inc/rest-endpoints.php` — кастомный REST-эндпоинт `/wp-json/kama/v1/projects` с transient-кэшем и автосбросом при сохранении записи.
