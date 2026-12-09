import type { NextRequest } from "next/server";
import { proxyToBackend } from "../../../lib/backend-api";

export const runtime = "nodejs";
export const dynamic = "force-dynamic";

// Public expression-of-interest form: Laravel validates, rate-limits and stores it.
export async function POST(request: NextRequest) {
  return proxyToBackend(request);
}

