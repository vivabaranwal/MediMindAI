import apiClient, { ensureCsrfCookie } from "@/services/apiClient";
import type { DemoRole } from "@/lib/demo";
import type { User } from "@/store/authStore";

/** One-click demo sign-in (DEMO_MODE only). No password is shown, typed or sent. */
export async function demoLogin(role: DemoRole): Promise<User> {
  await ensureCsrfCookie();
  const { data } = await apiClient.post("/auth/demo-login", { role });
  return data.user as User;
}

export interface AuthOptions {
  otp: boolean;
  password: boolean;
  demo: boolean;
}

/** Which sign-in methods the server offers (OTP is off without a real SMS provider). */
export async function fetchAuthOptions(): Promise<AuthOptions> {
  const { data } = await apiClient.get("/auth/options");
  return { otp: Boolean(data?.otp), password: data?.password !== false, demo: Boolean(data?.demo) };
}
