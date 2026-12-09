<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['parent_child_relationships', 'partnerships'] as $table) {
            Schema::table($table, function (Blueprint $table) {
                $table->unsignedBigInteger('lock_version')->default(1);
            });
        }
    }

    public function down(): void
    {
        foreach (['parent_child_relationships', 'partnerships'] as $table) {
            Schema::table($table, function (Blueprint $table) {
                $table->dropColumn('lock_version');
            });
        }
    }
};
