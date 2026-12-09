import type { NextRequest } from "next/server";
import { proxyToBackend } from "../../../../lib/backend-api";

export const runtime = "nodejs";
export const dynamic = "force-dynamic";

// Image uploads: Laravel checks the file contents and stores it privately.
export async function POST(request: NextRequest) {
  return proxyToBackend(request);
}

