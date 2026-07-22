<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Categories are content labels ("Bug Report", "Refund Request") and
     * are intentionally decoupled from teams: a category has a *default*
     * team for routing, but the two concepts can evolve independently
     * (e.g. re-routing all "billing_issue" tickets to a new team without
     * renaming the category itself).
     */
    public function up(): void
    {
        Schema::create('categories', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            // Matches the `label` slugs returned by the ML service's
            // /classify endpoint (e.g. "bug_report", "billing_issue").
            $table->string('slug', 100)->unique();
            $table->foreignId('default_team_id')
                ->nullable()
                ->constrained('teams')
                ->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('categories');
    }
};
