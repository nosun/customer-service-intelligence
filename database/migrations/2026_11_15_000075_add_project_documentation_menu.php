<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table(config('admin.database.menu_table'))->updateOrInsert(['uri' => 'docs'], [
            'parent_id' => 0,
            'order' => 90,
            'title' => '项目文档',
            'icon' => 'fa-book',
            'permission' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table(config('admin.database.menu_table'))->where('uri', 'docs')->delete();
    }
};
