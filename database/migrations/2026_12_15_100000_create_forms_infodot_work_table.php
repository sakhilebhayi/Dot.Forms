<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Actionable workflows W2 (work contract 0.4.2): a step of a business process in InfoDot that is done here as a form.
 * One row per InfoDot step; the source is unique, so the same step sent twice finds the form already made. The table is
 * prefixed because this database may be shared with other Dot platforms.
 *
 * A form is finished when it is published (forms.published_at is set; closing on a date keeps it, taking it out of use
 * clears it). Who published it is kept here, not on forms, because only a step's form needs to say.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('forms_infodot_work', function (Blueprint $table) {
            $table->id();
            $table->foreignId('team_id')->constrained('teams')->cascadeOnDelete();
            $table->string('source', 120)->unique();
            // Null once the form is deleted: the row stays so the step reads as cancelled.
            $table->foreignId('form_id')->nullable()->constrained('forms')->nullOnDelete();
            $table->foreignId('published_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('link', 500)->nullable();
            $table->string('context', 255)->nullable();
            $table->timestamps();
            $table->index('form_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('forms_infodot_work');
    }
};
