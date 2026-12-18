/**
 * SOLIS OPTICS — Next.js 15 App Router + Directus Headless CMS (ISR, Type-Safe Catalog, Server Action Cart)
 */

import { revalidateTag } from "next/cache";

export interface EyewearVariant {
  id: string;
  frameColor: string;
  swatchHex: string;
  lensType: "Optical CR-39" | "Polarized UV400" | "Photochromic";
  sku: string;
  stock: number;
  priceRub: number;
}

export interface EyewearProduct {
  id: string;
  slug: string;
  name: string;
  collection: "Atelier 26" | "Architectural" | "Sun Edition";
  material: string;
  bridgeMm: number;
  templeMm: number;
  heroImage: string;
  variants: EyewearVariant[];
}

const CMS_URL = process.env.DIRECTUS_URL ?? "https://cms.solis-optics.ru";
const CMS_TOKEN = process.env.DIRECTUS_PUBLIC_TOKEN ?? "";

/**
 * Загрузка каталога из Headless CMS Directus с тегированным ISR-кэшем Next.js 15
 */
export async function getSolisCatalog(collection?: string): Promise<EyewearProduct[]> {
  const filterQuery = collection && collection !== "all"
    ? `&filter[collection][_eq]=${encodeURIComponent(collection)}`
    : "";

  const res = await fetch(
    `${CMS_URL}/items/eyewear_products?fields=*,variants.*&sort=sort_order${filterQuery}`,
    {
      headers: CMS_TOKEN ? { Authorization: `Bearer ${CMS_TOKEN}` } : {},
      next: { revalidate: 300, tags: ["solis-catalog"] },
    }
  );

  if (!res.ok) {
    throw new Error(`Directus CMS error: HTTP ${res.status}`);
  }

  const json = (await res.json()) as { data: EyewearProduct[] };
  return json.data ?? [];
}

/**
 * Webhook-эндпоинт мгновенной инвалидации ISR-кэша при публикации новой коллекции в CMS
 */
export async function handleCmsRevalidateWebhook(secretHeader: string | null): Promise<{ revalidated: boolean }> {
  if (!secretHeader || secretHeader !== process.env.CMS_REVALIDATE_SECRET) {
    throw new Error("Unauthorized webhook signature");
  }
  revalidateTag("solis-catalog");
  return { revalidated: true };
}

/**
 * Server Action: бронирование примерки в бутике или оформление онлайн-заказа
 */
export async function submitBoutiqueFitting(formData: {
  customerName: string;
  phone: string;
  sku: string;
  prescriptionIncluded: boolean;
}) {
  "use server";

  const cleanPhone = formData.phone.replace(/\D/g, "");
  if (cleanPhone.length < 10 || cleanPhone.length > 15) {
    return { ok: false, error: "Укажите корректный номер телефона." };
  }

  const res = await fetch(`${CMS_URL}/items/fitting_requests`, {
    method: "POST",
    headers: {
      "Content-Type": "application/json",
      ...(CMS_TOKEN ? { Authorization: `Bearer ${CMS_TOKEN}` } : {}),
    },
    body: JSON.stringify({
      customer_name: formData.customerName.trim().slice(0, 80),
      phone: `+${cleanPhone}`,
      sku: formData.sku,
      prescription_included: formData.prescriptionIncluded,
      status: "new",
    }),
  });

  return { ok: res.ok };
}
