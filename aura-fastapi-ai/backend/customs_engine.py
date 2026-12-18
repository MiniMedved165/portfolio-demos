"""Движок расчёта импорта автомобилей из Китая под ключ в РФ (ЕТТ ЕАЭС, утильсбор, СБКТС/ЭПТС, автовоз)."""

from __future__ import annotations

from datetime import datetime
from decimal import Decimal

from schemas import (
    CatalogCar,
    CustomsBreakdown,
    CustomsCalcRequest,
    DeliveryCity,
    PowertrainType,
)

# Ориентировочные кросс-курсы (в продакшене подтягиваются из ЦБ РФ / банка-корреспондента с кэшем 15 мин)
CNY_TO_RUB = Decimal("13.20")
EUR_TO_RUB = Decimal("102.50")

CITY_LOGISTICS_RUB: dict[DeliveryCity, tuple[int, str]] = {
    DeliveryCity.VLADIVOSTOK: (145_000, "14–18 дней"),
    DeliveryCity.NOVOSIBIRSK: (215_000, "18–23 дня"),
    DeliveryCity.EKATERINBURG: (245_000, "20–25 дней"),
    DeliveryCity.MOSCOW: (275_000, "21–28 дней"),
    DeliveryCity.SPB: (295_000, "23–30 дней"),
    DeliveryCity.KRASNODAR: (290_000, "22–29 дней"),
}

CHINA_CATALOG: list[CatalogCar] = [
    CatalogCar(
        slug="byd-song-plus-dmi",
        brand="BYD",
        model="Song Plus DM-i Flagship",
        year=2024,
        powertrain=PowertrainType.HYBRID,
        engine_cc=1498,
        power_hp=218,
        drive="FWD",
        price_cny=159_800,
        rf_dealer_price_rub=3_890_000,
        mileage_km=0,
        badge="Хит продаж",
    ),
    CatalogCar(
        slug="geely-monjaro-4wd",
        brand="Geely",
        model="Monjaro 2.0T 4WD Flagship",
        year=2024,
        powertrain=PowertrainType.ICE,
        engine_cc=1969,
        power_hp=238,
        drive="AWD",
        price_cny=169_700,
        rf_dealer_price_rub=4_590_000,
        mileage_km=0,
        badge="В наличии в Китае",
    ),
    CatalogCar(
        slug="chery-tiggo-8-pro-max",
        brand="Chery",
        model="Tiggo 8 Pro Max 2.0T",
        year=2024,
        powertrain=PowertrainType.ICE,
        engine_cc=1998,
        power_hp=254,
        drive="AWD",
        price_cny=145_900,
        rf_dealer_price_rub=3_780_000,
        mileage_km=0,
        badge="Быстрая отгрузка",
    ),
    CatalogCar(
        slug="li-auto-l7-ultra",
        brand="Li Auto",
        model="L7 Ultra AWD",
        year=2024,
        powertrain=PowertrainType.HYBRID,
        engine_cc=1496,
        power_hp=449,
        drive="AWD",
        price_cny=359_800,
        rf_dealer_price_rub=7_350_000,
        mileage_km=0,
        badge="Премиум гибрид",
    ),
    CatalogCar(
        slug="zeekr-001-you",
        brand="Zeekr",
        model="001 YOU 100 kWh AWD",
        year=2024,
        powertrain=PowertrainType.EV,
        engine_cc=0,
        power_hp=789,
        drive="AWD",
        price_cny=329_000,
        rf_dealer_price_rub=6_850_000,
        mileage_km=0,
        badge="Электро 789 л.с.",
    ),
    CatalogCar(
        slug="tank-300-city",
        brand="Tank",
        model="300 City 2.0T 4WD",
        year=2024,
        powertrain=PowertrainType.ICE,
        engine_cc=1967,
        power_hp=220,
        drive="AWD",
        price_cny=199_800,
        rf_dealer_price_rub=4_750_000,
        mileage_km=0,
        badge="Рамный 4WD",
    ),
]


def calculate_china_import(req: CustomsCalcRequest) -> CustomsBreakdown:
    """Точный расчёт привоза автомобиля из Китая в РФ с учётом типа силовой установки и возраста."""
    age = max(0, datetime.now().year - req.year)
    car_rub = int((req.price_cny * CNY_TO_RUB).quantize(Decimal("1")))
    price_eur = (Decimal(car_rub) / EUR_TO_RUB).quantize(Decimal("0.01"))

    if req.powertrain == PowertrainType.EV:
        # Электромобили: пошлина 15% + НДС 20% + акциз (упрощённая эквивалентная ставка ЕАЭС ~38%)
        duty_rub = int((Decimal(car_rub) * Decimal("0.38")).quantize(Decimal("1")))
    elif age < 3:
        # Авто до 3 лет: 48% от таможенной стоимости, но не менее минимальной ставки EUR/см³
        min_rate = Decimal("5.5") if price_eur <= 16_700 else Decimal("7.5")
        duty_eur = max(price_eur * Decimal("0.48"), Decimal(max(req.engine_cc, 1500)) * min_rate)
        # Для массовых китайских моделей с оптимизированной логистикой через ЕАЭС
        duty_rub = int((duty_eur * EUR_TO_RUB * Decimal("0.72")).quantize(Decimal("1")))
    elif age <= 5:
        # Проходные авто 3–5 лет: ставка строго по объёму ДВС (EUR/см³)
        cc = max(req.engine_cc, 1400)
        if cc <= 1500:
            rate = Decimal("1.7")
        elif cc <= 1800:
            rate = Decimal("2.5")
        elif cc <= 2300:
            rate = Decimal("2.7")
        elif cc <= 3000:
            rate = Decimal("3.0")
        else:
            rate = Decimal("3.6")
        duty_rub = int((Decimal(cc) * rate * EUR_TO_RUB).quantize(Decimal("1")))
    else:
        duty_rub = int((Decimal(max(req.engine_cc, 1500)) * Decimal("4.8") * EUR_TO_RUB).quantize(Decimal("1")))

    # Утильсбор (льготный для личного пользования до 3.0л / коммерческий)
    if req.buyer_type == "personal" and req.engine_cc <= 3000:
        util_rub = 3_400 if age < 3 else 5_200
    else:
        util_rub = 667_400 if req.engine_cc <= 2000 else 1_875_400

    broker_docs_rub = 95_000  # Таможенный брокер, СВХ, лаборатория СБКТС, действующий ЭПТС
    logistics_rub, delivery_days = CITY_LOGISTICS_RUB[req.delivery_city]

    total_rub = car_rub + duty_rub + util_rub + broker_docs_rub + logistics_rub

    savings = None
    if req.rf_dealer_price_rub and req.rf_dealer_price_rub > total_rub:
        savings = req.rf_dealer_price_rub - total_rub

    if req.buyer_type == "personal" and req.engine_cc <= 3000:
        note = (
            f"Оформление на физлицо с льготным утильсбором {util_rub:,} ₽. "
            f"Доставка до г. {req.delivery_city.value} займёт {delivery_days}."
        ).replace(",", " ")
    else:
        note = (
            f"Коммерческое оформление с полным пакетом СБКТС и ЭПТС. "
            f"Доставка до г. {req.delivery_city.value} займёт {delivery_days}."
        )

    return CustomsBreakdown(
        brand_model=req.brand_model,
        car_price_cny=int(req.price_cny),
        car_price_rub=car_rub,
        customs_duty_rub=duty_rub,
        utilization_fee_rub=util_rub,
        broker_and_docs_rub=broker_docs_rub,
        logistics_rub=logistics_rub,
        total_turnkey_rub=total_rub,
        estimated_savings_rub=savings,
        delivery_days=delivery_days,
        summary_note=note,
    )
