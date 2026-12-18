"""
AURA — FastAPI-сервис импорта автомобилей из Китая под ключ.
Включает каталог моделей, калькулятор таможни ЕАЭС/РФ, AI-консьерж подбора и приём заявок.
"""

from __future__ import annotations

import secrets
from decimal import Decimal

from fastapi import FastAPI, HTTPException, Query
from fastapi.middleware.cors import CORSMiddleware

from ai_concierge import run_ai_concierge
from customs_engine import CHINA_CATALOG, calculate_china_import
from schemas import (
    AIConciergeQuery,
    AIConciergeResponse,
    CatalogCar,
    CustomsBreakdown,
    CustomsCalcRequest,
    DeliveryCity,
    LeadCreatedResponse,
    LeadCreateRequest,
    PowertrainType,
)

app = FastAPI(
    title="AURA China Auto Import API",
    description="FastAPI + Pydantic v2 бэкенд каталога, калькулятора таможни РФ и AI-подбора автомобилей из Китая.",
    version="3.0.0",
)

app.add_middleware(
    CORSMiddleware,
    allow_origins=["https://danil-butorov.ru", "http://127.0.0.1:8000"],
    allow_methods=["GET", "POST"],
    allow_headers=["Content-Type"],
)


@app.get("/api/v1/health")
async def healthcheck() -> dict[str, str]:
    return {"status": "ok", "service": "aura-china-import"}


@app.get("/api/v1/catalog", response_model=list[CatalogCar])
async def list_catalog(
    powertrain: PowertrainType | None = Query(default=None),
    max_price_rub: int | None = Query(default=None, ge=1_000_000),
    city: DeliveryCity = Query(default=DeliveryCity.MOSCOW),
) -> list[CatalogCar]:
    items = list(CHINA_CATALOG)
    if powertrain:
        items = [c for c in items if c.powertrain == powertrain]
    if max_price_rub:
        filtered: list[CatalogCar] = []
        for car in items:
            est = calculate_china_import(
                CustomsCalcRequest(
                    brand_model=f"{car.brand} {car.model}",
                    price_cny=Decimal(car.price_cny),
                    engine_cc=car.engine_cc,
                    year=car.year,
                    powertrain=car.powertrain,
                    delivery_city=city,
                    rf_dealer_price_rub=car.rf_dealer_price_rub,
                )
            )
            if est.total_turnkey_rub <= max_price_rub:
                filtered.append(car)
        items = filtered
    return items


@app.post("/api/v1/estimate", response_model=CustomsBreakdown)
async def estimate_turnkey_import(req: CustomsCalcRequest) -> CustomsBreakdown:
    try:
        return calculate_china_import(req)
    except Exception as exc:
        raise HTTPException(status_code=400, detail=str(exc)) from exc


@app.post("/api/v1/ai-concierge/match", response_model=AIConciergeResponse)
async def match_car_with_ai(query: AIConciergeQuery) -> AIConciergeResponse:
    return await run_ai_concierge(query)


@app.post("/api/v1/leads", response_model=LeadCreatedResponse, status_code=201)
async def create_import_lead(req: LeadCreateRequest) -> LeadCreatedResponse:
    lead_id = f"AURA-{secrets.token_hex(3).upper()}"
    # В продакшене: сохранение в PostgreSQL + отправка уведомления менеджеру в Telegram / CRM
    return LeadCreatedResponse(
        lead_id=lead_id,
        message=f"Заявка {lead_id} принята. Менеджер свяжется по {req.phone} и подготовит расчёт на {req.car_interest}.",
    )
