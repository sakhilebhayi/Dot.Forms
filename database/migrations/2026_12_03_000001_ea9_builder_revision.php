<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * EA-9 (N-F1): a counter the builder compares before it saves, so a tab that has been open since before another editor's save
 * cannot delete the fields that editor added. Without a websocket there is no live "someone changed this" banner to rely on.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('forms', 'builder_revision')) {
            Schema::table('forms', function (Blueprint $table) {
                $table->unsignedInteger('builder_revision')->default(0);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('forms', 'builder_revision')) {
            Schema::table('forms', function (Blueprint $table) {
                $table->dropColumn('builder_revision');
            });
        }
    }
};
