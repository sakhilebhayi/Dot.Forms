<?php

use App\Support\Database\IndexDropper;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * EA-3 (POPIA): what a respondent agreed to, and who did what with personal data.
 * - form_submissions.consent_at / consent_text: the moment and the exact wording a
 *   respondent ticked (D-01). Null on copies lodged without a consent box.
 * - form_audit_events: exports, deletions, erasures, downloads and decisions (D-06).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('form_submissions', function (Blueprint $table): void {
            $table->timestamp('consent_at')->nullable()->after('user_agent');
            $table->string('consent_text', 255)->nullable()->after('consent_at');
            $table->index(['form_id', 'submitted_at']);
        });

        Schema::create('form_audit_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('form_id')->nullable()->index();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('action', 64);
            $table->json('meta')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['team_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('form_audit_events');

        IndexDropper::dropKeepingForeignKeys('form_submissions', 'form_submissions_form_id_submitted_at_index');

        Schema::table('form_submissions', function (Blueprint $table): void {
            $table->dropColumn(['consent_at', 'consent_text']);
        });
    }
};
