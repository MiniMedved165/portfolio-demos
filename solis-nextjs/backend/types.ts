/**
 * SOLIS OPTICS — Типы предметной области для Next.js 15 App Router + Directus Headless CMS
 */

export type CollectionSlug = "metal" | "sun" | "acetate" | "blue-light";

export type LensTypeCode =
  | "optical-cr39"
  | "blue-block"
  | "polarized-uv400"
  | "photochromic";

export interface LensOption {
  code: LensTypeCode;
  label: string;
  shortLabel: string;
  description: string;
  extraPriceRub: number;
}

export interface EyewearVariant {
  id: string;
  sku: string;
  frameColor: string;
  swatchHex: string;
  stock: number;
  priceRub: number;
  imageUrl: string | null;
}

export interface EyewearProduct {
  id: string;
  slug: string;
  name: string;
  subtitle: string;
  collection: CollectionSlug;
  collectionTitle: string;
  material: string;
  weightGrams: number;
  lensWidthMm: number;
  bridgeMm: number;
  templeMm: number;
  heroImage: string;
  badge: string | null;
  sortOrder: number;
  variants: EyewearVariant[];
}

export interface CollectionCard {
  slug: CollectionSlug;
  title: string;
  tagline: string;
  coverImage: string;
  itemsCount: number;
}

export interface CustomerReview {
  id: string;
  authorName: string;
  city: string;
  rating: 1 | 2 | 3 | 4 | 5;
  quote: string;
  avatarInitials: string;
  purchasedModel: string;
  publishedAt: string;
}

export interface CartItem {
  id: string;
  productSlug: string;
  productName: string;
  sku: string;
  frameColor: string;
  lensCode: LensTypeCode;
  lensLabel: string;
  prescriptionIncluded: boolean;
  unitPriceRub: number;
  quantity: number;
}

export interface CartState {
  items: CartItem[];
  totalQuantity: number;
  subtotalRub: number;
  deliveryRub: number;
  totalRub: number;
}

export interface FittingRequestInput {
  customerName: string;
  phone: string;
  format: "boutique" | "home-delivery";
  preferredDate?: string;
  selectedSkus?: string[];
  prescriptionIncluded?: boolean;
  comment?: string;
}

export interface DirectusWebhookPayload {
  event: string;
  collection: string;
  keys: Array<string | number>;
  timestamp?: string;
}
