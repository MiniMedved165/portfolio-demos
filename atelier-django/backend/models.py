"""
ATELIER STUDIO — Django 5 + PostgreSQL модели данных для фотостудии
с естественным светом, онлайн-бронированием 24/7 и умным замком.
"""

from __future__ import annotations

from decimal import Decimal

from django.contrib.auth import get_user_model
from django.core.validators import MaxValueValidator, MinValueValidator
from django.db import models
from django.db.models import F, Q

User = get_user_model()


class StudioHall(models.Model):
    """Зал фотостудии (Солнечный зал, Зал с терракотовыми арками, Светлая гостиная)."""

    slug = models.SlugField("Слаг зала", unique=True, max_length=64)
    name = models.CharField("Название зала", max_length=120)
    subtitle = models.CharField("Краткое описание", max_length=240, blank=True)
    area_sqm = models.PositiveIntegerField(
        "Площадь, м²",
        validators=[MinValueValidator(20), MaxValueValidator(500)],
    )
    ceiling_height_m = models.DecimalField(
        "Высота потолков, м",
        max_digits=4,
        decimal_places=2,
        default=Decimal("4.20"),
    )
    hourly_rate = models.DecimalField(
        "Ставка в час, ₽",
        max_digits=9,
        decimal_places=2,
        validators=[MinValueValidator(Decimal("500.00"))],
    )
    has_cyclorama = models.BooleanField("Есть циклорама", default=False)
    has_natural_light = models.BooleanField("Естественный солнечный свет", default=True)
    max_guests = models.PositiveSmallIntegerField("Максимум гостей", default=8)
    smart_lock_device_id = models.CharField("ID умного замка (TTLock/Aqara)", max_length=64)
    is_active = models.BooleanField("Доступен для бронирования", default=True)
    sort_order = models.PositiveSmallIntegerField("Порядок отображения", default=10)

    class Meta:
        ordering = ["sort_order", "hourly_rate"]
        verbose_name = "Зал студии"
        verbose_name_plural = "Залы студии"

    def __str__(self) -> str:
        return f"{self.name} ({self.area_sqm} м² · {self.hourly_rate:.0f} ₽/ч)"


class RentalPackage(models.Model):
    """Пакетный тариф аренды (Почасовая, Полдня 4 ч, Полный день 8 ч, Клубный абонемент)."""

    code = models.SlugField("Код тарифа", unique=True, max_length=32)
    title = models.CharField("Название тарифа", max_length=120)
    hours_included = models.PositiveSmallIntegerField("Часов в пакете", default=1)
    discount_percent = models.DecimalField(
        "Скидка от базовой ставки, %",
        max_digits=5,
        decimal_places=2,
        default=Decimal("0.00"),
        validators=[MinValueValidator(Decimal("0.00")), MaxValueValidator(Decimal("40.00"))],
    )
    includes_basic_light = models.BooleanField("Базовый свет включён", default=True)
    is_active = models.BooleanField("Активен", default=True)

    class Meta:
        ordering = ["hours_included"]
        verbose_name = "Тариф аренды"
        verbose_name_plural = "Тарифы аренды"

    def __str__(self) -> str:
        return f"{self.title} ({self.hours_included} ч, -{self.discount_percent:.0f}%)"


class EquipmentItem(models.Model):
    """Дополнительное съёмочное оборудование (Profoto D2, Aputure 600D, дым-машина и др.)."""

    code = models.SlugField("Код позиции", unique=True, max_length=64)
    title = models.CharField("Название оборудования", max_length=120)
    category = models.CharField(
        "Категория",
        max_length=32,
        choices=[
            ("light", "Свет"),
            ("modifier", "Модификаторы"),
            ("props", "Реквизит"),
        ],
        default="light",
    )
    price_per_booking = models.DecimalField(
        "Стоимость за бронь, ₽",
        max_digits=8,
        decimal_places=2,
        validators=[MinValueValidator(Decimal("0.00"))],
    )
    quantity_in_stock = models.PositiveSmallIntegerField("Количество в студии", default=2)
    is_active = models.BooleanField("Доступно", default=True)

    class Meta:
        ordering = ["category", "price_per_booking"]
        verbose_name = "Оборудование"
        verbose_name_plural = "Оборудование"

    def __str__(self) -> str:
        return f"{self.title} (+{self.price_per_booking:.0f} ₽)"


class StudioBooking(models.Model):
    """Бронирование зала с персональным PIN-кодом для круглосуточного входа."""

    class Status(models.TextChoices):
        PENDING = "pending", "Ожидает оплаты"
        CONFIRMED = "confirmed", "Оплачено и подтверждено"
        CANCELLED = "cancelled", "Отменено"
        COMPLETED = "completed", "Завершено"

    hall = models.ForeignKey(
        StudioHall,
        on_delete=models.PROTECT,
        related_name="bookings",
        verbose_name="Зал",
    )
    client = models.ForeignKey(
        User,
        on_delete=models.PROTECT,
        related_name="studio_bookings",
        verbose_name="Клиент",
    )
    package = models.ForeignKey(
        RentalPackage,
        on_delete=models.SET_NULL,
        null=True,
        blank=True,
        related_name="bookings",
        verbose_name="Тариф",
    )
    start_at = models.DateTimeField("Начало аренды", db_index=True)
    end_at = models.DateTimeField("Окончание аренды", db_index=True)
    guests_count = models.PositiveSmallIntegerField("Количество участников", default=3)
    equipment = models.ManyToManyField(
        EquipmentItem,
        blank=True,
        related_name="bookings",
        verbose_name="Доп. оборудование",
    )
    base_price = models.DecimalField("Базовая стоимость зала, ₽", max_digits=10, decimal_places=2, default=Decimal("0.00"))
    discount_amount = models.DecimalField("Скидка по тарифу, ₽", max_digits=10, decimal_places=2, default=Decimal("0.00"))
    equipment_price = models.DecimalField("Оборудование, ₽", max_digits=10, decimal_places=2, default=Decimal("0.00"))
    total_price = models.DecimalField("Итоговая стоимость, ₽", max_digits=10, decimal_places=2)

    access_pin = models.CharField("Персональный PIN-код 24/7", max_length=12, blank=True)
    smart_lock_passcode_id = models.CharField("ID кода в API замка", max_length=64, blank=True)
    pin_valid_from = models.DateTimeField("PIN действует с", null=True, blank=True)
    pin_valid_until = models.DateTimeField("PIN действует до", null=True, blank=True)

    status = models.CharField(
        "Статус",
        max_length=16,
        choices=Status.choices,
        default=Status.PENDING,
        db_index=True,
    )
    client_phone = models.CharField("Телефон клиента", max_length=32, blank=True)
    notes = models.TextField("Комментарий к съёмке", blank=True)
    created_at = models.DateTimeField("Создано", auto_now_add=True)
    updated_at = models.DateTimeField("Обновлено", auto_now=True)

    class Meta:
        ordering = ["-start_at"]
        verbose_name = "Бронирование"
        verbose_name_plural = "Бронирования"
        indexes = [
            models.Index(fields=["hall", "start_at", "end_at"], name="booking_hall_window_idx"),
            models.Index(fields=["hall", "status", "start_at"], name="booking_hall_status_idx"),
        ]
        constraints = [
            models.CheckConstraint(
                condition=Q(end_at__gt=F("start_at")),
                name="booking_end_after_start",
            ),
            models.CheckConstraint(
                condition=Q(total_price__gte=0),
                name="booking_non_negative_total",
            ),
        ]

    @property
    def duration_hours(self) -> int:
        return int((self.end_at - self.start_at).total_seconds() // 3600)

    def __str__(self) -> str:
        return f"#{self.pk} {self.hall.name} ({self.start_at:%d.%m %H:%M}–{self.end_at:%H:%M})"


class SmartLockAccessLog(models.Model):
    """Аудит выдачи, обновления и отзыва PIN-кодов доступа в зал."""

    class Action(models.TextChoices):
        ISSUED = "issued", "Выдан PIN"
        REVOKED = "revoked", "Отозван PIN"
        FAILED = "failed", "Ошибка синхронизации с замком"

    booking = models.ForeignKey(
        StudioBooking,
        on_delete=models.CASCADE,
        related_name="lock_logs",
        verbose_name="Бронирование",
    )
    device_id = models.CharField("ID устройства замка", max_length=64)
    action = models.CharField("Событие", max_length=16, choices=Action.choices)
    external_passcode_id = models.CharField("Внешний ID кода", max_length=64, blank=True)
    details = models.TextField("Подробности", blank=True)
    created_at = models.DateTimeField("Время события", auto_now_add=True)

    class Meta:
        ordering = ["-created_at"]
        verbose_name = "Лог умного замка"
        verbose_name_plural = "Логи умного замка"
