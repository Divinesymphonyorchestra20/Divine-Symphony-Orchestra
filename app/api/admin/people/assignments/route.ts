import type { NextRequest } from "next/server";
import { proxyToBackend } from "../../../../../lib/backend-api";

export const runtime = "nodejs";
export const dynamic = "force-dynamic";

// Musician instrument assignments, handled by Laravel.
export async function POST(request: NextRequest) {
  return proxyToBackend(request);
}

export async function DELETE(request: NextRequest) {
  return proxyToBackend(request);
}

