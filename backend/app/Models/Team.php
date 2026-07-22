<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Team extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'slug',
    ];

    // ------------------------------------------------------------------
    // Relationships
    // ------------------------------------------------------------------

    /** Agents/admins whose home team this is. */
    public function agents(): HasMany
    {
        return $this->hasMany(User::class);
    }

    /** Tickets currently routed to this team. */
    public function tickets(): HasMany
    {
        return $this->hasMany(Ticket::class);
    }

    /** Categories that default-route to this team. */
    public function defaultCategories(): HasMany
    {
        return $this->hasMany(Category::class, 'default_team_id');
    }
}
