"""
ATELIER STUDIO — Django 5 HTTP / JSON views для расписания залов,
онлайн-бронирования с защитой от двойных записей (HTTP 409) и управления PIN-доступом.
"""

from __future__ import annotations

import json
from datetime import date, datetime
from typing import Any

from django.contrib.auth.decorators import login_required
from django.core.exceptions import ValidationError
from django.http import HttpRequest, JsonResponse
from django.shortcuts import get_object_or_404
from django.views.decorators.http import require_GET, require_POST

from .booking_service import (
    BookingConflictError,
    cancel_booking,
    create_safe_booking,
    get_hall_day_slots,
)
from .models import EquipmentItem, RentalPackage, StudioBooking, StudioHall


def _serialize_booking(booking: StudioBooking) -> dict[str, Any]:
    return {
        "id": booking.pk,
        "hall": {
            "id": booking.hall_id,
            "slug": booking.hall.slug,
            "name": booking.hall.name,
            "area_sqm": booking.hall.area_sqm,
        },
        "start_at": booking.start_at.isoformat(),
        "end_at": booking.end_at.isoformat(),
        "hours": booking.duration_hours,
        "guests_count": booking.guests_count,
        "base_price": float(booking.base_price),
        "discount_amount": float(booking.discount_amount),
        "equipment_price": float(booking.equipment_price),
        "total_price": float(booking.total_price),
        "access_pin": booking.access_pin if booking.status == StudioBooking.Status.CONFIRMED else None,
        "pin_valid_from": booking.pin_valid_from.isoformat() if booking.pin_valid_from else None,
        "pin_valid_until": booking.pin_valid_until.isoformat() if booking.pin_valid_until else None,
        "status": booking.status,
    }


@require_GET
def studio_catalog_api(request: HttpRequest) -> JsonResponse:
    """Возвращает активные залы, тарифные пакеты и каталог съёмочного оборудования."""
    halls = [
        {
            "id": h.pk,
            "slug": h.slug,
            "name": h.name,
            "subtitle": h.subtitle,
            "area_sqm": h.area_sqm,
            "ceiling_height_m": float(h.ceiling_height_m),
            "hourly_rate": float(h.hourly_rate),
            "max_guests": h.max_guests,
        }
        for h in StudioHall.objects.filter(is_active=True)
    ]
    packages = [
        {
            "code": p.code,
            "title": p.title,
            "hours_included": p.hours_included,
            "discount_percent": float(p.discount_percent),
        }
        for p in RentalPackage.objects.filter(is_active=True)
    ]
    equipment = [
        {
            "id": e.pk,
            "code": e.code,
            "title": e.title,
            "category": e.category,
            "price_per_booking": float(e.price_per_booking),
        }
        for e in EquipmentItem.objects.filter(is_active=True)
    ]
    return JsonResponse({"halls": halls, "packages": packages, "equipment": equipment})


@require_GET
def hall_slots_api(request: HttpRequest, hall_slug: str) -> JsonResponse:
    """Возвращает сетку доступности часов для выбранного зала и даты (YYYY-MM-DD)."""
    hall = get_object_or_404(StudioHall, slug=hall_slug, is_active=True)
    raw_date = request.GET.get("date")
    try:
        target_date = date.fromisoformat(raw_date) if raw_date else date.today()
    except ValueError:
        return JsonResponse({"error": "Некорректный формат даты. Используйте YYYY-MM-DD."}, status=400)

    slots = get_hall_day_slots(hall, target_date)
    return JsonResponse(
        {
            "hall": {"id": hall.pk, "slug": hall.slug, "name": hall.name, "hourly_rate": float(hall.hourly_rate)},
            "date": target_date.isoformat(),
            "slots": [{"hour": s.hour, "label": s.label, "available": s.is_available} for s in slots],
        }
    )


@login_required
@require_POST
def booking_create_api(request: HttpRequest) -> JsonResponse:
    """
    Создаёт бронирование зала в транзакции с блокировкой строки.
    Возвращает HTTP 201 с персональным PIN-кодом или HTTP 409 при конфликте слота.
    """
    try:
        payload = json.loads(request.body.decode("utf-8"))
    except (UnicodeDecodeError, json.JSONDecodeError):
        return JsonResponse({"error": "Некорректный JSON в теле запроса."}, status=400)

    try:
        hall_id = int(payload["hall_id"])
        start_at = datetime.fromisoformat(payload["start_at"])
        hours = int(payload["hours"])
        guests_count = int(payload.get("guests_count", 3))
        equipment_ids = [int(x) for x in payload.get("equipment_ids", [])]
    except (KeyError, TypeError, ValueError):
        return JsonResponse(
            {"error": "Обязательные поля: hall_id (int), start_at (ISO-8601), hours (int)."},
            status=400,
        )

    try:
        booking = create_safe_booking(
            hall_id=hall_id,
            client=request.user,
            start_at=start_at,
            hours=hours,
            package_code=payload.get("package_code"),
            equipment_ids=equipment_ids,
            guests_count=guests_count,
            client_phone=str(payload.get("client_phone", "")),
            notes=str(payload.get("notes", "")),
        )
    except StudioHall.DoesNotExist:
        return JsonResponse({"error": "Указанный зал не найден."}, status=404)
    except BookingConflictError as exc:
        return JsonResponse({"error": exc.messages[0], "code": "slot_conflict"}, status=409)
    except ValidationError as exc:
        return JsonResponse({"error": exc.messages[0], "code": "validation_error"}, status=400)

    return JsonResponse({"booking": _serialize_booking(booking)}, status=201)


@login_required
@require_GET
def my_bookings_api(request: HttpRequest) -> JsonResponse:
    """Возвращает список бронирований текущего авторизованного пользователя."""
    qs = (
        StudioBooking.objects.filter(client=request.user)
        .select_related("hall")
        .order_by("-start_at")[:30]
    )
    return JsonResponse({"bookings": [_serialize_booking(b) for b in qs]})


@login_required
@require_POST
def booking_cancel_api(request: HttpRequest, booking_id: int) -> JsonResponse:
    """Отменяет бронирование и отзывает временный PIN-код на замке."""
    try:
        booking = cancel_booking(booking_id=booking_id, actor=request.user)
    except StudioBooking.DoesNotExist:
        return JsonResponse({"error": "Бронирование не найдено."}, status=404)
    except ValidationError as exc:
        return JsonResponse({"error": exc.messages[0]}, status=403)

    return JsonResponse({"booking": _serialize_booking(booking)}, status=200)
