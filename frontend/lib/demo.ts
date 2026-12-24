/** Public demo mode (NEXT_PUBLIC_DEMO_MODE=true): one-click role sign-in and synthetic data. */
export const DEMO_MODE = process.env.NEXT_PUBLIC_DEMO_MODE === "true";

export type DemoRole = "reception" | "junior" | "senior" | "admin";

export interface DemoRoleCard {
  role: DemoRole;
  label: string;
  person: string;
  home: string;
  does: string;
}

export const DEMO_ROLES: DemoRoleCard[] = [
  { role: "reception", label: "Reception", person: "Asha Menon", home: "/reception", does: "Registers patients, checks them in and uploads reports." },
  { role: "junior", label: "Junior doctor", person: "Dr. Kabir Rao", home: "/junior-doctor/dashboard", does: "Takes the history with AI-suggested questions and hands the case on." },
  { role: "senior", label: "Senior doctor", person: "Dr. Meera Iyer", home: "/senior-doctor/dashboard", does: "Reviews the AI brief and reports, writes the SOAP note and prescribes." },
  { role: "admin", label: "Admin", person: "Clinic Admin", home: "/admin", does: "Sees staff, analytics and the audit trail." },
];

export const DEMO_STEPS = [
  { title: "Reception", text: "Check in a waiting patient (or register a new one) and send them to the junior doctor." },
  { title: "Junior doctor", text: "Get AI intake questions, record the answers and generate a case summary. Red flags raise the risk in code." },
  { title: "Senior doctor", text: "Generate the brief, ask about the CBC report with citations, draft and sign the SOAP note, and see the penicillin allergy block." },
  { title: "Admin", text: "Open the audit trail to see who viewed and changed which record." },
];

export const DEMO_BANNER_TEXT = "Demo with fictional patients. Do not enter real patient information. Data resets every day.";

/** "What to try here" hints, one per portal. */
export const DEMO_HINTS: Record<DemoRole, { title: string; steps: string[] }> = {
  reception: {
    title: "What to try here",
    steps: [
      "Arjun Mehta and Sneha Pillai are waiting: press Send to doctor on one of them to check them in for the junior doctor.",
      "Or register a new (fictional) patient with an allergy and AI consent, and book an appointment.",
      "Open a patient to upload a report (PDF, JPG, PNG or WEBP) and watch it being analysed.",
      "Next: Try as Junior doctor from the start page.",
    ],
  },
  junior: {
    title: "What to try here",
    steps: [
      "Open Imran Sheikh and generate AI intake questions, then answer them and create the summary.",
      "Answer yes to a red-flag question (for example breathing difficulty): the risk is raised in code, whatever the AI says.",
      "Meenakshi Rao has not consented to AI: see that the AI features stay locked.",
      "Hand the case to Dr. Meera Iyer. Next: Try as Senior doctor.",
    ],
  },
  senior: {
    title: "What to try here",
    steps: [
      "Open Rohan Kulkarni: generate the AI brief, then ask the chat about the CBC report and check its citations.",
      "Open the photographed lab report: see the extracted text, its OCR confidence and the abnormal value flagged.",
      "Generate a SOAP draft, edit it and sign it.",
      "Prescribe Amoxicillin: the penicillin allergy blocks approval unless you explicitly override it.",
    ],
  },
  admin: {
    title: "What to try here",
    steps: [
      "Open the audit trail: every view and change of a patient record is listed with who did it.",
      "Check the analytics and the staff list. Data resets every day at 03:00 IST.",
    ],
  },
};
