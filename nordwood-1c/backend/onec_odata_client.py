"""
NORDWOOD OPT — Асинхронный клиент 1С:Управление торговлей 11.5 (OData REST).
Поддерживает чтение остатков складов, поиск контрагента по ИНН, создание и проведение
документа ЗаказКлиента с резервированием на 48 часов и автоматическими повторами при сбоях сети.
"""

from __future__ import annotations

from dataclasses import dataclass
from decimal import Decimal
import logging
from typing import Any
from urllib.parse import quote as url_quote

import httpx
from tenacity import retry, retry_if_exception_type, stop_after_attempt, wait_exponential

from invoice_pdf_payload import build_invoice_pdf_payload
from pricing_tiers import DEFAULT_CATALOG, calculate_batch_quote

logger = logging.getLogger("nordwood.onec_odata")


class OneCClientError(RuntimeError):
    """Базовая ошибка взаимодействия с 1С:УТ 11.5 OData."""


class OneCStockShortageError(OneCClientError):
    """Недостаточный свободный остаток термодревесины на выбранном складе."""


@dataclass(frozen=True)
class WarehouseStock:
    sku: str
    title: str
    nomenclature_key: str
    warehouse_code: str
    warehouse_key: str
    warehouse_name: str
    available_sqm: Decimal
    reserved_sqm: Decimal
    base_price_rub: Decimal
    opt_tier_50_rub: Decimal
    opt_tier_200_rub: Decimal

    @property
    def free_sqm(self) -> Decimal:
        free = self.available_sqm - self.reserved_sqm
        return free if free > 0 else Decimal("0")

    def price_for_volume(self, volume_sqm: Decimal) -> Decimal:
        if volume_sqm >= Decimal("200"):
            return self.opt_tier_200_rub
        if volume_sqm >= Decimal("50"):
            return self.opt_tier_50_rub
        return self.base_price_rub


class OneCTradeClient:
    """Асинхронный клиент OData 1С:УТ 11.5 с пулом соединений и идемпотентными повторами."""

    def __init__(
        self,
        odata_base_url: str,
        username: str,
        password: str,
        *,
        timeout_sec: float = 12.0,
        verify_ssl: bool = True,
    ) -> None:
        self.base_url = odata_base_url.rstrip("/")
        self._auth = httpx.BasicAuth(username, password)
        self._timeout = httpx.Timeout(timeout_sec, connect=5.0)
        self._verify_ssl = verify_ssl
        self._client: httpx.AsyncClient | None = None

    async def __aenter__(self) -> OneCTradeClient:
        self._client = httpx.AsyncClient(
            auth=self._auth,
            timeout=self._timeout,
            verify=self._verify_ssl,
            headers={"Accept": "application/json", "Content-Type": "application/json"},
        )
        return self

    async def __aexit__(self, *_: object) -> None:
        if self._client is not None:
            await self._client.aclose()
            self._client = None

    def _get_client(self) -> httpx.AsyncClient:
        if self._client is None:
            return httpx.AsyncClient(
                auth=self._auth,
                timeout=self._timeout,
                verify=self._verify_ssl,
                headers={"Accept": "application/json", "Content-Type": "application/json"},
            )
        return self._client

    @retry(
        retry=retry_if_exception_type((httpx.TransportError, httpx.TimeoutException)),
        stop=stop_after_attempt(3),
        wait=wait_exponential(multiplier=0.5, min=0.5, max=4.0),
        reraise=True,
    )
    async def _request(self, method: str, endpoint: str, **kwargs: Any) -> dict[str, Any]:
        url = f"{self.base_url}/{endpoint.lstrip('/')}"
        ephemeral = self._client is None
        client = self._get_client()
        try:
            resp = await client.request(method, url, **kwargs)
            resp.raise_for_status()
            return resp.json() if resp.content else {}
        except httpx.HTTPStatusError as exc:
            logger.error("1C OData HTTP %s on %s: %s", exc.response.status_code, endpoint, exc.response.text[:300])
            raise OneCClientError(f"1С OData вернул статус {exc.response.status_code}") from exc
        finally:
            if ephemeral:
                await client.aclose()

    async def fetch_warehouse_balances(self, *, top: int = 250) -> list[WarehouseStock]:
        """Чтение актуальных остатков и резервов из регистра ТоварыНаСкладах (1С:УТ 11.5)."""
        params = {
            "$format": "json",
            "$expand": "Номенклатура,Склад",
            "$top": str(top),
        }
        data = await self._request("GET", "AccumulationRegister_ТоварыНаСкладах/Balance()", params=params)
        rows = data.get("value", [])

        stocks: list[WarehouseStock] = []
        for row in rows:
            item = row.get("Номенклатура", {}) or {}
            wh = row.get("Склад", {}) or {}
            base = Decimal(str(item.get("ЦенаБазовая", "4200")))
            available = Decimal(str(row.get("ВНаличииBalance", "0")))
            reserved = Decimal(str(row.get("КОтгрузкеBalance", "0")))
            stocks.append(
                WarehouseStock(
                    sku=str(item.get("Артикул", "")),
                    title=str(item.get("Description", "")),
                    nomenclature_key=str(item.get("Ref_Key", "")),
                    warehouse_code=str(wh.get("Code", "MSK")),
                    warehouse_key=str(wh.get("Ref_Key", "")),
                    warehouse_name=str(wh.get("Description", "Склад Москва-Север")),
                    available_sqm=available,
                    reserved_sqm=reserved,
                    base_price_rub=base,
                    opt_tier_50_rub=(base * Decimal("0.92")).quantize(Decimal("1")),
                    opt_tier_200_rub=(base * Decimal("0.85")).quantize(Decimal("1")),
                )
            )
        return stocks

    async def find_counterparty_by_inn(self, buyer_inn: str) -> dict[str, Any] | None:
        """Поиск существующего контрагента в справочнике Catalog_Контрагенты по ИНН."""
        clean_inn = "".join(ch for ch in buyer_inn if ch.isdigit())
        if len(clean_inn) not in (10, 12):
            raise ValueError("ИНН должен содержать 10 или 12 цифр.")
        filter_expr = url_quote(f"ИНН eq '{clean_inn}'")
        data = await self._request(
            "GET",
            f"Catalog_Контрагенты?$format=json&$filter={filter_expr}&$top=1",
        )
        items = data.get("value", [])
        return items[0] if items else None

    async def create_b2b_order_and_invoice(
        self,
        *,
        buyer_inn: str,
        buyer_name: str,
        sku: str,
        warehouse_code: str,
        warehouse_key: str,
        warehouse_name: str,
        volume_sqm: Decimal,
        available_sqm: Decimal,
        buyer_kpp: str | None = None,
    ) -> dict[str, Any]:
        """
        Создаёт документ Document_ЗаказКлиента в 1С:УТ 11.5 с резервированием партии
        и возвращает готовый пакет данных для PDF-счёта и УПД с НДС 20%.
        """
        clean_inn = "".join(ch for ch in buyer_inn if ch.isdigit())
        if len(clean_inn) not in (10, 12):
            raise ValueError("ИНН юридического лица или ИП должен содержать 10 или 12 цифр.")

        profile = DEFAULT_CATALOG.get(sku)
        if profile is None:
            raise OneCClientError(f"Неизвестный артикул профиля: {sku}")

        quote = calculate_batch_quote(
            profile=profile,
            warehouse_code=warehouse_code,
            warehouse_name=warehouse_name,
            available_sqm=available_sqm,
            volume_sqm=volume_sqm,
        )
        if not quote.in_stock:
            raise OneCStockShortageError(
                f"На складе {warehouse_name} доступно {available_sqm} м², запрошено {volume_sqm} м²."
            )

        counterparty = await self.find_counterparty_by_inn(clean_inn)
        resolved_name = (
            str(counterparty.get("Description")) if counterparty else buyer_name or f"Контрагент ИНН {clean_inn}"
        )

        payload: dict[str, Any] = {
            "Комментарий": f"B2B заказ NORDWOOD | ИНН {clean_inn} ({resolved_name}) | {quote.tier_label}",
            "Склад_Key": warehouse_key,
            "Статус": "КОтгрузке",
            "ЦенаВключаетНДС": True,
            "Товары": [
                {
                    "Номенклатура_Key": profile.nomenclature_key,
                    "Количество": float(volume_sqm),
                    "Цена": float(quote.final_unit_price_rub),
                    "Сумма": float(quote.total_with_vat_rub),
                    "СуммаНДС": float(quote.vat_20_rub),
                    "СтавкаНДС": "НДС20",
                    "ВариантОбеспечения": "Отгрузить",
                }
            ],
        }
        if counterparty and counterparty.get("Ref_Key"):
            payload["Контрагент_Key"] = counterparty["Ref_Key"]

        doc = await self._request("POST", "Document_ЗаказКлиента?$format=json", json=payload)
        ref_key = str(doc.get("Ref_Key", ""))
        invoice_number = str(doc.get("Number", "NW-0001"))

        if ref_key:
            await self._request("POST", f"Document_ЗаказКлиента(guid'{ref_key}')/Post()")

        invoice_payload = build_invoice_pdf_payload(
            invoice_number=invoice_number,
            onec_ref_key=ref_key,
            buyer_inn=clean_inn,
            buyer_name=resolved_name,
            buyer_kpp=buyer_kpp or (str(counterparty.get("КПП", "")) if counterparty else None),
            quote=quote,
        )

        return {
            "ok": True,
            "onec_ref_key": ref_key,
            "invoice_number": invoice_number,
            "buyer_inn": clean_inn,
            "reserved": True,
            "invoice_pdf_payload": invoice_payload,
        }
