import { afterEach, describe, expect, it, vi } from "vitest";
import { createElement } from "react";
import { renderToStaticMarkup } from "react-dom/server";

vi.mock("next/navigation", () => ({ useRouter: () => ({ push: vi.fn() }) }));

const post = vi.fn();
const get = vi.fn();
vi.mock("@/services/apiClient", () => ({
  default: { post: (...a: unknown[]) => post(...a), get: (...a: unknown[]) => get(...a) },
  ensureCsrfCookie: vi.fn().mockResolvedValue(undefined),
}));

import { DemoButtons } from "@/components/demo/DemoButtons";
import { DemoBanner } from "@/components/demo/DemoBanner";
import { DEMO_BANNER_TEXT, DEMO_ROLES } from "@/lib/demo";
import { demoLogin, fetchAuthOptions } from "@/services/demo.service";

afterEach(() => {
  post.mockReset();
  get.mockReset();
});

describe("demo buttons", () => {
  it("offer one Try-as button per role and no password field anywhere", () => {
    const html = renderToStaticMarkup(createElement(DemoButtons));
    for (const label of ["Reception", "Junior doctor", "Senior doctor", "Admin"]) {
      expect(html).toContain(`Try as ${label}`);
    }
    expect(html).not.toMatch(/type="password"|<input/i);
    expect(DEMO_ROLES.map((r) => r.role)).toEqual(["reception", "junior", "senior", "admin"]);
  });

  it("sign in through POST /auth/demo-login with only the role", async () => {
    post.mockResolvedValue({ data: { user: { id: 3, role: "doctor", doctor_level: "senior" } } });
    const user = await demoLogin("senior");
    expect(post).toHaveBeenCalledWith("/auth/demo-login", { role: "senior" });
    expect(user.doctor_level).toBe("senior");
  });

  it("each role lands on its own portal", () => {
    expect(Object.fromEntries(DEMO_ROLES.map((r) => [r.role, r.home]))).toEqual({
      reception: "/reception",
      junior: "/junior-doctor/dashboard",
      senior: "/senior-doctor/dashboard",
      admin: "/admin",
    });
  });
});

describe("demo banner and auth options", () => {
  it("shows the fictional-data warning on every page when demo mode is on", () => {
    expect(renderToStaticMarkup(createElement(DemoBanner, { enabled: true }))).toContain(DEMO_BANNER_TEXT);
    expect(renderToStaticMarkup(createElement(DemoBanner, { enabled: false }))).toBe("");
    expect(DEMO_BANNER_TEXT).toBe("Demo with fictional patients. Do not enter real patient information. Data resets every day.");
  });

  it("reads whether OTP is offered", async () => {
    get.mockResolvedValue({ data: { otp: false, password: true, demo: true } });
    expect(await fetchAuthOptions()).toEqual({ otp: false, password: true, demo: true });
    expect(get).toHaveBeenCalledWith("/auth/options");
  });
});
