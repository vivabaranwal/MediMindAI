import { describe, expect, it } from "vitest";
import { toQueueEntry } from "@/lib/receptionQueue";

describe("toQueueEntry", () => {
  it("keeps the appointment id for check-in and the patient id for record links", () => {
    const row = toQueueEntry(
      { id: 10, slot_token: 1, patient_id: 12, patient: { patient_code: "MM-2026-00012", name: "Arjun Mehta", age: 28, gender: "Male" }, status: "in_queue" },
      "Dr. Kabir Rao",
    );
    expect(row.id).toBe(10);
    expect(row.patientId).toBe(12);
    expect(row.name).toBe("Arjun Mehta");
    expect(row.status).toBe("Waiting");
  });

  it("maps backend statuses to the labels the queue shows", () => {
    const base = { id: 1, slot_token: 1, patient_id: 1 };
    expect(toQueueEntry({ ...base, status: "in_consultation" }, "").status).toBe("In Consultation");
    expect(toQueueEntry({ ...base, status: "completed" }, "").status).toBe("Completed");
    expect(toQueueEntry({ ...base, status: "cancelled" }, "").code).toBe("PT-1");
  });
});
