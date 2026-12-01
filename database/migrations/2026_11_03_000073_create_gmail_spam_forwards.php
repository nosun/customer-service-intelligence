<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gmail_spam_forwards', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('gmail_spam_review_id')->constrained('gmail_spam_reviews')->cascadeOnDelete();
            $table->string('recipient');
            $table->string('message_id_header')->unique();
            $table->string('state')->default('pending');
            $table->string('sent_message_id')->nullable();
            $table->timestamp('forwarded_at')->nullable();
            $table->text('error')->nullable();
            $table->timestamps();
            $table->unique(['gmail_spam_review_id', 'recipient']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gmail_spam_forwards');
    }
};
