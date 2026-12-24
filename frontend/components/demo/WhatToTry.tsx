"use client";

import { useEffect, useState } from "react";
import { DEMO_HINTS, DEMO_MODE, type DemoRole } from "@/lib/demo";

const storageKey = (role: DemoRole) => `medimind-demo-hint-dismissed:${role}`;

/** Dismissible "What to try here" panel with the next workflow step for this portal (demo mode only). */
export function WhatToTry({ role }: { role: DemoRole }) {
  const [hidden, setHidden] = useState(true);

  useEffect(() => {
    setHidden(window.localStorage.getItem(storageKey(role)) === "1");
  }, [role]);

  if (!DEMO_MODE || hidden) return null;
  const hint = DEMO_HINTS[role];

  return (
    <aside className="mb-6 border border-clinical-blue bg-clinical-blue-light rounded-[4px] p-4 text-left print:hidden" aria-label="What to try here">
      <div className="flex justify-between items-start gap-4">
        <h2 className="text-xs font-bold uppercase tracking-wider text-clinical-blue">{hint.title}</h2>
        <button
          type="button"
          onClick={() => {
            window.localStorage.setItem(storageKey(role), "1");
            setHidden(true);
          }}
          className="text-xs font-semibold text-clinical-blue hover:underline"
        >
          Dismiss
        </button>
      </div>
      <ol className="list-decimal pl-5 mt-2 space-y-1 text-sm text-gray-600">
        {hint.steps.map((s) => (
          <li key={s}>{s}</li>
        ))}
      </ol>
    </aside>
  );
}
