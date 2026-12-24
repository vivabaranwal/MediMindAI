import { DEMO_BANNER_TEXT, DEMO_MODE } from "@/lib/demo";

/** Shown on every page in demo mode. */
export function DemoBanner({ enabled = DEMO_MODE }: { enabled?: boolean }) {
  if (!enabled) return null;
  return (
    <div className="w-full bg-gray-600 text-white px-4 py-2 text-xs font-semibold text-center tracking-wide print:hidden" role="note">
      {DEMO_BANNER_TEXT}
    </div>
  );
}
