<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'mysql') {
            Schema::table('product_question_agent_runs', function (Blueprint $table): void {
                $table->unsignedBigInteger('active_product_question_id')->nullable()
                    ->virtualAs("CASE WHEN status IN ('queued', 'running') THEN product_question_id ELSE NULL END");
                $table->unique('active_product_question_id', 'product_question_agent_one_active');
            });

            return;
        }
        DB::statement("CREATE UNIQUE INDEX product_question_agent_one_active ON product_question_agent_runs(product_question_id) WHERE status IN ('queued', 'running')");
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            Schema::table('product_question_agent_runs', function (Blueprint $table): void {
                $table->dropUnique('product_question_agent_one_active');
                $table->dropColumn('active_product_question_id');
            });

            return;
        }
        DB::statement('DROP INDEX IF EXISTS product_question_agent_one_active');
    }
};
