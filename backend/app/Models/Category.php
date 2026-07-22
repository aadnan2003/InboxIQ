<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Category extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'slug',
        'default_team_id',
    ];

    // ------------------------------------------------------------------
    // Relationships
    // ------------------------------------------------------------------

    /** The team a ticket in this category routes to by default. */
    public function defaultTeam(): BelongsTo
    {
        return $this->belongsTo(Team::class, 'default_team_id');
    }

    /** Tickets currently classified into this category. */
    public function tickets(): HasMany
    {
        return $this->hasMany(Ticket::class);
    }

    /** Every classification log entry (model + agent) that named this category. */
    public function classifications(): HasMany
    {
        return $this->hasMany(TicketClassification::class, 'predicted_category_id');
    }
}
