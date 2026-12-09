import type { NextRequest } from "next/server";
import { proxyToBackend } from "../../../../lib/backend-api";

export const runtime = "nodejs";
export const dynamic = "force-dynamic";

// Media library metadata, publishing and archiving, handled by Laravel.
export async function GET(request: NextRequest) {
  return proxyToBackend(request);
}

export async function PUT(request: NextRequest) {
  return proxyToBackend(request);
}

export async function DELETE(request: NextRequest) {
  return proxyToBackend(request);
}

