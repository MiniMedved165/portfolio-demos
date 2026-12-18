"""
Тесты сервисного слоя и защиты от двойного бронирования ATELIER STUDIO.
"""

from __future__ import annotations

from datetime import timedelta
from decimal import Decimal

from django.contrib.auth import get_user_model
from django.core.exceptions import ValidationError
from django.test import TestCase
from django.utils import timezone

from .booking_service import (
    BookingConflictError,
    cancel_booking,
    create_safe_booking,
    get_hall_day_slots,
)
from .models import (
    EquipmentItem,
    RentalPackage,
    SmartLockAccessLog,
    StudioBooking,
    StudioHall,
)
from .smart_lock_client import SmartLockClient

User = get_user_model()


class StudioBookingServiceTests(TestCase):
    def setUp(self) -> None:
        self.user = User.objects.create_user(username="photographer", password="safe-password-123")
        self.other_user = User.objects.create_user(username="stylist", password="safe-password-456")

        self.sunroom = StudioHall.objects.create(
            slug="sunroom",
            name="Солнечный зал",
            area_sqm=75,
            hourly_rate=Decimal("2800.00"),
            max_guests=8,
            smart_lock_device_id="LOCK-SUN-01",
        )
        self.half_day_pkg = RentalPackage.objects.create(
            code="half-day",
            title="Полдня (4 часа)",
            hours_included=4,
            discount_percent=Decimal("10.00"),
        )
        self.aputure = EquipmentItem.objects.create(
            code="aputure-600d",
            title="Aputure 600D Pro + софтбокс",
            price_per_booking=Decimal("1500.00"),
        )
        self.lock_client = SmartLockClient(client_id="", api_token="")  # Sandbox mode
        self.tomorrow_10 = (timezone.now() + timedelta(days=1)).replace(
            hour=10, minute=0, second=0, microsecond=0
        )

    def test_create_booking_issues_pin_and_calculates_package_discount(self) -> None:
        booking = create_safe_booking(
            hall_id=self.sunroom.pk,
            client=self.user,
            start_at=self.tomorrow_10,
            hours=4,
            package_code="half-day",
            equipment_ids=[self.aputure.pk],
            lock_client=self.lock_client,
        )

        # 2800 * 4 = 11200; -10% (1120) = 10080; + 1500 Aputure = 11580
        self.assertEqual(booking.status, StudioBooking.Status.CONFIRMED)
        self.assertEqual(booking.base_price, Decimal("11200.00"))
        self.assertEqual(booking.discount_amount, Decimal("1120.00"))
        self.assertEqual(booking.equipment_price, Decimal("1500.00"))
        self.assertEqual(booking.total_price, Decimal("11580.00"))
        self.assertRegex(booking.access_pin, r"^\d{3}-\d{3}$")
        self.assertEqual(booking.lock_logs.filter(action=SmartLockAccessLog.Action.ISSUED).count(), 1)

    def test_overlapping_slot_raises_booking_conflict(self) -> None:
        create_safe_booking(
            hall_id=self.sunroom.pk,
            client=self.user,
            start_at=self.tomorrow_10,
            hours=3,
            lock_client=self.lock_client,
        )

        with self.assertRaises(BookingConflictError):
            create_safe_booking(
                hall_id=self.sunroom.pk,
                client=self.other_user,
                start_at=self.tomorrow_10 + timedelta(hours=2),
                hours=2,
                lock_client=self.lock_client,
            )

    def test_adjacent_slot_is_allowed_without_overlap(self) -> None:
        first = create_safe_booking(
            hall_id=self.sunroom.pk,
            client=self.user,
            start_at=self.tomorrow_10,
            hours=2,
            lock_client=self.lock_client,
        )
        second = create_safe_booking(
            hall_id=self.sunroom.pk,
            client=self.other_user,
            start_at=self.tomorrow_10 + timedelta(hours=2),
            hours=2,
            lock_client=self.lock_client,
        )
        self.assertEqual(first.end_at, second.start_at)
        self.assertNotEqual(first.access_pin, second.access_pin)

    def test_cancel_booking_revokes_pin_and_frees_slots(self) -> None:
        booking = create_safe_booking(
            hall_id=self.sunroom.pk,
            client=self.user,
            start_at=self.tomorrow_10,
            hours=2,
            lock_client=self.lock_client,
        )
        slots_before = {s.hour: s.is_available for s in get_hall_day_slots(self.sunroom, self.tomorrow_10.date())}
        self.assertFalse(slots_before[10])
        self.assertFalse(slots_before[11])

        cancelled = cancel_booking(booking_id=booking.pk, actor=self.user, lock_client=self.lock_client)
        self.assertEqual(cancelled.status, StudioBooking.Status.CANCELLED)
        self.assertEqual(cancelled.lock_logs.filter(action=SmartLockAccessLog.Action.REVOKED).count(), 1)

        slots_after = {s.hour: s.is_available for s in get_hall_day_slots(self.sunroom, self.tomorrow_10.date())}
        self.assertTrue(slots_after[10])
        self.assertTrue(slots_after[11])

    def test_past_time_and_invalid_duration_rejected(self) -> None:
        with self.assertRaises(ValidationError):
            create_safe_booking(
                hall_id=self.sunroom.pk,
                client=self.user,
                start_at=timezone.now() - timedelta(hours=1),
                hours=2,
                lock_client=self.lock_client,
            )

        with self.assertRaises(ValidationError):
            create_safe_booking(
                hall_id=self.sunroom.pk,
                client=self.user,
                start_at=self.tomorrow_10,
                hours=20,
                lock_client=self.lock_client,
            )
