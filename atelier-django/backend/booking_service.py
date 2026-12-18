"""
ATELIER SPACE — Django 5 + PostgreSQL (транзакционное бронирование без накладок + генерация PIN для умного замка)
"""

from __future__ import annotations

import secrets
from datetime import datetime, timedelta
from decimal import Decimal

from django.contrib.auth import get_user_model
from django.core.exceptions import ValidationError
from django.db import models, transaction
from django.utils import timezone

User = get_user_model()


class StudioHall(models.Model):
    slug = models.SlugField(unique=True)
    name = models.CharField("Название зала", max_length=120)
    area_sqm = models.PositiveIntegerField("Площадь, м²")
    hourly_rate = models.DecimalField("Ставка в час, ₽", max_digits=9, decimal_places=2)
    has_cyclorama = models.BooleanField(default=True)
    smart_lock_device_id = models.CharField(max_length=64)

    class Meta:
        ordering = ["hourly_rate"]


class EquipmentItem(models.Model):
    title = models.CharField(max_length=120)
    price_per_booking = models.DecimalField(max_digits=8, decimal_places=2)
    is_active = models.BooleanField(default=True)


class StudioBooking(models.Model):
    class Status(models.TextChoices):
        PENDING = "pending", "Ожидает оплаты"
        CONFIRMED = "confirmed", "Оплачено и подтверждено"
        CANCELLED = "cancelled", "Отменено"

    hall = models.ForeignKey(StudioHall, on_delete=models.PROTECT, related_name="bookings")
    client = models.ForeignKey(User, on_delete=models.PROTECT, related_name="studio_bookings")
    start_at = models.DateTimeField(db_index=True)
    end_at = models.DateTimeField(db_index=True)
    equipment = models.ManyToManyField(EquipmentItem, blank=True)
    total_price = models.DecimalField(max_digits=10, decimal_places=2)
    access_pin = models.CharField(max_length=8, blank=True)
    status = models.CharField(max_length=16, choices=Status.choices, default=Status.PENDING)
    created_at = models.DateTimeField(auto_now_add=True)

    class Meta:
        indexes = [
            models.Index(fields=["hall", "start_at", "end_at"]),
        ]


@transaction.atomic
def create_safe_booking(
    *,
    hall_id: int,
    client: User,
    start_at: datetime,
    hours: int,
    equipment_ids: list[int] | None = None,
) -> StudioBooking:
    """
    Атомарное создание брони с блокировкой строки зала (SELECT ... FOR UPDATE),
    полностью исключающее двойное бронирование одного и того же слота.
    """
    if hours < 1 or hours > 14:
        raise ValidationError("Длительность аренды должна быть от 1 до 14 часов.")
    if start_at < timezone.now():
        raise ValidationError("Нельзя забронировать прошедшее время.")

    end_at = start_at + timedelta(hours=hours)

    # Пессимистическая блокировка зала в PostgreSQL на время проверки пересечений
    hall = StudioHall.objects.select_for_update().get(pk=hall_id)

    has_overlap = StudioBooking.objects.filter(
        hall=hall,
        status__in=[StudioBooking.Status.PENDING, StudioBooking.Status.CONFIRMED],
        start_at__lt=end_at,
        end_at__gt=start_at,
    ).exists()

    if has_overlap:
        raise ValidationError("Выбранный временной слот уже занят. Пожалуйста, выберите другое время.")

    equipment_qs = EquipmentItem.objects.filter(pk__in=equipment_ids or [], is_active=True)
    equip_sum = sum((item.price_per_booking for item in equipment_qs), Decimal("0.00"))
    total_price = hall.hourly_rate * Decimal(hours) + equip_sum

    # Одноразовый 6-значный PIN для умного замка TTLock / Aqara (действует строго в окно аренды)
    pin_code = f"{secrets.randbelow(900000) + 100000}"

    booking = StudioBooking.objects.create(
        hall=hall,
        client=client,
        start_at=start_at,
        end_at=end_at,
        total_price=total_price,
        access_pin=pin_code,
        status=StudioBooking.Status.CONFIRMED,
    )
    if equipment_qs:
        booking.equipment.set(equipment_qs)

    return booking
