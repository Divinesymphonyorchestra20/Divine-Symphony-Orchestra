import type { NextRequest } from "next/server";
import { proxyToBackend } from "../../../../lib/backend-api";

export const runtime = "nodejs";
export const dynamic = "force-dynamic";

// Current administrator, from Laravel.
export async function GET(request: NextRequest) {
  return proxyToBackend(request);
}

