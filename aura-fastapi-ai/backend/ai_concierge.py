"""Асинхронный AI-консьерж подбора авто из Китая (LLM Structured Extraction + отказоустойчивый локальный парсер)."""

from __future__ import annotations

import json
import os
import re
from decimal import Decimal

import httpx

from customs_engine import CHINA_CATALOG, calculate_china_import
from schemas import (
    AIConciergeMatch,
    AIConciergeQuery,
    AIConciergeResponse,
    CustomsCalcRequest,
    PowertrainType,
)


def _extract_filters_locally(prompt: str) -> tuple[int | None, PowertrainType | None, str | None]:
    """Детерминированный разбор запроса пользователя (используется как мгновенный фоллбэк без ключа LLM)."""
    text = prompt.lower()

    # Бюджет: «до 4 млн», «3.5 млн», «3 600 000»
    budget_rub = None
    m_mln = re.search(r"(\d+(?:[.,]\d+)?)\s*(?:млн|m\b)", text)
    if m_mln:
        budget_rub = int(float(m_mln.group(1).replace(",", ".")) * 1_000_000)
    else:
        m_rub = re.search(r"(\d[\d\s]{5,8})\s*(?:₽|руб)?", text)
        if m_rub:
            budget_rub = int(m_rub.group(1).replace(" ", ""))

    powertrain = None
    if any(w in text for w in ("электро", "zeekr", "ev", "батаре")):
        powertrain = PowertrainType.EV
    elif any(w in text for w in ("гибрид", "byd", "li ", "lixiang", "song", "dm-i")):
        powertrain = PowertrainType.HYBRID
    elif any(w in text for w in ("бензин", "двс", "monjaro", "tiggo", "tank", "geely", "chery")):
        powertrain = PowertrainType.ICE

    brand_hint = None
    for b in ("byd", "geely", "chery", "li auto", "zeekr", "tank"):
        if b in text or (b == "li auto" and ("li " in text or "lixiang" in text)):
            brand_hint = b
            break

    return budget_rub, powertrain, brand_hint


async def _extract_filters_via_llm(prompt: str) -> tuple[int | None, PowertrainType | None, str | None] | None:
    """Извлечение параметров поиска через OpenAI-совместимый API в строгом JSON-формате."""
    api_key = os.getenv("OPENAI_API_KEY")
    if not api_key:
        return None

    payload = {
        "model": os.getenv("OPENAI_MODEL", "gpt-4o-mini"),
        "response_format": {"type": "json_object"},
        "messages": [
            {
                "role": "system",
                "content": (
                    "Извлеки из запроса клиента параметры подбора авто из Китая. "
                    "Верни строго JSON с ключами: budget_rub (int|null), "
                    "powertrain ('ice'|'hybrid'|'ev'|null), brand (str|null)."
                ),
            },
            {"role": "user", "content": prompt},
        ],
        "temperature": 0.1,
    }
    try:
        async with httpx.AsyncClient(timeout=8.0) as client:
            resp = await client.post(
                os.getenv("OPENAI_BASE_URL", "https://api.openai.com/v1/chat/completions"),
                headers={"Authorization": f"Bearer {api_key}"},
                json=payload,
            )
            resp.raise_for_status()
            raw = resp.json()["choices"][0]["message"]["content"]
            data = json.loads(raw)
            pt = PowertrainType(data["powertrain"]) if data.get("powertrain") in ("ice", "hybrid", "ev") else None
            return data.get("budget_rub"), pt, (data.get("brand") or "").lower() or None
    except Exception:
        return None


async def run_ai_concierge(query: AIConciergeQuery) -> AIConciergeResponse:
    extracted = await _extract_filters_via_llm(query.prompt)
    budget_rub, powertrain, brand_hint = extracted or _extract_filters_locally(query.prompt)

    scored: list[tuple[int, AIConciergeMatch]] = []
    for car in CHINA_CATALOG:
        est = calculate_china_import(
            CustomsCalcRequest(
                brand_model=f"{car.brand} {car.model}",
                price_cny=Decimal(car.price_cny),
                engine_cc=car.engine_cc,
                year=car.year,
                powertrain=car.powertrain,
                delivery_city=query.delivery_city,
                rf_dealer_price_rub=car.rf_dealer_price_rub,
            )
        )
        score = 0
        reasons: list[str] = []
        if brand_hint and brand_hint in f"{car.brand} {car.model}".lower():
            score += 50
            reasons.append(f"точное совпадение по марке {car.brand}")
        if powertrain and car.powertrain == powertrain:
            score += 30
            reasons.append("подходящий тип двигателя")
        if budget_rub:
            if est.total_turnkey_rub <= budget_rub:
                score += 25
                reasons.append("укладывается в заданный бюджет под ключ")
            elif est.total_turnkey_rub <= int(budget_rub * 1.12):
                score += 8
                reasons.append("близко к целевому бюджету")
            else:
                score -= 20
        if est.estimated_savings_rub:
            reasons.append(f"выгода ~{est.estimated_savings_rub:,} ₽ к дилеру в РФ".replace(",", " "))

        scored.append(
            (
                score,
                AIConciergeMatch(
                    car=car,
                    estimate=est,
                    match_reason="; ".join(reasons[:2]) or "оптимальное соотношение цены и комплектации",
                ),
            )
        )

    scored.sort(key=lambda item: (-item[0], item[1].estimate.total_turnkey_rub))
    top_matches = [item[1] for item in scored[:3]]

    best = top_matches[0]
    reply = (
        f"По вашему запросу лучше всего подходит {best.car.brand} {best.car.model} ({best.car.year}) — "
        f"под ключ в г. {query.delivery_city.value} выйдет ориентировочно "
        f"{best.estimate.total_turnkey_rub:,} ₽ ({best.estimate.delivery_days})."
    ).replace(",", " ")

    return AIConciergeResponse(
        parsed_budget_rub=budget_rub,
        parsed_powertrain=powertrain,
        recommendations=top_matches,
        concierge_reply=reply,
    )
