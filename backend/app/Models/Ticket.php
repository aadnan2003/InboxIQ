<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class Ticket extends Model
{
    use HasFactory;

    protected $fillable = [
        'uuid',
        'customer_id',
        'assigned_agent_id',
        'team_id',
        'category_id',
        'subject',
        'body',
        'status',
        'urgency',
        'sentiment',
        'classification_source',
        'classification_confidence',
        'classified_at',
    ];

    protected function casts(): array
    {
        return [
            'classification_confidence' => 'decimal:3',
            'classified_at' => 'datetime',
        ];
    }

    /**
     * Every ticket gets a public-facing UUID the moment it's created,
     * so callers never have to remember to set one themselves and the
     * auto-increment `id` never has to be exposed in a customer-visible
     * URL or email.
     */
    protected static function booted(): void
    {
        static::creating(function (Ticket $ticket) {
            if (empty($ticket->uuid)) {
                $ticket->uuid = (string) Str::uuid();
            }
        });
    }

    /** Route-model binding by UUID instead of the internal auto-increment id. */
    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    // ------------------------------------------------------------------
    // Relationships
    // ------------------------------------------------------------------

    public function customer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'customer_id');
    }

    public function assignedAgent(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_agent_id');
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /** Full append-only status transition log for this ticket. */
    public function statusHistory(): HasMany
    {
        return $this->hasMany(TicketStatusHistory::class);
    }

    /** Full audit trail of every model prediction + agent correction. */
    public function classifications(): HasMany
    {
        return $this->hasMany(TicketClassification::class);
    }

    /** The most recent classification log entry, model or agent-sourced. */
    public function latestClassification(): HasMany
    {
        return $this->classifications()->latest('created_at');
    }

    // ------------------------------------------------------------------
    // Convenience helpers
    // ------------------------------------------------------------------

    public function isUnclassified(): bool
    {
        return $this->classification_source === 'unclassified';
    }

    public function wasAgentOverridden(): bool
    {
        return $this->classification_source === 'agent_override';
    }
}
