/**
 * Free-tier cold starts. The API (and the AI engine) sleep after 15 idle minutes and take up to a minute
 * to wake. When the proxy reports the server unreachable, the app shows a banner and polls the health
 * route every 5 s for up to 90 s, then carries on either way.
 */

export const WAKE_POLL_MS = 5_000;
export const WAKE_MAX_MS = 90_000;

/** Does this failed response mean "the clinic server is asleep / starting", rather than an app error? */
export function isServerWaking(status: number | undefined, body: unknown): boolean {
  const code = typeof body === "object" && body !== null ? (body as { code?: unknown }).code : undefined;
  if (code === "backend_unreachable" || code === "upstream_timeout") return true;
  if (status === 502 || status === 504) return true;
  // A 503 without our JSON error code comes from the platform (instance starting), not from Laravel.
  return status === 503 && typeof code !== "string";
}

export type WakeState = "idle" | "waking" | "awake" | "gave_up";

export interface WakeMonitorDeps {
  /** Resolves true when the health route answers and the database is up. */
  ping: () => Promise<boolean>;
  onChange: (state: WakeState) => void;
  now?: () => number;
  sleep?: (ms: number) => Promise<void>;
  pollMs?: number;
  maxMs?: number;
}

/** Polls `ping` until it succeeds or `maxMs` passes. Concurrent calls share one run. */
export function createWakeMonitor(deps: WakeMonitorDeps) {
  const now = deps.now ?? (() => Date.now());
  const sleep = deps.sleep ?? ((ms: number) => new Promise<void>((r) => setTimeout(r, ms)));
  const pollMs = deps.pollMs ?? WAKE_POLL_MS;
  const maxMs = deps.maxMs ?? WAKE_MAX_MS;
  let running: Promise<WakeState> | null = null;

  const run = async (): Promise<WakeState> => {
    deps.onChange("waking");
    const started = now();
    for (;;) {
      let ok = false;
      try {
        ok = await deps.ping();
      } catch {
        ok = false;
      }
      if (ok) {
        deps.onChange("awake");
        return "awake";
      }
      if (now() - started + pollMs > maxMs) {
        deps.onChange("gave_up");
        return "gave_up";
      }
      await sleep(pollMs);
    }
  };

  return {
    start(): Promise<WakeState> {
      running ??= run().finally(() => {
        running = null;
      });
      return running;
    },
    get active() {
      return running !== null;
    },
  };
}

/** Health probe through the web app's own origin (proxied to Laravel's /api/health). */
export async function pingHealth(fetchImpl: typeof fetch = fetch): Promise<boolean> {
  const res = await fetchImpl("/api/health", { cache: "no-store", headers: { Accept: "application/json" } });
  if (!res.ok) return false;
  const body = (await res.json().catch(() => null)) as { database?: string } | null;
  return body?.database === "ok";
}
