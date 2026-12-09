import { NextRequest, NextResponse } from "next/server";
import { adminGet, BackendUnavailableError, proxyToBackend } from "../../../../lib/backend-api";
import { normalizeInstitutionalStore, type InstitutionalStore } from "../../../../lib/institutional-cms";

export const runtime = "nodejs";
export const dynamic = "force-dynamic";

/** Laravel checks the session and permissions; missing content is filled with the built-in defaults. */
export async function GET(request: NextRequest) {
  try {
    const result = await adminGet<InstitutionalStore>(request, "/api/admin/institutional");
    if (result.status !== 200 && result.status !== 404) {
      return NextResponse.json({ error: result.error || "The content could not be loaded." }, { status: result.status, headers: { "Cache-Control": "no-store" } });
    }
    return NextResponse.json(normalizeInstitutionalStore(result.data), { headers: { "Cache-Control": "no-store" } });
  } catch (error) {
    const status = error instanceof BackendUnavailableError ? error.status : 503;
    return NextResponse.json({ error: "The content service is temporarily unavailable." }, { status, headers: { "Cache-Control": "no-store" } });
  }
}

export async function PUT(request: NextRequest) {
  return proxyToBackend(request);
}
