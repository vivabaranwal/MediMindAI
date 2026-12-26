"use client";

import React, { useEffect, useState } from "react";
import { useAuthStore } from "@/store/authStore";
import { useJuniorDoctorStore } from "@/store/juniorDoctorStore";
import { Spinner } from "@/components/ui/LoadingState";
import { Alert } from "@/components/ui/Alert";

/**
 * Patient pages read the patient from the junior doctor's queue in the store. When a page is opened
 * directly (a deep link or a reload) the store is empty, so load today's queue first, then render.
 */
export const EnsureQueuePatient: React.FC<{ patientId: number; children: React.ReactNode }> = ({ patientId, children }) => {
  const known = useJuniorDoctorStore((s) => s.patients.some((p) => p.id === patientId));
  const fetchQueue = useJuniorDoctorStore((s) => s.fetchQueue);
  const { user, ready, initialize } = useAuthStore();
  const [state, setState] = useState<"loading" | "done" | "error">(known ? "done" : "loading");
  const [error, setError] = useState("");

  useEffect(() => {
    if (!ready) void initialize();
  }, [ready, initialize]);

  useEffect(() => {
    if (known) {
      setState("done");
      return;
    }
    if (!ready) return;
    if (!user?.doctor_id) {
      setState("done"); // the page shows its own "not found" message
      return;
    }
    let active = true;
    setState("loading");
    fetchQueue(user.doctor_id)
      .then(() => active && setState("done"))
      .catch((err) => {
        if (!active) return;
        setError(err instanceof Error ? err.message : "Could not load the patient queue.");
        setState("error");
      });
    return () => {
      active = false;
    };
    // Load once per patient id; `known` flips to true when the queue arrives.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [patientId, ready, user?.doctor_id]);

  if (!known && state === "loading") {
    return (
      <div className="flex flex-col items-center justify-center py-24 space-y-4">
        <Spinner />
        <span className="text-xs font-bold text-gray-400 uppercase tracking-widest">Loading patient record...</span>
      </div>
    );
  }

  if (state === "error") {
    return (
      <div className="max-w-2xl mx-auto py-8">
        <Alert type="error" titleText="Could not load the patient">
          {error}
        </Alert>
      </div>
    );
  }

  return <>{children}</>;
};
