"""
Клиент интеграции с умными замками TTLock / Aqara Cloud API для ATELIER STUDIO.
Генерирует временные 6-значные PIN-коды строго на интервал аренды (с буфером 15 мин до и 10 мин после).
"""

from __future__ import annotations

import hashlib
import hmac
import json
import logging
import os
import secrets
import time
from dataclasses import dataclass
from datetime import datetime
from typing import Any
from urllib import error, request

logger = logging.getLogger("atelier.smart_lock")


class SmartLockError(RuntimeError):
    """Исключение при сбое обмена с облачным API умного замка."""


@dataclass(frozen=True, slots=True)
class PinProvisionResult:
    """Результат выпуска временного PIN-кода на умном замке."""

    pin_code: str
    formatted_pin: str
    passcode_id: str
    device_id: str
    valid_from: datetime
    valid_until: datetime
    provider: str


def generate_secure_pin() -> tuple[str, str]:
    """
    Генерирует криптографически стойкий 6-значный PIN-код без тривиальных паттернов
    (исключает 000000, 123456, 111111 и т.п.).
    Возвращает кортеж (raw_pin, formatted_pin), например ('492814', '492-814').
    """
    forbidden = {"000000", "111111", "123456", "654321", "999999"}
    for _ in range(20):
        raw = f"{secrets.randbelow(900000) + 100000}"
        if raw not in forbidden and len(set(raw)) >= 3:
            return raw, f"{raw[:3]}-{raw[3:]}"
    fallback = f"{secrets.randbelow(800000) + 150000}"
    return fallback, f"{fallback[:3]}-{fallback[3:]}"


class SmartLockClient:
    """
    HTTP-клиент для облачного API умных замков (TTLock v3 / совместимый шлюз).
    Если SMART_LOCK_API_TOKEN не задан в окружении (dev/staging), работает
    в детерминированном локальном sandbox-режиме без внешних сетевых вызовов.
    """

    def __init__(
        self,
        *,
        base_url: str | None = None,
        client_id: str | None = None,
        api_token: str | None = None,
        signing_secret: str | None = None,
        timeout_seconds: float = 6.0,
        max_retries: int = 2,
    ) -> None:
        self.base_url = (base_url or os.getenv("SMART_LOCK_API_URL", "https://euapi.ttlock.com/v3")).rstrip("/")
        self.client_id = client_id or os.getenv("SMART_LOCK_CLIENT_ID", "")
        self.api_token = api_token or os.getenv("SMART_LOCK_API_TOKEN", "")
        self.signing_secret = signing_secret or os.getenv("SMART_LOCK_SIGNING_SECRET", "")
        self.timeout_seconds = timeout_seconds
        self.max_retries = max_retries

    @property
    def is_sandbox(self) -> bool:
        return not bool(self.api_token and self.client_id)

    def issue_temporary_pin(
        self,
        *,
        device_id: str,
        booking_ref: str,
        valid_from: datetime,
        valid_until: datetime,
    ) -> PinProvisionResult:
        """Выпускает временный 6-значный PIN-код для конкретного замка и окна аренды."""
        if valid_until <= valid_from:
            raise SmartLockError("Время окончания действия PIN должно быть позже времени начала.")

        raw_pin, formatted_pin = generate_secure_pin()

        if self.is_sandbox:
            passcode_id = f"sbx_{device_id}_{booking_ref}_{raw_pin[-3:]}"
            logger.info(
                "Sandbox PIN issued for device=%s booking=%s window=%s..%s",
                device_id,
                booking_ref,
                valid_from.isoformat(),
                valid_until.isoformat(),
            )
            return PinProvisionResult(
                pin_code=raw_pin,
                formatted_pin=formatted_pin,
                passcode_id=passcode_id,
                device_id=device_id,
                valid_from=valid_from,
                valid_until=valid_until,
                provider="sandbox",
            )

        payload = {
            "clientId": self.client_id,
            "accessToken": self.api_token,
            "lockId": device_id,
            "keyboardPwd": raw_pin,
            "keyboardPwdName": f"ATELIER-{booking_ref}",
            "startDate": int(valid_from.timestamp() * 1000),
            "endDate": int(valid_until.timestamp() * 1000),
            "addType": 2,  # Gateway / Wi-Fi bridge push
            "date": int(time.time() * 1000),
        }
        response = self._post_json("/keyboardPwd/add", payload, idempotency_key=f"issue-{booking_ref}")
        passcode_id = str(response.get("keyboardPwdId") or "")
        if not passcode_id:
            raise SmartLockError(f"API замка не вернул keyboardPwdId: {response}")

        return PinProvisionResult(
            pin_code=raw_pin,
            formatted_pin=formatted_pin,
            passcode_id=passcode_id,
            device_id=device_id,
            valid_from=valid_from,
            valid_until=valid_until,
            provider="ttlock",
        )

    def revoke_pin(self, *, device_id: str, passcode_id: str) -> bool:
        """Отзывает ранее выданный PIN-код (при отмене брони)."""
        if not passcode_id:
            return False

        if self.is_sandbox:
            logger.info("Sandbox PIN revoked for device=%s passcode_id=%s", device_id, passcode_id)
            return True

        payload = {
            "clientId": self.client_id,
            "accessToken": self.api_token,
            "lockId": device_id,
            "keyboardPwdId": passcode_id,
            "deleteType": 2,
            "date": int(time.time() * 1000),
        }
        response = self._post_json("/keyboardPwd/delete", payload, idempotency_key=f"revoke-{passcode_id}")
        return response.get("errcode", 0) == 0

    def _post_json(self, endpoint: str, payload: dict[str, Any], *, idempotency_key: str) -> dict[str, Any]:
        body = json.dumps(payload, separators=(",", ":"), ensure_ascii=False).encode("utf-8")
        headers = {
            "Content-Type": "application/json",
            "X-Idempotency-Key": idempotency_key,
        }
        if self.signing_secret:
            signature = hmac.new(self.signing_secret.encode("utf-8"), body, hashlib.sha256).hexdigest()
            headers["X-Atelier-Signature"] = signature

        url = f"{self.base_url}{endpoint}"
        last_exc: Exception | None = None

        for attempt in range(self.max_retries + 1):
            req = request.Request(url, data=body, headers=headers, method="POST")
            try:
                with request.urlopen(req, timeout=self.timeout_seconds) as resp:
                    raw = resp.read().decode("utf-8")
                    data = json.loads(raw) if raw else {}
                    if data.get("errcode") not in (None, 0):
                        raise SmartLockError(f"Smart lock API error: {data}")
                    return data
            except (error.URLError, TimeoutError, json.JSONDecodeError) as exc:
                last_exc = exc
                if attempt < self.max_retries:
                    time.sleep(0.4 * (attempt + 1))
                    continue
                break

        raise SmartLockError(f"Не удалось связаться с сервером умного замка: {last_exc}") from last_exc
