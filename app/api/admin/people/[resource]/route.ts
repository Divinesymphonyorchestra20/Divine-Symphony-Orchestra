import type { NextRequest } from "next/server";
import { proxyToBackend } from "../../../../../lib/backend-api";

export const runtime = "nodejs";
export const dynamic = "force-dynamic";

// People records, handled by Laravel.
export async function GET(request: NextRequest) {
  return proxyToBackend(request);
}

export async function POST(request: NextRequest) {
  return proxyToBackend(request);
}

export async function PATCH(request: NextRequest) {
  return proxyToBackend(request);
}

