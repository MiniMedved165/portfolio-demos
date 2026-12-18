"""
NORDWOOD OPT — Модуль расчёта оптовых колонок цен и НДС 20% для фасадной термодревесины.
Поддерживает розничную колонку, Опт 50+ м² (−8%) и Крупный опт 200+ м² (−15%),
а также проверку доступных остатков по региональным складам (Москва, СПб, Екатеринбург).
"""

from __future__ import annotations

from dataclasses import dataclass
from decimal import Decimal, ROUND_HALF_UP
from enum import Enum


class PriceTier(str, Enum):
    RETAIL = "retail"      # до 50 м² (базовая колонка)
    OPT_50 = "opt_50"      # 50–199 м² (−8%)
    BULK_200 = "bulk_200"  # 200+ м² (−15%)


TIER_THRESHOLDS: tuple[tuple[Decimal, PriceTier, Decimal, str], ...] = (
    (Decimal("200"), PriceTier.BULK_200, Decimal("0.85"), "Крупный опт 200+ м² (−15%)"),
    (Decimal("50"), PriceTier.OPT_50, Decimal("0.92"), "Опт 50+ м² (−8%)"),
    (Decimal("0"), PriceTier.RETAIL, Decimal("1.00"), "Базовая колонка (до 50 м²)"),
)

VAT_RATE = Decimal("0.20")
MONEY_QUANT = Decimal("0.01")
RUB_QUANT = Decimal("1")


@dataclass(frozen=True)
class ProfileSKU:
    sku: str
    title: str
    wood_species: str
    dimensions_mm: str
    pack_sqm: Decimal
    base_price_rub: Decimal
    nomenclature_key: str

    def unit_price_for_tier(self, tier: PriceTier) -> Decimal:
        multipliers = {
            PriceTier.RETAIL: Decimal("1.00"),
            PriceTier.OPT_50: Decimal("0.92"),
            PriceTier.BULK_200: Decimal("0.85"),
        }
        return (self.base_price_rub * multipliers[tier]).quantize(RUB_QUANT, rounding=ROUND_HALF_UP)


@dataclass(frozen=True)
class QuoteBreakdown:
    sku: str
    title: str
    warehouse_code: str
    warehouse_name: str
    requested_sqm: Decimal
    available_sqm: Decimal
    in_stock: bool
    tier: PriceTier
    tier_label: str
    discount_percent: int
    base_unit_price_rub: Decimal
    final_unit_price_rub: Decimal
    subtotal_without_vat_rub: Decimal
    vat_20_rub: Decimal
    total_with_vat_rub: Decimal
    savings_rub: Decimal
    estimated_packs: int
    estimated_weight_kg: Decimal


def resolve_price_tier(volume_sqm: Decimal) -> tuple[PriceTier, Decimal, str, int]:
    """Определяет оптовую колонку цен, коэффициент скидки и читаемую метку."""
    if volume_sqm <= 0:
        raise ValueError("Объём партии в м² должен быть положительным числом.")
    for threshold, tier, mult, label in TIER_THRESHOLDS:
        if volume_sqm >= threshold:
            discount_pct = int((Decimal("1.00") - mult) * 100)
            return tier, mult, label, discount_pct
    return PriceTier.RETAIL, Decimal("1.00"), "Базовая колонка (до 50 м²)", 0


def calculate_batch_quote(
    *,
    profile: ProfileSKU,
    warehouse_code: str,
    warehouse_name: str,
    available_sqm: Decimal,
    volume_sqm: Decimal,
    density_kg_per_sqm: Decimal = Decimal("13.8"),
) -> QuoteBreakdown:
    """
    Рассчитывает коммерческое предложение по партии:
    - автоматическое переключение оптовой колонки (Розница / Опт 50+ / Крупный опт 200+);
    - выделение НДС 20% из итоговой цены (цены прайса включают НДС);
    - расчёт количества упаковок и ориентировочного веса для логистики фурой.
    """
    tier, mult, label, discount_pct = resolve_price_tier(volume_sqm)
    final_unit = (profile.base_price_rub * mult).quantize(RUB_QUANT, rounding=ROUND_HALF_UP)

    total_with_vat = (final_unit * volume_sqm).quantize(MONEY_QUANT, rounding=ROUND_HALF_UP)
    vat_20 = (total_with_vat * VAT_RATE / (Decimal("1") + VAT_RATE)).quantize(
        MONEY_QUANT, rounding=ROUND_HALF_UP
    )
    subtotal_without_vat = (total_with_vat - vat_20).quantize(MONEY_QUANT, rounding=ROUND_HALF_UP)

    retail_total = (profile.base_price_rub * volume_sqm).quantize(MONEY_QUANT, rounding=ROUND_HALF_UP)
    savings = (retail_total - total_with_vat).quantize(MONEY_QUANT, rounding=ROUND_HALF_UP)

    packs = int((volume_sqm / profile.pack_sqm).to_integral_value(rounding=ROUND_HALF_UP))
    packs = max(1, packs)
    weight_kg = (volume_sqm * density_kg_per_sqm).quantize(Decimal("0.1"), rounding=ROUND_HALF_UP)

    return QuoteBreakdown(
        sku=profile.sku,
        title=profile.title,
        warehouse_code=warehouse_code,
        warehouse_name=warehouse_name,
        requested_sqm=volume_sqm,
        available_sqm=available_sqm,
        in_stock=available_sqm >= volume_sqm,
        tier=tier,
        tier_label=label,
        discount_percent=discount_pct,
        base_unit_price_rub=profile.base_price_rub,
        final_unit_price_rub=final_unit,
        subtotal_without_vat_rub=subtotal_without_vat,
        vat_20_rub=vat_20,
        total_with_vat_rub=total_with_vat,
        savings_rub=savings,
        estimated_packs=packs,
        estimated_weight_kg=weight_kg,
    )


DEFAULT_CATALOG: dict[str, ProfileSKU] = {
    "NW-ASH-PLANK-BEVEL": ProfileSKU(
        sku="NW-ASH-PLANK-BEVEL",
        title="Планкен скошенный 20×140 мм (Термоясень Экстра)",
        wood_species="Термоясень 215°C",
        dimensions_mm="20×140×2000–3000",
        pack_sqm=Decimal("2.24"),
        base_price_rub=Decimal("4450"),
        nomenclature_key="a4f01902-6c12-11ef-81a2-005056b74201",
    ),
    "NW-ASH-PLANK-STRAIGHT": ProfileSKU(
        sku="NW-ASH-PLANK-STRAIGHT",
        title="Планкен прямой 20×140 мм (Термоясень Экстра)",
        wood_species="Термоясень 215°C",
        dimensions_mm="20×140×2000–3000",
        pack_sqm=Decimal("2.24"),
        base_price_rub=Decimal("4200"),
        nomenclature_key="a4f01902-6c12-11ef-81a2-005056b74202",
    ),
    "NW-ASH-DECK-26": ProfileSKU(
        sku="NW-ASH-DECK-26",
        title="Террасная доска 26×140 мм (Термоясень паз-гребень)",
        wood_species="Термоясень 215°C",
        dimensions_mm="26×140×2000–3000",
        pack_sqm=Decimal("1.68"),
        base_price_rub=Decimal("5150"),
        nomenclature_key="a4f01902-6c12-11ef-81a2-005056b74203",
    ),
}
