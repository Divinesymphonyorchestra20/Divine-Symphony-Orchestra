import { NextRequest, NextResponse } from "next/server";
import { clearAdminCookies, revokeAdminSession } from "../../../../lib/admin-auth";

export const runtime = "nodejs";
export const dynamic = "force-dynamic";

export async function POST(request: NextRequest) {
  try {
    await revokeAdminSession(request);
  } catch (error) {
    console.error("Administrator session revocation failed", { code: (error as { code?: string }).code ?? "unknown" });
  }
  const response = NextResponse.json({ ok: true }, { headers: { "Cache-Control": "no-store", "Clear-Site-Data": "\"cache\"" } });
  clearAdminCookies(response);
  return response;
}
