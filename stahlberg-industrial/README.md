# STAHLBERG — Инженерная теплотехника и радиаторы (1С-Битрикс D7 + Битрикс24)

Индустриальный шоурум дизайнерских радиаторов с фасетным подбором по техническим параметрам и дилерским запросом КП по ИНН на стеке **1С-Битрикс D7 ORM + Битрикс24 REST API**.

## Ссылки
- **Live Demo:** [https://danil-butorov.ru/stahlberg-industrial/demo/](https://danil-butorov.ru/stahlberg-industrial/demo/)
- **Bitrix D7 + B24 Backend:** [`backend/`](./backend/)

## Структура проекта
- `index.html` — промышленный каталог радиаторов с подбором по мощности (Вт), материалу, высоте и цвету RAL, расчётом спецификации, срочным тепловым расчётом и формой дилерского КП с проверкой ИНН.
- `img/` — локальные WebP-фотографии радиаторов и реализованных инженерных объектов.
- `backend/RadiatorCatalogService.php` — сервис выборки и фасетной фильтрации каталога на Bitrix D7 ORM.
- `backend/SmartFilterCache.php` — тегированный кэш инфоблока для мгновенного отклика фильтра.
- `backend/Bitrix24DealGateway.php` — интеграция с Битрикс24 (`crm.deal.add` + `crm.deal.productrows.set`) с передачей ИНН и строк спецификации.
- `backend/ajax_quote.php` — AJAX-обработчик дилерской заявки на КП.
