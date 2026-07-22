<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tickets', function (Blueprint $table) {
            $table->id();

            // Public-facing identifier. Never expose the auto-increment
            // `id` in customer-visible URLs/emails.
            $table->uuid('uuid')->unique();

            $table->foreignId('customer_id')
                ->constrained('users')
                ->cascadeOnDelete();

            $table->foreignId('assigned_agent_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->foreignId('team_id')
                ->nullable()
                ->constrained('teams')
                ->nullOnDelete();

            $table->foreignId('category_id')
                ->nullable()
                ->constrained('categories')
                ->nullOnDelete();

            $table->string('subject', 255);
            $table->text('body');

            $table->enum('status', ['open', 'in_progress', 'resolved', 'closed'])
                ->default('open');

            $table->enum('urgency', ['low', 'medium', 'high', 'critical'])
                ->nullable();

            $table->enum('sentiment', ['positive', 'neutral', 'negative'])
                ->nullable();

            // Drives the UI badge: "AI-classified" vs "agent override" vs
            // "still waiting on classification" (e.g. ML service was down).
            $table->enum('classification_source', ['ai', 'agent_override', 'unclassified'])
                ->default('unclassified');

            // 0.000-1.000, mirrors the confidence returned by /classify.
            $table->decimal('classification_confidence', 4, 3)->nullable();
            $table->timestamp('classified_at')->nullable();

            $table->timestamps();

            $table->index(['status', 'team_id']);
            $table->index(['status', 'urgency']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tickets');
    }
};
