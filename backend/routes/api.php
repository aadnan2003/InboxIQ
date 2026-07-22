<?php

use App\Http\Controllers\TicketController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| InboxIQ API Routes
|--------------------------------------------------------------------------
|
| All routes here are automatically prefixed with /api by Laravel's
| RouteServiceProvider. The `auth:sanctum` group covers everything that
| requires a logged-in agent/admin (or an authenticated customer, for
| `show`); ticket creation stays outside that group on purpose so a
| guest can submit a ticket with no account at all.
|
*/

Route::get('/health', function () {
    return response()->json([
        'status' => 'ok',
        'service' => 'inboxiq-laravel',
        'time' => now()->toIso8601String(),
    ]);
});

// Public: guest ticket submission. TicketController::store() handles
// both an authenticated customer (via the sanctum guard resolving the
// bearer token, if one is present) and a guest identified by
// customer_name/customer_email, creating a customer-role User on the
// fly for the latter. No `auth:sanctum` middleware here deliberately —
// requiring auth would make guest submission impossible.
Route::post('/tickets', [TicketController::class, 'store']);

Route::middleware('auth:sanctum')->group(function () {
    // Viewing a ticket requires being the customer who filed it, the
    // assigned agent, a same-team agent, or an admin -- enforced inside
    // TicketController::show().
    Route::get('/tickets/{ticket}', [TicketController::class, 'show']);

    // Overriding a classification requires agent/admin role -- enforced
    // inside TicketController::override() via $user->canTriage().
    Route::patch('/tickets/{ticket}/override', [TicketController::class, 'override']);
});
