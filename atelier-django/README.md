# ATELIER SPACE — Django 5 + PostgreSQL + Smart Lock PIN

Платформа почасового бронирования фотостудий на Django 5: транзакционная блокировка select_for_update() и генерация PIN доступа.

## Ссылки
- **Live Demo:** [https://danil-butorov.ru/atelier-django/demo/](https://danil-butorov.ru/atelier-django/demo/)
- **Backend / Интеграция:** [`backend/booking_service.py`](./backend/booking_service.py)

## Структура проекта
- `index.html` — автономный интерактивный фронтенд-стенд
- `img/hero.webp` — оптимизированная графика первого экрана
- `backend/booking_service.py` — реальный серверный модуль интеграции с целевым стеком
