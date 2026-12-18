"""
NORDWOOD OPT — Интеграция с 1С:Управление торговлей 11.5 (OData REST + остатки складов + оптовые колонки цен + счёт по ИНН)
"""

from __future__ import annotations

from dataclasses import dataclass
from decimal import Decimal
from typing import Any
import httpx


@dataclass(frozen=True)
class WarehouseStock:
    sku: str
    title: str
    warehouse_name: str
    available_sqm: Decimal
    base_price_rub: Decimal
    opt_tier_50_rub: Decimal
    opt_tier_200_rub: Decimal

    def price_for_volume(self, volume_sqm: Decimal) -> Decimal:
        if volume_sqm >= Decimal("200"):
            return self.opt_tier_200_rub
        if volume_sqm >= Decimal("50"):
            return self.opt_tier_50_rub
        return self.base_price_rub


class OneCTradeClient:
    """Асинхронный клиент OData 1С:УТ 11 с резервированием и созданием документа ЗаказКлиента."""

    def __init__(self, odata_base_url: str, username: str, password: str) -> None:
        self.base_url = odata_base_url.rstrip("/")
        self.auth = (username, password)

    async def fetch_warehouse_balances(self) -> list[WarehouseStock]:
        """Чтение актуальных остатков из регистра накопления ТоварыНаСкладах (1С OData)."""
        url = f"{self.base_url}/AccumulationRegister_ТоварыНаСкладах/Balance()"
        params = {"$format": "json", "$expand": "Номенклатура,Склад", "$top": "200"}
        async with httpx.AsyncClient(auth=self.auth, timeout=10.0) as client:
            resp = await client.get(url, params=params)
            resp.raise_for_status()
            rows = resp.json().get("value", [])

        stocks: list[WarehouseStock] = []
        for row in rows:
            item = row.get("Номенклатура", {})
            wh = row.get("Склад", {})
            base = Decimal(str(item.get("ЦенаБазовая", "4200")))
            stocks.append(
                WarehouseStock(
                    sku=str(item.get("Артикул", "")),
                    title=str(item.get("Description", "")),
                    warehouse_name=str(wh.get("Description", "Склад Москва")),
                    available_sqm=Decimal(str(row.get("ВНаличииBalance", "0"))),
                    base_price_rub=base,
                    opt_tier_50_rub=(base * Decimal("0.92")).quantize(Decimal("1")),
                    opt_tier_200_rub=(base * Decimal("0.85")).quantize(Decimal("1")),
                )
            )
        return stocks

    async def create_b2b_order_and_invoice(
        self,
        *,
        buyer_inn: str,
        buyer_name: str,
        warehouse_key: str,
        items: list[dict[str, Any]],
    ) -> dict[str, Any]:
        """Создаёт документ Document_ЗаказКлиента в 1С:УТ и возвращает номер счёта и резерв."""
        clean_inn = "".join(ch for ch in buyer_inn if ch.isdigit())
        if len(clean_inn) not in (10, 12):
            raise ValueError("ИНН юридического лица или ИП должен содержать 10 или 12 цифр.")

        payload = {
            "Комментарий": f"B2B заказ с nordwood-opt.ru | ИНН {clean_inn} ({buyer_name})",
            "Склад_Key": warehouse_key,
            "Статус": "КОтгрузке",
            "Товары": [
                {
                    "Номенклатура_Key": row["nomenclature_key"],
                    "Количество": float(row["qty_sqm"]),
                    "Цена": float(row["unit_price"]),
                    "Сумма": float(row["qty_sqm"] * row["unit_price"]),
                    "СтавкаНДС": "НДС20",
                    "ВариантОбеспечения": "Отгрузить",
                }
                for row in items
            ],
        }

        async with httpx.AsyncClient(auth=self.auth, timeout=12.0) as client:
            resp = await client.post(
                f"{self.base_url}/Document_ЗаказКлиента?$format=json",
                json=payload,
            )
            resp.raise_for_status()
            doc = resp.json()

        return {
            "ok": True,
            "onec_ref_key": doc.get("Ref_Key"),
            "invoice_number": doc.get("Number"),
            "buyer_inn": clean_inn,
            "reserved": True,
        }
