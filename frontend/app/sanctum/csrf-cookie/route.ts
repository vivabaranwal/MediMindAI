import type { NextRequest } from "next/server";
import { forwardToBackend } from "@/lib/server/backendProxy";

export const dynamic = "force-dynamic";
// Node runtime (streams request bodies to Laravel) and up to 60 s per request (Vercel Hobby's limit).
export const runtime = "nodejs";
export const maxDuration = 60;

export const GET = (req: NextRequest) => forwardToBackend(req, "/sanctum/csrf-cookie");
