# ATELIER STUDIO — Онлайн-бронирование фотостудии 24/7 (Django 5 + PostgreSQL)

Веб-сервис почасового бронирования залов и съёмочного оборудования 24/7 на **Django 5 + PostgreSQL** с транзакционной защитой от накладок (`select_for_update()`) и автоматической выдачей 6-значного PIN-кода от умного замка.

## Ссылки
- **Live Demo:** [https://danil-butorov.ru/atelier-django/demo/](https://danil-butorov.ru/atelier-django/demo/)
- **Django 5 Backend:** [`backend/`](./backend/)

## Структура проекта
- `index.html` — сайт фотостудии с естественным светом: залы, удобства, тарифные пакеты, отзывы, живой календарь слотов, выбор доп. света, защита от двойного бронирования и мгновенная выдача PIN-кода доступа.
- `img/` — локальные WebP-фотографии залов и бэкстейджа студии.
- `backend/models.py` — модели Django (`Hall`, `EquipmentItem`, `Booking`, `AccessPinCode`) с ограничениями целостности.
- `backend/booking_service.py` — транзакционный сервис бронирования с `@transaction.atomic` и пессимистической блокировкой `select_for_update()`.
- `backend/smart_lock_client.py` — клиент генерации временных PIN-кодов для умного замка (TTLock / Aqara).
- `backend/views.py` — API-представления расписания слотов и оформления брони.
- `backend/tests.py` — юнит- и конкурентные тесты на защиту от накладок броней.
