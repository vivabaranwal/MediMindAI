import React, { useEffect, useState } from "react";
import { UploadedReport } from "@/types/senior-doctor";
import type { ReportTextDto } from "@/types/ai";
import { AiService } from "@/services/ai.service";
import { LOW_CONFIDENCE_TEXT, isReportBusy, reportErrorText } from "@/lib/reports";
import { Modal } from "@/components/ui/Modal";
import { Button } from "@/components/ui/Button";
import { Alert } from "@/components/ui/Alert";

interface ReportViewerProps {
  report: UploadedReport | null;
  isOpen: boolean;
  onClose: () => void;
  onReanalyze?: (reportId: number) => void;
}

const WARNING_TEXT: Record<string, string> = {
  patient_name_mismatch: "The name printed on this report does not match the patient. Check it was attached to the right record.",
  low_confidence_ocr: LOW_CONFIDENCE_TEXT,
};

const FLAG_STYLE: Record<string, string> = {
  low: "text-clinical-amber",
  high: "text-clinical-amber",
  critical: "text-clinical-red",
  normal: "text-gray-600",
  unknown: "text-gray-500",
};

export const ReportViewer: React.FC<ReportViewerProps> = ({ report, isOpen, onClose, onReanalyze }) => {
  const [text, setText] = useState<ReportTextDto | null>(null);
  const [textOpen, setTextOpen] = useState(false);
  const [textError, setTextError] = useState("");
  const reportId = report?.reportId;

  useEffect(() => {
    setText(null);
    setTextOpen(false);
    setTextError("");
  }, [reportId]);

  if (!report) return null;
  const analysed = report.status === "analyzed";
  const pending = isReportBusy(report.status);

  const toggleText = async () => {
    if (textOpen) {
      setTextOpen(false);
      return;
    }
    setTextOpen(true);
    if (!text) {
      try {
        setText(await AiService.reportText(report.reportId));
      } catch (err) {
        setTextError(err instanceof Error ? err.message : "Could not load the extracted text.");
      }
    }
  };

  return (
    <Modal isOpen={isOpen} onClose={onClose} titleText={`REPORT: ${report.name}`}>
      <div className="space-y-5 text-left text-xs">
        {report.warnings.map((w) => (
          <Alert key={w} type="warning" titleText="Check this report">
            {WARNING_TEXT[w] ?? w}
          </Alert>
        ))}

        {pending && (
          <Alert type="info" titleText="Analysis in progress">
            The report is being read (OCR where needed) and summarised. This updates by itself.
          </Alert>
        )}

        {(report.status === "failed" || report.status === "not_analyzed") && (
          <Alert type="warning" titleText="Not analysed">
            {reportErrorText(report.analysisError)}
          </Alert>
        )}

        {analysed && (
          <>
            {report.summary && (
              <div>
                <span className="text-[10px] text-gray-400 block font-bold uppercase tracking-wider">AI SUMMARY</span>
                <p className="font-normal text-xs text-gray-650 bg-gray-50 p-3 rounded border border-gray-200 leading-relaxed mt-1">{report.summary}</p>
              </div>
            )}

            {report.abnormalities.length > 0 && (
              <div>
                <span className="text-[10px] text-clinical-red block font-bold uppercase tracking-wider">ABNORMAL FINDINGS</span>
                <ul className="mt-2 space-y-1.5">
                  {report.abnormalities.map((abn, idx) => (
                    <li key={idx} className="bg-clinical-red-light text-clinical-red px-2.5 py-1 rounded text-[11px] font-semibold">
                      {abn}
                    </li>
                  ))}
                </ul>
              </div>
            )}

            {report.values.length > 0 && (
              <div>
                <span className="text-[10px] text-gray-400 block font-bold uppercase tracking-wider">EXTRACTED VALUES</span>
                <table className="w-full mt-2 border border-gray-200 text-[11px]">
                  <thead className="bg-gray-50 text-gray-400 uppercase text-[10px]">
                    <tr>
                      <th className="text-left p-2">Test</th>
                      <th className="text-left p-2">Result</th>
                      <th className="text-left p-2">Reference</th>
                      <th className="text-left p-2">Flag</th>
                      <th className="text-left p-2">Page</th>
                    </tr>
                  </thead>
                  <tbody>
                    {report.values.map((v, i) => (
                      <tr key={i} className="border-t border-gray-150">
                        <td className="p-2 font-semibold text-gray-600">{v.name}</td>
                        <td className="p-2">{v.value}{v.unit ? ` ${v.unit}` : ""}</td>
                        <td className="p-2 text-gray-500">{v.reference_range ?? "—"}</td>
                        <td className={`p-2 font-bold uppercase ${FLAG_STYLE[v.flag]}`}>{v.flag}</td>
                        <td className="p-2 text-gray-500">{v.page ?? "—"}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            )}

            {report.observations.length > 0 && (
              <div>
                <span className="text-[10px] text-gray-400 block font-bold uppercase tracking-wider">OBSERVATIONS ON THE REPORT</span>
                <ul className="list-disc pl-4 mt-1 space-y-1 text-gray-600 font-normal">
                  {report.observations.map((o, i) => (
                    <li key={i}>{o}</li>
                  ))}
                </ul>
              </div>
            )}

            <p className="text-[10px] text-gray-400 font-normal leading-relaxed">
              AI draft for clinician review. Values were extracted automatically (OCR and AI) and are not verified: check
              them against the original document (page numbers above) before relying on any of them.
            </p>
          </>
        )}

        {analysed && (
          <div>
            <div className="flex items-center justify-between gap-3">
              <span className="text-[10px] text-gray-400 block font-bold uppercase tracking-wider">
                EXTRACTED TEXT
                {report.ocrConfidence != null && ` · OCR confidence ${Math.round(report.ocrConfidence)}%`}
              </span>
              <div className="flex gap-2">
                <a
                  href={`/api/reports/${report.reportId}/download`}
                  className="text-[11px] font-semibold text-clinical-blue hover:underline"
                >
                  Open original
                </a>
                <button type="button" onClick={toggleText} className="text-[11px] font-semibold text-clinical-blue hover:underline">
                  {textOpen ? "Hide extracted text" : "View extracted text"}
                </button>
              </div>
            </div>
            {textOpen && (
              <div className="mt-2 space-y-2">
                {textError && <p className="text-clinical-red">{textError}</p>}
                {!text && !textError && <p className="text-gray-400">Loading…</p>}
                {text?.warning && (
                  <Alert type="warning" titleText="Hard to read">
                    {text.warning}
                  </Alert>
                )}
                {text?.pages.map((p) => (
                  <div key={p.page} className="border border-gray-200 rounded">
                    <div className="bg-gray-50 px-2 py-1 text-[10px] font-bold uppercase text-gray-400 flex justify-between">
                      <span>Page {p.page}</span>
                      <span>{p.ocr ? `OCR · confidence ${p.confidence != null ? Math.round(p.confidence) + "%" : "n/a"}` : "Text layer"}</span>
                    </div>
                    {/* Rendered as plain text: never HTML. */}
                    <pre className="whitespace-pre-wrap font-mono text-[11px] text-gray-600 p-2 max-h-64 overflow-auto">{p.text}</pre>
                  </div>
                ))}
              </div>
            )}
          </div>
        )}
      </div>

      <div className="flex justify-between pt-4 mt-6 border-t border-gray-200">
        {onReanalyze ? (
          <Button variant="secondary" onClick={() => onReanalyze(report.reportId)} disabled={pending}>
            {report.status === "failed" || report.status === "not_analyzed" ? "RETRY" : "RE-ANALYSE"}
          </Button>
        ) : (
          <span />
        )}
        <Button variant="secondary" onClick={onClose}>
          CLOSE
        </Button>
      </div>
    </Modal>
  );
};
