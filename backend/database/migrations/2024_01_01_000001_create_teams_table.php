<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Teams are the org-level routing unit (e.g. "Billing", "Technical").
     * Created before `users` gets its team_id foreign key, and before
     * `categories` gets its default_team_id foreign key.
     */
    public function up(): void
    {
        Schema::create('teams', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            // Stable machine-readable key. This is the value the ML
            // service's category->team routing logic keys off of, so it
            // must never silently change once ticket data references it.
            $table->string('slug', 100)->unique();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('teams');
    }
};
