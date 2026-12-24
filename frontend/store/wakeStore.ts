import { create } from "zustand";
import { createWakeMonitor, pingHealth, type WakeState } from "@/lib/wake";

interface WakeStore {
  state: WakeState;
  /** The proxy said the server is asleep/starting: show the banner and poll until it answers. */
  serverUnreachable: () => void;
  /** Fire-and-forget health ping on the landing and login pages, so Render (and the AI engine) start waking early. */
  warmUp: () => void;
}

export const useWakeStore = create<WakeStore>((set, get) => {
  const monitor = createWakeMonitor({
    ping: () => pingHealth(),
    onChange: (state) => set({ state }),
  });

  return {
    state: "idle",
    serverUnreachable: () => {
      void monitor.start();
    },
    warmUp: () => {
      if (typeof window === "undefined" || monitor.active || get().state === "awake") return;
      pingHealth()
        .then((ok) => (ok ? set({ state: "awake" }) : get().serverUnreachable()))
        .catch(() => get().serverUnreachable());
    },
  };
});
