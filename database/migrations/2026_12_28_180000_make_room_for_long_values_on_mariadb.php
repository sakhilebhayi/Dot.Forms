<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * SQLite keeps text of any length; MariaDB refuses what does not fit. The builder accepts web addresses of 2,048 characters, and the searchable
 * text of a copy (20,000 characters) can pass the 64 KB of a `text` column. Nothing to do on SQLite, where these columns have no limit.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            return;
        }

        Schema::table('form_integrations', function (Blueprint $table) {
            $table->string('url', 2048)->change();
        });

        Schema::table('form_submissions', function (Blueprint $table) {
            $table->mediumText('search_text')->nullable()->change();
        });

        foreach (['forms', 'form_versions', 'form_templates'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->mediumText('description')->nullable()->change();
            });
        }
    }

    public function down(): void
    {
        // Nothing: the narrower columns could cut what is stored by then.
    }
};
