"use client";

import { useState } from "react";
import { useRouter } from "next/navigation";
import { DEMO_ROLES, type DemoRole } from "@/lib/demo";
import { useAuthStore } from "@/store/authStore";

interface DemoButtonsProps {
  /** Injected in tests; defaults to the auth store's demo sign-in. */
  login?: (role: DemoRole) => Promise<unknown>;
  navigate?: (href: string) => void;
}

/** One-click "Try as …" buttons. Nothing to type and no password anywhere. */
export function DemoButtons({ login, navigate }: DemoButtonsProps) {
  const router = useRouter();
  const storeLogin = useAuthStore((s) => s.demoLogin);
  const [busy, setBusy] = useState<DemoRole | null>(null);
  const [error, setError] = useState("");

  const go = async (role: DemoRole, home: string) => {
    setBusy(role);
    setError("");
    try {
      await (login ?? storeLogin)(role);
      (navigate ?? router.push)(home);
    } catch (err) {
      setError(err instanceof Error ? err.message : "Demo sign-in failed.");
      setBusy(null);
    }
  };

  return (
    <div className="space-y-3">
      <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
        {DEMO_ROLES.map((r) => (
          <div key={r.role} className="bg-white border border-gray-300 rounded-[4px] p-5 flex flex-col justify-between gap-4">
            <div>
              <h3 className="font-bold text-gray-650 uppercase tracking-wider text-sm">{r.label}</h3>
              <p className="text-xs text-gray-400 font-semibold mt-1">{r.person}</p>
              <p className="text-sm text-gray-500 mt-3 leading-relaxed">{r.does}</p>
            </div>
            <button
              type="button"
              data-role={r.role}
              onClick={() => go(r.role, r.home)}
              disabled={busy !== null}
              className="w-full bg-clinical-blue text-white font-semibold rounded px-4 py-3 hover:bg-clinical-blue-dark disabled:bg-gray-300 disabled:text-gray-500"
            >
              {busy === r.role ? "Signing in…" : `Try as ${r.label}`}
            </button>
          </div>
        ))}
      </div>
      {error && (
        <p role="alert" className="text-sm text-clinical-red font-semibold">
          {error}
        </p>
      )}
    </div>
  );
}
