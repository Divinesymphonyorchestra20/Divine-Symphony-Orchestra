import type { NextRequest } from "next/server";
import { proxyToBackend } from "../../../../lib/backend-api";

export const runtime = "nodejs";
export const dynamic = "force-dynamic";

// Sign-in is handled by Laravel (rate limits, lockout, session cookie).
export async function POST(request: NextRequest) {
  return proxyToBackend(request);
}

