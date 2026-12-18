/**
 * SOLIS OPTICS — Next.js 15 App Router + Directus SDK Headless CMS слой каталога
 * Поддерживает тегированное ISR-кэширование, фильтрацию по коллекциям и поиск.
 */

import { createDirectus, readItems, rest, staticToken } from "@directus/sdk";
import type {
  CollectionCard,
  CollectionSlug,
  CustomerReview,
  EyewearProduct,
  LensOption,
} from "./types";

interface SolisDirectusSchema {
  eyewear_products: EyewearProduct[];
  eyewear_collections: CollectionCard[];
  customer_reviews: CustomerReview[];
}

const DIRECTUS_URL = process.env.DIRECTUS_URL ?? "https://cms.solis-optics.ru";
const DIRECTUS_TOKEN = process.env.DIRECTUS_PUBLIC_TOKEN ?? "";

export const CACHE_TAGS = {
  catalog: "solis-catalog",
  collections: "solis-collections",
  reviews: "solis-reviews",
  product: (slug: string) => `solis-product:${slug}`,
} as const;

export const LENS_OPTIONS: readonly LensOption[] = [
  {
    code: "optical-cr39",
    label: "Оптические CR-39 с антибликом",
    shortLabel: "CR-39",
    description: "Базовые тонкие линзы с олеофобным и антибликовым покрытием",
    extraPriceRub: 0,
  },
  {
    code: "blue-block",
    label: "Защита от синего света",
    shortLabel: "Blue Block",
    description: "Снижают нагрузку на глаза при длительной работе за экраном",
    extraPriceRub: 3200,
  },
  {
    code: "polarized-uv400",
    label: "Поляризация UV400",
    shortLabel: "UV400",
    description: "100% защита от ультрафиолета и бликов для города и вождения",
    extraPriceRub: 4500,
  },
  {
    code: "photochromic",
    label: "Фотохромные «Хамелеон»",
    shortLabel: "Хамелеон",
    description: "Прозрачные в помещении и плавно затемняются на солнце",
    extraPriceRub: 8900,
  },
] as const;

function createSolisDirectusClient(tags: string[], revalidate = 300) {
  const client = createDirectus<SolisDirectusSchema>(DIRECTUS_URL).with(
    rest({
      onRequest: (options) => ({
        ...options,
        next: { revalidate, tags },
      }),
    })
  );

  return DIRECTUS_TOKEN ? client.with(staticToken(DIRECTUS_TOKEN)) : client;
}

/**
 * Загружает каталог оправ из Directus с фильтрацией по коллекции и поисковому запросу
 */
export async function getSolisCatalog(params?: {
  collection?: CollectionSlug | "all";
  search?: string;
}): Promise<EyewearProduct[]> {
  const client = createSolisDirectusClient([CACHE_TAGS.catalog], 300);

  const filter: Record<string, unknown> = {
    status: { _eq: "published" },
  };

  if (params?.collection && params.collection !== "all") {
    filter.collection = { _eq: params.collection };
  }

  const query = params?.search?.trim();

  const items = await client.request(
    readItems("eyewear_products", {
      fields: ["*", { variants: ["*"] }] as never,
      filter: filter as never,
      sort: ["sortOrder"] as never,
      ...(query ? { search: query } : {}),
    })
  );

  return (items as unknown as EyewearProduct[]) ?? [];
}

/**
 * Загружает одну модель оправы по slug для страницы товара или конфигуратора
 */
export async function getSolisProductBySlug(
  slug: string
): Promise<EyewearProduct | null> {
  const cleanSlug = slug.trim().toLowerCase();
  if (!cleanSlug) return null;

  const client = createSolisDirectusClient(
    [CACHE_TAGS.catalog, CACHE_TAGS.product(cleanSlug)],
    300
  );

  const items = await client.request(
    readItems("eyewear_products", {
      fields: ["*", { variants: ["*"] }] as never,
      filter: {
        slug: { _eq: cleanSlug },
        status: { _eq: "published" },
      } as never,
      limit: 1,
    })
  );

  const list = items as unknown as EyewearProduct[];
  return list[0] ?? null;
}

/**
 * Загружает 4 основные коллекции главной страницы
 */
export async function getSolisCollections(): Promise<CollectionCard[]> {
  const client = createSolisDirectusClient([CACHE_TAGS.collections], 600);
  const items = await client.request(
    readItems("eyewear_collections", {
      fields: ["*"] as never,
      sort: ["sort_order"] as never,
    })
  );
  return (items as unknown as CollectionCard[]) ?? [];
}

/**
 * Загружает опубликованные отзывы клиентов из Directus
 */
export async function getSolisReviews(limit = 6): Promise<CustomerReview[]> {
  const client = createSolisDirectusClient([CACHE_TAGS.reviews], 600);
  const items = await client.request(
    readItems("customer_reviews", {
      fields: ["*"] as never,
      filter: { status: { _eq: "published" } } as never,
      sort: ["-publishedAt"] as never,
      limit,
    })
  );
  return (items as unknown as CustomerReview[]) ?? [];
}

/**
 * Расчёт итоговой цены конфигурации (оправа + выбранный тип линз)
 */
export function calculateConfiguredPrice(
  basePriceRub: number,
  lensCode: LensOption["code"]
): number {
  const lens = LENS_OPTIONS.find((item) => item.code === lensCode);
  return Math.max(0, basePriceRub + (lens?.extraPriceRub ?? 0));
}
