# PULSE EVENTS — Ивент-агентство и автоматизация QR-билетов на n8n

Сайт ивент-агентства с интерактивной регистрацией гостей, мгновенной генерацией именного QR-пропуска и готовым 7-нодовым сценарием автоматизации **n8n** (Webhook → валидация → HMAC-SHA256 QR → Google Sheets + AmoCRM + Telegram).

## Ссылки
- **Live Demo:** [https://danil-butorov.ru/pulse-n8n/demo/](https://danil-butorov.ru/pulse-n8n/demo/)
- **n8n Workflow & Signer:** [`backend/`](./backend/)

## Структура проекта
- `index.html` — журнально-постерный сайт ивент-агентства с галереей мероприятий, онлайн-регистрацией с мгновенным именным QR-билетом и формой обратной связи.
- `img/` — локальные WebP-фотографии мероприятий и гала-вечеров.
- `backend/workflow.json` — экспортируемый 7-нодовый workflow для импорта в self-hosted n8n.
- `backend/qr_signer.js` — модуль криптографической подписи и timing-safe верификации QR-билетов (HMAC-SHA256) для Code-ноды.
- `backend/webhook_test.http` — набор тестовых HTTP-запросов для проверки webhook-триггера.
