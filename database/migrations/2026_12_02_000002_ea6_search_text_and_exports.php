<?php

use App\Support\AnswerSearch;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * EA-6 (F-06, P-02): a normalised searchable text column on each copy, kept in step on
 * write, and the table that tracks a queued export. Additive. The backfill writes one
 * small row at a time (never a long write transaction), so it is safe on the live SQLite
 * file; until a copy is backfilled the search still finds it the old way.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('form_submissions', 'search_text')) {
            Schema::table('form_submissions', function (Blueprint $table): void {
                $table->text('search_text')->nullable()->after('data');
            });
        }

        if (! Schema::hasTable('form_exports')) {
            Schema::create('form_exports', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->foreignId('team_id')->constrained()->cascadeOnDelete();
                $table->foreignId('form_id')->constrained()->cascadeOnDelete();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->string('format', 8);
                $table->json('field_ids');
                $table->string('status', 12)->default('pending');
                $table->string('path')->nullable();
                $table->unsignedInteger('row_count')->nullable();
                $table->timestamp('completed_at')->nullable();
                $table->timestamp('expires_at')->nullable();
                $table->timestamps();
                $table->index(['form_id', 'user_id', 'created_at']);
                $table->index('expires_at');
            });
        }

        AnswerSearch::backfill();
    }

    public function down(): void
    {
        Schema::dropIfExists('form_exports');

        if (Schema::hasColumn('form_submissions', 'search_text')) {
            Schema::table('form_submissions', fn (Blueprint $table) => $table->dropColumn('search_text'));
        }
    }
};
