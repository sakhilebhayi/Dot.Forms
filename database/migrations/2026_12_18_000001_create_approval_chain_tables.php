<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Approval chains (docs/programme/APPROVAL_CHAINS_PLAN.md): a form's steps, in order, and the decisions taken on each
 * copy. Adds two tables and changes nothing that exists; the single stamp on form_submissions stays as it is.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('form_approval_steps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('form_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('position');
            $table->string('label', 60);
            // The named people who may decide this step: 1 to 5 user ids, all members of the form's team.
            $table->json('approver_ids');
            $table->timestamps();

            $table->unique(['form_id', 'position']);
        });

        Schema::create('submission_approvals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('form_submission_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('position');
            // A snapshot of the step as it was when the copy came in, so changing the form's chain moves nobody's approval.
            $table->string('label', 60);
            $table->json('approver_ids');
            $table->string('decision', 16)->nullable();
            $table->string('reason', 500)->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->unique(['form_submission_id', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('submission_approvals');
        Schema::dropIfExists('form_approval_steps');
    }
};
