import type { NextRequest } from "next/server";
import { proxyToBackend } from "../../../../lib/backend-api";

export const runtime = "nodejs";
export const dynamic = "force-dynamic";

// Media files: Laravel serves published files to everyone and drafts only to administrators.
export async function GET(request: NextRequest) {
  return proxyToBackend(request);
}

