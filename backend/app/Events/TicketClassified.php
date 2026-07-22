<?php

namespace App\Events;

use App\Models\Ticket;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PresenceChannel;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Broadcast the instant a ticket's classification changes -- whether
 * that's the AI's initial prediction landing (via ClassifyTicketJob) or
 * an agent's manual override (via TicketController::override).
 *
 * Broadcast on TWO private channels:
 *   - `tickets.{uuid}`  so anyone with that ticket's detail view open
 *     (customer or agent) gets a live update without polling.
 *   - `teams.{team_id}` so an agent's ticket-board/kanban view updates
 *     live when a *new* ticket lands in their queue, without them
 *     having any single ticket's detail view open yet.
 *
 * Authorization for both channels is defined in routes/channels.php
 * (not generated here) -- e.g. a customer may only listen on their own
 * ticket's channel, an agent only on their own team's channel.
 */
class TicketClassified implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public readonly Ticket $ticket,
    ) {
        // Eager-load relationships needed by broadcastWith() up front so
        // the queue worker that dispatches this event doesn't trigger
        // lazy-loaded queries at serialization time.
        $this->ticket->loadMissing(['category', 'team', 'assignedAgent']);
    }

    /**
     * @return array<int, Channel>
     */
    public function broadcastOn(): array
    {
        $channels = [
            new PrivateChannel("tickets.{$this->ticket->uuid}"),
        ];

        if ($this->ticket->team_id) {
            $channels[] = new PrivateChannel("teams.{$this->ticket->team_id}");
        }

        return $channels;
    }

    /** Custom event name so the Vue client can listen for a stable,
     *  explicit name instead of the fully-qualified PHP class name. */
    public function broadcastAs(): string
    {
        return 'ticket.classified';
    }

    /**
     * The payload delivered to Echo listeners on the frontend. Kept
     * intentionally flat and small -- only what the ticket board/detail
     * view needs to update its badges without a follow-up API call.
     *
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'ticket' => [
                'uuid' => $this->ticket->uuid,
                'subject' => $this->ticket->subject,
                'status' => $this->ticket->status,
                'urgency' => $this->ticket->urgency,
                'sentiment' => $this->ticket->sentiment,
                'classification_source' => $this->ticket->classification_source,
                'classification_confidence' => $this->ticket->classification_confidence,
                'classified_at' => $this->ticket->classified_at?->toIso8601String(),
                'category' => $this->ticket->category ? [
                    'id' => $this->ticket->category->id,
                    'name' => $this->ticket->category->name,
                    'slug' => $this->ticket->category->slug,
                ] : null,
                'team' => $this->ticket->team ? [
                    'id' => $this->ticket->team->id,
                    'name' => $this->ticket->team->name,
                    'slug' => $this->ticket->team->slug,
                ] : null,
                'assigned_agent' => $this->ticket->assignedAgent ? [
                    'id' => $this->ticket->assignedAgent->id,
                    'name' => $this->ticket->assignedAgent->name,
                ] : null,
            ],
        ];
    }
}
