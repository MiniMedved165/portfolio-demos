"use server";

/**
 * SOLIS OPTICS — Server Actions корзины и записи на примерку в бутик с Zod-валидацией
 */

import { cookies } from "next/headers";
import { revalidateTag } from "next/cache";
import { z } from "zod";
import {
  CACHE_TAGS,
  LENS_OPTIONS,
  calculateConfiguredPrice,
  getSolisProductBySlug,
} from "./cms-catalog";
import type { CartItem, CartState, FittingRequestInput } from "./types";

const CART_COOKIE_NAME = "solis_cart_v1";
const FREE_DELIVERY_THRESHOLD_RUB = 15000;
const STANDARD_DELIVERY_RUB = 650;

const DIRECTUS_URL = process.env.DIRECTUS_URL ?? "https://cms.solis-optics.ru";
const DIRECTUS_WRITE_TOKEN =
  process.env.DIRECTUS_SERVER_TOKEN ?? process.env.DIRECTUS_PUBLIC_TOKEN ?? "";

const addToCartSchema = z.object({
  productSlug: z.string().min(2).max(80),
  sku: z.string().min(2).max(64),
  lensCode: z.enum([
    "optical-cr39",
    "blue-block",
    "polarized-uv400",
    "photochromic",
  ]),
  prescriptionIncluded: z.boolean().default(false),
  quantity: z.number().int().min(1).max(5).default(1),
});

const updateCartQtySchema = z.object({
  itemId: z.string().min(4).max(160),
  quantity: z.number().int().min(0).max(10),
});

const fittingRequestSchema = z.object({
  customerName: z
    .string()
    .trim()
    .min(2, "Укажите имя (минимум 2 символа).")
    .max(80, "Имя слишком длинное."),
  phone: z
    .string()
    .trim()
    .transform((val) => val.replace(/\D/g, ""))
    .refine(
      (digits) => digits.length >= 10 && digits.length <= 15,
      "Укажите корректный номер телефона."
    ),
  format: z.enum(["boutique", "home-delivery"]),
  preferredDate: z.string().max(40).optional(),
  selectedSkus: z.array(z.string().max(64)).max(6).optional(),
  prescriptionIncluded: z.boolean().optional().default(false),
  comment: z.string().trim().max(400).optional(),
});

function summarizeCart(items: CartItem[]): CartState {
  const totalQuantity = items.reduce((acc, item) => acc + item.quantity, 0);
  const subtotalRub = items.reduce(
    (acc, item) => acc + item.unitPriceRub * item.quantity,
    0
  );
  const deliveryRub =
    subtotalRub === 0 || subtotalRub >= FREE_DELIVERY_THRESHOLD_RUB
      ? 0
      : STANDARD_DELIVERY_RUB;

  return {
    items,
    totalQuantity,
    subtotalRub,
    deliveryRub,
    totalRub: subtotalRub + deliveryRub,
  };
}

async function readCartItems(): Promise<CartItem[]> {
  const store = await cookies();
  const raw = store.get(CART_COOKIE_NAME)?.value;
  if (!raw) return [];

  try {
    const parsed = JSON.parse(raw) as unknown;
    return Array.isArray(parsed) ? (parsed as CartItem[]) : [];
  } catch {
    return [];
  }
}

async function persistCartItems(items: CartItem[]): Promise<CartState> {
  const store = await cookies();
  store.set(CART_COOKIE_NAME, JSON.stringify(items), {
    httpOnly: true,
    sameSite: "lax",
    secure: process.env.NODE_ENV === "production",
    path: "/",
    maxAge: 60 * 60 * 24 * 14,
  });
  return summarizeCart(items);
}

export async function getCartStateAction(): Promise<CartState> {
  const items = await readCartItems();
  return summarizeCart(items);
}

/**
 * Добавление сконфигурированной оправы в корзину с проверкой цены и остатков в Directus
 */
export async function addToCartAction(input: z.input<typeof addToCartSchema>) {
  const parsed = addToCartSchema.safeParse(input);
  if (!parsed.success) {
    return {
      ok: false as const,
      error: parsed.error.issues[0]?.message ?? "Некорректные параметры товара.",
    };
  }

  const { productSlug, sku, lensCode, prescriptionIncluded, quantity } =
    parsed.data;

  const product = await getSolisProductBySlug(productSlug);
  if (!product) {
    return { ok: false as const, error: "Модель оправы не найдена в каталоге." };
  }

  const variant = product.variants.find((item) => item.sku === sku);
  if (!variant) {
    return { ok: false as const, error: "Выбранный оттенок оправы недоступен." };
  }

  if (variant.stock < quantity) {
    return {
      ok: false as const,
      error: "На складе недостаточно экземпляров выбранного оттенка.",
    };
  }

  const lens = LENS_OPTIONS.find((item) => item.code === lensCode);
  const unitPriceRub = calculateConfiguredPrice(variant.priceRub, lensCode);
  const itemId = `${sku}::${lensCode}::${prescriptionIncluded ? "rx" : "std"}`;

  const items = await readCartItems();
  const existing = items.find((item) => item.id === itemId);

  if (existing) {
    existing.quantity = Math.min(5, existing.quantity + quantity);
  } else {
    items.unshift({
      id: itemId,
      productSlug: product.slug,
      productName: product.name,
      sku: variant.sku,
      frameColor: variant.frameColor,
      lensCode,
      lensLabel: lens?.label ?? lensCode,
      prescriptionIncluded,
      unitPriceRub,
      quantity,
    });
  }

  const cart = await persistCartItems(items);
  return { ok: true as const, cart };
}

/**
 * Изменение количества или удаление позиции из корзины
 */
export async function updateCartQtyAction(
  input: z.input<typeof updateCartQtySchema>
) {
  const parsed = updateCartQtySchema.safeParse(input);
  if (!parsed.success) {
    return { ok: false as const, error: "Некорректное количество товара." };
  }

  const { itemId, quantity } = parsed.data;
  const items = await readCartItems();

  const nextItems =
    quantity === 0
      ? items.filter((item) => item.id !== itemId)
      : items.map((item) =>
          item.id === itemId ? { ...item, quantity } : item
        );

  const cart = await persistCartItems(nextItems);
  return { ok: true as const, cart };
}

export async function clearCartAction() {
  const cart = await persistCartItems([]);
  return { ok: true as const, cart };
}

/**
 * Запись на примерку в бутик на Малой Бронной или выездную примерку по Москве
 */
export async function submitBoutiqueFittingAction(input: FittingRequestInput) {
  const parsed = fittingRequestSchema.safeParse(input);
  if (!parsed.success) {
    return {
      ok: false as const,
      error: parsed.error.issues[0]?.message ?? "Проверьте заполнение полей формы.",
    };
  }

  const data = parsed.data;
  const cartItems = await readCartItems();
  const skus =
    data.selectedSkus && data.selectedSkus.length > 0
      ? data.selectedSkus
      : cartItems.map((item) => item.sku);

  const response = await fetch(`${DIRECTUS_URL}/items/fitting_requests`, {
    method: "POST",
    headers: {
      "Content-Type": "application/json",
      ...(DIRECTUS_WRITE_TOKEN
        ? { Authorization: `Bearer ${DIRECTUS_WRITE_TOKEN}` }
        : {}),
    },
    body: JSON.stringify({
      customer_name: data.customerName,
      phone: `+${data.phone}`,
      visit_format: data.format,
      preferred_date: data.preferredDate ?? null,
      selected_skus: skus,
      prescription_included: data.prescriptionIncluded,
      comment: data.comment ?? null,
      status: "new",
    }),
    cache: "no-store",
  });

  if (!response.ok) {
    return {
      ok: false as const,
      error: "Не удалось отправить заявку. Попробуйте повторить через минуту.",
    };
  }

  revalidateTag(CACHE_TAGS.catalog);
  return {
    ok: true as const,
    message:
      data.format === "boutique"
        ? "Запись в бутик на Малой Бронной подтверждена. Администратор свяжется с вами в течение 15 минут."
        : "Заявка на выездную примерку принята. Курьер-стилист уточнит удобный интервал доставки.",
  };
}
