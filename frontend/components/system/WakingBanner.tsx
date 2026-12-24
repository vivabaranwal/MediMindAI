"use client";

import { useWakeStore } from "@/store/wakeStore";

/** Full-width notice while the free-tier clinic server wakes up (polled every 5 s for up to 90 s). */
export function WakingBanner() {
  const state = useWakeStore((s) => s.state);
  if (state !== "waking" && state !== "gave_up") return null;

  return (
    <div role="status" aria-live="polite" className="w-full bg-clinical-amber-light text-clinical-amber border-b border-clinical-amber px-4 py-3 text-sm font-semibold text-center print:hidden">
      {state === "waking"
        ? "Waking up the clinic server, this can take up to a minute on the free tier…"
        : "The clinic server is taking longer than usual to wake up. You can keep going; actions may need a retry."}
    </div>
  );
}
