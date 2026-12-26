"use client";

import React from "react";
import { Section } from "@/store/seniorDoctorStore";
import { SimilarCasesResult } from "@/types/senior-doctor";
import { Card } from "@/components/ui/Card";
import { Button } from "@/components/ui/Button";
import { Alert } from "@/components/ui/Alert";
import { Spinner } from "@/components/ui/LoadingState";

const OUTCOME: Record<string, string> = {
  improved: "Improved at follow-up",
  no_change: "No change at follow-up",
  worsened: "Worsened at follow-up",
};

const monthLabel = (ym: string | null) => {
  if (!ym) return "Month not recorded";
  const d = new Date(`${ym}-01T00:00:00`);
  return Number.isNaN(d.getTime()) ? ym : d.toLocaleDateString("en-IN", { month: "short", year: "numeric" });
};

interface SimilarCasesPanelProps {
  section: Section<SimilarCasesResult>;
  onRetry: () => void;
  className?: string;
}

/** Closed cases of other patients that share diagnosis keywords with this one. Shown as recorded, de-identified. */
export const SimilarCasesPanel: React.FC<SimilarCasesPanelProps> = ({ section, onRetry, className = "" }) => {
  const data = section.data;

  return (
    <Card className={`border border-gray-300 ${className}`}>
      <div className="space-y-3 text-left">
        <div className="border-b border-gray-200 pb-3">
          <span className="text-[10px] text-gray-400 font-bold uppercase tracking-widest block mb-0.5">CLINIC RECORDS</span>
          <h3 className="text-base font-bold text-gray-650 tracking-tight">Similar past cases (matched by diagnosis keywords, de-identified)</h3>
          {data && data.terms.length > 0 && (
            <p className="text-[10px] text-gray-400 mt-1">
              Matched on {data.source === "diagnosis" ? "this visit's diagnosis" : "this visit's complaint"}: {data.terms.join(", ")}
            </p>
          )}
        </div>

        {section.status === "loading" && !data && (
          <div className="flex items-center gap-3 py-3">
            <Spinner />
            <span className="text-xs font-bold text-gray-400 uppercase tracking-widest">Searching closed cases...</span>
          </div>
        )}

        {section.status === "error" && (
          <Alert type="error" titleText="Similar cases unavailable">
            {section.error}
            <div className="mt-2">
              <Button variant="secondary" size="sm" onClick={onRetry}>
                Retry
              </Button>
            </div>
          </Alert>
        )}

        {data && data.cases.length === 0 && <p className="text-xs text-gray-450 py-2">No similar closed cases yet.</p>}

        {data && data.cases.length > 0 && (
          <ul className="space-y-2.5">
            {data.cases.map((c, i) => (
              <li key={i} className="bg-gray-50 border border-gray-200 rounded p-2.5 text-xs">
                <div className="flex justify-between gap-2 text-[10px] font-bold text-gray-400 uppercase tracking-wider">
                  <span>
                    {c.ageBand ? `Age ${c.ageBand}` : "Age not recorded"} · {c.sex || "Sex not recorded"}
                  </span>
                  <span>{monthLabel(c.visitMonth)}</span>
                </div>
                <p className="font-bold text-gray-650 mt-1">
                  {c.diagnosis || (c.chiefComplaint ? `Complaint: ${c.chiefComplaint}` : "Diagnosis not recorded")}
                </p>
                <p className="text-[11px] text-gray-500 mt-1">
                  <span className="font-bold text-gray-400 uppercase text-[10px]">Prescribed: </span>
                  {c.medicines.length > 0 ? c.medicines.join(", ") : "No signed prescription"}
                </p>
                <p className="text-[11px] text-gray-500 mt-0.5">
                  <span className="font-bold text-gray-400 uppercase text-[10px]">Follow-up / outcome: </span>
                  {[c.followUpAdvised ? "Follow-up advised" : null, c.outcome ? OUTCOME[c.outcome] ?? c.outcome : "Outcome not recorded"]
                    .filter(Boolean)
                    .join(" · ")}
                </p>
              </li>
            ))}
          </ul>
        )}

        <p className="text-[10px] text-gray-400 leading-relaxed pt-1 border-t border-gray-150">
          Plain keyword match over completed visits of patients who consented to data use. No names or contact details are shown. Not AI output and not
          a recommendation.
        </p>
      </div>
    </Card>
  );
};
