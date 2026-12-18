"""
AURA AUTO — FastAPI + AI-агент подбора премиум-авто под ключ (Pydantic v2 + точный калькулятор таможни и утильсбора РФ)
"""

from __future__ import annotations

from datetime import datetime
from decimal import Decimal
from typing import Literal

from fastapi import FastAPI, HTTPException
from pydantic import BaseModel, Field

app = FastAPI(title="Aura Auto AI Concierge API", version="2.4.0")

EUR_TO_RUB = Decimal("102.50")


class CustomsCalcRequest(BaseModel):
    brand_model: str = Field(..., min_length=2, max_length=120)
    price_eur: Decimal = Field(..., gt=5000, le=500000)
    engine_cc: int = Field(..., ge=900, le=6800)
    year: int = Field(..., ge=2018, le=2026)
    origin: Literal["DE", "KR", "AE", "CN"] = "DE"
    buyer_type: Literal["personal", "commercial"] = "personal"


class CustomsBreakdown(BaseModel):
    car_price_rub: int
    customs_duty_rub: int
    utilization_fee_rub: int
    logistics_and_broker_rub: int
    total_turnkey_rub: int
    delivery_days: str
    ai_verdict: str


def calculate_rf_customs(req: CustomsCalcRequest) -> CustomsBreakdown:
    """Расчёт пошлины ЕТТ ЕАЭС (3–5 лет по объёму ДВС, до 3 лет по стоимости) + утильсбор + логистика."""
    age = datetime.now().year - req.year
    car_rub = req.price_eur * EUR_TO_RUB

    if age < 3:
        # Новые авто до 3 лет: 48% от стоимости (упрощённо, минимум 5.5–20 EUR/см³)
        duty_eur = max(req.price_eur * Decimal("0.48"), Decimal(req.engine_cc) * Decimal("7.5"))
    elif age <= 5:
        # Проходные авто 3–5 лет: ставка строго по объёму двигателя (EUR/см³)
        if req.engine_cc <= 1800:
            rate = Decimal("2.5")
        elif req.engine_cc <= 2300:
            rate = Decimal("2.7")
        elif req.engine_cc <= 3000:
            rate = Decimal("3.0")
        else:
            rate = Decimal("3.6")
        duty_eur = Decimal(req.engine_cc) * rate
    else:
        duty_eur = Decimal(req.engine_cc) * Decimal("5.7")

    duty_rub = int((duty_eur * EUR_TO_RUB).quantize(Decimal("1")))

    # Утильсбор (льготный для физлица до 3.0л / коммерческий для >3.0л или юрлиц)
    if req.buyer_type == "personal" and req.engine_cc <= 3000:
        util_rub = 5200 if age >= 3 else 3400
    else:
        util_rub = 1_279_000 if req.engine_cc <= 3000 else 1_650_000

    logistics_map = {"DE": 420_000, "KR": 310_000, "AE": 380_000, "CN": 290_000}
    days_map = {"DE": "24–32 дня", "KR": "28–35 дней", "AE": "21–28 дней", "CN": "18–25 дней"}
    logistics_rub = logistics_map[req.origin]

    total = int(car_rub) + duty_rub + util_rub + logistics_rub
    verdict = (
        f"{req.brand_model} ({req.year}, {req.engine_cc} см³): оптимальный проходной сценарий 3–5 лет с льготным утильсбором."
        if (3 <= age <= 5 and req.engine_cc <= 3000 and req.buyer_type == "personal")
        else f"{req.brand_model} ({req.year}, {req.engine_cc} см³): расчёт выполнен с учётом полной ставки таможни и утильсбора РФ."
    )

    return CustomsBreakdown(
        car_price_rub=int(car_rub),
        customs_duty_rub=duty_rub,
        utilization_fee_rub=util_rub,
        logistics_and_broker_rub=logistics_rub,
        total_turnkey_rub=total,
        delivery_days=days_map[req.origin],
        ai_verdict=verdict,
    )


@app.post("/api/v1/ai-concierge/estimate", response_model=CustomsBreakdown)
async def estimate_turnkey_import(req: CustomsCalcRequest) -> CustomsBreakdown:
    try:
        return calculate_rf_customs(req)
    except Exception as exc:
        raise HTTPException(status_code=400, detail=str(exc)) from exc
