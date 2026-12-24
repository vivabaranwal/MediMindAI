<?php

namespace App\Services;

use App\Contracts\ReportFileStore;
use App\Jobs\AnalyzeReportJob;
use App\Models\Report;
use App\Repositories\Contracts\ReportRepositoryInterface;
use App\Services\Reports\ReportFileInspector;
use Illuminate\Http\UploadedFile;

class ReportService
{
    public function __construct(
        protected ReportRepositoryInterface $reportRepository,
        protected ReportFileStore $files,
        protected ReportFileInspector $inspector,
    ) {
    }

    /**
     * Check the file by its bytes, store it under a random key and queue the analysis.
     * The uploaded filename is kept only as a display label (path characters stripped).
     */
    public function uploadReport(UploadedFile $file, array $data, int $uploadedByUserId): Report
    {
        $bytes = (string) file_get_contents($file->getRealPath());
        $type = $this->inspector->inspect($bytes);

        return $this->createFromBytes($bytes, $type, $file->getClientOriginalName(), $data, $uploadedByUserId);
    }

    /** Used by uploads and by the demo seeder (sample files). */
    public function createFromBytes(string $bytes, array $type, string $originalName, array $data, ?int $uploadedByUserId): Report
    {
        $key = $this->files->put($bytes, $type['extension']);

        $report = $this->reportRepository->create([
            'patient_id' => $data['patient_id'],
            'encounter_id' => $data['encounter_id'] ?? null,
            'report_type' => $data['report_type'],
            'file_name' => self::displayName($originalName, $type['extension']),
            'file_path' => $key,
            'file_size' => strlen($bytes),
            'mime_type' => $type['mime'], // from the bytes, never the browser's claim
            'uploaded_by' => $uploadedByUserId,
            'status' => 'pending_analysis',
            'ai_processed' => false,
            'uploaded_at' => now(),
        ]);

        AnalyzeReportJob::dispatch($report->id)->afterCommit();

        return $report;
    }

    /** A filename safe to show and to send in Content-Disposition: no paths, no control characters. */
    public static function displayName(string $name, string $extension): string
    {
        $base = basename(str_replace('\\', '/', $name));
        $base = preg_replace('/[^\pL\pN ._()-]+/u', '_', $base) ?? '';
        $base = trim(mb_substr($base, 0, 120), ' ._');
        if ($base === '') {
            $base = 'report';
        }

        return str_ends_with(mb_strtolower($base), '.' . $extension) ? $base : "{$base}.{$extension}";
    }

    /**
     * Permanently delete a report: its derived search index entries first, then the file and record.
     *
     * If the report was analysed its text was indexed in the AI engine; deleting the record while leaving
     * that derived copy behind would defeat the deletion, so the delete is refused if the engine cannot
     * confirm the purge (AiServiceException propagates and nothing is removed).
     */
    public function deleteReport(Report $report): void
    {
        if ($report->ai_processed) {
            app(\App\Services\AIGatewayService::class)->deleteReport($report->id);
        }

        $this->files->delete($report->file_path);
        $report->delete();
    }

    public function contents(Report $report): ?string
    {
        return $this->files->get($report->file_path);
    }

    public function getReport(int $id): ?Report
    {
        return $this->reportRepository->find($id);
    }

    public function getReportsForPatient(int $patientId)
    {
        return $this->reportRepository->findByPatientId($patientId);
    }
}
