<?php

namespace App\Models;

use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable;

    protected $fillable = [
        'name',
        'email',
        'password',
        'role',
        'team_id',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    // ------------------------------------------------------------------
    // Relationships
    // ------------------------------------------------------------------

    /** The team this user belongs to, if they're an agent/admin. */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    /** Tickets this user submitted as a customer. */
    public function ticketsSubmitted(): HasMany
    {
        return $this->hasMany(Ticket::class, 'customer_id');
    }

    /** Tickets this user is currently assigned to work as an agent. */
    public function ticketsAssigned(): HasMany
    {
        return $this->hasMany(Ticket::class, 'assigned_agent_id');
    }

    /** Status-history rows this user personally triggered (agent actions). */
    public function statusChangesMade(): HasMany
    {
        return $this->hasMany(TicketStatusHistory::class, 'changed_by');
    }

    /** Classification corrections this user made as an agent. */
    public function classificationCorrections(): HasMany
    {
        return $this->hasMany(TicketClassification::class, 'corrected_by');
    }

    // ------------------------------------------------------------------
    // Role helpers
    // ------------------------------------------------------------------

    public function isCustomer(): bool
    {
        return $this->role === 'customer';
    }

    public function isAgent(): bool
    {
        return $this->role === 'agent';
    }

    public function isAdmin(): bool
    {
        return $this->role === 'admin';
    }

    /** True for anyone allowed to triage/override ticket classifications. */
    public function canTriage(): bool
    {
        return in_array($this->role, ['agent', 'admin'], true);
    }
}
