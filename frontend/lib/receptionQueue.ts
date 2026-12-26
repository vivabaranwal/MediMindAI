/** One row of the reception queue as the backend returns it (an appointment). */
export interface AppointmentRecord {
  id: number;
  slot_token: number;
  patient_id: number;
  patient?: { patient_code?: string; name?: string; age?: number; gender?: string };
  status: string;
  triage_level?: string;
}

/** One row of the reception queue as the dashboard shows it. */
export interface QueueEntry {
  /** The appointment id: used to check the patient in ("Send to Doctor"). */
  id: number;
  /** The patient id: used for links to the patient's record. */
  patientId: number;
  token: number;
  code: string;
  name: string;
  age: number | string;
  gender: string;
  doctor: string;
  status: string;
  triage: string;
}

export function toQueueEntry(appt: AppointmentRecord, doctorLabel: string): QueueEntry {
  let status = "Waiting";
  if (appt.status === "in_consultation") status = "In Consultation";
  if (appt.status === "completed") status = "Completed";
  if (appt.status === "cancelled") status = "Cancelled";

  return {
    id: appt.id,
    patientId: appt.patient_id,
    token: appt.slot_token,
    code: appt.patient?.patient_code || `PT-${appt.patient_id}`,
    name: appt.patient?.name || "Unknown Patient",
    age: appt.patient?.age || "--",
    gender: appt.patient?.gender || "Other",
    doctor: doctorLabel,
    status,
    triage: appt.triage_level || "green",
  };
}
