# AURA — Авто из Китая под ключ (FastAPI + AI-консьерж)

Коммерческий веб-сервис прямого импорта автомобилей из Китая в РФ с интерактивным каталогом, расчётом сметы в юанях/рублях и асинхронным бэкендом на **FastAPI + Pydantic v2**.

## Ссылки
- **Live Demo:** [https://danil-butorov.ru/aura-fastapi-ai/demo/](https://danil-butorov.ru/aura-fastapi-ai/demo/)
- **FastAPI Backend:** [`backend/`](./backend/)

## Архитектура проекта
- `index.html` — чистый коммерческий фронтенд (каталог с фильтрацией, умный подбор, детальный калькулятор таможни, этапы, FAQ и форма заявки).
- `img/` — 10 оптимизированных WebP-визуалов (Hero, студийные фото 6 моделей, логистика и CTA).
- `backend/app.py` — FastAPI-приложение с CORS и 5 REST-эндпоинтами:
  - `GET /api/v1/health` — проверка состояния сервиса;
  - `GET /api/v1/catalog` — фильтрация каталога по типу силовой установки (`ice`, `hybrid`, `ev`), бюджету и городу доставки;
  - `POST /api/v1/estimate` — расчёт стоимости под ключ (выкуп в юанях `¥`, пошлина ЕТТ ЕАЭС, льготный/коммерческий утильсбор, СБКТС/ЭПТС, автовоз);
  - `POST /api/v1/ai-concierge/match` — AI-подбор авто по свободному текстовому запросу (OpenAI Structured JSON + локальный детерминированный фоллбэк);
  - `POST /api/v1/leads` — валидация номера телефона, согласия 152-ФЗ и регистрация заявки.
- `backend/schemas.py` — строгие модели запросов и ответов на Pydantic v2.
- `backend/customs_engine.py` — бизнес-логика расчёта ЕТТ ЕАЭС, утильсбора и региональной логистики.
- `backend/ai_concierge.py` — асинхронный AI-модуль подбора с `httpx`.

## Локальный запуск бэкенда
```bash
cd backend
python -m venv .venv
.venv\Scripts\activate  # Linux/macOS: source .venv/bin/activate
pip install -r requirements.txt
uvicorn app:app --reload --port 8001
```
После запуска интерактивная документация OpenAPI доступна на `http://127.0.0.1:8001/docs`.
