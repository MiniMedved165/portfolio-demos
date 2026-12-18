# SOLIS OPTICS — Бутиковый интернет-магазин оптики (Next.js 15 + Directus CMS)

Премиальный интернет-магазин дизайнерских оправ и оптики на стеке **Next.js 15 App Router + TypeScript + Headless CMS Directus** с тегированным ISR-кэшированием и серверными действиями корзины.

## Ссылки
- **Live Demo:** [https://danil-butorov.ru/solis-nextjs/demo/](https://danil-butorov.ru/solis-nextjs/demo/)
- **Backend / Next.js + Directus Layer:** [`backend/`](./backend/)

## Структура проекта
- `index.html` — витрина оптики в тёплой editorial-стилистике: коллекции, живой поиск, интерактивный конфигуратор оправ и линз, выдвижная корзина с пересчётом и запись на примерку в бутик.
- `img/` — локальные WebP-фотографии коллекций и деталей оправ.
- `backend/types.ts` — строгие TypeScript-интерфейсы каталога, вариантов линз, корзины и вебхука Directus.
- `backend/cms-catalog.ts` — клиент Directus SDK с тегированным `revalidateTag` и нормализацией медиа-ассетов.
- `backend/actions.ts` — Next.js Server Actions (`addToCart`, `bookFitting`) с валидацией через Zod.
- `backend/route.ts` — обработчик webhook-запросов Directus с проверкой подписи HMAC-SHA256 и сбросом ISR-кэша.
- `backend/package.json` — зависимости проекта (`next`, `react`, `@directus/sdk`, `zod`).
