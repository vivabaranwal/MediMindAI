import axios from "axios";

/** An error from the API with the stable machine-readable `code` the backend sends. */
export class ApiError extends Error {
  constructor(
    message: string,
    public readonly code?: string,
    public readonly status?: number,
  ) {
    super(message);
    this.name = "ApiError";
  }
}

const FALLBACKS: Record<string, string> = {
  ai_consent_required:
    "This patient has not consented to AI-assisted processing. Record their consent on the patient profile to use AI features.",
  ai_unreachable: "The AI engine is waking up (free tier, up to a minute). Please press Retry shortly.",
  ai_not_configured: "The AI service is not configured on this deployment. Contact an administrator.",
  llm_rate_limited: "The AI is busy on the free tier. Please try again in a minute.",
  rate_limited: "Too many requests. Please wait a minute and try again.",
  payload_too_large: "That is too large to send. Files must be 10 MB or less.",
  otp_unavailable: "Sign-in with a mobile code is not available here. Use email and password.",
  backend_unreachable: "Waking up the clinic server (free tier). This can take up to a minute.",
  upstream_timeout: "The clinic server took too long to answer (it may be waking up). Please try again.",
  demo_not_ready: "The demo data is still being prepared. Please try again in a minute.",
  llm_error: "The AI model could not complete the request. Please try again.",
  llm_output_invalid: "The AI returned an unusable answer. Please try again.",
};

/** Normalise any thrown value into an ApiError with a message safe to show to a clinician. */
export function toApiError(err: unknown, fallback = "Something went wrong."): ApiError {
  if (err instanceof ApiError) return err;

  if (axios.isAxiosError(err)) {
    const body = err.response?.data as { message?: string; code?: string; errors?: Record<string, string[]> } | undefined;
    const code = body?.code;
    const validation = body?.errors ? Object.values(body.errors)[0]?.[0] : undefined;
    const status = err.response?.status;
    const message =
      (code && FALLBACKS[code]) ||
      (status === 429 ? FALLBACKS.rate_limited : undefined) ||
      (status === 413 ? FALLBACKS.payload_too_large : undefined) ||
      validation ||
      body?.message ||
      (err.response ? fallback : "Cannot reach the server. Check your connection.");
    return new ApiError(message, code, err.response?.status);
  }

  return new ApiError(err instanceof Error ? err.message : fallback);
}
