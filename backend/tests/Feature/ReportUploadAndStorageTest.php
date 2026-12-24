<?php

namespace Tests\Feature;

use App\Contracts\ReportFileStore;
use App\Models\Patient;
use App\Models\Report;
use App\Models\User;
use App\Services\Ai\ConsentService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Support\SampleFiles;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Uploads with real files generated in the test, both storage drivers, the extracted-text view and every
 * failure state. The engine is faked at the HTTP boundary; the queue is sync, so analysis runs in-request.
 */
class ReportUploadAndStorageTest extends TestCase
{
    use RefreshDatabase;

    private User $desk;
    private Patient $patient;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        config(['services.fastapi.url' => 'http://engine.test', 'services.fastapi.secret' => 'upload-test-secret-0123456789']);
        Storage::fake();

        $this->desk = User::create(['name' => 'Desk', 'email' => 'desk@x.test', 'mobile' => '+919333300001',
            'password' => bcrypt('a-strong-password'), 'role' => 'front_desk', 'status' => 'active']);
        $this->desk->assignRole('front_desk');
        $this->patient = Patient::create(['name' => 'Upload Patient', 'mobile' => '+919333300002']);
        app(ConsentService::class)->record($this->patient, ConsentService::AI, true);
        Sanctum::actingAs($this->desk);
    }

    private function engineAnswers(array $extraction = [], array $pages = null): void
    {
        Http::fake(['engine.test/internal/v1/reports/ingest' => Http::response([
            'report_id' => 1,
            'extraction' => $extraction + ['pages' => 1, 'ocr_pages' => 0, 'characters' => 300, 'low_confidence_pages' => [],
                'average_confidence' => null, 'low_confidence' => false, 'pages_detail' => []],
            'document_type' => 'blood_test', 'summary' => 'CBC with a raised WBC.', 'patient_name_detected' => null, 'report_date' => null,
            'values' => [['name' => 'Total WBC Count', 'value' => '14.8', 'unit' => 'x10^3/uL', 'reference_range' => '4.0 - 11.0', 'flag' => 'high', 'page' => 1, 'source' => 'model']],
            'abnormalities' => ['Total WBC Count: 14.8 x10^3/uL is high (reference 4.0 - 11.0) [page 1].'],
            'observations' => [], 'chunks_indexed' => 1,
            'page_texts' => $pages ?? [['page' => 1, 'ocr' => false, 'confidence' => null, 'text' => 'Total WBC Count 14.8 x10^3/uL 4.0 - 11.0']],
            'disclaimer' => 'x', 'meta' => ['model' => 'gemini-3.5-flash-lite', 'latency_ms' => 10, 'prompt_version' => 't'],
        ])]);
    }

    private function upload(string $name, string $bytes)
    {
        return $this->postJson('/api/reports/upload', [
            'file' => UploadedFile::fake()->createWithContent($name, $bytes),
            'patient_id' => $this->patient->id, 'report_type' => 'blood_test',
        ]);
    }

    // ------------------------------------------------------------- accepted kinds

    public static function goodFiles(): array
    {
        return [
            'text pdf' => ['cbc.pdf', fn () => SampleFiles::textPdf(), 'application/pdf'],
            'scanned pdf' => ['scan.pdf', fn () => SampleFiles::scannedPdf(), 'application/pdf'],
            'png' => ['scan.png', fn () => SampleFiles::png(), 'image/png'],
            'jpg photo' => ['photo.jpg', fn () => SampleFiles::jpg(), 'image/jpeg'],
        ];
    }

    #[DataProvider('goodFiles')]
    public function test_supported_files_are_stored_checked_and_analysed(string $name, \Closure $bytes, string $mime): void
    {
        $this->engineAnswers();
        $id = $this->upload($name, $bytes())->assertCreated()->json('data.id');

        $report = Report::find($id);
        $this->assertSame('analyzed', $report->status);
        $this->assertSame($mime, $report->mime_type); // from the bytes
        $this->assertStringNotContainsString($name, $report->file_path); // random storage key, never the upload name
    }

    public function test_type_comes_from_the_bytes_not_the_name(): void
    {
        $this->engineAnswers();
        $id = $this->upload('looks-like.pdf', SampleFiles::png())->assertCreated()->json('data.id');
        $this->assertSame('image/png', Report::find($id)->mime_type);
    }

    // -------------------------------------------------------------- refused kinds

    public static function badFiles(): array
    {
        return [
            'exe renamed to pdf' => ['invoice.pdf', fn () => SampleFiles::exeRenamed(), 'Unsupported file type'],
            'encrypted pdf' => ['locked.pdf', fn () => SampleFiles::encryptedPdf(), 'encrypted'],
            'corrupt pdf' => ['broken.pdf', fn () => SampleFiles::corruptPdf(), 'corrupt'],
            'pdf over the page cap' => ['long.pdf', fn () => SampleFiles::manyPagesPdf(31), 'more than 30 pages'],
        ];
    }

    #[DataProvider('badFiles')]
    public function test_unsafe_or_unsupported_files_are_refused_with_a_clear_message(string $name, \Closure $bytes, string $message): void
    {
        Http::fake();
        $this->upload($name, $bytes())->assertStatus(422)->assertJsonValidationErrors(['file'])
            ->assertJson(fn ($json) => $json->where('errors.file.0', fn ($m) => str_contains(strtolower($m), strtolower($message)))->etc());
        $this->assertSame(0, Report::count());
        Http::assertNothingSent();
    }

    public function test_oversized_file_is_refused(): void
    {
        $this->postJson('/api/reports/upload', [
            'file' => UploadedFile::fake()->create('huge.pdf', 11 * 1024, 'application/pdf'),
            'patient_id' => $this->patient->id, 'report_type' => 'blood_test',
        ])->assertStatus(422)->assertJsonValidationErrors(['file']);
    }

    // ------------------------------------------------------------ failure states

    public static function engineFailures(): array
    {
        return [
            'unreadable scan' => ['ocr_failed', 422, 'failed'],
            'engine-side encrypted/corrupt' => ['file_rejected', 400, 'failed'],
            'engine not configured' => ['llm_not_configured', 503, 'failed'],
        ];
    }

    #[DataProvider('engineFailures')]
    public function test_engine_failures_end_in_a_readable_failed_state(string $code, int $status, string $expected): void
    {
        Http::fake(['engine.test/*' => Http::response(['error' => ['code' => $code, 'message' => 'x']], $status)]);
        $id = $this->upload('scan.png', SampleFiles::png())->assertCreated()->json('data.id');

        $report = Report::find($id);
        $this->assertSame($expected, $report->status);
        $this->assertNotNull($report->analysis_error);
        $this->getJson("/api/reports/{$id}")->assertJsonPath('data.status', 'failed');
    }

    public function test_transient_failures_are_retried_and_end_failed_when_exhausted(): void
    {
        Http::fake(['engine.test/*' => Http::response(['error' => ['code' => 'llm_rate_limited', 'message' => 'busy']], 503)]);
        \Illuminate\Support\Facades\Queue::fake();
        $job = new \App\Jobs\AnalyzeReportJob(
            app(\App\Services\ReportService::class)->createFromBytes(SampleFiles::png(), ['extension' => 'png', 'mime' => 'image/png'],
                'x.png', ['patient_id' => $this->patient->id, 'report_type' => 'blood_test'], $this->desk->id)->id
        );
        try {
            $job->handle(app(\App\Services\Ai\ReportAnalysisService::class));
            $this->fail('a transient error must be re-thrown so the queue retries');
        } catch (\App\Exceptions\AiServiceException $e) {
            $this->assertSame('llm_rate_limited', $e->errorCode);
        }
        $job->failed($e);
        $this->assertSame('ai_unavailable', Report::find($job->reportId)->analysis_error);
    }

    // ------------------------------------------------- extracted text + download

    public function test_extracted_text_with_confidence_and_low_confidence_warning(): void
    {
        $this->engineAnswers(
            ['ocr_pages' => 1, 'average_confidence' => 48.5, 'low_confidence' => true, 'low_confidence_pages' => [1]],
            [['page' => 1, 'ocr' => true, 'confidence' => 48.5, 'text' => 'CRP 18.4 mg/L 0 - 5']],
        );
        $id = $this->upload('photo.jpg', SampleFiles::jpg())->assertCreated()->json('data.id');

        $report = Report::find($id);
        $this->assertTrue($report->low_confidence);
        $this->assertContains('low_confidence_ocr', $report->ai_findings['warnings']);

        $this->getJson("/api/reports/{$id}/text")->assertOk()
            ->assertJsonPath('data.average_confidence', 48.5)
            ->assertJsonPath('data.warning', 'Scan is hard to read, check values against the original.')
            ->assertJsonPath('data.pages.0.text', 'CRP 18.4 mg/L 0 - 5');
        // The text is not part of the normal report payload, and neither is the storage key.
        $this->getJson("/api/reports/{$id}")->assertJsonMissingPath('data.extracted_text')->assertJsonMissingPath('data.file_path');
    }

    public function test_download_is_an_attachment_with_the_checked_type_and_a_safe_name(): void
    {
        $this->engineAnswers();
        $bytes = SampleFiles::textPdf();
        $id = $this->upload('../../etc/<script>cbc.pdf', $bytes)->assertCreated()->json('data.id');

        $r = $this->get("/api/reports/{$id}/download")->assertOk();
        $this->assertSame($bytes, $r->getContent());
        $this->assertSame('application/pdf', $r->headers->get('Content-Type'));
        $this->assertSame('nosniff', $r->headers->get('X-Content-Type-Options'));
        $disposition = $r->headers->get('Content-Disposition');
        $this->assertStringStartsWith('attachment;', $disposition);
        $this->assertStringNotContainsString('/', str_replace('attachment; filename=', '', explode(';', $disposition)[1] ?? ''));
        $this->assertStringNotContainsString('<script>', $disposition);
    }

    // ----------------------------------------------------------------- drivers

    public static function drivers(): array
    {
        return ['local disk' => ['local'], 'database (bytea)' => ['database']];
    }

    #[DataProvider('drivers')]
    public function test_both_storage_drivers_store_read_and_delete(string $driver): void
    {
        config(['reports.storage' => $driver]);
        $this->app->forgetInstance(ReportFileStore::class);
        $this->engineAnswers();

        $bytes = SampleFiles::jpg(); // binary, with NUL bytes
        $id = $this->upload('photo.jpg', $bytes)->assertCreated()->json('data.id');
        $report = Report::find($id);

        $this->assertSame($driver === 'database', str_starts_with($report->file_path, 'db:'));
        $this->assertSame($driver === 'database' ? 1 : 0, DB::table('report_blobs')->count());
        $this->assertSame($bytes, $this->get("/api/reports/{$id}/download")->getContent());

        Http::fake(['engine.test/*' => Http::response(['report_id' => $id, 'deleted' => true])]);
        $this->deleteJson("/api/reports/{$id}")->assertOk();
        $this->assertSame(0, DB::table('report_blobs')->count());
        $this->assertFalse(app(ReportFileStore::class)->exists($report->file_path));
    }

    public function test_database_driver_enforces_the_10_mb_cap(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        app(\App\Services\Reports\DatabaseReportFileStore::class)->put(str_repeat('x', 10 * 1024 * 1024 + 1), 'pdf');
    }

    public function test_production_defaults_to_the_database_driver(): void
    {
        $this->assertSame('database', (function () {
            $env = $_ENV['APP_ENV'] ?? null;
            putenv('REPORT_STORAGE');
            unset($_ENV['REPORT_STORAGE'], $_SERVER['REPORT_STORAGE']);
            $_ENV['APP_ENV'] = 'production';
            $config = require config_path('reports.php');
            $_ENV['APP_ENV'] = $env;
            $_ENV['REPORT_STORAGE'] = $_SERVER['REPORT_STORAGE'] = 'local';

            return $config['storage'];
        })());
    }
}
