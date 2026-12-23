"use client";

import { useEffect } from "react";
import { useWakeStore } from "@/store/wakeStore";

/** Pings the health route once on load so a sleeping API and AI engine start waking before the first click. */
export function HealthWarmer() {
  const warmUp = useWakeStore((s) => s.warmUp);
  useEffect(() => {
    warmUp();
  }, [warmUp]);
  return null;
}
