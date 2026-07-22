<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Extends Laravel's default `users` table (created by the framework's
     * stock migration) to support InboxIQ's single-table customer/agent
     * model. `password` is left nullable at the framework level already
     * handles guests via Sanctum/session differently — customers who
     * never authenticate simply never get a password set.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->enum('role', ['customer', 'agent', 'admin'])
                ->default('customer')
                ->after('email');

            $table->foreignId('team_id')
                ->nullable()
                ->after('role')
                ->constrained('teams')
                ->nullOnDelete();

            $table->index('role');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropForeign(['team_id']);
            $table->dropIndex(['role']);
            $table->dropColumn(['role', 'team_id']);
        });
    }
};
