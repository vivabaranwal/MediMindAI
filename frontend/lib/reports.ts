/** Readable reasons for a report that could not be analysed (reports.analysis_error codes). */
export const REPORT_ERROR_TEXT: Record<string, string> = {
  ai_consent_required: "Not analysed: the patient has not consented to AI-assisted processing.",
  ocr_failed: "No readable text was found. The scan may be too blurred, dark or small. Upload a clearer copy.",
  file_rejected: "The file could not be read (it may be damaged, encrypted or have too many pages).",
  file_too_large: "The file is too large to analyse.",
  unsupported_file_type: "Unsupported file type. Upload a PDF, JPG, PNG or WEBP.",
  ai_unavailable: "The AI engine was unavailable (it may have been asleep or busy on the free tier). Use Retry.",
  ai_not_configured: "The AI engine is not configured on this deployment yet. Use Retry once it is.",
  llm_rate_limited: "The AI was busy on the free tier. Use Retry in a minute.",
  file_missing: "The stored file could not be found.",
};

export const LOW_CONFIDENCE_TEXT = "Scan is hard to read, check values against the original.";

export const reportErrorText = (code: string | null | undefined): string =>
  (code && REPORT_ERROR_TEXT[code]) || "This report could not be analysed. Use Retry.";

export const isReportBusy = (status: string): boolean => status === "pending_analysis" || status === "analyzing";
