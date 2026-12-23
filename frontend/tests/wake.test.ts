import { describe, expect, it, vi } from "vitest";
import { createWakeMonitor, isServerWaking, pingHealth, WAKE_MAX_MS, WAKE_POLL_MS, type WakeState } from "@/lib/wake";

/** A fake clock: sleep() advances time instantly. */
function clock() {
  let t = 0;
  return { now: () => t, sleep: async (ms: number) => void (t += ms) };
}

describe("isServerWaking", () => {
  it("treats the proxy's unreachable/timeout codes and platform 502/503/504 as a sleeping server", () => {
    expect(isServerWaking(503, { code: "backend_unreachable" })).toBe(true);
    expect(isServerWaking(504, { code: "upstream_timeout" })).toBe(true);
    expect(isServerWaking(502, "<html>Bad gateway</html>")).toBe(true);
    expect(isServerWaking(503, "<html>Service starting</html>")).toBe(true);
  });

  it("does not treat Laravel's own errors as a sleeping server", () => {
    expect(isServerWaking(503, { code: "ai_unreachable" })).toBe(false); // the AI engine, shown inline instead
    expect(isServerWaking(503, { code: "llm_rate_limited" })).toBe(false);
    expect(isServerWaking(422, { message: "invalid" })).toBe(false);
    expect(isServerWaking(401, {})).toBe(false);
  });
});

describe("createWakeMonitor", () => {
  it("shows the banner, polls every 5 s and hides it once the server answers", async () => {
    const c = clock();
    const states: WakeState[] = [];
    const ping = vi.fn().mockResolvedValueOnce(false).mockResolvedValueOnce(false).mockResolvedValueOnce(true);

    const result = await createWakeMonitor({ ping, onChange: (s) => states.push(s), ...c }).start();

    expect(result).toBe("awake");
    expect(states).toEqual(["waking", "awake"]);
    expect(ping).toHaveBeenCalledTimes(3);
    expect(c.now()).toBe(2 * WAKE_POLL_MS);
  });

  it("gives up after 90 s and lets the user carry on", async () => {
    const c = clock();
    const states: WakeState[] = [];
    const ping = vi.fn().mockResolvedValue(false);

    const result = await createWakeMonitor({ ping, onChange: (s) => states.push(s), ...c }).start();

    expect(result).toBe("gave_up");
    expect(states.at(-1)).toBe("gave_up");
    expect(c.now()).toBeLessThanOrEqual(WAKE_MAX_MS);
    expect(ping.mock.calls.length).toBe(WAKE_MAX_MS / WAKE_POLL_MS + 1); // t = 0, 5, ..., 90 s
  });

  it("treats a throwing ping as not awake yet", async () => {
    const c = clock();
    const ping = vi.fn().mockRejectedValueOnce(new Error("network")).mockResolvedValueOnce(true);
    expect(await createWakeMonitor({ ping, onChange: () => undefined, ...c }).start()).toBe("awake");
  });

  it("shares one polling loop between concurrent failures", async () => {
    const c = clock();
    const ping = vi.fn().mockResolvedValueOnce(false).mockResolvedValueOnce(true);
    const monitor = createWakeMonitor({ ping, onChange: () => undefined, ...c });
    const [a, b] = await Promise.all([monitor.start(), monitor.start()]);
    expect([a, b]).toEqual(["awake", "awake"]);
    expect(ping).toHaveBeenCalledTimes(2);
  });
});

describe("pingHealth", () => {
  it("is healthy only when the API answers and its database is up", async () => {
    const ok = vi.fn().mockResolvedValue(new Response(JSON.stringify({ status: "degraded", database: "ok", engine: "waking" })));
    expect(await pingHealth(ok as unknown as typeof fetch)).toBe(true);
    expect(ok).toHaveBeenCalledWith("/api/health", expect.objectContaining({ cache: "no-store" }));

    const dbDown = vi.fn().mockResolvedValue(new Response(JSON.stringify({ status: "down", database: "error" })));
    expect(await pingHealth(dbDown as unknown as typeof fetch)).toBe(false);

    const asleep = vi.fn().mockResolvedValue(new Response("{}", { status: 503 }));
    expect(await pingHealth(asleep as unknown as typeof fetch)).toBe(false);
  });
});
