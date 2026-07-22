<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The AI audit log. `tickets` holds *current* classification state;
     * this table holds the *full history* of every model prediction and
     * every agent correction, independent of what ends up on the ticket
     * row. This is the table a future retraining job would export from,
     * and the `raw_response` column preserves the exact FastAPI payload
     * for debugging/reproducibility even as the schema around it evolves.
     */
    public function up(): void
    {
        Schema::create('ticket_classifications', function (Blueprint $table) {
            $table->id();

            $table->foreignId('ticket_id')
                ->constrained('tickets')
                ->cascadeOnDelete();

            $table->enum('source', ['model', 'agent_feedback']);

            // e.g. "baseline_v1.0" - lets you correlate predictions with
            // exactly which model produced them once you have more than one.
            $table->string('model_version', 50)->nullable();

            $table->foreignId('predicted_category_id')
                ->nullable()
                ->constrained('categories')
                ->nullOnDelete();

            $table->string('predicted_urgency', 20)->nullable();
            $table->string('predicted_sentiment', 20)->nullable();
            $table->decimal('confidence', 4, 3)->nullable();

            // Full FastAPI response body, verbatim.
            $table->json('raw_response')->nullable();

            $table->foreignId('corrected_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->string('correction_reason', 255)->nullable();

            $table->timestamp('created_at')->useCurrent();

            $table->index('ticket_id');
            $table->index('source');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ticket_classifications');
    }
};
