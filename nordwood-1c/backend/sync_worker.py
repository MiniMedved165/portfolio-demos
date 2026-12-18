"""
NORDWOOD OPT — Фоновый асинхронный воркер синхронизации остатков складов 1С:УТ 11.5 -> Redis.
Запускается как отдельный процесс / systemd-сервис, обновляет матрицу свободных остатков
по складам Москва, Санкт-Петербург и Екатеринбург каждые 60 секунд с защитой от наложений.
"""

from __future__ import annotations

import asyncio
from datetime import datetime, timezone
import json
import logging
import os
import signal
from typing import Any

from dotenv import load_dotenv
import redis.asyncio as redis

from onec_odata_client import OneCTradeClient, WarehouseStock

logging.basicConfig(
    level=logging.INFO,
    format="%(asctime)s [%(levelname)s] %(name)s: %(message)s",
)
logger = logging.getLogger("nordwood.sync_worker")

REDIS_STOCKS_KEY = "nordwood:stocks:v1"
REDIS_META_KEY = "nordwood:stocks:meta"
REDIS_LOCK_KEY = "nordwood:stocks:sync_lock"


def serialize_stocks(stocks: list[WarehouseStock]) -> dict[str, Any]:
    """Преобразует список остатков из 1С в компактную витринную структуру для фронтенда."""
    by_warehouse: dict[str, dict[str, Any]] = {}
    for row in stocks:
        wh_bucket = by_warehouse.setdefault(
            row.warehouse_code,
            {
                "warehouse_code": row.warehouse_code,
                "warehouse_key": row.warehouse_key,
                "warehouse_name": row.warehouse_name,
                "total_free_sqm": 0.0,
                "items": [],
            },
        )
        free_float = float(row.free_sqm)
        wh_bucket["total_free_sqm"] = round(wh_bucket["total_free_sqm"] + free_float, 2)
        wh_bucket["items"].append(
            {
                "sku": row.sku,
                "title": row.title,
                "available_sqm": float(row.available_sqm),
                "reserved_sqm": float(row.reserved_sqm),
                "free_sqm": free_float,
                "prices": {
                    "retail": int(row.base_price_rub),
                    "opt_50": int(row.opt_tier_50_rub),
                    "bulk_200": int(row.opt_tier_200_rub),
                },
            }
        )
    return {
        "updated_at": datetime.now(timezone.utc).isoformat(),
        "warehouses": by_warehouse,
    }


async def run_single_sync(client: OneCTradeClient, rdb: redis.Redis, ttl_sec: int = 300) -> int:
    """Выполняет один атомарный цикл синхронизации под распределённым lock в Redis."""
    lock_acquired = await rdb.set(REDIS_LOCK_KEY, "1", nx=True, ex=45)
    if not lock_acquired:
        logger.warning("Пропуск цикла: другой экземпляр sync_worker уже выполняет обновление.")
        return 0

    try:
        stocks = await client.fetch_warehouse_balances()
        payload = serialize_stocks(stocks)
        raw_json = json.dumps(payload, ensure_ascii=False)

        async with rdb.pipeline(transaction=True) as pipe:
            pipe.set(REDIS_STOCKS_KEY, raw_json, ex=ttl_sec)
            pipe.hset(
                REDIS_META_KEY,
                mapping={
                    "last_sync_utc": payload["updated_at"],
                    "rows_synced": str(len(stocks)),
                    "status": "ok",
                },
            )
            await pipe.execute()

        logger.info("Синхронизировано %d позиций остатков по %d складам.", len(stocks), len(payload["warehouses"]))
        return len(stocks)
    except Exception as exc:
        await rdb.hset(
            REDIS_META_KEY,
            mapping={
                "last_error_utc": datetime.now(timezone.utc).isoformat(),
                "last_error": str(exc)[:240],
                "status": "degraded",
            },
        )
        logger.exception("Ошибка синхронизации остатков из 1С:УТ 11.5")
        raise
    finally:
        await rdb.delete(REDIS_LOCK_KEY)


async def worker_loop() -> None:
    load_dotenv()
    odata_url = os.environ["ONEC_ODATA_URL"]
    odata_user = os.environ["ONEC_ODATA_USER"]
    odata_pass = os.environ["ONEC_ODATA_PASSWORD"]
    redis_url = os.getenv("REDIS_URL", "redis://127.0.0.1:6379/0")
    interval_sec = int(os.getenv("SYNC_INTERVAL_SEC", "60"))

    stop_event = asyncio.Event()
    loop = asyncio.get_running_loop()
    for sig in (signal.SIGINT, signal.SIGTERM):
        try:
            loop.add_signal_handler(sig, stop_event.set)
        except NotImplementedError:
            pass

    rdb = redis.from_url(redis_url, decode_responses=True)
    async with OneCTradeClient(odata_url, odata_user, odata_pass) as client:
        logger.info("Воркер синхронизации NORDWOOD запущен (интервал %d сек).", interval_sec)
        while not stop_event.is_set():
            try:
                await run_single_sync(client, rdb)
            except Exception:
                pass
            try:
                await asyncio.wait_for(stop_event.wait(), timeout=interval_sec)
            except asyncio.TimeoutError:
                continue

    await rdb.aclose()
    logger.info("Воркер синхронизации NORDWOOD корректно остановлен.")


if __name__ == "__main__":
    asyncio.run(worker_loop())
