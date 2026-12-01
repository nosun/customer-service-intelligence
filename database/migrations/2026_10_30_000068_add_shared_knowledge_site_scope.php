<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('knowledge_articles', function (Blueprint $table): void {
            // NULL retains the existing global/single-site semantics.
            $table->json('site_keys')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('knowledge_articles', fn (Blueprint $table) => $table->dropColumn('site_keys'));
    }
};
