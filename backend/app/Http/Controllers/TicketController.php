<?php

namespace App\Http\Controllers;

use App\Events\TicketClassified;
use App\Jobs\ClassifyTicketJob;
use App\Models\Category;
use App\Models\Ticket;
use App\Models\TicketClassification;
use App\Models\TicketStatusHistory;
use App\Models\User;
use App\Services\MlClassificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Rule;
use Illuminate\Support\Str;

class TicketController extends Controller
{
    /**
     * Create a new ticket and kick off (async) AI classification.
     *
     * Accepts either an authenticated customer, or guest submission via
     * name + email (a new customer-role User is created/reused). Either
     * way, the ticket is persisted as `unclassified` and returned to the
     * caller immediately -- ClassifyTicketJob runs on the queue and the
     * frontend finds out the result via the TicketClassified broadcast,
     * not by waiting on this request.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'subject' => ['required', 'string', 'max:255'],
            'body' => ['required', 'string', 'max:10000'],
            'customer_name' => ['required_without:customer_authenticated', 'string', 'max:255'],
            'customer_email' => ['required_without:customer_authenticated', 'email', 'max:255'],
        ]);

        $authenticatedCustomer = $request->user();

        $customer = $authenticatedCustomer
            ?? User::firstOrCreate(
                ['email' => $validated['customer_email']],
                [
                    'name' => $validated['customer_name'],
                    'role' => 'customer',
                    // Guests never log in with this password; a random
                    // hash satisfies the NOT NULL column without ever
                    // being a usable credential.
                    'password' => Hash::make(Str::random(40)),
                ]
            );

        $ticket = DB::transaction(function () use ($validated, $customer) {
            $ticket = Ticket::create([
                'customer_id' => $customer->id,
                'subject' => $validated['subject'],
                'body' => $validated['body'],
                'status' => 'open',
                'classification_source' => 'unclassified',
            ]);

            TicketStatusHistory::create([
                'ticket_id' => $ticket->id,
                'from_status' => null,
                'to_status' => 'open',
                // Null = system-driven; ticket creation itself isn't an
                // agent action even when the requester is authenticated.
                'changed_by' => null,
            ]);

            return $ticket;
        });

        ClassifyTicketJob::dispatch($ticket);

        return response()->json([
            'data' => $ticket->fresh(),
        ], 201);
    }

    /**
     * Return a single ticket, including its classification audit trail
     * and status history. Access is restricted to the customer who
     * filed it, its assigned agent, any agent on the team it's routed
     * to, or an admin — the same reasoning used in routes/channels.php
     * for the matching broadcast channel, kept consistent on purpose.
     */
    public function show(Request $request, Ticket $ticket): JsonResponse
    {
        $user = $request->user();

        $isOwner = $ticket->customer_id === $user->id;
        $isAssignedAgent = $ticket->assigned_agent_id === $user->id;
        $isSameTeamStaff = $user->canTriage()
            && $ticket->team_id !== null
            && $user->team_id === $ticket->team_id;

        if (!($isOwner || $isAssignedAgent || $isSameTeamStaff || $user->isAdmin())) {
            abort(403, 'You are not authorized to view this ticket.');
        }

        return response()->json([
            'data' => $ticket->load([
                'customer:id,name,email',
                'assignedAgent:id,name',
                'team',
                'category',
                'statusHistory' => fn ($query) => $query->latest('created_at'),
                'classifications' => fn ($query) => $query->latest('created_at'),
            ]),
        ]);
    }

    /**
     * Agent/admin correction of a ticket's category and/or urgency.
     *
     * Persists the override on the ticket itself, writes an
     * `agent_feedback` row to the classification audit log capturing
     * both the original AI prediction and what changed, and forwards
     * that same correction to the ML service's /feedback endpoint
     * asynchronously (via dispatch()->afterResponse()) so the agent's
     * UI never waits on that network call.
     */
    public function override(Request $request, Ticket $ticket, MlClassificationService $ml): JsonResponse
    {
        $agent = $request->user();

        if (!$agent || !$agent->canTriage()) {
            abort(403, 'Only agents or admins may override a ticket classification.');
        }

        $validated = $request->validate([
            'category_id' => ['nullable', 'integer', 'exists:categories,id'],
            'urgency' => ['nullable', Rule::in(['low', 'medium', 'high', 'critical'])],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        if (empty($validated['category_id']) && empty($validated['urgency'])) {
            abort(422, 'At least one of category_id or urgency must be provided.');
        }

        // Snapshot the most recent model prediction *before* we touch
        // anything -- this is what /feedback needs as "original_prediction"
        // and it must reflect what the AI actually said, not what the
        // ticket currently holds after our own update below.
        $originalModelPrediction = $ticket->classifications()
            ->where('source', 'model')
            ->latest('created_at')
            ->first();

        $originalCategorySlug = $originalModelPrediction?->predictedCategory?->slug
            ?? $ticket->category?->slug
            ?? 'general_inquiry';
        $originalUrgency = $originalModelPrediction?->predicted_urgency ?? $ticket->urgency ?? 'medium';
        $originalSentiment = $originalModelPrediction?->predicted_sentiment ?? $ticket->sentiment ?? 'neutral';
        $originalConfidence = (float) ($originalModelPrediction?->confidence ?? $ticket->classification_confidence ?? 0.0);

        $corrected = [];
        $newCategory = null;
        $previousStatus = $ticket->status;

        DB::transaction(function () use (
            $validated, $ticket, $agent, $previousStatus, &$corrected, &$newCategory
        ) {
            $updates = [
                'classification_source' => 'agent_override',
                'classified_at' => now(),
            ];

            if (!empty($validated['category_id'])) {
                $newCategory = Category::findOrFail($validated['category_id']);
                $updates['category_id'] = $newCategory->id;
                // Re-routing follows the new category's default team,
                // unless the ticket was already manually assigned a team.
                $updates['team_id'] = $newCategory->default_team_id ?? $ticket->team_id;
                $corrected['category'] = $newCategory->slug;
            }

            if (!empty($validated['urgency'])) {
                $updates['urgency'] = $validated['urgency'];
                $corrected['urgency'] = $validated['urgency'];
            }

            $ticket->update($updates);

            TicketClassification::create([
                'ticket_id' => $ticket->id,
                'source' => 'agent_feedback',
                'predicted_category_id' => $newCategory?->id ?? $ticket->category_id,
                'predicted_urgency' => $validated['urgency'] ?? $ticket->urgency,
                'predicted_sentiment' => $ticket->sentiment,
                'confidence' => null, // human correction, not a model confidence score
                'raw_response' => null,
                'corrected_by' => $agent->id,
                'correction_reason' => $validated['reason'] ?? null,
            ]);

            TicketStatusHistory::create([
                'ticket_id' => $ticket->id,
                'from_status' => $previousStatus,
                'to_status' => $ticket->status,
                'changed_by' => $agent->id,
            ]);
        });

        $feedbackPayload = [
            'ticket_id' => $ticket->id,
            'original_prediction' => [
                'category' => $originalCategorySlug,
                'urgency' => $originalUrgency,
                'sentiment' => $originalSentiment,
                'confidence' => $originalConfidence,
            ],
            'corrected' => $corrected,
            'corrected_by_agent_id' => $agent->id,
            'reason' => $validated['reason'] ?? null,
        ];

        // Fire-and-forget: the agent's UI should not wait on this
        // network round-trip to FastAPI. dispatch()->afterResponse()
        // runs the closure after the HTTP response has already been
        // sent to the client.
        dispatch(function () use ($ml, $feedbackPayload) {
            $ml->sendFeedback($feedbackPayload);
        })->afterResponse();

        $freshTicket = $ticket->fresh(['category', 'team', 'assignedAgent']);

        broadcast(new TicketClassified($freshTicket))->toOthers();

        return response()->json([
            'data' => $freshTicket,
        ]);
    }
}
