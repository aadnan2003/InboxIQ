<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TicketClassification extends Model
{
    use HasFactory;

    /**
     * This table is append-only by design (an audit log), so it tracks
     * only `created_at` -- there is no `updated_at` column to manage.
     */
    const UPDATED_AT = null;

    protected $fillable = [
        'ticket_id',
        'source',
        'model_version',
        'predicted_category_id',
        'predicted_urgency',
        'predicted_sentiment',
        'confidence',
        'raw_response',
        'corrected_by',
        'correction_reason',
    ];

    protected function casts(): array
    {
        return [
            'confidence' => 'decimal:3',
            'raw_response' => 'array',
            'created_at' => 'datetime',
        ];
    }

    // ------------------------------------------------------------------
    // Relationships
    // ------------------------------------------------------------------

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class);
    }

    public function predictedCategory(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'predicted_category_id');
    }

    /** The agent who made this correction, only set when source = agent_feedback. */
    public function correctedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'corrected_by');
    }

    // ------------------------------------------------------------------
    // Convenience helpers
    // ------------------------------------------------------------------

    public function isModelPrediction(): bool
    {
        return $this->source === 'model';
    }

    public function isAgentFeedback(): bool
    {
        return $this->source === 'agent_feedback';
    }
}
