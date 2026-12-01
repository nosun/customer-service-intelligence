<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_question_agent_runs', function (Blueprint $table): void {
            $table->string('id', 32)->primary();
            $table->foreignId('product_question_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_question_draft_id')->nullable()->constrained()->nullOnDelete();
            $table->string('status')->index();
            $table->string('input_hash', 64);
            $table->json('input_snapshot');
            $table->json('candidate')->nullable();
            $table->json('review')->nullable();
            $table->json('confirmation_questions')->nullable();
            $table->text('error_message')->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->index(['product_question_id', 'input_hash']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_question_agent_runs');
    }
};
