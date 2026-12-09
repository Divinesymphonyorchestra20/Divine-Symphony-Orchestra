import type { NextRequest } from "next/server";
import { proxyToBackend } from "../../../../lib/backend-api";

export const runtime = "nodejs";
export const dynamic = "force-dynamic";

// Sign-out revokes the session in Laravel and clears the cookie.
export async function POST(request: NextRequest) {
  return proxyToBackend(request);
}

