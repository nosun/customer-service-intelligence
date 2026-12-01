<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gmail_spam_reviews', function (Blueprint $table): void {
            $table->id();
            $table->string('mailbox');
            $table->string('gmail_message_id');
            $table->string('gmail_thread_id')->nullable();
            $table->string('content_hash', 64);
            $table->text('subject')->nullable();
            $table->string('verdict')->nullable();
            $table->decimal('confidence', 5, 4)->nullable();
            $table->json('analysis')->nullable();
            $table->string('model')->nullable();
            $table->string('state')->default('pending');
            $table->text('error')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('restored_at')->nullable();
            $table->timestamps();
            $table->unique(['mailbox', 'gmail_message_id']);
        });
        Schema::create('gmail_spam_review_runs', function (Blueprint $table): void {
            $table->id();
            $table->string('mailbox');
            $table->string('query');
            $table->string('status')->default('running');
            $table->json('report')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->string('notification_status')->default('pending')->index();
            $table->timestamp('notified_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gmail_spam_review_runs');
        Schema::dropIfExists('gmail_spam_reviews');
    }
};
