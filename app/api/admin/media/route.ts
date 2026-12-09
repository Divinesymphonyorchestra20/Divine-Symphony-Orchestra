import { NextRequest, NextResponse } from "next/server";
import { put } from "@vercel/blob";
import { randomUUID } from "node:crypto";
import { requireAdmin } from "../../../../lib/admin-auth";
import { isDatabaseContentStoreEnabled } from "../../../../lib/content-store";
import { queryDatabase } from "../../../../db/client";
import { upsertBlobMediaAsset } from "../../../../lib/blob-media-library";
import { detectImageType } from "../../../../lib/image-signature";
import { consumeRateLimit, rateLimits, tooManyRequestsHeaders } from "../../../../lib/rate-limit";
import { jsonError } from "../../../../lib/request";

export const runtime = "nodejs";
export const dynamic = "force-dynamic";

const MAX_BYTES = 12 * 1024 * 1024;
const EXTENSIONS: Record<string, string> = { "image/jpeg": "jpg", "image/png": "png", "image/webp": "webp", "image/gif": "gif" };

export async function POST(request: NextRequest) {
  const auth = await requireAdmin(request, "media.upload", "Your administrator account cannot upload media.");
  if ("response" in auth) return auth.response;
  if (!process.env.BLOB_READ_WRITE_TOKEN) return jsonError("DSO private media storage is not connected.", 503);

  // Refuse oversized bodies before buffering them (multipart overhead allowance: 64 KB).
  const declared = Number(request.headers.get("content-length") || 0);
  if (!declared || declared > MAX_BYTES + 64 * 1024) return jsonError("Each image must be 12 MB or smaller.", 413);

  const limit = await consumeRateLimit(rateLimits.mediaUploadPerAdmin, auth.identity.email).catch(() => null);
  if (limit && !limit.allowed) return jsonError("Too many uploads in the last hour. Try again later.", 429, tooManyRequestsHeaders(limit));

  let form: FormData;
  try {
    form = await request.formData();
  } catch {
    return jsonError("The upload could not be read.", 400);
  }
  const file = form.get("file");
  if (!(file instanceof File)) return jsonError("Choose an image file to upload.", 400);
  if (file.size > MAX_BYTES) return jsonError("Each image must be 12 MB or smaller.", 413);

  // Trust the bytes, not the browser-supplied type or extension.
  const bytes = new Uint8Array(await file.arrayBuffer());
  const contentType = detectImageType(bytes);
  if (!contentType) return jsonError("Use a JPG, PNG, WebP or GIF image.", 415);

  const baseName = file.name.replace(/\.[^.]*$/, "").replace(/[^a-zA-Z0-9_-]/g, "-").slice(-80) || "dso-image";
  const cleanName = `${baseName}.${EXTENSIONS[contentType]}`;
  const originalFilename = file.name.slice(0, 255);
  const altText = String(form.get("altText") || "").slice(0, 1000);
  const caption = String(form.get("caption") || "").slice(0, 1000);
  const credit = String(form.get("credit") || "").slice(0, 500);

  try {
    const blob = await put(`media/${Date.now()}-${cleanName}`, Buffer.from(bytes), {
      access: "private",
      addRandomSuffix: true,
      contentType,
      cacheControlMaxAge: 31536000,
    });
    let id: string = randomUUID();
    if (isDatabaseContentStoreEnabled()) {
      const asset = await queryDatabase<{ id: string }>(
        `INSERT INTO public.media_assets
          (blob_path, original_filename, content_type, byte_size, alt_text, caption, credit, status, uploaded_by)
         VALUES ($1, $2, $3, $4, $5, $6, $7, 'draft', $8)
         ON CONFLICT (blob_path) DO UPDATE
         SET original_filename = EXCLUDED.original_filename,
             content_type = EXCLUDED.content_type,
             byte_size = EXCLUDED.byte_size,
             updated_at = now()
         RETURNING id::text`,
        [blob.pathname, originalFilename, contentType, bytes.byteLength, altText, caption, credit, auth.actorId],
      );
      id = asset.rows[0].id;
      await queryDatabase(
        "INSERT INTO public.audit_events (actor_user_id, action, resource_type, resource_id, metadata) VALUES ($1, 'media.uploaded', 'media_asset', $2, $3::jsonb)",
        [auth.actorId, id, JSON.stringify({ contentType, byteSize: bytes.byteLength })],
      );
    } else {
      await upsertBlobMediaAsset({
        id, blob_path: blob.pathname, original_filename: originalFilename, content_type: contentType, byte_size: bytes.byteLength,
        alt_text: altText, caption, credit,
        permission_status: "not_recorded", permission_notes: "", status: "draft",
        created_at: new Date().toISOString(), usages: [],
      });
    }
    return NextResponse.json({ id, pathname: blob.pathname, filename: originalFilename, contentType, size: bytes.byteLength });
  } catch (error) {
    console.error("Media upload failed", { name: (error as Error)?.name ?? "Error" });
    return jsonError("The image could not be stored. Please try again.", 500);
  }
}
