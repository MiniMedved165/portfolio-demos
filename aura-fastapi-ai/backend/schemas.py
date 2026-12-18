"""Pydantic v2 схемы для сервиса подбора и расчёта авто из Китая под ключ (AURA)."""

from __future__ import annotations

from decimal import Decimal
from enum import Enum
from typing import Literal

from pydantic import BaseModel, Field, field_validator


class PowertrainType(str, Enum):
    ICE = "ice"          # Бензин / ДВС
    HYBRID = "hybrid"    # Последовательный / подключаемый гибрид
    EV = "ev"            # Полный электромобиль


class DeliveryCity(str, Enum):
    MOSCOW = "Москва"
    SPB = "Санкт-Петербург"
    EKATERINBURG = "Екатеринбург"
    KRASNODAR = "Краснодар"
    NOVOSIBIRSK = "Новосибирск"
    VLADIVOSTOK = "Владивосток"


class CatalogCar(BaseModel):
    slug: str
    brand: str
    model: str
    year: int
    powertrain: PowertrainType
    engine_cc: int = Field(..., ge=0, le=6000)
    power_hp: int = Field(..., ge=50, le=1200)
    drive: Literal["FWD", "AWD", "RWD"]
    price_cny: int = Field(..., gt=50_000)
    rf_dealer_price_rub: int = Field(..., gt=1_000_000)
    in_stock_china: bool = True
    mileage_km: int = 0
    badge: str = "В наличии"


class CustomsCalcRequest(BaseModel):
    brand_model: str = Field(..., min_length=2, max_length=120)
    price_cny: Decimal = Field(..., gt=40_000, le=2_500_000)
    engine_cc: int = Field(default=1969, ge=0, le=6000)
    year: int = Field(default=2024, ge=2019, le=2026)
    powertrain: PowertrainType = PowertrainType.ICE
    buyer_type: Literal["personal", "commercial"] = "personal"
    delivery_city: DeliveryCity = DeliveryCity.MOSCOW
    rf_dealer_price_rub: int | None = None


class CustomsBreakdown(BaseModel):
    brand_model: str
    car_price_cny: int
    car_price_rub: int
    customs_duty_rub: int
    utilization_fee_rub: int
    broker_and_docs_rub: int
    logistics_rub: int
    total_turnkey_rub: int
    estimated_savings_rub: int | None = None
    delivery_days: str
    summary_note: str


class AIConciergeQuery(BaseModel):
    prompt: str = Field(..., min_length=3, max_length=400)
    delivery_city: DeliveryCity = DeliveryCity.MOSCOW


class AIConciergeMatch(BaseModel):
    car: CatalogCar
    estimate: CustomsBreakdown
    match_reason: str


class AIConciergeResponse(BaseModel):
    parsed_budget_rub: int | None = None
    parsed_powertrain: PowertrainType | None = None
    recommendations: list[AIConciergeMatch]
    concierge_reply: str


class LeadCreateRequest(BaseModel):
    name: str = Field(..., min_length=2, max_length=80)
    phone: str = Field(..., min_length=10, max_length=24)
    car_interest: str = Field(..., min_length=2, max_length=160)
    delivery_city: DeliveryCity = DeliveryCity.MOSCOW
    estimated_total_rub: int | None = None
    consent_152fz: bool = True

    @field_validator("phone")
    @classmethod
    def validate_phone(cls, value: str) -> str:
        digits = "".join(ch for ch in value if ch.isdigit())
        if len(digits) < 10 or len(digits) > 12:
            raise ValueError("Укажите корректный номер телефона РФ (10–11 цифр).")
        return value.strip()

    @field_validator("consent_152fz")
    @classmethod
    def require_consent(cls, value: bool) -> bool:
        if not value:
            raise ValueError("Необходимо согласие на обработку персональных данных.")
        return value


class LeadCreatedResponse(BaseModel):
    lead_id: str
    status: Literal["accepted"] = "accepted"
    message: str
