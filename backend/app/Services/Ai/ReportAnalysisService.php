<?php

namespace App\Services\Ai;

use App\Exceptions\AiConsentRequiredException;
use App\Exceptions\AiServiceException;
use App\Models\Report;
use App\Services\AIGatewayService;
use Illuminate\Support\Facades\Log;
use App\Contracts\ReportFileStore;

class ReportAnalysisService
{
    public const PENDING = 'pending_analysis';
    public const ANALYZING = 'analyzing';
    public const ANALYZED = 'analyzed';
    public const FAILED = 'failed';
    public const NOT_ANALYZED = 'not_analyzed';

    public function __construct(
        private AIGatewayService $ai,
        private ConsentService $consent,
        private ReportFileStore $files,
    ) {
    }

    /**
     * Run extraction/OCR + structuring + indexing for one stored report.
     *
     * Terminal problems (unreadable file, no consent) are recorded on the report and
     * return normally. Transient AI failures are re-thrown so the queue retries.
     */
    public function analyze(Report $report): Report
    {
        $report->loadMissing('patient');

        try {
            $this->consent->assertAiConsent($report->patient);
        } catch (AiConsentRequiredException) {
            return $this->markStopped($report, self::NOT_ANALYZED, 'ai_consent_required');
        }

        $contents = $this->files->get($report->file_path);
        if ($contents === null) {
            return $this->markStopped($report, self::FAILED, 'file_missing');
        }

        $report->update(['status' => self::ANALYZING, 'analysis_error' => null]);

        try {
            $result = $this->ai->ingestReport(
                $contents,
                // A neutral name: the uploaded filename may contain the patient's name and the engine needs none.
                'report-' . $report->id . '.' . $this->extension($report),
                $report->id,
                $report->patient_id,
                $report->encounter_id,
            );
        } catch (AiServiceException $e) {
            if ($e->isRetryable()) {
                $report->update(['status' => self::PENDING]);
                throw $e;
            }

            Log::warning('[report] analysis rejected', ['report_id' => $report->id, 'code' => $e->errorCode]);
            return $this->markStopped($report, self::FAILED, $e->errorCode);
        }

        $warnings = [];
        if ($this->nameMismatch($report->patient->name, $result['patient_name_detected'] ?? null)) {
            $warnings[] = 'patient_name_mismatch';
        }
        $confidence = $result['extraction']['average_confidence'] ?? null;
        $lowConfidence = ! empty($result['extraction']['low_confidence_pages'])
            || ($confidence !== null && $confidence < (float) config('reports.low_confidence'));
        if ($lowConfidence) {
            $warnings[] = 'low_confidence_ocr';
        }

        $report->update([
            'status' => self::ANALYZED,
            'analysis_error' => null,
            'ai_processed' => true,
            'ai_processed_at' => now(),
            'ai_summary' => $result['summary'],
            'llm_model_used' => $result['meta']['model'] ?? null,
            'extracted_text' => json_encode($result['page_texts'] ?? []),
            'ocr_confidence' => $confidence,
            'low_confidence' => $lowConfidence,
            'ai_findings' => [
                'document_type' => $result['document_type'],
                'report_date' => $result['report_date'],
                'patient_name_detected' => $result['patient_name_detected'],
                'values' => self::namedValues($result['values'] ?? []),
                'abnormalities' => $result['abnormalities'],
                'observations' => $result['observations'],
                'extraction' => $result['extraction'],
                'chunks_indexed' => $result['chunks_indexed'],
                'warnings' => $warnings,
            ],
        ]);

        return $report->fresh();
    }

    /**
     * Value rows that name a test. A row with no test name (an OCR fragment such as "mg/dL 7 0-100")
     * tells the doctor nothing and is dropped. The engine filters these too; this is the second line.
     */
    public static function namedValues(array $values): array
    {
        return array_values(array_filter($values, function ($v) {
            $name = is_array($v) ? trim((string) ($v['name'] ?? '')) : '';

            return $name !== '' && preg_match('/\pL/u', $name) === 1
                && preg_match('~^(?:%|(?:mg|g|ng|pg|mcg|iu|u|mmol|mol|meq|ml|l|mm)(?:/(?:dl|l|ml|ul|mm3|cumm|hpf|min|h|day))?|mmhg|fl)$~i', $name) !== 1;
        }));
    }

    /** Called when the queue has exhausted its retries. */
    public function markExhausted(Report $report): void
    {
        $this->markStopped($report, self::FAILED, 'ai_unavailable');
    }

    private function extension(Report $report): string
    {
        return match ($report->mime_type) {
            'image/png' => 'png',
            'image/jpeg' => 'jpg',
            'image/webp' => 'webp',
            default => 'pdf',
        };
    }

    private function markStopped(Report $report, string $status, string $reason): Report
    {
        $report->update(['status' => $status, 'analysis_error' => $reason, 'ai_processed' => false]);

        return $report->fresh();
    }

    /**
     * A report whose printed patient name shares no word with the registered name was
     * probably attached to the wrong patient. Misses are safe (no warning); only an
     * obvious mismatch warns.
     */
    private function nameMismatch(string $registered, ?string $detected): bool
    {
        if ($detected === null || trim($detected) === '') {
            return false;
        }

        $tokens = fn (string $s) => collect(preg_split('/[^\p{L}]+/u', mb_strtolower($s), -1, PREG_SPLIT_NO_EMPTY))
            ->reject(fn ($t) => mb_strlen($t) < 2 || in_array($t, ['mr', 'mrs', 'ms', 'dr', 'shri', 'smt'], true));

        return $tokens($registered)->intersect($tokens($detected))->isEmpty();
    }
}
