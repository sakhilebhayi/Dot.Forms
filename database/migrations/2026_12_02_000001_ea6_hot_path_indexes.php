<?php

use App\Support\Database\IndexDropper;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * EA-6 (P-04): indexes for the hot lookups that had none. Additive and idempotent: it
 * only creates what is missing, on SQLite and PostgreSQL alike, and never rewrites a row.
 * (form_submissions.form_id is already the left edge of three composite indexes.)
 */
return new class extends Migration
{
    /** @var array<string, array<string, array<int, string>>> table => index name => columns */
    private array $indexes = [
        'form_fields' => ['form_fields_form_id_order_index' => ['form_id', 'order']],
        'forms' => [
            'forms_team_id_index' => ['team_id'],
            'forms_user_id_index' => ['user_id'],
        ],
        'form_submissions' => [
            'form_submissions_submitted_at_index' => ['submitted_at'],
            'form_submissions_assigned_to_index' => ['assigned_to'],
            'form_submissions_user_id_index' => ['user_id'],
            'form_submissions_decided_by_index' => ['decided_by'],
        ],
        'form_user_roles' => ['form_user_roles_user_id_index' => ['user_id']],
        'ai_suggestions' => ['ai_suggestions_form_id_index' => ['form_id']],
    ];

    public function up(): void
    {
        foreach ($this->indexes as $table => $indexes) {
            foreach ($indexes as $name => $columns) {
                if (Schema::hasIndex($table, $name)) {
                    continue;
                }

                Schema::table($table, fn (Blueprint $t) => $t->index($columns, $name));
            }
        }
    }

    public function down(): void
    {
        foreach ($this->indexes as $table => $indexes) {
            foreach (array_keys($indexes) as $name) {
                if (Schema::hasIndex($table, $name)) {
                    IndexDropper::dropKeepingForeignKeys($table, $name);
                }
            }
        }
    }
};
