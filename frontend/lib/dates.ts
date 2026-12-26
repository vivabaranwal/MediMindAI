const pad = (n: number) => String(n).padStart(2, "0");

/** YYYY-MM-DD in the browser's local time. `toISOString()` gives the UTC date, which is the wrong day near midnight. */
export const toLocalIsoDate = (d: Date = new Date()): string =>
  `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;

export const CLINIC_TIME_ZONE = "Asia/Kolkata";

/**
 * A server timestamp shown in clinic time (IST), e.g. "26 Dec 2026, 14:05:09 IST". A bare
 * "YYYY-MM-DD HH:MM:SS" without a zone is treated as UTC, which is how the server stores it.
 */
export const formatClinicDateTime = (value: string | null | undefined): string => {
  if (!value) return "—";
  const iso = /(?:[zZ]|[+-]\d{2}:?\d{2})$/.test(value) ? value : `${value.replace(" ", "T")}Z`;
  const d = new Date(iso);
  if (Number.isNaN(d.getTime())) return value;
  const text = new Intl.DateTimeFormat("en-IN", {
    timeZone: CLINIC_TIME_ZONE,
    day: "2-digit",
    month: "short",
    year: "numeric",
    hour: "2-digit",
    minute: "2-digit",
    second: "2-digit",
    hour12: false,
  }).format(d);
  return `${text} IST`;
};
