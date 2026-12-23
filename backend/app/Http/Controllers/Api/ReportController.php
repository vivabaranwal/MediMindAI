<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreReportRequest;
use App\Jobs\AnalyzeReportJob;
use App\Models\Report;
use App\Services\Ai\ReportAnalysisService;
use App\Services\ReportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;

class ReportController extends Controller
{
    public function __construct(protected ReportService $reportService)
    {
    }

    /**
     * Upload a report. The type is checked from the bytes (ReportFileInspector); a rejected file is a 422
     * with a readable reason under errors.file. Analysis runs on the queue; the UI polls the report status.
     */
    public function upload(StoreReportRequest $request): JsonResponse
    {
        $report = $this->reportService->uploadReport($request->file('file'), $request->validated(), Auth::id());

        return response()->json([
            'success' => true,
            'message' => 'Report uploaded. Analysis has started.',
            'data' => $report->fresh(),
        ], 201);
    }

    public function show(int $id): JsonResponse
    {
        $report = $this->find($id);
        Gate::authorize('view', $report);

        return response()->json(['success' => true, 'data' => $report]);
    }

    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'patient_id' => ['required', 'integer', 'exists:patients,id'],
        ]);
        Gate::authorize('view', \App\Models\Patient::findOrFail((int) $request->query('patient_id')));

        return response()->json([
            'success' => true,
            'data' => $this->reportService->getReportsForPatient((int) $request->query('patient_id')),
        ]);
    }

    /**
     * Text read from the report, page by page, with OCR confidence: what the doctor compares against the
     * original. Values read by OCR are not verified.
     */
    public function text(int $id): JsonResponse
    {
        $report = $this->find($id);
        Gate::authorize('viewText', $report);

        return response()->json(['success' => true, 'data' => [
            'report_id' => $report->id,
            'status' => $report->status,
            'average_confidence' => $report->ocr_confidence,
            'low_confidence' => $report->low_confidence,
            'warning' => $report->low_confidence ? 'Scan is hard to read, check values against the original.' : null,
            'pages' => $report->pageTexts(),
        ]]);
    }

    /** Delete a report and everything derived from it. */
    public function destroy(int $id): JsonResponse
    {
        $report = $this->find($id);
        Gate::authorize('delete', $report);

        $this->reportService->deleteReport($report);

        return response()->json(['success' => true, 'message' => 'Report deleted.']);
    }

    /** Re-run AI analysis (e.g. after a failure, or after the patient grants AI consent). */
    public function reanalyze(int $id): JsonResponse
    {
        $report = $this->find($id);
        Gate::authorize('view', $report);

        $report->update(['status' => ReportAnalysisService::PENDING, 'analysis_error' => null]);
        AnalyzeReportJob::dispatch($report->id)->afterCommit();

        return response()->json(['success' => true, 'data' => $report->fresh()], 202);
    }

    /**
     * Download the original file: always as an attachment, with the content type decided at upload from
     * the bytes, never sniffed by the browser.
     */
    public function download(int $id)
    {
        $report = $this->find($id);
        Gate::authorize('view', $report);

        $contents = $this->reportService->contents($report);
        if ($contents === null) {
            return response()->json(['success' => false, 'message' => 'File not found.'], 404);
        }

        $name = ReportService::displayName((string) $report->file_name, pathinfo((string) $report->file_name, PATHINFO_EXTENSION) ?: 'pdf');
        $ascii = preg_replace('/[^\x20-\x7E]/', '_', $name) ?: 'report';

        return response($contents, Response::HTTP_OK, [
            'Content-Type' => $report->mime_type ?: 'application/octet-stream',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $name, $ascii),
            'Content-Length' => (string) strlen($contents),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function find(int $id): Report
    {
        $report = $this->reportService->getReport($id);
        abort_if(! $report, 404, 'Report not found.');

        return $report;
    }
}
