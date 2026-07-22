<?php

use App\Models\Ticket;
use App\Models\User;
use Illuminate\Support\Facades\Broadcast;

/*
|--------------------------------------------------------------------------
| Broadcast Channels
|--------------------------------------------------------------------------
|
| Authorization callbacks for the private channels TicketClassified
| broadcasts on. Both are deliberately conservative: return false (not
| an exception) for anyone who doesn't clearly qualify, since a wrongly
| authorized channel silently leaks another customer's ticket updates.
|
*/

/**
 * `tickets.{uuid}` - anyone with a legitimate reason to watch this
 * specific ticket's live updates: the customer who filed it, its
 * assigned agent, any agent on the team it's routed to, or an admin.
 */
Broadcast::channel('tickets.{uuid}', function (User $user, string $uuid) {
    $ticket = Ticket::where('uuid', $uuid)->first();

    if (!$ticket) {
        return false;
    }

    if ($ticket->customer_id === $user->id) {
        return true;
    }

    if ($ticket->assigned_agent_id === $user->id) {
        return true;
    }

    if ($user->canTriage() && $ticket->team_id !== null && $user->team_id === $ticket->team_id) {
        return true;
    }

    return $user->isAdmin();
});

/**
 * `teams.{teamId}` - the team-wide feed used by an agent's kanban/board
 * view to learn about newly-routed tickets without having any single
 * ticket's detail view open. Only staff on that team (or an admin) may
 * subscribe; customers never have a reason to listen on a team channel.
 */
Broadcast::channel('teams.{teamId}', function (User $user, int $teamId) {
    if (!$user->canTriage()) {
        return false;
    }

    return $user->isAdmin() || (int) $user->team_id === $teamId;
});
