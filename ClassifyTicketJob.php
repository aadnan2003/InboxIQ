<?php

namespace App\Jobs;

use App\Events\TicketClassified;
use App\Models\Category;
use App\Models\Ticket;
use App\Models\TicketClassification;
use App\Models\TicketStatusHistory;
use App\Services\MlClassificationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Classifies a ticket via the ML microservice and persists the result.
 *
 * Dispatched immediately after ticket creation, off the request/response
 * cycle -- the customer-facing "create ticket" call never waits on this.
 * Retries with increasing backoff act as a lightweight circuit breaker:
 * combined with MlClassificationService's cache-based "known down" flag,
 * a genuinely offline ML service gets hit far less than 3 times across
 * the whole retry window, not 3 times back-to-back.
 */
class ClassifyTicketJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Total attempts before the job is considered permanently failed. */
    public int $tries = 3;

    /** Seconds to wait before each retry: 5s, then 15s, then 60s. */
    public array $backoff = [5, 15, 60];

    /** Hard ceiling so a stuck attempt can't hold the queue worker forever. */
    public int $timeout = 15;

    public function __construct(
        private readonly Ticket $ticket,
    ) {
    }

    public function handle(MlClassificationService $ml): void
    {
        $result = $ml->classify($this->ticket);

        if (is_null($result)) {
            // Service unreachable or returned something unusable.
            // Throwing lets Laravel's queue retry/backoff mechanism take
            // over; failed() below handles the case where all attempts
            // are exhausted.
            throw new \RuntimeException(
                "ML classification returned no result for ticket {$this->ticket->id}."
            );
        }

        // A 422 low-confidence response still carries a `fallback` block
        // with the same shape as a 200 -- normalize both into one array
        // so the persistence logic below doesn't need to branch on it.
        $prediction = $result['category'] ?? null
            ? $result
            : ($result['fallback'] ?? null);

        if (is_null($prediction)) {
            Log::warning('ML response had neither a top-level result nor a fallback.', [
                'ticket_id' => $this->ticket->id,
                'response' => $result,
            ]);
            throw new \RuntimeException(
                "Unusable ML response shape for ticket {$this->ticket->id}."
            );
        }

        $this->persistClassification($prediction);
    }

    private function persistClassification(array $prediction): void
    {
        $categorySlug = $prediction['category']['label'];
        $urgency = $prediction['urgency']['label'];
        $sentiment = $prediction['sentiment']['label'];
        $confidence = $prediction['category']['confidence'];
        $modelVersion = $prediction['model_version'] ?? null;

        $category = Category::where('slug', $categorySlug)->first();
        $team = $category?->default_team_id
            ? $category->defaultTeam
            : null;

        DB::transaction(function () use (
            $category, $team, $urgency, $sentiment, $confidence, $modelVersion, $prediction
        ) {
            $previousStatus = $this->ticket->status;

            $this->ticket->update([
                'category_id' => $category?->id,
                'team_id' => $team?->id,
                'urgency' => $urgency,
                'sentiment' => $sentiment,
                'classification_source' => 'ai',
                'classification_confidence' => $confidence,
                'classified_at' => now(),
                // Auto-routing moves a brand-new ticket into the active
                // queue; it does not resolve/close anything.
                'status' => $previousStatus === 'open' ? 'open' : $previousStatus,
            ]);

            TicketClassification::create([
                'ticket_id' => $this->ticket->id,
                'source' => 'model',
                'model_version' => $modelVersion,
                'predicted_category_id' => $category?->id,
                'predicted_urgency' => $urgency,
                'predicted_sentiment' => $sentiment,
                'confidence' => $confidence,
                'raw_response' => $prediction,
            ]);

            if ($team) {
                TicketStatusHistory::create([
                    'ticket_id' => $this->ticket->id,
                    'from_status' => $previousStatus,
                    'to_status' => $this->ticket->fresh()->status,
                    'changed_by' => null, // system/AI-driven
                ]);
            }
        });

        Log::info('Ticket classified and persisted.', [
            'ticket_id' => $this->ticket->id,
            'category' => $categorySlug,
            'urgency' => $urgency,
            'confidence' => $confidence,
        ]);

        broadcast(new TicketClassified($this->ticket->fresh()))->toOthers();
    }

    /**
     * Called by the queue after all retry attempts are exhausted.
     * The ticket is never left in limbo -- it falls back to
     * `unclassified` so it surfaces in a manual-triage view instead of
     * silently sitting unrouted with no indication anything went wrong.
     */
    public function failed(Throwable $exception): void
    {
        $this->ticket->update([
            'classification_source' => 'unclassified',
        ]);

        Log::error('ClassifyTicketJob permanently failed; ticket left for manual triage.', [
            'ticket_id' => $this->ticket->id,
            'error' => $exception->getMessage(),
        ]);
    }
}
