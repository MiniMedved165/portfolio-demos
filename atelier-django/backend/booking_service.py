"""
ATELIER STUDIO — сервисный слой Django 5 + PostgreSQL.
Транзакционное бронирование без накладок (SELECT ... FOR UPDATE), расчёт тарифов
и автоматический выпуск/отзыв 6-значного PIN-кода для умного замка 24/7.
"""

from __future__ import annotations

from dataclasses import dataclass
from datetime import date, datetime, time, timedelta
from decimal import Decimal, ROUND_HALF_UP
from typing import Iterable

from django.contrib.auth import get_user_model
from django.core.exceptions import ValidationError
from django.db import transaction
from django.utils import timezone

from .models import (
    EquipmentItem,
    RentalPackage,
    SmartLockAccessLog,
    StudioBooking,
    StudioHall,
)
from .smart_lock_client import SmartLockClient, SmartLockError

User = get_user_model()

PIN_EARLY_ACCESS_MINUTES = 15
PIN_GRACE_EXIT_MINUTES = 10
STUDIO_OPEN_HOUR = 8
STUDIO_CLOSE_HOUR = 23


class BookingConflictError(ValidationError):
    """Ошибка пересечения временного слота (используется для возврата HTTP 409)."""


@dataclass(frozen=True, slots=True)
class PriceQuote:
    """Прозрачная смета бронирования до подтверждения."""

    base_price: Decimal
    discount_amount: Decimal
    equipment_price: Decimal
    total_price: Decimal
    hours: int
    package_code: str | None


@dataclass(frozen=True, slots=True)
class TimeSlotAvailability:
    """Доступность почасового слота для календаря на фронтенде."""

    hour: int
    label: str
    is_available: bool


def _quantize_money(value: Decimal) -> Decimal:
    return value.quantize(Decimal("0.01"), rounding=ROUND_HALF_UP)


def calculate_booking_quote(
    *,
    hall: StudioHall,
    hours: int,
    package: RentalPackage | None = None,
    equipment_items: Iterable[EquipmentItem] = (),
) -> PriceQuote:
    """Рассчитывает итоговую стоимость аренды с учётом пакета и доп. оборудования."""
    if hours < 1 or hours > 14:
        raise ValidationError("Длительность аренды должна быть от 1 до 14 часов.")

    base_price = _quantize_money(hall.hourly_rate * Decimal(hours))

    discount_percent = Decimal("0.00")
    package_code: str | None = None
    if package and package.is_active and hours >= package.hours_included:
        discount_percent = package.discount_percent
        package_code = package.code

    discount_amount = _quantize_money(base_price * discount_percent / Decimal("100"))
    equipment_price = _quantize_money(
        sum((item.price_per_booking for item in equipment_items if item.is_active), Decimal("0.00"))
    )
    total_price = _quantize_money(base_price - discount_amount + equipment_price)

    return PriceQuote(
        base_price=base_price,
        discount_amount=discount_amount,
        equipment_price=equipment_price,
        total_price=total_price,
        hours=hours,
        package_code=package_code,
    )


def get_hall_day_slots(hall: StudioHall, target_date: date) -> list[TimeSlotAvailability]:
    """Возвращает сетку почасовых слотов зала на выбранную дату с учётом активных броней."""
    tz = timezone.get_current_timezone()
    day_start = timezone.make_aware(datetime.combine(target_date, time(STUDIO_OPEN_HOUR, 0)), tz)
    day_end = timezone.make_aware(datetime.combine(target_date, time(STUDIO_CLOSE_HOUR, 0)), tz)

    active_bookings = list(
        StudioBooking.objects.filter(
            hall=hall,
            status__in=[StudioBooking.Status.PENDING, StudioBooking.Status.CONFIRMED],
            start_at__lt=day_end,
            end_at__gt=day_start,
        ).only("start_at", "end_at")
    )

    now = timezone.now()
    slots: list[TimeSlotAvailability] = []
    for hour in range(STUDIO_OPEN_HOUR, STUDIO_CLOSE_HOUR):
        slot_start = timezone.make_aware(datetime.combine(target_date, time(hour, 0)), tz)
        slot_end = slot_start + timedelta(hours=1)
        is_busy = any(b.start_at < slot_end and b.end_at > slot_start for b in active_bookings)
        is_past = slot_start < now
        slots.append(
            TimeSlotAvailability(
                hour=hour,
                label=f"{hour:02d}:00",
                is_available=(not is_busy and not is_past),
            )
        )
    return slots


@transaction.atomic
def create_safe_booking(
    *,
    hall_id: int,
    client: User,
    start_at: datetime,
    hours: int,
    package_code: str | None = None,
    equipment_ids: list[int] | None = None,
    guests_count: int = 3,
    client_phone: str = "",
    notes: str = "",
    lock_client: SmartLockClient | None = None,
) -> StudioBooking:
    """
    Атомарное создание брони с пессимистической блокировкой строки зала
    (SELECT ... FOR UPDATE), полностью исключающее двойное бронирование слота,
    и синхронным выпуском персонального 6-значного PIN-кода входа 24/7.
    """
    if hours < 1 or hours > 14:
        raise ValidationError("Длительность аренды должна быть от 1 до 14 часов.")
    if timezone.is_naive(start_at):
        start_at = timezone.make_aware(start_at, timezone.get_current_timezone())
    if start_at < timezone.now():
        raise ValidationError("Нельзя забронировать прошедшее время.")

    end_at = start_at + timedelta(hours=hours)

    # Блокируем строку зала в PostgreSQL до коммита транзакции
    hall = StudioHall.objects.select_for_update().get(pk=hall_id, is_active=True)

    if guests_count < 1 or guests_count > hall.max_guests:
        raise ValidationError(
            f"Для зала «{hall.name}» допустимо от 1 до {hall.max_guests} участников съёмки."
        )

    has_overlap = StudioBooking.objects.filter(
        hall=hall,
        status__in=[StudioBooking.Status.PENDING, StudioBooking.Status.CONFIRMED],
        start_at__lt=end_at,
        end_at__gt=start_at,
    ).exists()

    if has_overlap:
        raise BookingConflictError(
            "Выбранный временной слот уже занят. Пожалуйста, выберите другое время или зал."
        )

    package = None
    if package_code:
        package = RentalPackage.objects.filter(code=package_code, is_active=True).first()

    equipment_items = list(
        EquipmentItem.objects.filter(pk__in=equipment_ids or [], is_active=True)
    )
    quote = calculate_booking_quote(
        hall=hall,
        hours=hours,
        package=package,
        equipment_items=equipment_items,
    )

    pin_valid_from = start_at - timedelta(minutes=PIN_EARLY_ACCESS_MINUTES)
    pin_valid_until = end_at + timedelta(minutes=PIN_GRACE_EXIT_MINUTES)

    booking = StudioBooking.objects.create(
        hall=hall,
        client=client,
        package=package,
        start_at=start_at,
        end_at=end_at,
        guests_count=guests_count,
        base_price=quote.base_price,
        discount_amount=quote.discount_amount,
        equipment_price=quote.equipment_price,
        total_price=quote.total_price,
        pin_valid_from=pin_valid_from,
        pin_valid_until=pin_valid_until,
        status=StudioBooking.Status.CONFIRMED,
        client_phone=client_phone.strip(),
        notes=notes.strip(),
    )
    if equipment_items:
        booking.equipment.set(equipment_items)

    client_instance = lock_client or SmartLockClient()
    try:
        pin_res = client_instance.issue_temporary_pin(
            device_id=hall.smart_lock_device_id,
            booking_ref=str(booking.pk),
            valid_from=pin_valid_from,
            valid_until=pin_valid_until,
        )
    except SmartLockError as exc:
        SmartLockAccessLog.objects.create(
            booking=booking,
            device_id=hall.smart_lock_device_id,
            action=SmartLockAccessLog.Action.FAILED,
            details=str(exc),
        )
        raise ValidationError("Не удалось выпустить PIN-код доступа. Повторите попытку позже.") from exc

    booking.access_pin = pin_res.formatted_pin
    booking.smart_lock_passcode_id = pin_res.passcode_id
    booking.save(update_fields=["access_pin", "smart_lock_passcode_id", "updated_at"])

    SmartLockAccessLog.objects.create(
        booking=booking,
        device_id=hall.smart_lock_device_id,
        action=SmartLockAccessLog.Action.ISSUED,
        external_passcode_id=pin_res.passcode_id,
        details=f"Выпущен PIN ({pin_res.provider}) на окно {pin_valid_from:%H:%M}–{pin_valid_until:%H:%M}",
    )
    return booking


@transaction.atomic
def cancel_booking(
    *,
    booking_id: int,
    actor: User,
    lock_client: SmartLockClient | None = None,
) -> StudioBooking:
    """Отменяет активное бронирование и немедленно отзывает PIN-код на умном замке."""
    booking = (
        StudioBooking.objects.select_for_update()
        .select_related("hall")
        .get(pk=booking_id)
    )

    if booking.client_id != actor.pk and not actor.is_staff:
        raise ValidationError("Недостаточно прав для отмены этого бронирования.")
    if booking.status == StudioBooking.Status.CANCELLED:
        return booking

    client_instance = lock_client or SmartLockClient()
    if booking.smart_lock_passcode_id:
        client_instance.revoke_pin(
            device_id=booking.hall.smart_lock_device_id,
            passcode_id=booking.smart_lock_passcode_id,
        )
        SmartLockAccessLog.objects.create(
            booking=booking,
            device_id=booking.hall.smart_lock_device_id,
            action=SmartLockAccessLog.Action.REVOKED,
            external_passcode_id=booking.smart_lock_passcode_id,
            details="PIN отозван при отмене бронирования пользователем.",
        )

    booking.status = StudioBooking.Status.CANCELLED
    booking.save(update_fields=["status", "updated_at"])
    return booking
