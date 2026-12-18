/**
 * SOLIS OPTICS — Next.js 15 App Router Webhook Route Handler (/api/revalidate)
 * Проверяет HMAC-SHA256 подпись от Directus Flows и точечно сбрасывает ISR-кэш.
 */

import { createHmac, timingSafeEqual } from "node:crypto";
import { revalidatePath, revalidateTag } from "next/cache";
import { NextRequest, NextResponse } from "next/server";
import { z } from "zod";
import { CACHE_TAGS } from "./cms-catalog";

export const runtime = "nodejs";

const webhookPayloadSchema = z.object({
  event: z.string().min(1),
  collection: z.enum([
    "eyewear_products",
    "eyewear_variants",
    "eyewear_collections",
    "customer_reviews",
  ]),
  keys: z.array(z.union([z.string(), z.number()])).default([]),
  slug: z.string().optional(),
});

function verifyHmacSignature(
  rawBody: string,
  signatureHeader: string | null,
  secret: string
): boolean {
  if (!signatureHeader || !secret) return false;

  const providedHex = signatureHeader.replace(/^sha256=/i, "").trim();
  const expectedHex = createHmac("sha256", secret)
    .update(rawBody, "utf8")
    .digest("hex");

  const providedBuf = Buffer.from(providedHex, "utf8");
  const expectedBuf = Buffer.from(expectedHex, "utf8");

  if (providedBuf.length !== expectedBuf.length) {
    return false;
  }

  return timingSafeEqual(providedBuf, expectedBuf);
}

export async function POST(request: NextRequest) {
  const secret = process.env.CMS_REVALIDATE_SECRET ?? "";
  if (!secret) {
    return NextResponse.json(
      { ok: false, error: "Webhook secret is not configured" },
      { status: 500 }
    );
  }

  const rawBody = await request.text();
  const signature = request.headers.get("x-solis-signature");

  if (!verifyHmacSignature(rawBody, signature, secret)) {
    return NextResponse.json(
      { ok: false, error: "Invalid HMAC signature" },
      { status: 401 }
    );
  }

  let jsonBody: unknown;
  try {
    jsonBody = JSON.parse(rawBody);
  } catch {
    return NextResponse.json(
      { ok: false, error: "Malformed JSON body" },
      { status: 400 }
    );
  }

  const parsed = webhookPayloadSchema.safeParse(jsonBody);
  if (!parsed.success) {
    return NextResponse.json(
      {
        ok: false,
        error: "Invalid webhook payload",
        issues: parsed.error.issues,
      },
      { status: 422 }
    );
  }

  const { collection, slug } = parsed.data;
  const revalidatedTags: string[] = [];

  if (collection === "eyewear_products" || collection === "eyewear_variants") {
    revalidateTag(CACHE_TAGS.catalog);
    revalidatedTags.push(CACHE_TAGS.catalog);
    if (slug) {
      const productTag = CACHE_TAGS.product(slug);
      revalidateTag(productTag);
      revalidatedTags.push(productTag);
    }
  } else if (collection === "eyewear_collections") {
    revalidateTag(CACHE_TAGS.collections);
    revalidateTag(CACHE_TAGS.catalog);
    revalidatedTags.push(CACHE_TAGS.collections, CACHE_TAGS.catalog);
  } else if (collection === "customer_reviews") {
    revalidateTag(CACHE_TAGS.reviews);
    revalidatedTags.push(CACHE_TAGS.reviews);
  }

  revalidatePath("/");

  return NextResponse.json({
    ok: true,
    collection,
    revalidatedTags,
    revalidatedAt: new Date().toISOString(),
  });
}
