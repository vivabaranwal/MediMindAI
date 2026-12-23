<?php

namespace App\Services;

use App\Exceptions\AiServiceException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * The only class that talks to the AI engine. It knows transport, auth and error
 * mapping; it knows nothing about encounters or patients (see EncounterContextBuilder).
 *
 * Failures always throw AiServiceException. There are no fallback payloads.
 */
class AIGatewayService
{
    public function brief(array $payload): array
    {
        return $this->post('briefs', $payload);
    }

    public function soap(array $payload): array
    {
        return $this->post('soap', $payload);
    }

    public function intakeQuestions(array $payload): array
    {
        return $this->post('intake/questions', $payload);
    }

    public function intakeSummary(array $payload): array
    {
        return $this->post('intake/summary', $payload);
    }

    public function suggestions(array $payload): array
    {
        return $this->post('suggestions', $payload);
    }

    public function checkPrescription(array $payload): array
    {
        return $this->post('prescriptions/check', $payload);
    }

    public function chat(array $payload): array
    {
        return $this->post('chat', $payload);
    }

    /**
     * Send a stored report to the engine for extraction/OCR, structuring and indexing.
     */
    public function ingestReport(string $contents, string $filename, int $reportId, int $patientId, ?int $encounterId): array
    {
        $fields = ['report_id' => $reportId, 'patient_id' => $patientId];
        if ($encounterId !== null) {
            $fields['encounter_id'] = $encounterId;
        }

        return $this->send(
            fn (PendingRequest $http) => $http
                ->timeout((int) config('ai.timeouts.ingest'))
                ->attach('file', $contents, $filename)
                ->post('reports/ingest', $fields),
            'reports/ingest',
        );
    }

    /** Remove every indexed chunk of one patient (daily demo reset). */
    public function deletePatientVectors(int $patientId): array
    {
        return $this->send(
            fn (PendingRequest $http) => $http->timeout((int) config('ai.timeouts.default'))->delete("patients/{$patientId}/vectors"),
            'patients/vectors',
        );
    }

    /**
     * Is the engine up? Calls its content-free /health (never the model). A short timeout: a sleeping
     * engine is reported as "waking" and the request itself starts waking it.
     *
     * @return array{state: string, detail?: array}
     */
    public function health(?int $timeout = null): array
    {
        $url = (string) config('services.fastapi.url');
        if ($url === '' || (string) config('services.fastapi.secret') === '') {
            return ['state' => 'not_configured'];
        }

        try {
            $response = Http::timeout($timeout ?? (int) config('ai.timeouts.health'))
                ->acceptJson()->get(rtrim($url, '/') . '/health');
        } catch (ConnectionException) {
            return ['state' => 'waking'];
        }

        if ($response->status() === 502 || $response->status() === 503 && ! is_array($response->json('problems'))) {
            return ['state' => 'waking'];
        }
        if (! $response->ok()) {
            return ['state' => 'error', 'detail' => ['status' => $response->status()]];
        }

        $body = (array) $response->json();
        // Only the configuration summary is relayed: it holds names, never values or data.
        return ['state' => ($body['status'] ?? '') === 'ok' ? 'ok' : 'degraded', 'detail' => array_intersect_key($body, array_flip([
            'status', 'llm_provider', 'llm', 'vector_store', 'internal_auth', 'problems',
        ]))];
    }

    /** Remove a report's chunks from the search index. */
    public function deleteReport(int $reportId): array
    {
        return $this->send(
            fn (PendingRequest $http) => $http->timeout((int) config('ai.timeouts.default'))->delete("reports/{$reportId}"),
            'reports/delete',
        );
    }

    private function post(string $path, array $payload): array
    {
        return $this->send(
            fn (PendingRequest $http) => $http
                ->timeout((int) config('ai.timeouts.default'))
                ->post($path, $payload),
            $path,
        );
    }

    private function client(string $requestId): PendingRequest
    {
        $secret = (string) config('services.fastapi.secret');
        $url = (string) config('services.fastapi.url');

        if ($secret === '' || $url === '') {
            throw new AiServiceException('The AI service is not configured.', 'ai_not_configured', 503, $requestId);
        }

        $wakeRetries = max(0, (int) config('ai.wake_retries'));

        return Http::baseUrl(rtrim($url, '/') . '/internal/v1')
            ->acceptJson()
            ->connectTimeout(15)
            ->withHeaders(['X-Internal-Secret' => $secret, 'X-Request-ID' => $requestId])
            // Retry when the engine could not be reached, or when the platform in front of it answered 502/503
            // without the engine's error envelope (a sleeping free instance being woken). An engine error with
            // its own code (e.g. llm_rate_limited, already retried inside the engine) is never replayed.
            ->retry(1 + $wakeRetries, (int) config('ai.wake_retry_delay_ms'), function ($e) {
                if ($e instanceof ConnectionException) {
                    return true;
                }
                $response = $e->response ?? null;

                return $response !== null && in_array($response->status(), [502, 503], true) && ! is_array($response->json('error'));
            }, throw: false);
    }

    private function send(callable $call, string $path): array
    {
        $requestId = (string) Str::uuid();
        $started = microtime(true);

        try {
            /** @var Response $response */
            $response = $call($this->client($requestId));
        } catch (ConnectionException $e) {
            Log::error('[ai] engine unreachable', ['path' => $path, 'request_id' => $requestId]);
            $this->wakeInBackground();
            throw new AiServiceException('The AI engine is waking up (free tier). Please try again in a minute.', 'ai_unreachable', 503, $requestId);
        }

        Log::info('[ai] call', [
            'path' => $path,
            'status' => $response->status(),
            'ms' => (int) ((microtime(true) - $started) * 1000),
            'request_id' => $requestId,
        ]);

        if ($response->failed()) {
            throw $this->toException($response, $requestId);
        }

        $json = $response->json();
        if (! is_array($json)) {
            throw new AiServiceException('The AI service returned an unreadable response.', 'llm_output_invalid', 502, $requestId);
        }

        return $json;
    }

    private function toException(Response $response, string $requestId): AiServiceException
    {
        $error = $response->json('error');
        if (! is_array($error) && in_array($response->status(), [502, 503, 504], true)) {
            // The platform, not the engine, answered: the instance is still starting.
            $this->wakeInBackground();
            return new AiServiceException('The AI engine is waking up (free tier). Please try again in a minute.', 'ai_unreachable', 503, $requestId);
        }
        $error = is_array($error) ? $error : [];
        $code = (string) ($error['code'] ?? 'internal_error');
        $message = (string) ($error['message'] ?? 'The AI service failed.');

        if ($code === 'llm_rate_limited') {
            return new AiServiceException('The AI is busy on the free tier. Please try again in a minute.', 'llm_rate_limited', 503, $requestId);
        }
        if (in_array($code, ['llm_not_configured', 'engine_not_configured'], true)) {
            Log::critical('[ai] engine is missing configuration', ['code' => $code, 'request_id' => $requestId]);
            return new AiServiceException('The AI service is not configured on this deployment.', 'ai_not_configured', 503, $requestId);
        }

        // Engine-side client errors are mapped to 4xx for the browser; its own faults are 502/503.
        $status = match (true) {
            in_array($code, ['file_rejected', 'file_too_large', 'unsupported_file_type', 'ocr_failed', 'validation_error', 'request_too_large'], true) => 422,
            $code === 'unauthorized' => 503, // our misconfiguration, not the user's problem
            $response->status() >= 500 => in_array($code, ['retrieval_error', 'ocr_unavailable'], true) ? 503 : 502,
            default => 502,
        };

        if ($code === 'unauthorized') {
            Log::critical('[ai] engine rejected our credentials', ['request_id' => $requestId]);
            $message = 'The AI service is not available.';
            $code = 'ai_not_configured';
        }

        return new AiServiceException($message, $code, $status, $requestId);
    }

    /** Queue a short job that keeps pinging the engine's /health so it is awake when the user retries. */
    private function wakeInBackground(): void
    {
        try {
            \App\Jobs\WarmEngineJob::dispatchOnce();
        } catch (\Throwable) {
            // Waking is best effort; never turn an AI error into a different error.
        }
    }
}
