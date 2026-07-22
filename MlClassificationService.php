<?php

namespace App\Services;

use App\Models\Ticket;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Thin HTTP client wrapping the InboxIQ ML microservice.
 *
 * This class owns exactly one responsibility: turn a Ticket into a
 * validated classification result, or a null/exception on failure.
 * It knows nothing about queues, retries-at-the-job-level, or how the
 * result gets persisted -- that orchestration lives in
 * ClassifyTicketJob, which keeps this class trivially unit-testable
 * with Http::fake().
 */
class MlClassificationService
{
    private const HEALTH_CACHE_KEY = 'ml_service_down';
    private const HEALTH_CACHE_TTL_SECONDS = 30;

    private string $baseUri;
    private string $apiKey;
    private int $timeoutSeconds;
    private int $retries;

    public function __construct()
    {
        $this->baseUri = rtrim(config('services.ml_service.base_uri'), '/');
        $this->apiKey = config('services.ml_service.api_key');
        $this->timeoutSeconds = (int) config('services.ml_service.timeout', 3);
        $this->retries = (int) config('services.ml_service.retries', 2);

        if (empty($this->apiKey)) {
            // Same "fail fast" philosophy as the Python side's
            // security.py: a misconfigured secret should be loud, not
            // silently send unauthenticated (and therefore rejected)
            // requests all day.
            throw new \RuntimeException(
                'ML_SERVICE_API_KEY is not configured. Refusing to call the ML service.'
            );
        }
    }

    /**
     * Calls POST /classify for the given ticket.
     *
     * Returns the decoded response array on success (whether that's a
     * confident 200 result or a 422 low-confidence-with-fallback body
     * -- both are usable by the caller), or null if the service could
     * not be reached or returned an unrecoverable error. Never throws
     * for expected failure modes; callers should treat null as
     * "try again later / fall back to manual triage".
     */
    public function classify(Ticket $ticket): ?array
    {
        if ($this->isKnownDown()) {
            Log::info('Skipping ML classification call: service marked down in cache.', [
                'ticket_id' => $ticket->id,
            ]);
            return null;
        }

        try {
            $response = Http::withHeaders([
                    'X-Internal-Api-Key' => $this->apiKey,
                ])
                ->timeout($this->timeoutSeconds)
                ->retry($this->retries, 200, throw: false)
                ->post("{$this->baseUri}/classify", [
                    'ticket_id' => $ticket->id,
                    'subject' => $ticket->subject,
                    'body' => $ticket->body,
                ]);

            // 200 = confident prediction. 422 = low-confidence, but the
            // response body still carries a usable `fallback` block per
            // the contract -- both are "success" from this method's
            // point of view, the caller decides what to do with each.
            if ($response->successful() || $response->status() === 422) {
                $this->clearDownFlag();
                return $response->json();
            }

            Log::warning('ML service returned an unexpected status.', [
                'ticket_id' => $ticket->id,
                'status' => $response->status(),
                'body' => $response->body(),
            ]);
            return null;
        } catch (ConnectionException $e) {
            // Service unreachable entirely: down, DNS failure, network
            // partition inside the Docker network. Mark it down so the
            // next N seconds of jobs skip the HTTP round-trip instead
            // of each waiting out their own timeout individually.
            Log::error('ML service unreachable.', [
                'ticket_id' => $ticket->id,
                'error' => $e->getMessage(),
            ]);
            $this->markDown();
            return null;
        }
    }

    /**
     * Calls POST /feedback to log an agent's correction. Intentionally
     * fire-and-forget: failures here are logged but never bubble up,
     * since nothing user-facing depends on this succeeding.
     */
    public function sendFeedback(array $payload): void
    {
        try {
            $response = Http::withHeaders([
                    'X-Internal-Api-Key' => $this->apiKey,
                ])
                ->timeout($this->timeoutSeconds)
                ->post("{$this->baseUri}/feedback", $payload);

            if (!$response->successful()) {
                Log::warning('ML feedback logging returned non-success.', [
                    'ticket_id' => $payload['ticket_id'] ?? null,
                    'status' => $response->status(),
                ]);
            }
        } catch (ConnectionException $e) {
            // Feedback logging is best-effort. Losing one correction to
            // a transient network blip is an acceptable tradeoff for
            // never blocking or retrying an agent's UI action on it.
            Log::warning('ML feedback call failed (non-fatal).', [
                'ticket_id' => $payload['ticket_id'] ?? null,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Calls GET /health. Used by the scheduled health-check (see
     * app/Console/Kernel.php) to proactively cache service availability
     * rather than relying only on reactive failures from classify().
     */
    public function isHealthy(): bool
    {
        try {
            $response = Http::timeout(2)->get("{$this->baseUri}/health");

            if ($response->successful()) {
                $this->clearDownFlag();
                return true;
            }
        } catch (ConnectionException $e) {
            Log::warning('ML health check failed.', ['error' => $e->getMessage()]);
        }

        $this->markDown();
        return false;
    }

    private function isKnownDown(): bool
    {
        return (bool) Cache::get(self::HEALTH_CACHE_KEY, false);
    }

    private function markDown(): void
    {
        Cache::put(self::HEALTH_CACHE_KEY, true, self::HEALTH_CACHE_TTL_SECONDS);
    }

    private function clearDownFlag(): void
    {
        Cache::forget(self::HEALTH_CACHE_KEY);
    }
}
