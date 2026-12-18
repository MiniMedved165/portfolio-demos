# ГРИФОН · ПРАВО — Адвокатское бюро + локальная EspoCRM (152-ФЗ РФ)

Корпоративный сайт юридического бюро с приёмом конфиденциальных обращений под NDA и передачей заявок в локально развёрнутую **Self-Hosted EspoCRM** на сервере в РФ без зарубежных облаков.

## Ссылки
- **Live Demo:** [https://danil-butorov.ru/grifon-pravo/demo/](https://danil-butorov.ru/grifon-pravo/demo/)
- **PHP 8.3 + Docker EspoCRM Backend:** [`backend/`](./backend/)

## Структура проекта
- `index.html` — статусный сайт адвокатского бюро: практики, выигранные кейсы, конфиденциальная форма обращения с согласием 152-ФЗ и присвоением номера дела `GRF-XXXX`.
- `img/` — локальные WebP-фотографии бюро и практик.
- `backend/EspoCrmSelfHostedClient.php` — PHP 8.3 клиент EspoCRM API с подписью запросов HMAC-SHA256.
- `backend/NdaLeadRouter.php` — ролевая ACL-маршрутизация обращений по практикам, пометка `NDA-Restricted` и аудит согласия 152-ФЗ с хэшированием IP.
- `backend/endpoint.php` — REST-обработчик формы обращения с проверкой CSRF и валидацией полей.
- `backend/docker-compose.espocrm.yml` — конфигурация изолированного развёртывания EspoCRM + MariaDB на сервере в РФ.
