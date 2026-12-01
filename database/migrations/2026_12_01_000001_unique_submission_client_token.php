<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * EA-2 (F-08): one copy per page token. A concurrent retry of the same submit could pass
 * the check-then-insert guard and lodge two copies (and two emails). Any duplicates that
 * already exist keep their rows; only the later ones lose the token.
 */
return new class extends Migration
{
    public function up(): void
    {
        $duplicates = DB::table('form_submissions')
            ->select('form_id', 'client_token', DB::raw('MIN(id) as keep_id'))
            ->whereNotNull('client_token')
            ->groupBy('form_id', 'client_token')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        foreach ($duplicates as $duplicate) {
            DB::table('form_submissions')
                ->where('form_id', $duplicate->form_id)
                ->where('client_token', $duplicate->client_token)
                ->where('id', '!=', $duplicate->keep_id)
                ->update(['client_token' => null]);
        }

        Schema::table('form_submissions', function (Blueprint $table): void {
            $table->dropIndex(['form_id', 'client_token']);
            $table->unique(['form_id', 'client_token']);
        });
    }

    public function down(): void
    {
        Schema::table('form_submissions', function (Blueprint $table): void {
            $table->dropUnique(['form_id', 'client_token']);
            $table->index(['form_id', 'client_token']);
        });
    }
};
