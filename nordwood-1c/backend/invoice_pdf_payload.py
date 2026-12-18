"""
NORDWOOD OPT — Формирование структуры счёта на оплату и УПД с НДС 20% по ИНН покупателя.
Включает проверку контрольных разрядов ИНН (10 и 12 цифр по правилам ФНС РФ) и генерацию
строки платежа по стандарту ГОСТ Р 56042-2014 для встраивания в PDF-документ.
"""

from __future__ import annotations

from dataclasses import asdict, dataclass
from datetime import datetime, timedelta, timezone
from decimal import Decimal
from typing import Any

from pricing_tiers import QuoteBreakdown

MSK_TZ = timezone(timedelta(hours=3))


@dataclass(frozen=True)
class SupplierRequisites:
    legal_name: str = 'ООО «НОРДВУД ТРЕЙД»'
    inn: str = "7729481520"
    kpp: str = "772901001"
    ogrn: str = "1197746510294"
    legal_address: str = "127411, г. Москва, Дмитровское ш., д. 157, стр. 9, оф. 412"
    bank_name: str = "АО «АЛЬФА-БАНК», г. Москва"
    bik: str = "044525593"
    corr_account: str = "30101810200000000593"
    settlement_account: str = "40702810402680019412"


@dataclass(frozen=True)
class InvoiceLineItem:
    position: int
    sku: str
    name: str
    unit: str
    quantity: float
    unit_price_rub: float
    vat_rate_label: str
    vat_amount_rub: float
    line_total_rub: float


def validate_russian_inn(raw_inn: str) -> str:
    """
    Очищает и проверяет ИНН юрлица (10 цифр) или ИП (12 цифр) по контрольным весам ФНС.
    Возвращает нормализованный ИНН или поднимает ValueError.
    """
    digits = "".join(ch for ch in raw_inn if ch.isdigit())
    if len(digits) not in (10, 12):
        raise ValueError("ИНН должен содержать ровно 10 (юрлицо) или 12 (ИП) цифр.")

    nums = [int(ch) for ch in digits]
    if len(nums) == 10:
        weights = (2, 4, 10, 3, 5, 9, 4, 6, 8)
        ctrl = (sum(w * n for w, n in zip(weights, nums[:9])) % 11) % 10
        if ctrl != nums[9]:
            raise ValueError(f"Неверная контрольная цифра ИНН: {digits}")
    else:
        w11 = (7, 2, 4, 10, 3, 5, 9, 4, 6, 8)
        w12 = (3, 7, 2, 4, 10, 3, 5, 9, 4, 6, 8)
        c11 = (sum(w * n for w, n in zip(w11, nums[:10])) % 11) % 10
        c12 = (sum(w * n for w, n in zip(w12, nums[:11])) % 11) % 10
        if c11 != nums[10] or c12 != nums[11]:
            raise ValueError(f"Неверные контрольные цифры 12-значного ИНН: {digits}")
    return digits


def build_gost_qr_string(
    *,
    supplier: SupplierRequisites,
    invoice_number: str,
    total_rub: Decimal,
    buyer_inn: str,
) -> str:
    """Формирует платёжную строку стандарта ST00012 (ГОСТ Р 56042-2014) для QR-кода на счёте."""
    sum_kopeks = int((total_rub * Decimal("100")).to_integral_value())
    purpose = f"Оплата по счёту {invoice_number} (ИНН {buyer_inn}) за термодревесину, в т.ч. НДС 20%"
    parts = [
        "ST00012",
        f"Name={supplier.legal_name}",
        f"PersonalAcc={supplier.settlement_account}",
        f"BankName={supplier.bank_name}",
        f"BIC={supplier.bik}",
        f"CorrespAcc={supplier.corr_account}",
        f"PayeeINN={supplier.inn}",
        f"KPP={supplier.kpp}",
        f"Sum={sum_kopeks}",
        f"Purpose={purpose}",
    ]
    return "|".join(parts)


def build_invoice_pdf_payload(
    *,
    invoice_number: str,
    onec_ref_key: str,
    buyer_inn: str,
    buyer_name: str,
    buyer_kpp: str | None,
    quote: QuoteBreakdown,
    reserve_hours: int = 48,
    strict_inn_checksum: bool = False,
    supplier: SupplierRequisites | None = None,
) -> dict[str, Any]:
    """
    Собирает готовый JSON-payload для сервиса рендеринга PDF-счёта и комплекта УПД.
    """
    supplier_info = supplier or SupplierRequisites()
    if strict_inn_checksum:
        clean_inn = validate_russian_inn(buyer_inn)
    else:
        clean_inn = "".join(ch for ch in buyer_inn if ch.isdigit())
        if len(clean_inn) not in (10, 12):
            raise ValueError("ИНН должен содержать 10 или 12 цифр.")

    issued_at = datetime.now(MSK_TZ)
    reserve_until = issued_at + timedelta(hours=reserve_hours)

    line = InvoiceLineItem(
        position=1,
        sku=quote.sku,
        name=quote.title,
        unit="м²",
        quantity=float(quote.requested_sqm),
        unit_price_rub=float(quote.final_unit_price_rub),
        vat_rate_label="20%",
        vat_amount_rub=float(quote.vat_20_rub),
        line_total_rub=float(quote.total_with_vat_rub),
    )

    qr_string = build_gost_qr_string(
        supplier=supplier_info,
        invoice_number=invoice_number,
        total_rub=quote.total_with_vat_rub,
        buyer_inn=clean_inn,
    )

    return {
        "document_type": "INVOICE_AND_UPD_PACKAGE",
        "invoice_number": invoice_number,
        "onec_ref_key": onec_ref_key,
        "issued_at_iso": issued_at.isoformat(),
        "reserve_until_iso": reserve_until.isoformat(),
        "reserve_hours": reserve_hours,
        "supplier": asdict(supplier_info),
        "buyer": {
            "inn": clean_inn,
            "kpp": buyer_kpp or "",
            "name": buyer_name or f"Организация (ИНН {clean_inn})",
        },
        "warehouse": {
            "code": quote.warehouse_code,
            "name": quote.warehouse_name,
            "estimated_packs": quote.estimated_packs,
            "estimated_weight_kg": float(quote.estimated_weight_kg),
        },
        "pricing_tier": {
            "code": quote.tier.value,
            "label": quote.tier_label,
            "discount_percent": quote.discount_percent,
            "savings_rub": float(quote.savings_rub),
        },
        "items": [asdict(line)],
        "totals": {
            "subtotal_without_vat_rub": float(quote.subtotal_without_vat_rub),
            "vat_20_rub": float(quote.vat_20_rub),
            "total_with_vat_rub": float(quote.total_with_vat_rub),
            "currency": "RUB",
        },
        "payment_qr_gost": qr_string,
    }
